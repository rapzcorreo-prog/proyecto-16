<?php
declare(strict_types=1);

use App\Core\Database\MigrationRunner;
use App\Core\Logging\Logger;

$root = dirname(__DIR__);
require $root . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    throw new RuntimeException('pdo_sqlite es necesario; ejecute con -d extension=pdo_sqlite.');
}

$sourcePath = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'data'
    . DIRECTORY_SEPARATOR . 'system16.sqlite';
$temporaryPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sistema16-m12-m20-' . bin2hex(random_bytes(8)) . '.sqlite';
$source = new PDO('sqlite:' . $sourcePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$source->exec('PRAGMA foreign_keys=ON');
$source->exec('VACUUM INTO ' . $source->quote($temporaryPath));
unset($source);

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException('Falló la prueba de esquema M12–M20: ' . $message);
};
$expectSqlFailure = static function (callable $operation, string $message) use ($assert): void {
    try {
        $operation();
    } catch (PDOException) {
        $assert(true, $message);
        return;
    }
    $assert(false, $message);
};

try {
    $pdo = new PDO('sqlite:' . $temporaryPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA foreign_keys=ON');
    $runner = new MigrationRunner(
        $pdo,
        $root . DIRECTORY_SEPARATOR . 'migrations',
        new Logger($root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'test-m12-m20.log'),
    );
    $runner->migrate();
    $assert($runner->migrate() === [], 'una segunda ejecución no repite migraciones');

    $expectedTables = [
        'tbl_16_m12_customers','tbl_16_m12_customer_addresses','tbl_16_m12_sales_channels',
        'tbl_16_m12_pos_terminals','tbl_16_m12_cash_register_sessions','tbl_16_m12_cash_register_movements',
        'tbl_16_m12_sales','tbl_16_m12_sale_lines','tbl_16_m12_sale_payments','tbl_16_m12_sales_returns',
        'tbl_16_m12_sales_return_lines','tbl_16_m12_customer_interactions','tbl_16_m12_customer_claims',
        'tbl_16_m13_iot_devices','tbl_16_m13_iot_sensors','rel_16_m13_device_assignments',
        'tbl_16_m13_iot_readings','tbl_16_m13_iot_device_events',
        'tbl_16_m14_document_versions','rel_16_m14_document_entity_links',
        'tbl_16_m15_workflow_definitions','tbl_16_m15_workflow_versions','tbl_16_m15_workflow_steps',
        'tbl_16_m15_workflow_instances','tbl_16_m15_workflow_instance_steps','tbl_16_m15_workflow_approvals',
        'tbl_16_m15_workflow_events','tbl_16_m16_tax_document_types','tbl_16_m16_tax_rates',
        'tbl_16_m16_electronic_invoices','tbl_16_m16_electronic_invoice_lines',
        'tbl_16_m16_electronic_invoice_submissions','tbl_16_m16_electronic_invoice_responses',
        'tbl_16_m16_credit_debit_notes','tbl_16_m17_report_definitions','tbl_16_m17_pdf_log',
        'tbl_16_m17_pdf_artifacts','tbl_16_m18_thermal_printers','tbl_16_m18_print_templates',
        'tbl_16_m18_print_jobs','tbl_16_m18_print_job_attempts','tbl_16_m19_qr_identifiers',
        'tbl_16_m19_qr_validation_events','tbl_16_m19_cryptographic_key_references',
        'tbl_16_m20_kpi_definitions','tbl_16_m20_kpi_values','tbl_16_m20_dashboard_definitions',
        'tbl_16_m20_dashboard_widgets','tbl_16_m20_analytics_export_jobs',
    ];
    $assert(count($expectedTables) === 49, 'la lista de tablas esperadas contiene 49 tablas');
    $actual = $pdo->query("SELECT name FROM sqlite_schema WHERE type='table' AND (name LIKE 'tbl_16_m12_%' OR name LIKE 'tbl_16_m13_%' OR name LIKE 'rel_16_m13_%' OR name LIKE 'tbl_16_m14_document_versions' OR name LIKE 'rel_16_m14_%' OR name LIKE 'tbl_16_m15_%' OR name LIKE 'tbl_16_m16_%' OR name LIKE 'tbl_16_m17_%' OR name LIKE 'tbl_16_m18_%' OR name LIKE 'tbl_16_m19_%' OR name LIKE 'tbl_16_m20_%') ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    sort($expectedTables);
    $assert($actual === $expectedTables, 'existen exactamente las 49 tablas oficiales nuevas');
    $businessCount = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_schema WHERE type='table' AND (name LIKE 'tbl_16_%' OR name LIKE 'rel_16_%')")->fetchColumn();
    $assert($businessCount === 120, 'el total de tablas de negocio es 120');
    $assert($pdo->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'integrity_check devuelve ok');
    $assert($pdo->query('PRAGMA foreign_key_check')->fetchAll() === [], 'foreign_key_check no devuelve filas');
    $assert((string) $pdo->query("SELECT checksum FROM schema_migrations WHERE version='0013_m10_finance'")->fetchColumn()
        === hash_file('sha256', $root . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0013_m10_finance.php'),
        'el checksum de 0013 permanece intacto');
    $assert((string) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version='0014_m12_m20_schema'")->fetchColumn() === '1',
        '0014 queda registrada exactamente una vez');
    $assert((int) $pdo->query("SELECT COUNT(*) FROM sqlite_schema WHERE type='index' AND name='ux_m1_document_sequences_id_company'")->fetchColumn() === 1,
        'se agrega clave candidata compuesta para secuencias existentes');

    $insertCompany = $pdo->prepare("INSERT INTO tbl_16_m1_companies(company_code,legal_name) VALUES(?,?)");
    $insertCompany->execute(['TEST-M12-A-' . bin2hex(random_bytes(3)), 'Prueba M12 A']);
    $companyA = (int) $pdo->lastInsertId();
    $insertCompany->execute(['TEST-M12-B-' . bin2hex(random_bytes(3)), 'Prueba M12 B']);
    $companyB = (int) $pdo->lastInsertId();
    $insertBranch = $pdo->prepare("INSERT INTO tbl_16_m1_branches(company_id,branch_code,branch_name) VALUES(?,?,?)");
    $insertBranch->execute([$companyA, 'TEST-A', 'Sucursal A']);
    $branchA = (int) $pdo->lastInsertId();
    $insertBranch->execute([$companyB, 'TEST-B', 'Sucursal B']);
    $branchB = (int) $pdo->lastInsertId();

    $insertUser = $pdo->prepare("INSERT INTO tbl_16_m5_users(company_id,default_branch_id,username,email,display_name,password_hash) VALUES(?,?,?,?,?,'test-hash')");
    $insertUser->execute([$companyA, $branchA, 'test.m12.a', 'm12a@example.invalid', 'M12 A']);
    $userA = (int) $pdo->lastInsertId();
    $insertUser->execute([$companyB, $branchB, 'test.m12.b', 'm12b@example.invalid', 'M12 B']);
    $userB = (int) $pdo->lastInsertId();

    $insertChannel = $pdo->prepare('INSERT INTO tbl_16_m12_sales_channels(company_id,channel_code,channel_name) VALUES(?,?,?)');
    $insertChannel->execute([$companyA, 'STORE', 'Tienda']);
    $channelA = (int) $pdo->lastInsertId();
    $insertChannel->execute([$companyB, 'STORE', 'Tienda']);
    $channelB = (int) $pdo->lastInsertId();
    $insertCustomer = $pdo->prepare('INSERT INTO tbl_16_m12_customers(company_id,customer_code,display_name) VALUES(?,?,?)');
    $insertCustomer->execute([$companyA, 'CUST-A', 'Cliente A']);
    $customerA = (int) $pdo->lastInsertId();
    $insertCustomer->execute([$companyB, 'CUST-B', 'Cliente B']);
    $customerB = (int) $pdo->lastInsertId();

    $insertSale = $pdo->prepare("INSERT INTO tbl_16_m12_sales(company_id,branch_id,customer_id,sales_channel_id,sale_number,currency_code) VALUES(?,?,?,?,?,'USD')");
    $insertSale->execute([$companyA, $branchA, $customerA, $channelA, 'SALE-A']);
    $assert(true, 'se puede crear una venta con relaciones del mismo tenant');
    $expectSqlFailure(
        static fn () => $insertSale->execute([$companyA, $branchA, $customerB, $channelA, 'SALE-CROSS']),
        'una venta no puede referenciar al cliente de otra empresa',
    );

    $insertKpi = $pdo->prepare("INSERT INTO tbl_16_m20_kpi_definitions(company_id,source_module_code,kpi_code,kpi_name,unit_code,periodicity_code,formula_spec) VALUES(?,'M12',?,'Ventas','COUNT','DAILY','{}')");
    $insertKpi->execute([$companyA, 'SALES-A']);
    $kpiA = (int) $pdo->lastInsertId();
    $insertKpi->execute([$companyB, 'SALES-B']);
    $kpiB = (int) $pdo->lastInsertId();
    $expectSqlFailure(static function () use ($pdo,$companyA,$kpiB): void {
        $pdo->prepare("INSERT INTO tbl_16_m20_kpi_values(company_id,kpi_definition_id,definition_version,period_start,period_end,value_text) VALUES(?,?,1,'2026-01-01','2026-01-02','cross-tenant')")
            ->execute([$companyA,$kpiB]);
    }, 'un valor KPI no puede referenciar definición de otro tenant');
    $pdo->prepare("INSERT INTO tbl_16_m20_kpi_values(company_id,kpi_definition_id,definition_version,period_start,period_end,value_text) VALUES(?,?,1,'2026-01-01','2026-01-02','ok')")
        ->execute([$companyA,$kpiA]);
    $assert(true, 'se puede guardar un valor KPI de su empresa');

    $insertDevice = $pdo->prepare('INSERT INTO tbl_16_m13_iot_devices(company_id,device_code,device_type) VALUES(?,?,?)');
    $insertDevice->execute([$companyA, 'DEVICE-A', 'TEST']);
    $deviceA = (int) $pdo->lastInsertId();
    $insertWarehouse = $pdo->prepare('INSERT INTO tbl_16_m4_warehouses(company_id,branch_id,warehouse_code,warehouse_name) VALUES(?,?,?,?)');
    $insertWarehouse->execute([$companyA, $branchA, 'WH-A', 'Almacén A']);
    $warehouseA = (int) $pdo->lastInsertId();
    $insertWarehouse->execute([$companyB, $branchB, 'WH-B', 'Almacén B']);
    $warehouseB = (int) $pdo->lastInsertId();
    $insertLocation = $pdo->prepare('INSERT INTO tbl_16_m4_warehouse_locations(warehouse_id,location_code) VALUES(?,?)');
    $insertLocation->execute([$warehouseA, 'LOC-A']);
    $locationA = (int) $pdo->lastInsertId();
    $insertLocation->execute([$warehouseB, 'LOC-B']);
    $locationB = (int) $pdo->lastInsertId();
    $expectSqlFailure(static function () use ($pdo,$companyA,$deviceA): void {
        $pdo->prepare('INSERT INTO rel_16_m13_device_assignments(company_id,device_id,warehouse_location_id) VALUES(?,?,?)')->execute([$companyA,$deviceA,null]);
    }, 'una asignación M13 exige exactamente un destino');
    $expectSqlFailure(static function () use ($pdo,$companyA,$deviceA,$locationB): void {
        $pdo->prepare('INSERT INTO rel_16_m13_device_assignments(company_id,device_id,warehouse_location_id) VALUES(?,?,?)')->execute([$companyA,$deviceA,$locationB]);
    }, 'una ubicación M04 de otro tenant no puede asignarse al dispositivo');
    $pdo->prepare('INSERT INTO rel_16_m13_device_assignments(company_id,device_id,warehouse_location_id) VALUES(?,?,?)')->execute([$companyA,$deviceA,$locationA]);
    $assert(true, 'una ubicación del mismo tenant se puede asignar al dispositivo');

    $assert($pdo->query('PRAGMA foreign_key_check')->fetchAll() === [], 'las relaciones siguen válidas tras las pruebas de tenant');
    $assert($pdo->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'la base temporal conserva integridad después de las escrituras');
    echo 'OK: ' . $assertions . " verificaciones de esquema M12–M20.\n";
} finally {
    unset($pdo,$runner,$insertCompany,$insertBranch,$insertUser,$insertChannel,$insertCustomer,$insertSale,$insertKpi,$insertDevice,$insertWarehouse,$insertLocation,$expectSqlFailure,$assert);
    gc_collect_cycles();
    foreach ([$temporaryPath, $temporaryPath . '-wal', $temporaryPath . '-shm'] as $file) {
        if (is_file($file)) unlink($file);
    }
}
