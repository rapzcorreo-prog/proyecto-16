<?php
declare(strict_types=1);

use App\Core\Config\EnvironmentConfig;
use App\Core\Database\DatabaseManager;
use App\Core\Database\MigrationRunner;
use App\Core\Logging\Logger;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

$root = dirname(__DIR__);
$logger = new Logger($root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'log'
    . DIRECTORY_SEPARATOR . 'application.log');

try {
    $configuration = EnvironmentConfig::load($root);
    $connection = (new DatabaseManager($configuration))->initialize();
    $runner = new MigrationRunner(
        $connection,
        $root . DIRECTORY_SEPARATOR . 'migrations',
        $logger,
    );
    $runner->initialize();

    echo 'Base SQLite inicializada: ' . $configuration->databasePath . PHP_EOL;
    echo "Registro técnico schema_migrations disponible; no se ejecutaron migraciones de negocio.\n";
} catch (Throwable $exception) {
    $logger->error('initialization', 'La inicialización de SQLite terminó con error.', [
        'exception' => $exception::class,
    ]);
    fwrite(STDERR, "No se pudo inicializar SQLite. Revise var/log/application.log.\n");
    exit(1);
}
