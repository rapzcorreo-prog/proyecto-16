<?php
declare(strict_types=1);

namespace App\Core\Database;

use RuntimeException;
use Throwable;

final class MigrationExecutionException extends RuntimeException
{
    public function __construct(string $version, Throwable $previous)
    {
        parent::__construct('Falló la migración ' . $version . '; la transacción se revirtió.', 0, $previous);
    }
}
