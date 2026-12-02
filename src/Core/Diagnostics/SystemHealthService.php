<?php
declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Config\ConfigurationService;
use PDO;
use RuntimeException;

final readonly class SystemHealthService
{
    public function __construct(
        private PDO $connection,
        private ConfigurationService $configuration,
    ) {
    }

    public function report(): array
    {
        $config = $this->configuration->environment();
        $checks = [];
        $checks[] = $this->check('php', PHP_VERSION_ID >= 80300, PHP_VERSION);
        $checks[] = $this->check(
            'pdo_sqlite',
            in_array('sqlite', PDO::getAvailableDrivers(), true),
            in_array('sqlite', PDO::getAvailableDrivers(), true) ? 'disponible' : 'no disponible',
        );

        $sqliteVersion = (string) $this->connection->query('SELECT sqlite_version()')->fetchColumn();
        $checks[] = $this->check('sqlite', version_compare($sqliteVersion, '3.0.0', '>='), $sqliteVersion);

        $journalMode = strtolower((string) $this->connection->query('PRAGMA journal_mode')->fetchColumn());
        $checks[] = $this->check('wal', $journalMode === 'wal', $journalMode);
        $foreignKeys = (int) $this->connection->query('PRAGMA foreign_keys')->fetchColumn();
        $checks[] = $this->check('foreign_keys', $foreignKeys === 1, $foreignKeys === 1 ? 'activadas' : 'desactivadas');
        $busyTimeout = (int) $this->connection->query('PRAGMA busy_timeout')->fetchColumn();
        $checks[] = $this->check(
            'busy_timeout_ms',
            $busyTimeout === $config->busyTimeoutMs,
            (string) $busyTimeout,
        );
        $integrity = (string) $this->connection->query('PRAGMA integrity_check')->fetchColumn();
        $checks[] = $this->check('integrity_check', $integrity === 'ok', $integrity);
        $foreignKeyViolations = $this->connection->query('PRAGMA foreign_key_check')->fetchAll();
        $checks[] = $this->check(
            'foreign_key_check',
            $foreignKeyViolations === [],
            (string) count($foreignKeyViolations),
        );

        $storageWritable = is_writable(dirname($config->databasePath))
            && (!is_file($config->databasePath) || is_writable($config->databasePath));
        $checks[] = $this->check('storage_writable', $storageWritable, $storageWritable ? 'escribible' : 'no escribible');

        $registryExists = (int) $this->connection->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'schema_migrations'",
        )->fetchColumn() === 1;
        $migrationCount = $registryExists
            ? (int) $this->connection->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()
            : null;
        $checks[] = [
            'name' => 'migration_registry',
            'status' => $registryExists ? 'ok' : 'not_initialized',
            'details' => $registryExists ? (string) $migrationCount : 'No inicializado',
        ];

        $failed = array_filter($checks, static fn (array $check): bool => $check['status'] === 'error');

        return [
            'application' => [
                'name' => $config->applicationName,
                'version' => $config->applicationVersion,
                'environment' => $config->environment,
            ],
            'status' => $failed === [] ? 'ok' : 'error',
            'checks' => array_values($checks),
        ];
    }

    private function check(string $name, bool $passed, string $details): array
    {
        return [
            'name' => $name,
            'status' => $passed ? 'ok' : 'error',
            'details' => $details,
        ];
    }
}
