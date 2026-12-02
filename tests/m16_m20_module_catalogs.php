<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$databasePath = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'data'
    . DIRECTORY_SEPARATOR . 'system16.sqlite';
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "Falta el controlador PDO SQLite; no se puede validar el catálogo contra la base real.\n");
    exit(1);
}

$pdo = new PDO('sqlite:' . $databasePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys=ON');
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Falló la validación MVC M16–M20: ' . $message);
    }
};

$modules = [
    'M16_EInvoicing' => 'm16',
    'M17_PDFReports' => 'm17',
    'M18_ThermalPrinting' => 'm18',
    'M19_QRTraceability' => 'm19',
    'M20_Analytics' => 'm20',
];
$catalogs = [];
foreach ($modules as $folder => $prefix) {
    $base = $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Modules'
        . DIRECTORY_SEPARATOR . $folder;
    $catalogPath = $base . DIRECTORY_SEPARATOR . 'Models' . DIRECTORY_SEPARATOR . 'EntityCatalog.json';
    $data = json_decode((string) file_get_contents($catalogPath), true, 512, JSON_THROW_ON_ERROR);
    $catalogs += $data;
    foreach ([
        'Models/ModuleCatalog.php',
        'Repositories/ModuleRepository.php',
        'Services/' . match ($prefix) {
            'm16' => 'EInvoicingService.php',
            'm17' => 'PDFReportsService.php',
            'm18' => 'ThermalPrintingService.php',
            'm19' => 'QRTraceabilityService.php',
            default => 'AnalyticsService.php',
        },
        'Controllers/' . match ($prefix) {
            'm16' => 'EInvoicingController.php',
            'm17' => 'PDFReportsController.php',
            'm18' => 'ThermalPrintingController.php',
            'm19' => 'QRTraceabilityController.php',
            default => 'AnalyticsController.php',
        },
        'Routes/ModuleRoutes.php',
    ] as $relative) {
        $assert(is_file($base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative)),
            $folder . ' contiene ' . $relative);
    }
}

foreach ($catalogs as $entity => $definition) {
    $table = (string) ($definition['table'] ?? '');
    $tableCheck = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=:table");
    $tableCheck->execute([':table' => $table]);
    $assert($tableCheck->fetchColumn() !== false, $entity . ' tiene tabla física');
    $columns = $pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_COLUMN, 1);
    $declared = array_unique(array_merge(array_keys($definition['fields'] ?? []), array_keys($definition['columns'] ?? [])));
    foreach ($declared as $column) {
        $assert(in_array($column, $columns, true), $entity . '.' . $column . ' existe en SQLite');
    }
}

foreach ($catalogs as $entity => $definition) {
    foreach (($definition['fields'] ?? []) as $field => $specification) {
        $type = is_array($specification) ? (string) ($specification[1] ?? '') : '';
        if (str_starts_with($type, 'ref:')) {
            $target = 'tbl_16_' . substr($type, 4);
            $targetCheck = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=:table");
            $targetCheck->execute([':table' => $target]);
            $assert($targetCheck->fetchColumn() !== false, $entity . '.' . $field . ' referencia ' . $target);
        }
    }
}

$assert(
    (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version='0015_module_runtime_permissions'")->fetchColumn() === 1,
    'la migración de permisos M16–M20 está aplicada',
);
$enabled = $pdo->query("SELECT COUNT(*) FROM tbl_16_m1_module_registry WHERE module_code IN ('M16','M17','M18','M19','M20') AND is_enabled=1")->fetchColumn();
$assert((int) $enabled === 5, 'los cinco módulos están habilitados en el registro');

$integrity = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
$assert($integrity === 'ok', 'integrity_check');
$foreignKeyErrors = $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
$assert($foreignKeyErrors === [], 'foreign_key_check sin errores');

echo 'OK: ' . $assertions . " verificaciones de catálogos y esquema M16–M20.\n";
