<?php
declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use RuntimeException;

final readonly class SqlFileMigration implements VerifiableMigration
{
    public function __construct(
        private string $filePath,
        private string $expectedChecksum,
    ) {
    }

    public function up(PDO $connection): void
    {
        if (!$connection->inTransaction()) {
            throw new RuntimeException('La migración SQL debe ejecutarse dentro de una transacción.');
        }

        $this->verify();
        $sql = file_get_contents($this->filePath);
        if ($sql === false) {
            throw new RuntimeException('No se pudo leer el archivo SQL de la migración.');
        }

        if ($connection->exec($sql) === false) {
            throw new RuntimeException('SQLite no pudo ejecutar el archivo SQL de la migración.');
        }
    }

    public function verify(): void
    {
        $checksum = hash_file('sha256', $this->filePath);
        if ($checksum === false || !hash_equals($this->expectedChecksum, $checksum)) {
            throw new RuntimeException('El checksum del archivo SQL no coincide con la migración aprobada.');
        }
    }
}
