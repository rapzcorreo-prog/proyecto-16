<?php
declare(strict_types=1);

use App\Core\Config\EnvironmentConfig;
use App\Core\Database\DatabaseManager;
use App\Core\Database\MigrationRunner;
use App\Core\Logging\Logger;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

$root = dirname(__DIR__);
$logger = new Logger($root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'log'
    . DIRECTORY_SEPARATOR . 'application.log');

try {
    $configuration = EnvironmentConfig::load($root);
    $connection = (new DatabaseManager($configuration))->connection();
    $runner = new MigrationRunner(
        $connection,
        $root . DIRECTORY_SEPARATOR . 'migrations',
        $logger,
    );
    $applied = $runner->migrate();
    echo $applied === []
        ? "Migraciones al día; no hay migraciones pendientes.\n"
        : 'Migraciones aplicadas: ' . implode(', ', $applied) . PHP_EOL;
} catch (Throwable $exception) {
    $logger->error('migrations', 'El comando de migración terminó con error.', [
        'exception' => $exception::class,
    ]);
    fwrite(STDERR, "Error al ejecutar migraciones. Revise var/log/application.log.\n");
    exit(1);
}
