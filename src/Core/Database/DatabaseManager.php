<?php
declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Config\EnvironmentConfig;
use PDO;
use PDOException;
use RuntimeException;

final class DatabaseManager
{
    private ?PDO $connection = null;

    public function __construct(private readonly EnvironmentConfig $config)
    {
    }

    public function connection(): PDO
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        if (is_dir($this->config->databasePath)) {
            throw new RuntimeException('APP_DB_PATH apunta a un directorio, no a un archivo.');
        }
        if (!is_file($this->config->databasePath)) {
            throw new RuntimeException(
                'La base de datos no está inicializada. Ejecute php bin/init.php desde la raíz del proyecto.',
            );
        }

        return $this->openConnection(false);
    }

    public function initialize(): PDO
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        if (is_dir($this->config->databasePath)) {
            throw new RuntimeException('APP_DB_PATH apunta a un directorio, no a un archivo.');
        }

        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('El controlador PDO SQLite no está habilitado.');
        }

        $directory = dirname($this->config->databasePath);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('No se pudo preparar el almacenamiento de SQLite.');
        }

        return $this->openConnection(true);
    }

    private function openConnection(bool $initialize): PDO
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('El controlador PDO SQLite no está habilitado.');
        }

        try {
            $timeoutSeconds = max(1, (int) ceil($this->config->busyTimeoutMs / 1000));
            $pdo = new PDO(
                'sqlite:' . $this->config->databasePath,
                null,
                null,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_TIMEOUT => $timeoutSeconds,
                ],
            );
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = ' . $this->config->busyTimeoutMs);
            $pdo->exec('PRAGMA wal_autocheckpoint = 1000');

            $journalMode = strtolower((string) $pdo->query(
                $initialize ? 'PRAGMA journal_mode = WAL' : 'PRAGMA journal_mode',
            )->fetchColumn());
            if ($journalMode !== 'wal') {
                throw new RuntimeException('SQLite no confirmó el modo WAL.');
            }
            if ((int) $pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
                throw new RuntimeException('SQLite no activó las claves foráneas.');
            }
            if ((int) $pdo->query('PRAGMA busy_timeout')->fetchColumn() !== $this->config->busyTimeoutMs) {
                throw new RuntimeException('SQLite no confirmó el tiempo de espera configurado.');
            }

            if (!is_file($this->config->databasePath)) {
                throw new RuntimeException('SQLite no creó el archivo de base de datos esperado.');
            }

            return $this->connection = $pdo;
        } catch (PDOException $exception) {
            throw new RuntimeException('No se pudo inicializar la conexión SQLite.', 0, $exception);
        }
    }
}
