<?php
declare(strict_types=1);

use App\Core\Config\ConfigurationService;
use App\Core\Config\EnvironmentConfig;
use App\Core\Database\DatabaseManager;
use App\Core\Diagnostics\SystemHealthService;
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
    $connection = (new DatabaseManager($configuration))->connection();
    $report = (new SystemHealthService($connection, new ConfigurationService($configuration)))->report();
    echo json_encode(
        $report,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
    ) . PHP_EOL;
    exit($report['status'] === 'ok' ? 0 : 1);
} catch (Throwable $exception) {
    $logger->error('diagnostics', 'El diagnóstico del sistema terminó con error.', [
        'exception' => $exception::class,
    ]);
    fwrite(STDERR, "No se pudo completar el diagnóstico. Revise var/log/application.log.\n");
    exit(1);
}
