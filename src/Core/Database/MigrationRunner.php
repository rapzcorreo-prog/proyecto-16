<?php
declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Logging\Logger;
use PDO;
use RuntimeException;
use Throwable;

final class MigrationRunner
{
    public function __construct(
        private readonly PDO $connection,
        private readonly string $migrationDirectory,
        private readonly Logger $logger,
    ) {
    }

    public function migrate(): array
    {
        $this->initialize();
        $files = glob($this->migrationDirectory . DIRECTORY_SEPARATOR . '*.php');
        if ($files === false) {
            throw new RuntimeException('No se pudo leer el directorio de migraciones.');
        }
        sort($files, SORT_STRING);

        $available = [];
        foreach ($files as $file) {
            $filename = basename($file);
            if (preg_match('/^(\d{4,}_[a-z][a-z0-9_]*)\.php$/', $filename, $matches) !== 1) {
                throw new RuntimeException('Nombre de migración inválido: ' . $filename);
            }
            $available[$matches[1]] = $file;
        }

        $appliedRows = $this->connection
            ->query('SELECT version, checksum FROM schema_migrations ORDER BY version')
            ->fetchAll();
        foreach ($appliedRows as $row) {
            $version = (string) $row['version'];
            if (!isset($available[$version])) {
                throw new RuntimeException('Falta el archivo de la migración aplicada ' . $version . '.');
            }

            $checksum = hash_file('sha256', $available[$version]);
            if ($checksum === false || !hash_equals((string) $row['checksum'], $checksum)) {
                throw new RuntimeException('Cambió el contenido de la migración aplicada ' . $version . '.');
            }
            $migration = require $available[$version];
            if (!$migration instanceof Migration) {
                throw new RuntimeException(
                    'El archivo ' . basename($available[$version]) . ' no devuelve una migración válida.',
                );
            }
            if ($migration instanceof VerifiableMigration) {
                $migration->verify();
            }
        }

        $appliedVersions = array_fill_keys(array_map(
            static fn (array $row): string => (string) $row['version'],
            $appliedRows,
        ), true);
        $executed = [];

        foreach ($available as $version => $file) {
            if (isset($appliedVersions[$version])) {
                continue;
            }

            $migration = require $file;
            if (!$migration instanceof Migration) {
                throw new RuntimeException('El archivo ' . basename($file) . ' no devuelve una migración válida.');
            }
            $checksum = hash_file('sha256', $file);
            if ($checksum === false) {
                throw new RuntimeException('No se pudo calcular la integridad de ' . basename($file) . '.');
            }

            $startedAt = hrtime(true);
            try {
                $this->connection->beginTransaction();
                $migration->up($this->connection);
                $elapsedMs = (int) ((hrtime(true) - $startedAt) / 1_000_000);
                $statement = $this->connection->prepare(
                    'INSERT INTO schema_migrations (version, checksum, applied_at, execution_time_ms)
                     VALUES (:version, :checksum, :applied_at, :execution_time_ms)',
                );
                $statement->execute([
                    'version' => $version,
                    'checksum' => $checksum,
                    'applied_at' => gmdate(DATE_ATOM),
                    'execution_time_ms' => $elapsedMs,
                ]);
                $this->connection->commit();
                $executed[] = $version;
            } catch (Throwable $exception) {
                if ($this->connection->inTransaction()) {
                    $this->connection->rollBack();
                }
                $this->logger->error('migrations', 'La ejecución de una migración falló.', [
                    'version' => $version,
                    'exception' => $exception::class,
                ]);
                throw new MigrationExecutionException($version, $exception);
            }
        }

        return $executed;
    }

    public function initialize(): void
    {
        $this->ensureRegistry();
    }

    private function ensureRegistry(): void
    {
        if (!is_dir($this->migrationDirectory)) {
            throw new RuntimeException('No existe el directorio de migraciones.');
        }

        $this->connection->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version TEXT PRIMARY KEY,
                checksum TEXT NOT NULL,
                applied_at TEXT NOT NULL,
                execution_time_ms INTEGER NOT NULL CHECK (execution_time_ms >= 0)
            )',
        );
    }
}
