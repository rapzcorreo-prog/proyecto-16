<?php
declare(strict_types=1);

use App\Config\EnvironmentConfig;
use App\Database\DatabaseManager;
use App\Database\MigrationRunner;
use App\Http\CsrfToken;
use App\Http\Request;
use App\Http\RetailModuleController;
use App\Logging\Logger;
use App\Core\Security\CompanyContext;
use App\Modules\RetailModuleService;
use App\Modules\M03_Telemetry\Services\TelemetryService;
use App\Modules\M03_Telemetry\Views\TelemetryView;
use App\Core\Support\ValidationException;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "Falta el controlador PDO SQLite. Cargue pdo_sqlite para ejecutar las pruebas.\n");
    exit(1);
}

$temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sistema16-modules-' . bin2hex(random_bytes(6));
if (!mkdir($temporaryDirectory, 0700)) {
    throw new RuntimeException('No se pudo crear el directorio temporal de pruebas.');
}
session_save_path($temporaryDirectory);
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Prueba fallida: ' . $message);
    }
};

try {
    $root = dirname(__DIR__);
    $config = EnvironmentConfig::load($root, [
        'APP_ENV' => 'development',
        'APP_DB_PATH' => $temporaryDirectory . DIRECTORY_SEPARATOR . 'modules.sqlite',
    ]);
    $manager = new DatabaseManager($config);
    $pdo = $manager->initialize();
    $logger = new Logger($temporaryDirectory . DIRECTORY_SEPARATOR . 'test.log');
    $runner = new MigrationRunner($pdo, $root . DIRECTORY_SEPARATOR . 'migrations', $logger);
    $assert(
        $runner->migrate() === ['0001_m1_core', '0002_m2_operations', '0003_m3_telemetry', '0004_m5_user_access', '0005_m4_inventory', '0006_m6_audit', '0007_m8_assets_minimum', '0008_m7_planning', '0009_m11_purchasing', '0010_m8_maintenance', '0011_m14_documents', '0012_m9_hseq', '0013_m10_finance', '0014_m12_m20_schema', '0015_module_runtime_permissions', '0016_permissions_and_company_reports'],
        'aplica en orden las migraciones verificadas',
    );
    $assert($runner->migrate() === [], 'no repite migraciones aplicadas');
    $checksumDirectory = $temporaryDirectory . DIRECTORY_SEPARATOR . 'checksum-migrations';
    if (!mkdir($checksumDirectory, 0700)) {
        throw new RuntimeException('No se pudo preparar la prueba de checksum.');
    }
    $checksumDatabaseConfig = EnvironmentConfig::load($root, [
        'APP_ENV' => 'testing',
        'APP_DB_PATH' => $temporaryDirectory . DIRECTORY_SEPARATOR . 'checksum.sqlite',
    ]);
    $checksumManager = new DatabaseManager($checksumDatabaseConfig);
    $checksumConnection = $checksumManager->initialize();
    $checksumSql = $checksumDirectory . DIRECTORY_SEPARATOR . 'source.sql';
    file_put_contents($checksumSql, 'CREATE TABLE checksum_probe (id INTEGER PRIMARY KEY);');
    $sqlHash = hash_file('sha256', $checksumSql);
    if ($sqlHash === false) {
        throw new RuntimeException('No se pudo calcular el checksum SQL de prueba.');
    }
    $checksumMigration = $checksumDirectory . DIRECTORY_SEPARATOR . '0001_checksum_source.php';
    file_put_contents(
        $checksumMigration,
        "<?php\nreturn new \\App\\Database\\SqlFileMigration("
        . var_export($checksumSql, true) . ', ' . var_export($sqlHash, true) . ");\n",
    );
    $checksumRunner = new MigrationRunner($checksumConnection, $checksumDirectory, $logger);
    $assert($checksumRunner->migrate() === ['0001_checksum_source'], 'aplica migración con SQL fuente versionado');
    file_put_contents($checksumSql, 'CREATE TABLE checksum_probe_changed (id INTEGER PRIMARY KEY);');
    $sqlChecksumRejected = false;
    try {
        $checksumRunner->migrate();
    } catch (RuntimeException) {
        $sqlChecksumRejected = true;
    }
    $assert($sqlChecksumRejected, 'rechaza cambios en SQL fuente aunque la versión ya esté registrada');

    $tableCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
    )->fetchColumn();
    $assert($tableCount === 121, 'crea las 120 tablas de negocio previstas más schema_migrations');
    $expectedTables = [
        'rel_16_m11_supplier_products',
        'rel_16_m5_role_permissions',
        'rel_16_m5_user_branch_access',
        'rel_16_m5_user_roles',
        'rel_16_m7_schedule_assignments',
        'schema_migrations',
        'tbl_16_m12_customers', 'tbl_16_m12_customer_addresses', 'tbl_16_m12_sales_channels',
        'tbl_16_m12_pos_terminals', 'tbl_16_m12_cash_register_sessions', 'tbl_16_m12_cash_register_movements',
        'tbl_16_m12_sales', 'tbl_16_m12_sale_lines', 'tbl_16_m12_sale_payments',
        'tbl_16_m12_sales_returns', 'tbl_16_m12_sales_return_lines', 'tbl_16_m12_customer_interactions',
        'tbl_16_m12_customer_claims', 'tbl_16_m13_iot_devices', 'tbl_16_m13_iot_sensors',
        'rel_16_m13_device_assignments', 'tbl_16_m13_iot_readings', 'tbl_16_m13_iot_device_events',
        'tbl_16_m14_document_versions', 'rel_16_m14_document_entity_links',
        'tbl_16_m15_workflow_definitions', 'tbl_16_m15_workflow_versions', 'tbl_16_m15_workflow_steps',
        'tbl_16_m15_workflow_instances', 'tbl_16_m15_workflow_instance_steps', 'tbl_16_m15_workflow_approvals',
        'tbl_16_m15_workflow_events', 'tbl_16_m16_tax_document_types', 'tbl_16_m16_tax_rates',
        'tbl_16_m16_electronic_invoices', 'tbl_16_m16_electronic_invoice_lines',
        'tbl_16_m16_electronic_invoice_submissions', 'tbl_16_m16_electronic_invoice_responses',
        'tbl_16_m16_credit_debit_notes', 'tbl_16_m17_report_definitions', 'tbl_16_m17_pdf_log',
        'tbl_16_m17_pdf_artifacts', 'tbl_16_m18_thermal_printers', 'tbl_16_m18_print_templates',
        'tbl_16_m18_print_jobs', 'tbl_16_m18_print_job_attempts', 'tbl_16_m19_qr_identifiers',
        'tbl_16_m19_qr_validation_events', 'tbl_16_m19_cryptographic_key_references',
        'tbl_16_m20_kpi_definitions', 'tbl_16_m20_kpi_values', 'tbl_16_m20_dashboard_definitions',
        'tbl_16_m20_dashboard_widgets', 'tbl_16_m20_analytics_export_jobs',
        'tbl_16_m10_cost_allocations',
        'tbl_16_m10_cost_centers',
        'tbl_16_m10_expense_categories',
        'tbl_16_m10_financial_document_lines',
        'tbl_16_m10_financial_documents',
        'tbl_16_m10_financial_payment_records',
        'tbl_16_m1_branches',
        'tbl_16_m1_companies',
        'tbl_16_m1_document_sequences',
        'tbl_16_m1_module_registry',
        'tbl_16_m1_settings',
        'tbl_16_m2_process_definitions',
        'tbl_16_m2_process_instances',
        'tbl_16_m2_process_steps',
        'tbl_16_m2_process_task_history',
        'tbl_16_m2_process_tasks',
        'tbl_16_m3_monitoring_alert_events',
        'tbl_16_m3_monitoring_alerts',
        'tbl_16_m3_monitoring_rules',
        'tbl_16_m4_inventory_balances',
        'tbl_16_m4_inventory_count_lines',
        'tbl_16_m4_inventory_count_sessions',
        'tbl_16_m4_inventory_document_lines',
        'tbl_16_m4_inventory_documents',
        'tbl_16_m4_inventory_lots',
        'tbl_16_m4_inventory_movements',
        'tbl_16_m4_price_lists',
        'tbl_16_m4_product_barcodes',
        'tbl_16_m4_product_categories',
        'tbl_16_m4_product_prices',
        'tbl_16_m4_products',
        'tbl_16_m4_units_of_measure',
        'tbl_16_m4_warehouse_locations',
        'tbl_16_m4_warehouses',
        'tbl_16_m5_password_reset_tokens',
        'tbl_16_m5_permissions',
        'tbl_16_m5_roles',
        'tbl_16_m5_user_sessions',
        'tbl_16_m5_users',
        'tbl_16_m6_audit_event_changes',
        'tbl_16_m6_audit_events',
        'tbl_16_m7_operational_calendars',
        'tbl_16_m7_operational_schedules',
        'tbl_16_m7_operational_shifts',
        'tbl_16_m8_assets',
        'tbl_16_m8_maintenance_plan_tasks',
        'tbl_16_m8_maintenance_plans',
        'rel_16_m8_work_order_parts',
        'tbl_16_m8_work_order_tasks',
        'tbl_16_m8_work_orders',
        'tbl_16_m9_hseq_checklist_items',
        'tbl_16_m9_hseq_checklist_templates',
        'tbl_16_m9_hseq_corrective_actions',
        'tbl_16_m9_hseq_evidence',
        'tbl_16_m9_hseq_incidents',
        'tbl_16_m9_hseq_inspection_results',
        'tbl_16_m9_hseq_inspections',
        'tbl_16_m11_goods_receipt_lines',
        'tbl_16_m11_goods_receipts',
        'tbl_16_m11_purchase_order_lines',
        'tbl_16_m11_purchase_orders',
        'tbl_16_m11_purchase_request_lines',
        'tbl_16_m11_purchase_requests',
        'tbl_16_m11_supplier_contacts',
        'tbl_16_m11_suppliers',
        'tbl_16_m14_documents',
    ];
    $actualTables = $pdo->query(
        "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
    )->fetchAll(PDO::FETCH_COLUMN);
    sort($expectedTables, SORT_STRING);
    $assert($actualTables === $expectedTables, 'el inventario coincide exactamente con las tablas previstas');
    foreach ($expectedTables as $table) {
        $quotedTable = '"' . str_replace('"', '""', $table) . '"';
        $assert(count($pdo->query('PRAGMA table_info(' . $quotedTable . ')')->fetchAll()) > 1, 'columnas presentes en ' . $table);
        $createSql = (string) $pdo->query(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = " . $pdo->quote($table),
        )->fetchColumn();
        $assert(str_contains($createSql, 'CREATE TABLE'), 'definición SQL inspeccionable para ' . $table);
    }
    $assert((int) $pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1, 'activa las claves foráneas');
    $assert(strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()) === 'wal', 'mantiene WAL');
    $assert($pdo->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'la base pasa integrity_check');
    $assert($pdo->query('PRAGMA foreign_key_check')->fetchAll() === [], 'no hay violaciones de claves foráneas');
    $assert(count((new RetailModuleService($pdo))->entities('m1')) === 5, 'M1 presenta sus cinco entidades');
    $assert(count((new RetailModuleService($pdo))->entities('m2')) === 5, 'M2 presenta sus cinco entidades');
    $assert(count((new RetailModuleService($pdo))->entities('m3')) === 3, 'M3 presenta sus tres entidades');
    $assert(
        (int) $pdo->query("SELECT COUNT(*) FROM tbl_16_m1_module_registry WHERE implementation_status = 'AVAILABLE'")->fetchColumn() === 2
        && (int) $pdo->query("SELECT COUNT(*) FROM tbl_16_m1_module_registry WHERE implementation_status = 'AVAILABLE' AND module_code NOT IN ('M17','M20')")->fetchColumn() === 0,
        'mantiene AVAILABLE únicamente para M17 y M20 según la migración vigente',
    );

    $service = new RetailModuleService($pdo);
    $company1 = $service->save('companies', [
        'company_code' => 'TEST-A',
        'legal_name' => 'Empresa de prueba A',
        'default_timezone' => 'UTC',
        'status' => 'ACTIVE',
    ]);
    $company2 = $service->save('companies', [
        'company_code' => 'TEST-B',
        'legal_name' => 'Empresa de prueba B',
        'default_timezone' => 'UTC',
        'status' => 'ACTIVE',
    ]);
    $service->save('companies', [
        'company_code' => 'TEST-A',
        'legal_name' => 'Empresa de prueba A actualizada',
        'default_timezone' => 'UTC',
        'status' => 'ACTIVE',
    ], $company1);
    $assert(
        (string) $service->find('companies', $company1)['legal_name'] === 'Empresa de prueba A actualizada',
        'actualiza y vuelve a leer los datos de empresa',
    );
    $archivedCompany = $service->save('companies', [
        'company_code' => 'ARCHIVE-ME',
        'legal_name' => 'Empresa para desactivar',
        'default_timezone' => 'UTC',
        'status' => 'ACTIVE',
    ]);
    $service->archive('companies', $archivedCompany);
    $assert(
        (string) $service->find('companies', $archivedCompany)['status'] === 'INACTIVE',
        'desactiva empresas con archivo lógico en vez de borrado físico',
    );
    $reopenedConnection = new PDO('sqlite:' . $config->databasePath);
    $assert(
        (int) $reopenedConnection->query(
            "SELECT COUNT(*) FROM tbl_16_m1_companies WHERE company_code IN ('TEST-A', 'TEST-B')",
        )->fetchColumn() === 2,
        'los cambios persisten después de abrir una nueva conexión SQLite',
    );
    $branch1 = $service->save('branches', [
        'company_id' => (string) $company1,
        'branch_code' => 'SUC-1',
        'branch_name' => 'Sucursal Uno',
        'branch_type' => 'STORE',
        'timezone' => 'UTC',
        'status' => 'ACTIVE',
    ]);
    $branch2 = $service->save('branches', [
        'company_id' => (string) $company2,
        'branch_code' => 'SUC-2',
        'branch_name' => 'Sucursal Dos',
        'branch_type' => 'STORE',
        'timezone' => 'UTC',
        'status' => 'ACTIVE',
    ]);
    $settingsId = $service->save('settings', [
        'company_id' => (string) $company1,
        'parameter_key' => 'test.mode',
        'value_type' => 'BOOLEAN',
        'value_text' => 'true',
        'is_secret' => '0',
        'version' => '1',
        'is_active' => '1',
    ]);
    $assert($settingsId > 0, 'crea un parámetro de empresa');
    $secretSettingId = $service->save('settings', [
        'company_id' => (string) $company1,
        'parameter_key' => 'test.secret',
        'value_type' => 'STRING',
        'value_text' => 'secret-fixture-value',
        'is_secret' => '1',
        'version' => '1',
        'is_active' => '1',
    ]);
    $invalidTypedSettingRejected = false;
    try {
        $service->save('settings', [
            'company_id' => (string) $company1,
            'parameter_key' => 'invalid.integer',
            'value_type' => 'INTEGER',
            'value_text' => 'no-es-entero',
            'is_secret' => '0',
            'version' => '1',
            'is_active' => '1',
        ]);
    } catch (ValidationException) {
        $invalidTypedSettingRejected = true;
    }
    $assert($invalidTypedSettingRejected, 'valida que los parámetros respeten su tipo declarado');
    $crossBranchRejected = false;
    try {
        $service->save('settings', [
            'company_id' => (string) $company1,
            'branch_id' => (string) $branch2,
            'parameter_key' => 'invalid.branch',
            'value_type' => 'STRING',
            'value_text' => 'x',
            'is_secret' => '0',
            'version' => '1',
            'is_active' => '1',
        ]);
    } catch (ValidationException) {
        $crossBranchRejected = true;
    }
    $assert($crossBranchRejected, 'rechaza sucursal perteneciente a otra empresa');
    $assert(
        (int) $pdo->query("SELECT COUNT(*) FROM tbl_16_m1_settings WHERE parameter_key = 'test.mode'")->fetchColumn() === 1,
        'mantiene valores tipados y sin registros rechazados',
    );
    $sequence = $service->save('document_sequences', [
        'company_id' => (string) $company1,
        'document_type' => 'INVOICE',
        'series' => 'T001',
        'next_number' => '42',
        'number_width' => '8',
        'reset_period' => 'NEVER',
        'is_active' => '1',
    ]);
    $service->list('document_sequences', []);
    $assert(
        (int) $pdo->query('SELECT next_number FROM tbl_16_m1_document_sequences WHERE id = ' . $sequence)->fetchColumn() === 42,
        'consultar una secuencia no consume su número',
    );
    $issuedNumber = $service->issueDocumentNumber($sequence);
    $assert($issuedNumber === 'T001-00000042', 'reserva el consecutivo documental con el ancho configurado');
    $assert(
        (int) $pdo->query('SELECT next_number FROM tbl_16_m1_document_sequences WHERE id = ' . $sequence)->fetchColumn() === 43,
        'persiste el siguiente consecutivo después de reservar un número',
    );
    $pdo->exec(
        "CREATE TRIGGER fail_sequence_issue BEFORE UPDATE ON tbl_16_m1_document_sequences
         BEGIN SELECT RAISE(ABORT, 'forced sequence failure'); END",
    );
    $sequenceRollback = false;
    try {
        $service->issueDocumentNumber($sequence);
    } catch (PDOException) {
        $sequenceRollback = (int) $pdo->query(
            'SELECT next_number FROM tbl_16_m1_document_sequences WHERE id = ' . $sequence,
        )->fetchColumn() === 43;
    } finally {
        $pdo->exec('DROP TRIGGER fail_sequence_issue');
    }
    $assert($sequenceRollback, 'revierte la reserva si falla la actualización del consecutivo');
    $service->setModuleStatus('M02', 'IN_PROGRESS');
    $assert(
        (int) $pdo->query("SELECT is_enabled FROM tbl_16_m1_module_registry WHERE module_code = 'M02'")->fetchColumn() === 0,
        'el registro permite administrar el estado sin habilitar módulos incompletos',
    );
    $unverifiedModuleRejected = false;
    try {
        $service->setModuleStatus('M04', 'AVAILABLE');
    } catch (ValidationException) {
        $unverifiedModuleRejected = true;
    }
    $assert($unverifiedModuleRejected, 'impide declarar AVAILABLE un módulo no verificado');

    $process1 = $service->save('process_definitions', [
        'company_id' => (string) $company1,
        'branch_id' => (string) $branch1,
        'process_code' => 'RECEIVE',
        'process_name' => 'Recepción de prueba',
        'process_category' => 'OPERATIONS',
        'version' => '1',
        'status' => 'ACTIVE',
    ]);
    $process2 = $service->save('process_definitions', [
        'company_id' => (string) $company2,
        'branch_id' => (string) $branch2,
        'process_code' => 'PACK',
        'process_name' => 'Empaque de prueba',
        'process_category' => 'OPERATIONS',
        'version' => '1',
        'status' => 'ACTIVE',
    ]);
    $service->save('process_definitions', [
        'company_id' => (string) $company1,
        'branch_id' => (string) $branch1,
        'process_code' => 'RECEIVE',
        'process_name' => 'Recepción actualizada',
        'process_category' => 'OPERATIONS',
        'version' => '1',
        'status' => 'ACTIVE',
    ], $process1);
    $assert(
        (string) $service->find('process_definitions', $process1)['process_name'] === 'Recepción actualizada',
        'actualiza y vuelve a leer una definición de proceso',
    );
    $step1 = $service->save('process_steps', [
        'process_definition_id' => (string) $process1,
        'step_code' => 'CHECK',
        'step_name' => 'Verificar',
        'sequence_number' => '1',
        'step_type' => 'TASK',
        'is_required' => '1',
        'status' => 'ACTIVE',
    ]);
    $step2 = $service->save('process_steps', [
        'process_definition_id' => (string) $process2,
        'step_code' => 'PACK',
        'step_name' => 'Empacar',
        'sequence_number' => '1',
        'step_type' => 'TASK',
        'is_required' => '1',
        'status' => 'ACTIVE',
    ]);
    $instance = $service->save('process_instances', [
        'process_definition_id' => (string) $process1,
        'branch_id' => (string) $branch1,
        'instance_code' => 'RUN-001',
        'instance_name' => 'Ejecución de prueba',
        'priority' => 'HIGH',
    ]);
    $task = $service->save('process_tasks', [
        'instance_id' => (string) $instance,
        'process_step_id' => (string) $step1,
        'task_code' => 'TASK-1',
        'title' => 'Validar mercancía',
        'priority' => 'NORMAL',
        'assigned_to_reference' => 'pendiente-m5',
    ]);
    $service->transition('process_tasks', $task, 'start', 'Inicio de prueba');
    $service->transition('process_tasks', $task, 'complete', 'Completada');
    $service->transition('process_tasks', $task, 'reopen', 'Reapertura');
    $historyCount = (int) $pdo->query(
        'SELECT COUNT(*) FROM tbl_16_m2_process_task_history WHERE task_id = ' . $task,
    )->fetchColumn();
    $assert($historyCount === 4, 'creación y transiciones escriben historial');
    $assert(
        (string) $pdo->query('SELECT status FROM tbl_16_m2_process_tasks WHERE id = ' . $task)->fetchColumn() === 'PENDING',
        'reabrir tarea devuelve su estado a PENDING',
    );
    $pdo->exec(
        "CREATE TRIGGER fail_task_transition BEFORE INSERT ON tbl_16_m2_process_task_history
         WHEN NEW.event_type = 'STARTED'
         BEGIN SELECT RAISE(ABORT, 'forced transition failure'); END",
    );
    $transitionRolledBack = false;
    try {
        $service->transition('process_tasks', $task, 'start');
    } catch (PDOException) {
        $transitionRolledBack = (string) $pdo->query(
            'SELECT status FROM tbl_16_m2_process_tasks WHERE id = ' . $task,
        )->fetchColumn() === 'PENDING';
    } finally {
        $pdo->exec('DROP TRIGGER fail_task_transition');
    }
    $assert($transitionRolledBack, 'rollback mantiene estado de tarea si falla el historial');
    $wrongStepRejected = false;
    try {
        $service->save('process_tasks', [
            'instance_id' => (string) $instance,
            'process_step_id' => (string) $step2,
            'task_code' => 'TASK-X',
            'title' => 'Paso de otro proceso',
            'priority' => 'NORMAL',
        ]);
    } catch (ValidationException) {
        $wrongStepRejected = true;
    }
    $assert($wrongStepRejected, 'rechaza paso que pertenece a otra definición');

    $failingTaskId = -1;
    $pdo->exec(
        "CREATE TRIGGER fail_task_history BEFORE INSERT ON tbl_16_m2_process_task_history
         WHEN NEW.event_type = 'CREATED' AND NEW.notes IS NULL
         BEGIN SELECT RAISE(ABORT, 'forced test failure'); END",
    );
    try {
        $service->save('process_tasks', [
            'instance_id' => (string) $instance,
            'process_step_id' => (string) $step1,
            'task_code' => 'ROLLBACK',
            'title' => 'Debe revertirse',
            'priority' => 'NORMAL',
        ]);
        $failingTaskId = (int) $pdo->query(
            "SELECT id FROM tbl_16_m2_process_tasks WHERE task_code = 'ROLLBACK'",
        )->fetchColumn();
    } catch (PDOException) {
        $assert(
            (int) $pdo->query("SELECT COUNT(*) FROM tbl_16_m2_process_tasks WHERE task_code = 'ROLLBACK'")->fetchColumn() === 0,
            'rollback revierte la creación de tarea si falla su historial',
        );
    } finally {
        $pdo->exec('DROP TRIGGER fail_task_history');
    }
    $assert($failingTaskId === -1, 'la tarea con historial fallido no se conserva');
    $service->transition('process_tasks', $task, 'assign', 'Asignación local', 'operador-turno-a');
    $assert(
        (string) $pdo->query('SELECT assigned_to_reference FROM tbl_16_m2_process_tasks WHERE id = ' . $task)->fetchColumn()
            === 'operador-turno-a',
        'la transición de asignación persiste la referencia textual pendiente de M5',
    );
    $taskTimeline = $service->list('task_history', ['task_id' => (string) $task]);
    $assert(
        $taskTimeline['rows'][0]['event_type'] === 'CREATED'
            && $taskTimeline['rows'][count($taskTimeline['rows']) - 1]['event_type'] === 'ASSIGNED',
        'ordena cronológicamente el historial de la tarea',
    );

    $rule = $service->save('monitoring_rules', [
        'company_id' => (string) $company1,
        'branch_id' => (string) $branch1,
        'process_definition_id' => (string) $process1,
        'rule_code' => 'MANUAL-TEST',
        'rule_name' => 'Regla manual',
        'source_type' => 'MANUAL',
        'metric_key' => 'temperature',
        'comparison_operator' => 'GT',
        'threshold_value' => '8.5',
        'severity' => 'WARNING',
        'evaluation_window_seconds' => '0',
        'cooldown_seconds' => '30',
        'is_enabled' => '1',
    ]);
    $service->save('monitoring_rules', [
        'company_id' => (string) $company1,
        'branch_id' => (string) $branch1,
        'process_definition_id' => (string) $process1,
        'rule_code' => 'MANUAL-TEST',
        'rule_name' => 'Regla manual actualizada',
        'source_type' => 'MANUAL',
        'metric_key' => 'temperature',
        'comparison_operator' => 'GT',
        'threshold_value' => '8.5',
        'severity' => 'WARNING',
        'evaluation_window_seconds' => '0',
        'cooldown_seconds' => '30',
        'is_enabled' => '1',
    ], $rule);
    $assert(
        (string) $service->find('monitoring_rules', $rule)['rule_name'] === 'Regla manual actualizada',
        'actualiza y vuelve a leer una regla de monitoreo',
    );
    $telemetry = new TelemetryService($pdo);
    $compactRule = $telemetry->save('monitoring_rules', [
        'company_id' => (string) $company1,
        'rule_name' => 'Regla resumida',
        'source_type' => 'MANUAL',
        'metric_key' => 'humidity',
        'comparison_operator' => 'GTE',
        'threshold_value' => '70',
        'severity' => 'WARNING',
        'evaluation_window_seconds' => '0',
        'cooldown_seconds' => '300',
        'is_enabled' => '1',
    ]);
    $generatedRuleCode = (string) $telemetry->find('monitoring_rules', $compactRule)['rule_code'];
    $assert(str_starts_with($generatedRuleCode, 'RULE-'), 'genera el código de regla omitido en el formulario simplificado');
    $telemetry->save('monitoring_rules', [
        'company_id' => (string) $company1,
        'rule_name' => 'Regla resumida actualizada',
        'source_type' => 'MANUAL',
        'metric_key' => 'humidity',
        'comparison_operator' => 'GTE',
        'threshold_value' => '70',
        'severity' => 'WARNING',
        'evaluation_window_seconds' => '0',
        'cooldown_seconds' => '300',
        'is_enabled' => '1',
    ], $compactRule);
    $assert(
        (string) $telemetry->find('monitoring_rules', $compactRule)['rule_code'] === $generatedRuleCode,
        'conserva el código automático al editar una regla',
    );
    $ruleForm = TelemetryView::render(
        'M03 · Telemetría',
        'Telemetría y monitoreo',
        $telemetry->entities(),
        'monitoring_rules',
        $telemetry->entity('monitoring_rules'),
        ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1],
        null,
        'form',
        null,
        static fn (string $lookup, array $context = []): array => [],
    );
    $advancedStart = strpos($ruleForm, '<details class="advanced-fields">');
    $assert(
        $advancedStart !== false
            && strpos($ruleForm, 'name="metric_key"') < $advancedStart
            && strpos($ruleForm, 'name="configuration_json"') > $advancedStart
            && !str_contains($ruleForm, 'name="company_id"')
            && !str_contains($ruleForm, 'name="rule_code"'),
        'M03 muestra campos básicos y pliega los campos técnicos de reglas',
    );
    $alert = $service->save('monitoring_alerts', [
        'company_id' => (string) $company1,
        'branch_id' => (string) $branch1,
        'rule_id' => (string) $rule,
        'process_instance_id' => (string) $instance,
        'alert_code' => 'ALERT-MANUAL-1',
        'severity' => 'WARNING',
        'title' => 'Alerta manual de prueba',
        'message' => 'Entrada manual, no es lectura de sensor',
        'observed_value' => '9.2',
        'deduplication_key' => 'manual:test:1',
    ]);
    $assert(
        (string) $pdo->query('SELECT source_type FROM tbl_16_m3_monitoring_alerts WHERE id = ' . $alert)->fetchColumn() === 'MANUAL',
        'las alertas ingresadas desde el formulario se etiquetan MANUAL',
    );
    $compactAlert = $telemetry->save('monitoring_alerts', [
        'company_id' => (string) $company1,
        'rule_id' => (string) $compactRule,
        'title' => 'Alerta resumida',
        'observed_value' => '72',
    ]);
    $compactAlertRecord = $telemetry->find('monitoring_alerts', $compactAlert);
    $assert(
        str_starts_with((string) $compactAlertRecord['alert_code'], 'ALERT-')
            && $compactAlertRecord['severity'] === 'WARNING'
            && (float) $compactAlertRecord['threshold_value'] === 70.0,
        'M03 genera código y toma severidad y umbral de la regla para alertas',
    );
    $telemetry->save('monitoring_alerts', [
        'company_id' => (string) $company1,
        'rule_id' => (string) $compactRule,
        'title' => 'Alerta resumida actualizada',
        'observed_value' => '73',
    ], $compactAlert);
    $assert(
        (string) $telemetry->find('monitoring_alerts', $compactAlert)['alert_code']
            === (string) $compactAlertRecord['alert_code'],
        'conserva el código automático al editar una alerta',
    );
    $dashboardTelemetry = new TelemetryService($pdo);
    $dashboardTelemetry->setTenantContext(CompanyContext::fromIdentity(['id' => 9999, 'company_id' => $company1]));
    $criticalRule = $dashboardTelemetry->save('monitoring_rules', [
        'company_id' => (string) $company1,
        'rule_name' => 'Regla crítica para orden',
        'source_type' => 'MANUAL',
        'metric_key' => 'critical-order',
        'comparison_operator' => 'GT',
        'threshold_value' => '0',
        'severity' => 'CRITICAL',
        'evaluation_window_seconds' => '0',
        'cooldown_seconds' => '30',
        'is_enabled' => '1',
    ]);
    $criticalAlert = $dashboardTelemetry->save('monitoring_alerts', [
        'company_id' => (string) $company1,
        'rule_id' => (string) $criticalRule,
        'title' => 'Alerta crítica para orden',
        'observed_value' => '1',
    ]);
    $recentWarningRule = $dashboardTelemetry->save('monitoring_rules', [
        'company_id' => (string) $company1,
        'rule_name' => 'Regla de advertencia reciente',
        'source_type' => 'MANUAL',
        'metric_key' => 'warning-order',
        'comparison_operator' => 'GT',
        'threshold_value' => '0',
        'severity' => 'WARNING',
        'evaluation_window_seconds' => '0',
        'cooldown_seconds' => '30',
        'is_enabled' => '1',
    ]);
    $recentWarningAlert = $dashboardTelemetry->save('monitoring_alerts', [
        'company_id' => (string) $company1,
        'rule_id' => (string) $recentWarningRule,
        'title' => 'Alerta de advertencia reciente',
        'observed_value' => '1',
    ]);
    $alertDashboard = $dashboardTelemetry->analyticsData(['from' => 'fecha-invalida-ignorada', 'to' => 'fecha-invalida-ignorada']);
    $assert(
        (int) $alertDashboard['severeAlerts'][0]['id'] === $criticalAlert
            && (int) $alertDashboard['rows'][0]['id'] === $recentWarningAlert
            && !array_key_exists('from', $alertDashboard['filters'])
            && !array_key_exists('to', $alertDashboard['filters']),
        'prioriza alertas críticas en el destacado y conserva todas las alertas recientes sin filtro de fechas',
    );
    $alertForm = TelemetryView::render(
        'M03 · Telemetría',
        'Telemetría y monitoreo',
        $telemetry->entities(),
        'monitoring_alerts',
        $telemetry->entity('monitoring_alerts'),
        ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1],
        null,
        'form',
        null,
        static fn (string $lookup, array $context = []): array => [],
    );
    $advancedAlertStart = strpos($alertForm, '<details class="advanced-fields">');
    $assert(
        $advancedAlertStart !== false
            && strpos($alertForm, 'name="rule_id"') < $advancedAlertStart
            && strpos($alertForm, 'name="branch_id"') > $advancedAlertStart
            && !str_contains($alertForm, 'name="alert_code"')
            && !str_contains($alertForm, 'name="severity"')
            && !str_contains($alertForm, 'name="threshold_value"'),
        'M03 deja visibles los datos principales y pliega los datos complementarios de alertas',
    );
    $pdo->exec(
        "CREATE TRIGGER fail_alert_transition BEFORE INSERT ON tbl_16_m3_monitoring_alert_events
         WHEN NEW.event_type = 'ACKNOWLEDGED'
         BEGIN SELECT RAISE(ABORT, 'forced alert event failure'); END",
    );
    $alertTransitionRolledBack = false;
    try {
        $service->transition('monitoring_alerts', $alert, 'acknowledge');
    } catch (PDOException) {
        $alertTransitionRolledBack = (string) $pdo->query(
            'SELECT status FROM tbl_16_m3_monitoring_alerts WHERE id = ' . $alert,
        )->fetchColumn() === 'OPEN';
    } finally {
        $pdo->exec('DROP TRIGGER fail_alert_transition');
    }
    $assert($alertTransitionRolledBack, 'rollback mantiene estado de alerta si falla su evento');
    $service->transition('monitoring_alerts', $alert, 'acknowledge');
    $service->transition('monitoring_alerts', $alert, 'resolve');
    $service->transition('monitoring_alerts', $alert, 'close');
    $service->transition('monitoring_alerts', $alert, 'reopen');
    $eventCount = (int) $pdo->query(
        'SELECT COUNT(*) FROM tbl_16_m3_monitoring_alert_events WHERE alert_id = ' . $alert,
    )->fetchColumn();
    $assert($eventCount === 5, 'creación y transiciones de alerta escriben eventos');
    $alertList = $service->list('monitoring_alerts', [
        'status' => 'OPEN',
        'severity' => 'WARNING',
        'branch_id' => (string) $branch1,
        'from' => gmdate('Y-m-d'),
        'to' => gmdate('Y-m-d'),
    ]);
    $assert($alertList['total'] === 1, 'filtra alertas por estado, severidad, sucursal y fecha');
    $branchOnlyAlertList = $service->list('monitoring_alerts', ['branch_id' => (string) $branch1]);
    $assert($branchOnlyAlertList['total'] === 1, 'aplica el filtro de sucursal aunque no haya otros filtros');
    $assert(
        $service->evaluateRule($rule, '7.0', 'manual-sensor-a') === null,
        'la regla no genera alerta cuando el valor queda bajo el umbral',
    );
    $generatedAlert = $service->evaluateRule($rule, '9.0', 'manual-sensor-a');
    $deduplicatedAlert = $service->evaluateRule($rule, '9.4', 'manual-sensor-a');
    $assert($generatedAlert !== null && $generatedAlert === $deduplicatedAlert, 'genera y deduplica alertas con la clave de regla/origen');
    $assert(
        (string) $pdo->query('SELECT source_type FROM tbl_16_m3_monitoring_alerts WHERE id = ' . $generatedAlert)->fetchColumn()
            === 'MANUAL',
        'la evaluación manual no se presenta como telemetría real',
    );
    $generatedEvents = (int) $pdo->query(
        'SELECT COUNT(*) FROM tbl_16_m3_monitoring_alert_events WHERE alert_id = ' . $generatedAlert,
    )->fetchColumn();
    $assert($generatedEvents === 2, 'la creación y deduplicación conservan eventos de alerta');
    $generatedTimeline = $service->list('alert_events', ['alert_id' => (string) $generatedAlert]);
    $assert(
        $generatedTimeline['rows'][0]['event_type'] === 'TRIGGERED'
            && $generatedTimeline['rows'][1]['event_type'] === 'COMMENTED',
        'ordena cronológicamente los eventos de deduplicación de alertas',
    );
    $service->transition('monitoring_alerts', $generatedAlert, 'acknowledge');
    $service->transition('monitoring_alerts', $generatedAlert, 'resolve');
    $service->transition('monitoring_alerts', $generatedAlert, 'close');
    $pdo->prepare('UPDATE tbl_16_m3_monitoring_alerts SET triggered_at = :triggered_at WHERE id = :id')->execute([
        ':triggered_at' => gmdate('Y-m-d H:i:s', time() - 31),
        ':id' => $generatedAlert,
    ]);
    $afterCooldownAlert = $service->evaluateRule($rule, '9.1', 'manual-sensor-a');
    $assert(
        $afterCooldownAlert !== null && $afterCooldownAlert !== $generatedAlert,
        'permite una nueva alerta tras cerrar la anterior y vencer el cooldown',
    );
    $invalidTransitionRejected = false;
    try {
        $service->transition('monitoring_alerts', $alert, 'close');
    } catch (ValidationException) {
        $invalidTransitionRejected = true;
    }
    $assert($invalidTransitionRejected, 'rechaza transición inválida de alerta');

    $duplicateRejected = false;
    try {
        $service->save('companies', [
            'company_code' => 'test-a',
            'legal_name' => 'Duplicada',
            'default_timezone' => 'UTC',
            'status' => 'ACTIVE',
        ]);
    } catch (ValidationException) {
        $duplicateRejected = true;
    }
    $assert($duplicateRejected, 'valida la unicidad de códigos sin ocultar el conflicto');
    $listing = $service->list('companies', ['q' => 'Empresa de prueba', 'page' => '1']);
    $assert($listing['total'] === 2, 'búsqueda y paginación usan parámetros');
    for ($index = 1; $index <= 26; $index++) {
        $service->save('companies', [
            'company_code' => 'PAGE-' . $index,
            'legal_name' => 'Empresa paginada ' . $index,
            'default_timezone' => 'UTC',
            'status' => 'ACTIVE',
        ]);
    }
    $firstPage = $service->list('companies', ['q' => 'Empresa paginada', 'page' => '1']);
    $secondPage = $service->list('companies', ['q' => 'Empresa paginada', 'page' => '2']);
    $assert(count($firstPage['rows']) === 25 && count($secondPage['rows']) === 1, 'la paginación limita y avanza resultados');

    $moduleController = new RetailModuleController($service, $config, $logger);
    $csrf = CsrfToken::get();
    $moduleStatusResponse = $moduleController->handle('m1', new Request(
        'POST',
        '/modules/m1',
        [],
        [
            'csrf_token' => $csrf,
            'entity' => 'module_registry',
            'action' => 'module_status',
            'module_code' => 'M02',
            'implementation_status' => 'BLOCKED',
        ],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert($moduleStatusResponse->status === 303, 'actualiza el estado del registro desde el formulario local');
    $assert(
        (string) $pdo->query("SELECT implementation_status FROM tbl_16_m1_module_registry WHERE module_code = 'M02'")->fetchColumn()
            === 'BLOCKED',
        'persiste el estado del módulo en SQLite',
    );
    $moduleRegistryPage = $moduleController->handle('m1', new Request(
        'GET',
        '/modules/m1',
        ['entity' => 'module_registry'],
        [],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert(str_contains($moduleRegistryPage->body, 'Guardar estado'), 'muestra gestión local del registro de módulos');
    $secretSettingsPage = $moduleController->handle('m1', new Request(
        'GET',
        '/modules/m1',
        ['entity' => 'settings'],
        [],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert(
        !str_contains($secretSettingsPage->body, 'secret-fixture-value'),
        'no incluye valores de parámetros en la tabla web',
    );
    $secretDetailPage = $moduleController->handle('m1', new Request(
        'GET',
        '/modules/m1',
        ['entity' => 'settings', 'action' => 'view', 'id' => (string) $secretSettingId],
        [],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert(
        str_contains($secretDetailPage->body, '••••••••')
            && !str_contains($secretDetailPage->body, 'secret-fixture-value'),
        'enmascara los parámetros secretos en la vista de detalle',
    );
    $secretEditPage = $moduleController->handle('m1', new Request(
        'GET',
        '/modules/m1',
        ['entity' => 'settings', 'action' => 'edit', 'id' => (string) $secretSettingId],
        [],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert(
        !str_contains($secretEditPage->body, 'secret-fixture-value')
            && str_contains($secretEditPage->body, 'vacío conserva el valor guardado'),
        'no precarga valores secretos en formularios de edición',
    );
    $secretPreserved = $moduleController->handle('m1', new Request(
        'POST',
        '/modules/m1',
        [],
        [
            'csrf_token' => $csrf,
            'entity' => 'settings',
            'action' => 'save',
            'id' => (string) $secretSettingId,
            'company_id' => (string) $company1,
            'branch_id' => '',
            'parameter_key' => 'test.secret',
            'value_type' => 'STRING',
            'value_text' => '',
            'is_secret' => '1',
            'version' => '1',
            'is_active' => '1',
        ],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert(
        $secretPreserved->status === 303
            && (string) $pdo->query('SELECT value_text FROM tbl_16_m1_settings WHERE id = ' . $secretSettingId)->fetchColumn()
                === 'secret-fixture-value',
        'permite editar otros campos secretos sin sobrescribir el valor cuando se deja vacío',
    );
    $ruleEvaluationPage = $moduleController->handle('m3', new Request(
        'GET',
        '/modules/m3',
        ['entity' => 'monitoring_rules', 'action' => 'view', 'id' => (string) $rule],
        [],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert(str_contains($ruleEvaluationPage->body, 'Evaluar un valor manual'), 'expone formulario de evaluación desde la regla');
    $manualEvaluationResponse = $moduleController->handle('m3', new Request(
        'POST',
        '/modules/m3',
        [],
        [
            'csrf_token' => $csrf,
            'entity' => 'monitoring_rules',
            'action' => 'evaluate',
            'id' => (string) $rule,
            'observed_value' => '7.0',
            'source_reference' => 'web-manual-check',
            'process_instance_id' => '',
        ],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert(
        $manualEvaluationResponse->status === 303
            && str_contains($manualEvaluationResponse->headers['Location'], 'evaluated=clear'),
        'el formulario web evalúa la regla y comunica el resultado sin alertas',
    );
    $sequenceDetailPage = $moduleController->handle('m1', new Request(
        'GET',
        '/modules/m1',
        ['entity' => 'document_sequences', 'action' => 'view', 'id' => (string) $sequence],
        [],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert(str_contains($sequenceDetailPage->body, 'Reservar consecutivo'), 'expone la reserva desde el detalle de secuencia');
    $issueNumberResponse = $moduleController->handle('m1', new Request(
        'POST',
        '/modules/m1',
        [],
        [
            'csrf_token' => $csrf,
            'entity' => 'document_sequences',
            'action' => 'issue_number',
            'id' => (string) $sequence,
        ],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert(
        $issueNumberResponse->status === 303
            && str_contains($issueNumberResponse->headers['Location'], 'issued=T001-00000043'),
        'el formulario web reserva un consecutivo con token CSRF',
    );
    $webCompany = $moduleController->handle('m1', new Request(
        'POST',
        '/modules/m1',
        [],
        [
            'csrf_token' => $csrf,
            'entity' => 'companies',
            'action' => 'save',
            'company_code' => 'WEB-1',
            'legal_name' => '<script>alert(1)</script>',
            'default_timezone' => 'UTC',
            'status' => 'ACTIVE',
        ],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert($webCompany->status === 303, 'acepta POST local con CSRF válido');
    $webList = $moduleController->handle('m1', new Request(
        'GET',
        '/modules/m1',
        ['entity' => 'companies'],
        [],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert(str_contains($webList->body, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'escapa contenido para prevenir XSS');
    $assert(!str_contains($webList->body, '<script>alert(1)</script>'), 'no renderiza HTML de datos como código');
    $assert(str_contains($webList->body, 'src="/assets/app.js"'), 'carga el JavaScript local permitido por CSP');
    $assert(str_contains($webList->body, 'data-confirm="¿Desactivar este registro?'), 'mantiene confirmación de archivo compatible con CSP');
    $invalidQuery = $moduleController->handle('m1', new Request(
        'GET',
        '/modules/m1',
        ['entity' => 'companies', 'page' => ['1']],
        [],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert($invalidQuery->status === 422, 'rechaza parámetros de consulta no escalares');
    $invalidField = $moduleController->handle('m1', new Request(
        'POST',
        '/modules/m1',
        [],
        [
            'csrf_token' => $csrf,
            'entity' => 'companies',
            'action' => 'save',
            'company_code' => ['WEB-ARRAY'],
            'legal_name' => 'Campo mal formado',
            'default_timezone' => 'UTC',
            'status' => 'ACTIVE',
        ],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert($invalidField->status === 422, 'rechaza campos de formulario no escalares');
    $csrfRejected = $moduleController->handle('m1', new Request(
        'POST',
        '/modules/m1',
        [],
        ['entity' => 'companies', 'action' => 'save'],
        ['HTTP_HOST' => '127.0.0.1:8000', 'REMOTE_ADDR' => '127.0.0.1'],
    ));
    $assert($csrfRejected->status === 403, 'rechaza POST sin token CSRF');
    $remoteRejected = $moduleController->handle('m1', new Request(
        'POST',
        '/modules/m1',
        [],
        ['csrf_token' => $csrf, 'entity' => 'companies', 'action' => 'save'],
        ['HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '203.0.113.10'],
    ));
    $assert($remoteRejected->status === 403, 'deshabilita escrituras fuera de localhost');

    $assert(
        (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchColumn() === 121,
        'las operaciones web no crean tablas adicionales',
    );
    $assert($pdo->query('PRAGMA foreign_key_check')->fetchAll() === [], 'las relaciones siguen íntegras tras las operaciones');
    $assert($pdo->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'integridad válida tras CRUD y transiciones');
    echo 'OK: ' . $assertions . " verificaciones de M1-M3.\n";
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    unset($pdo, $manager, $runner, $service, $telemetry, $moduleController, $reopenedConnection, $checksumConnection, $checksumManager, $checksumRunner);
    foreach (new DirectoryIterator($temporaryDirectory . DIRECTORY_SEPARATOR . 'checksum-migrations') as $entry) {
        if (!$entry->isDot()) {
            unlink($entry->getPathname());
        }
    }
    rmdir($temporaryDirectory . DIRECTORY_SEPARATOR . 'checksum-migrations');
    foreach (new DirectoryIterator($temporaryDirectory) as $entry) {
        if ($entry->isDot()) {
            continue;
        }
        if ($entry->isDir()) {
            throw new RuntimeException('La limpieza encontró un directorio de prueba inesperado.');
        }
        unlink($entry->getPathname());
    }
    rmdir($temporaryDirectory);
}
