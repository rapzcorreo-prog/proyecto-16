<?php
declare(strict_types=1);

use App\Core\Config\EnvironmentConfig;
use App\Core\Database\DatabaseManager;
use App\Modules\M01_CoreConfig\Services\CoreConfigService;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M06_Audit\Services\AuditService;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require $root . DIRECTORY_SEPARATOR . 'bootstrap.php';

$pdo = (new DatabaseManager(EnvironmentConfig::load($root)))->connection();
$audit = new AuditService($pdo);
$auth = new AuthService($pdo, audit: $audit);
$core = new CoreConfigService($pdo, $auth);

$demoPassword = (string)(getenv('DEMO_ADMIN_PASSWORD') ?: 'Demo2026!Retail');
if (strlen($demoPassword) < 12) {
    throw new RuntimeException('DEMO_ADMIN_PASSWORD debe tener al menos 12 caracteres.');
}

$companies = [
    [
        'company_code' => 'RETAIL-DEMO-A',
        'legal_name' => 'Comercial Andina de Demostración S.A.C.',
        'trade_name' => 'Comercial Andina',
        'tax_identifier' => '20999999001',
        'country_code' => 'PE',
        'default_currency_code' => 'PEN',
        'default_timezone' => 'America/Lima',
        'branch_code' => 'CENTRAL',
        'branch_name' => 'Sucursal Centro',
        'username' => 'demo-admin',
        'email' => 'admin-a@example.test',
        'display_name' => 'Administrador de demostración A',
        'sku' => 'AND-LAP-001',
        'product_name' => 'Laptop empresarial de demostración',
        'supplier_code' => 'PROV-AND-01',
        'supplier_name' => 'Suministros Andinos Demo',
        'customer_code' => 'CLI-AND-001',
        'customer_name' => 'Cliente de prueba Andina',
        'sale_number' => 'V-DEMO-A-001',
    ],
    [
        'company_code' => 'RETAIL-DEMO-B',
        'legal_name' => 'Distribuidora Costa de Demostración S.A.C.',
        'trade_name' => 'Distribuidora Costa',
        'tax_identifier' => '20999999002',
        'country_code' => 'PE',
        'default_currency_code' => 'PEN',
        'default_timezone' => 'America/Lima',
        'branch_code' => 'PRINCIPAL',
        'branch_name' => 'Sucursal Principal',
        'username' => 'demo-admin',
        'email' => 'admin-b@example.test',
        'display_name' => 'Administrador de demostración B',
        'sku' => 'COS-IMP-001',
        'product_name' => 'Impresora multifuncional de demostración',
        'supplier_code' => 'PROV-COS-01',
        'supplier_name' => 'Tecnología Costera Demo',
        'customer_code' => 'CLI-COS-001',
        'customer_name' => 'Cliente de prueba Costa',
        'sale_number' => 'V-DEMO-B-001',
    ],
];

foreach ($companies as $demo) {
    $lookup = $pdo->prepare('SELECT id FROM tbl_16_m1_companies WHERE company_code = :code');
    $lookup->execute([':code' => $demo['company_code']]);
    $companyId = (int)$lookup->fetchColumn();

    if ($companyId < 1) {
        $created = $core->registerCompany(
            [
                'company_code' => $demo['company_code'],
                'legal_name' => $demo['legal_name'],
                'trade_name' => $demo['trade_name'],
                'tax_identifier' => $demo['tax_identifier'],
                'country_code' => $demo['country_code'],
                'default_currency_code' => $demo['default_currency_code'],
                'default_timezone' => $demo['default_timezone'],
            ],
            [[
                'branch_code' => $demo['branch_code'],
                'branch_name' => $demo['branch_name'],
                'branch_type' => 'HEAD_OFFICE',
                'country_code' => 'PE',
                'timezone' => 'America/Lima',
                'status' => 'ACTIVE',
            ]],
            [
                'username' => $demo['username'],
                'email' => $demo['email'],
                'display_name' => $demo['display_name'],
                'password' => $demoPassword,
            ],
        );
        $companyId = (int)$created['company_id'];
    }

    $branchQuery = $pdo->prepare('SELECT id FROM tbl_16_m1_branches WHERE company_id = :company ORDER BY id LIMIT 1');
    $branchQuery->execute([':company' => $companyId]);
    $branchId = (int)$branchQuery->fetchColumn();
    $userQuery = $pdo->prepare('SELECT id FROM tbl_16_m5_users WHERE company_id = :company AND username = :username');
    $userQuery->execute([':company' => $companyId, ':username' => $demo['username']]);
    $userId = (int)$userQuery->fetchColumn();
    if ($branchId < 1 || $userId < 1) {
        throw new RuntimeException('No se pudo resolver la sucursal o el administrador de ' . $demo['company_code']);
    }

    $alreadySeeded = $pdo->prepare('SELECT id FROM tbl_16_m4_products WHERE company_id = :company AND sku = :sku');
    $alreadySeeded->execute([':company' => $companyId, ':sku' => $demo['sku']]);
    if ((int)$alreadySeeded->fetchColumn() > 0) {
        echo $demo['company_code'] . ': datos de demostración ya presentes.' . PHP_EOL;
        continue;
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec("INSERT OR IGNORE INTO tbl_16_m4_units_of_measure(unit_code,unit_name,symbol,dimension_code,decimal_places,is_active) VALUES('UND','Unidad','und','COUNT',0,1)");
        $unitId = (int)$pdo->query("SELECT id FROM tbl_16_m4_units_of_measure WHERE unit_code='UND'")->fetchColumn();

        $stmt = $pdo->prepare("INSERT INTO tbl_16_m4_product_categories(company_id,category_code,category_name,description,status) VALUES(:company,'TECNOLOGIA','Tecnología','Categoría ficticia para demostración','ACTIVE')");
        $stmt->execute([':company' => $companyId]);
        $categoryId = (int)$pdo->lastInsertId();

        $stmt = $pdo->prepare("INSERT INTO tbl_16_m4_warehouses(company_id,branch_id,warehouse_code,warehouse_name,warehouse_type,status) VALUES(:company,:branch,'ALM-01','Almacén principal','STORE','ACTIVE')");
        $stmt->execute([':company' => $companyId, ':branch' => $branchId]);
        $warehouseId = (int)$pdo->lastInsertId();

        $stmt = $pdo->prepare("INSERT INTO tbl_16_m4_products(company_id,category_id,sku,product_name,description,base_unit_id,tracks_lot,status) VALUES(:company,:category,:sku,:name,'Artículo ficticio para explorar el ERP',:unit,0,'ACTIVE')");
        $stmt->execute([':company' => $companyId, ':category' => $categoryId, ':sku' => $demo['sku'], ':name' => $demo['product_name'], ':unit' => $unitId]);
        $productId = (int)$pdo->lastInsertId();

        $stmt = $pdo->prepare("INSERT INTO tbl_16_m4_price_lists(company_id,price_list_code,price_list_name,channel_code,currency_code,valid_from,status) VALUES(:company,'PVP-DEMO','Lista de precios de demostración','RETAIL','PEN',date('now'),'ACTIVE')");
        $stmt->execute([':company' => $companyId]);
        $priceListId = (int)$pdo->lastInsertId();
        $stmt = $pdo->prepare("INSERT INTO tbl_16_m4_product_prices(price_list_id,product_id,company_id,amount_minor,valid_from) VALUES(:list,:product,:company,125000,date('now'))");
        $stmt->execute([':list' => $priceListId, ':product' => $productId, ':company' => $companyId]);

        $stmt = $pdo->prepare("INSERT INTO tbl_16_m11_suppliers(company_id,supplier_code,supplier_name,tax_id,email,phone,status) VALUES(:company,:code,:name,'20999999111','proveedor@example.test','900000001','ACTIVE')");
        $stmt->execute([':company' => $companyId, ':code' => $demo['supplier_code'], ':name' => $demo['supplier_name']]);
        $supplierId = (int)$pdo->lastInsertId();
        $stmt = $pdo->prepare("INSERT INTO rel_16_m11_supplier_products(supplier_id,product_id,company_id,supplier_sku,lead_time_days,min_order_quantity,status) VALUES(:supplier,:product,:company,:sku,3,'1','ACTIVE')");
        $stmt->execute([':supplier' => $supplierId, ':product' => $productId, ':company' => $companyId, ':sku' => $demo['sku']]);

        $stmt = $pdo->prepare("INSERT INTO tbl_16_m12_customers(company_id,customer_code,customer_type,display_name,legal_name,tax_identifier,email,phone,status) VALUES(:company,:code,'BUSINESS',:name,:name,'20999999222','cliente@example.test','900000002','ACTIVE')");
        $stmt->execute([':company' => $companyId, ':code' => $demo['customer_code'], ':name' => $demo['customer_name']]);
        $customerId = (int)$pdo->lastInsertId();
        $stmt = $pdo->prepare("INSERT INTO tbl_16_m12_sales_channels(company_id,channel_code,channel_name,status) VALUES(:company,'DIRECT','Venta directa','ACTIVE')");
        $stmt->execute([':company' => $companyId]);
        $channelId = (int)$pdo->lastInsertId();

        // Entrada ficticia de 20 unidades y salida de 2 unidades por la venta demo.
        $insertDocument = $pdo->prepare("INSERT INTO tbl_16_m4_inventory_documents(company_id,branch_id,document_type,document_number,document_date,source_warehouse_id,destination_warehouse_id,status,created_by_user_id,notes,posted_at) VALUES(:company,:branch,:type,:number,date('now'),:source,:destination,'POSTED',:user,:notes,CURRENT_TIMESTAMP)");
        $insertLine = $pdo->prepare("INSERT INTO tbl_16_m4_inventory_document_lines(document_id,company_id,line_number,product_id,unit_id,quantity,unit_cost_minor,notes) VALUES(:document,:company,1,:product,:unit,:quantity,75000,:notes)");
        $insertMovement = $pdo->prepare("INSERT INTO tbl_16_m4_inventory_movements(company_id,document_id,document_line_id,product_id,warehouse_id,movement_type,quantity_delta,unit_cost_minor,performed_by_user_id) VALUES(:company,:document,:line,:product,:warehouse,:movement,:delta,75000,:user)");

        $insertDocument->execute([':company' => $companyId, ':branch' => $branchId, ':type' => 'RECEIPT', ':number' => 'ENT-DEMO-' . substr($demo['company_code'], -1), ':source' => null, ':destination' => $warehouseId, ':user' => $userId, ':notes' => 'Existencia inicial ficticia para demostración']);
        $receiptId = (int)$pdo->lastInsertId();
        $insertLine->execute([':document' => $receiptId, ':company' => $companyId, ':product' => $productId, ':unit' => $unitId, ':quantity' => '20', ':notes' => 'Recepción simulada']);
        $receiptLineId = (int)$pdo->lastInsertId();
        $insertMovement->execute([':company' => $companyId, ':document' => $receiptId, ':line' => $receiptLineId, ':product' => $productId, ':warehouse' => $warehouseId, ':movement' => 'IN', ':delta' => '20', ':user' => $userId]);

        $insertDocument->execute([':company' => $companyId, ':branch' => $branchId, ':type' => 'ISSUE', ':number' => 'SAL-DEMO-' . substr($demo['company_code'], -1), ':source' => $warehouseId, ':destination' => null, ':user' => $userId, ':notes' => 'Salida ficticia asociada a la venta de demostración']);
        $issueId = (int)$pdo->lastInsertId();
        $insertLine->execute([':document' => $issueId, ':company' => $companyId, ':product' => $productId, ':unit' => $unitId, ':quantity' => '2', ':notes' => 'Salida simulada por venta demo']);
        $issueLineId = (int)$pdo->lastInsertId();
        $insertMovement->execute([':company' => $companyId, ':document' => $issueId, ':line' => $issueLineId, ':product' => $productId, ':warehouse' => $warehouseId, ':movement' => 'OUT', ':delta' => '-2', ':user' => $userId]);
        $stmt = $pdo->prepare("INSERT INTO tbl_16_m4_inventory_balances(company_id,product_id,warehouse_id,quantity_on_hand) VALUES(:company,:product,:warehouse,'18')");
        $stmt->execute([':company' => $companyId, ':product' => $productId, ':warehouse' => $warehouseId]);

        $stmt = $pdo->prepare("INSERT INTO tbl_16_m12_sales(company_id,branch_id,customer_id,sales_channel_id,cashier_user_id,sale_number,currency_code,subtotal_minor,discount_minor,tax_minor,total_minor,status) VALUES(:company,:branch,:customer,:channel,:user,:sale,'PEN',250000,0,45000,295000,'COMPLETED')");
        $stmt->execute([':company' => $companyId, ':branch' => $branchId, ':customer' => $customerId, ':channel' => $channelId, ':user' => $userId, ':sale' => $demo['sale_number']]);
        $saleId = (int)$pdo->lastInsertId();
        $stmt = $pdo->prepare("INSERT INTO tbl_16_m12_sale_lines(company_id,sale_id,line_number,product_id,unit_id,description,quantity,unit_price_minor,discount_minor,tax_minor,line_total_minor) VALUES(:company,:sale,1,:product,:unit,:description,'2',125000,0,45000,295000)");
        $stmt->execute([':company' => $companyId, ':sale' => $saleId, ':product' => $productId, ':unit' => $unitId, ':description' => $demo['product_name']]);
        $stmt = $pdo->prepare("INSERT INTO tbl_16_m12_sale_payments(company_id,sale_id,payment_method,amount_minor,currency_code,payment_reference,status,paid_at) VALUES(:company,:sale,'CARD',295000,'PEN','PAGO-DEMO','PAID',CURRENT_TIMESTAMP)");
        $stmt->execute([':company' => $companyId, ':sale' => $saleId]);

        $pdo->commit();
        echo $demo['company_code'] . ': empresa, administrador y registros de ejemplo preparados.' . PHP_EOL;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}
