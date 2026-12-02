<?php
declare(strict_types=1);

use App\Core\Database\Migration;
use App\Core\Security\CompanyContext;
use App\Core\Security\CsrfToken;
use App\Core\Security\TenantContext;
use App\Modules\M04_Inventory\Models\ModuleCatalog as InventoryCatalog;
use App\Modules\M04_Inventory\Services\InventoryService;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M05_UserAccess\Services\UserAccessService;
use App\Modules\M06_Audit\Services\AuditService;
use App\Modules\M07_Planning\Services\PlanningService;
use App\Presentation\Shared\Components\RecordPage;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    throw new RuntimeException('pdo_sqlite es necesario; ejecute con -d extension=pdo_sqlite.');
}

$root = dirname(__DIR__);
$sourcePath = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'data'
    . DIRECTORY_SEPARATOR . 'system16.sqlite';
if (!is_file($sourcePath)) {
    throw new RuntimeException('No se encuentra la base real usada como fixture de integración.');
}
$temporaryPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sistema16-m04-m07-' . bin2hex(random_bytes(8)) . '.sqlite';
$sessionDirectory = null;
$source = new PDO('sqlite:' . $sourcePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$source->exec("VACUUM INTO " . $source->quote($temporaryPath));
unset($source);

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Falló una prueba de migración M04–M07: ' . $message);
    }
};

try {
    $pdo = new PDO('sqlite:' . $temporaryPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA foreign_keys=ON');
    $versions = [
        '0004_m5_user_access',
        '0005_m4_inventory',
        '0006_m6_audit',
        '0007_m8_assets_minimum',
        '0008_m7_planning',
    ];
    $appliedVersions = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    $appliedVersions = is_array($appliedVersions) ? array_fill_keys($appliedVersions, true) : [];
    foreach ($versions as $version) {
        $file = $root . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . $version . '.php';
        $migration = require $file;
        if (!$migration instanceof Migration) {
            throw new RuntimeException('Migración inválida: ' . $version);
        }
        $checksum = hash_file('sha256', $file);
        if (!is_string($checksum)) {
            throw new RuntimeException('No se pudo calcular el checksum de ' . $version);
        }
        if (isset($appliedVersions[$version])) {
            continue;
        }
        $pdo->beginTransaction();
        try {
            $migration->up($pdo);
            $statement = $pdo->prepare('INSERT INTO schema_migrations(version,checksum,applied_at,execution_time_ms) VALUES(?,?,?,0)');
            $statement->execute([$version, $checksum, gmdate(DATE_ATOM)]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }
    }

    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE (type='table' AND name GLOB 'tbl_16_m[0456789]*_*') OR (type='table' AND name GLOB 'rel_16_m[0578]*_*') ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    $assert(count(array_filter($tables, static fn (string $name): bool => str_contains($name, '_m5_') || str_starts_with($name, 'rel_16_m5_'))) === 8, 'crea exactamente las ocho tablas M05');
    $assert(count(array_filter($tables, static fn (string $name): bool => str_contains($name, '_m4_'))) === 15, 'crea exactamente las quince tablas M04');
    $assert(count(array_filter($tables, static fn (string $name): bool => str_contains($name, '_m6_'))) === 2, 'crea exactamente las dos tablas M06');
    $assert(count(array_filter($tables, static fn (string $name): bool => str_contains($name, '_m8_'))) === 6, 'crea las seis tablas M08 aprobadas');
    $assert(count(array_filter($tables, static fn (string $name): bool => str_contains($name, '_m7_'))) === 4, 'crea las cuatro tablas M07');
    $assert($pdo->query('PRAGMA foreign_key_check')->fetchAll() === [], 'todas las FKs quedan válidas tras las migraciones');
    $assert($pdo->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'la copia supera integrity_check');
    $assert((int) $pdo->query("SELECT COUNT(*) FROM schema_migrations")->fetchColumn() === 16, 'las dieciséis migraciones vigentes quedan registradas en la copia de integración');

    $audit = new AuditService($pdo);
    $auth = new AuthService($pdo, audit: $audit);
    $companyCode = 'TEST-' . bin2hex(random_bytes(5));
    $insertCompany = $pdo->prepare("INSERT INTO tbl_16_m1_companies(company_code,legal_name,status) VALUES(:code,'Empresa de pruebas de integración','ACTIVE')");
    $insertCompany->execute([':code' => $companyCode]);
    $companyId = (int) $pdo->lastInsertId();
    $otherCompanyCode = 'OTHER-' . bin2hex(random_bytes(5));
    $insertCompany->execute([':code' => $otherCompanyCode]);
    $otherCompanyId = (int) $pdo->lastInsertId();
    $insertBranch = $pdo->prepare("INSERT INTO tbl_16_m1_branches(company_id,branch_code,branch_name,status) VALUES(:company,'TEST-HQ','Sucursal de pruebas','ACTIVE')");
    $insertBranch->execute([':company' => $companyId]);
    $branchId = (int) $pdo->lastInsertId();
    $sessionDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sistema16-session-' . bin2hex(random_bytes(6));
    mkdir($sessionDirectory, 0700);
    session_save_path($sessionDirectory);
    $adminId = $auth->setupFirstAdmin($companyId, $branchId, 'test.admin', 'test.admin@example.invalid', 'Administrador de prueba', 'test-admin-password-2026');
    $assert($adminId > 0 && $auth->hasUsers(), 'M05 crea el primer administrador en una transacción');
    $assert($auth->authenticate('test.admin', 'test-admin-password-2026', $companyId), 'M05 autentica credenciales válidas dentro del tenant');
    $identity = $auth->currentIdentity();
    $assert(is_array($identity) && (int)$identity['id']===$adminId, 'M05 valida sesión persistida');
    $assert($auth->allows($adminId, 'M04:inventory:manage') && !$auth->allows($adminId, 'M04:inventory:delete'), 'M05 aplica permisos exactos y deny-by-default');
    $csrf=CsrfToken::get();$assert(CsrfToken::verify($csrf)&&!CsrfToken::verify('invalid-token'), 'M05 conserva protección CSRF por sesión');

    $users = new UserAccessService($pdo, auth: $auth, audit: $audit);
    $users->setTenantContext(CompanyContext::fromIdentity($identity, $auth->roles($adminId), $auth->permissions($adminId)));
    $roleForm=RecordPage::render(module:'M05',title:'Usuarios',path:'/modules/m5',entities:$users->entities(),entity:'roles',definition:$users->entity('roles'),listing:['rows'=>[],'total'=>0,'page'=>1,'pages'=>1],record:null,mode:'form',error:null,options:static fn(string $lookup,array $context=[]):array=>[],query:['entity'=>'roles']);
    $assert(str_contains($roleForm,'name="role_name"')&&!str_contains($roleForm,'name="role_code"'), 'M05 oculta el código interno en el formulario de roles');
    $userId = $users->save('users', ['company_id'=>$companyId,'default_branch_id'=>$branchId,'username'=>'operator.one','email'=>'operator@example.invalid','display_name'=>'Operador','password'=>'operator-password-2026','status'=>'ACTIVE','must_change_password'=>'0']);
    $userView = $users->find('users',$userId);
    $assert(is_array($userView) && !array_key_exists('password_hash',$userView), 'M05 CRUD no expone el hash de contraseña');
    $roleId = $users->save('roles',['company_id'=>$companyId,'role_name'=>'Inventario','description'=>'Operaciones de inventario','status'=>'ACTIVE']);
    $roleCode=(string)$users->find('roles',$roleId)['role_code'];
    $assert((bool)preg_match('/^ROLE-\d{6}$/',$roleCode), 'M05 genera automáticamente el código interno del rol');
    $users->save('roles',['company_id'=>$companyId,'role_name'=>'Inventario','description'=>'Operaciones de inventario','status'=>'ACTIVE'],$roleId);
    $assert($users->find('roles',$roleId)['role_code']===$roleCode, 'M05 conserva el código del rol al editarlo');
    $permissionStmt=$pdo->prepare("SELECT id FROM tbl_16_m5_permissions WHERE permission_code='M04:inventory:manage'");$permissionStmt->execute();$permissionId=(int)$permissionStmt->fetchColumn();
    $users->save('role_permissions',['role_id'=>$roleId,'permission_id'=>$permissionId]);
    $users->save('user_roles',['user_id'=>$userId,'role_id'=>$roleId,'company_id'=>$companyId]);
    $users->save('user_branch_access',['user_id'=>$userId,'branch_id'=>$branchId,'company_id'=>$companyId]);
    $assert($auth->allows($userId,'M04:inventory:manage'), 'M05 asigna roles y permisos a usuarios dentro del tenant');
    $lockoutId=$users->save('users',['company_id'=>$companyId,'default_branch_id'=>$branchId,'username'=>'lockout.user','email'=>'lockout@example.invalid','display_name'=>'Bloqueo','password'=>'lockout-password-2026','status'=>'ACTIVE','must_change_password'=>'0']);
    for($i=0;$i<5;$i++)$auth->authenticate('lockout.user','wrong-password',$companyId);
    $lockout=$pdo->prepare('SELECT locked_until FROM tbl_16_m5_users WHERE id=:id');$lockout->execute([':id'=>$lockoutId]);
    $assert(is_string($lockout->fetchColumn())&&!$auth->authenticate('lockout.user','lockout-password-2026',$companyId), 'M05 aplica bloqueo temporal tras cinco fallos');
    $resetToken=$auth->createResetToken($userId);$storedToken=$pdo->prepare('SELECT token_hash FROM tbl_16_m5_password_reset_tokens WHERE user_id=:id ORDER BY id DESC LIMIT 1');$storedToken->execute([':id'=>$userId]);$storedHash=(string)$storedToken->fetchColumn();
    $assert(hash_equals(hash('sha256',$resetToken),$storedHash)&&!hash_equals($storedHash,$resetToken), 'M05 almacena solo el hash del token de recuperación');
    $auth->resetPassword($resetToken,'operator-new-password-2026');
    $assert($auth->authenticate('operator.one','operator-new-password-2026',$companyId), 'M05 restablece y verifica una contraseña nueva');

    $inventory = new InventoryService($pdo,$audit,$auth);
    $navigationGroups=InventoryCatalog::navigationGroups();
    $assert(array_column($navigationGroups,'title')===['Catálogo','Almacenes','Precios','Existencias','Movimientos','Conteos'], 'M04 presenta exactamente seis secciones principales');
    $groupedPage=RecordPage::render(module:'M04',title:'Inventario',path:'/modules/m4',entities:$inventory->entities(),entity:'products',definition:$inventory->entity('products'),listing:['rows'=>[],'total'=>0,'page'=>1,'pages'=>1],record:null,mode:'list',error:null,options:static fn(string $lookup,array $context=[]):array=>[],query:['entity'=>'products'],navigationGroups:$navigationGroups);
    $primaryNav=preg_match('/<nav class="entity-nav" aria-label="Secciones">(.*?)<\\/nav>/s',$groupedPage,$navMatch)===1?$navMatch[1]:'';
    $assert(substr_count($primaryNav,'class="entity-nav-link')===6 && !str_contains($primaryNav,'Códigos de barras'), 'M04 agrupa los secundarios sin convertirlos en pestañas principales');
    $productDetail=RecordPage::render(module:'M04',title:'Inventario',path:'/modules/m4',entities:$inventory->entities(),entity:'products',definition:$inventory->entity('products'),listing:['rows'=>[],'total'=>0,'page'=>1,'pages'=>1],record:['id'=>77,'product_name'=>'Producto de prueba'],mode:'detail',error:null,options:static fn(string $lookup,array $context=[]):array=>[],query:['entity'=>'products'],navigationGroups:$navigationGroups);
    $assert(str_contains($productDetail,'entity=product_barcodes&amp;product_id=77') && str_contains($productDetail,'entity=inventory_movements&amp;product_id=77'), 'M04 integra códigos de barras y Kardex desde el detalle de producto');
    $renderInventoryForm=static function(string $entity)use($inventory,$navigationGroups):string{
        return RecordPage::render(module:'M04',title:'Inventario',path:'/modules/m4',entities:$inventory->entities(),entity:$entity,definition:$inventory->entity($entity),listing:['rows'=>[],'total'=>0,'page'=>1,'pages'=>1],record:null,mode:'form',error:null,options:static fn(string $lookup,array $context=[]):array=>[],query:['entity'=>$entity],navigationGroups:$navigationGroups);
    };
    $primaryFields=[
        'product_categories'=>['category_name','description'],
        'units_of_measure'=>['unit_name','symbol','dimension_code'],
        'products'=>['category_id','sku','product_name','base_unit_id','tracks_lot'],
        'product_barcodes'=>['product_id','barcode'],
        'warehouses'=>['branch_id','warehouse_name'],
        'warehouse_locations'=>['warehouse_id','location_name'],
        'price_lists'=>['price_list_name','currency_code','valid_from'],
        'product_prices'=>['price_list_id','product_id','amount_minor','valid_from'],
        'inventory_documents'=>['branch_id','document_type','document_date','source_warehouse_id','destination_warehouse_id'],
        'inventory_document_lines'=>['document_id','product_id','quantity'],
        'inventory_count_sessions'=>['warehouse_id'],
        'inventory_count_lines'=>['count_session_id','product_id','lot_id','counted_quantity'],
    ];
    $hiddenFields=[
        'product_categories'=>['company_id','category_code','parent_category_id'],
        'units_of_measure'=>['unit_code'],
        'products'=>['company_id'],
        'product_barcodes'=>['company_id'],
        'warehouses'=>['company_id','warehouse_code'],
        'warehouse_locations'=>['location_code'],
        'price_lists'=>['company_id','price_list_code'],
        'product_prices'=>['company_id'],
        'inventory_documents'=>['company_id','document_number'],
        'inventory_document_lines'=>['company_id','line_number','unit_id'],
        'inventory_count_sessions'=>['company_id','session_code'],
        'inventory_count_lines'=>['company_id','expected_quantity'],
    ];
    foreach($primaryFields as $entity=>$fields){
        $form=$renderInventoryForm($entity);
        $advancedStart=strpos($form,'<details class="advanced-fields">');
        $primaryForm=$advancedStart===false?$form:substr($form,0,$advancedStart);
        foreach($fields as $field)$assert(str_contains($primaryForm,'name="'.$field.'"'),'M04 mantiene '.$field.' visible como dato básico de '.$entity);
        foreach($hiddenFields[$entity] as $field)$assert(!str_contains($form,'name="'.$field.'"'),'M04 oculta el campo técnico '.$field.' de '.$entity);
    }
    $unitId=$inventory->save('units_of_measure',['unit_name'=>'Unidad','symbol'=>'u','dimension_code'=>'COUNT','decimal_places'=>'0','is_active'=>'1']);
    $unitCode=(string)$inventory->find('units_of_measure',$unitId)['unit_code'];
    $assert((bool)preg_match('/^UNIT-\d{6}$/',$unitCode), 'M04 genera el código técnico de la unidad');
    $parentCategoryId=$inventory->save('product_categories',['company_id'=>$companyId,'category_name'=>'Raíz','status'=>'ACTIVE']);
    $categoryId=$inventory->save('product_categories',['company_id'=>$companyId,'parent_category_id'=>$parentCategoryId,'category_name'=>'Pruebas','status'=>'ACTIVE']);
    $categoryCode=(string)$inventory->find('product_categories',$categoryId)['category_code'];
    $assert((bool)preg_match('/^CAT-\d{6}$/',$categoryCode), 'M04 genera el código técnico de la categoría');
    $inventory->save('product_categories',['company_id'=>$companyId,'category_name'=>'Pruebas actualizadas'],$categoryId);
    $updatedCategory=$inventory->find('product_categories',$categoryId);
    $assert($updatedCategory['category_code']===$categoryCode && (int)$updatedCategory['parent_category_id']===$parentCategoryId, 'M04 conserva código y relación existentes al editar la categoría');
    $productId=$inventory->save('products',['company_id'=>$companyId,'category_id'=>$categoryId,'sku'=>'TEST-001','product_name'=>'Producto de prueba','base_unit_id'=>$unitId,'tracks_lot'=>'0','status'=>'ACTIVE']);
    $warehouseId=$inventory->save('warehouses',['company_id'=>$companyId,'branch_id'=>$branchId,'warehouse_name'=>'Almacén de prueba','warehouse_type'=>'STORE','status'=>'ACTIVE']);
    $warehouseCode=(string)$inventory->find('warehouses',$warehouseId)['warehouse_code'];
    $assert((bool)preg_match('/^WH-\d{6}$/',$warehouseCode), 'M04 genera el código técnico del almacén');
    $locationId=$inventory->save('warehouse_locations',['warehouse_id'=>$warehouseId,'location_name'=>'Zona A']);
    $locationCode=(string)$inventory->find('warehouse_locations',$locationId)['location_code'];
    $assert((bool)preg_match('/^LOC-\d{6}$/',$locationCode), 'M04 genera el código técnico de la ubicación');
    $priceListId=$inventory->save('price_lists',['company_id'=>$companyId,'price_list_name'=>'Lista base','currency_code'=>'PEN','valid_from'=>'2026-01-01','status'=>'ACTIVE']);
    $priceListCode=(string)$inventory->find('price_lists',$priceListId)['price_list_code'];
    $assert((bool)preg_match('/^PRICE-\d{6}$/',$priceListCode), 'M04 genera el código técnico de la lista de precios');
    $receiptId=$inventory->save('inventory_documents',['company_id'=>$companyId,'branch_id'=>$branchId,'document_type'=>'RECEIPT','document_date'=>'2026-11-17','destination_warehouse_id'=>$warehouseId,'notes'=>'Recepción de prueba']);
    $receiptNumber=(string)$inventory->find('inventory_documents',$receiptId)['document_number'];
    $assert((bool)preg_match('/^DOC-\d{6}$/',$receiptNumber), 'M04 genera el número del documento');
    $receiptLineId=$inventory->save('inventory_document_lines',['document_id'=>$receiptId,'company_id'=>$companyId,'product_id'=>$productId,'quantity'=>'10.250']);
    $receiptLine=$inventory->find('inventory_document_lines',$receiptLineId);
    $assert((int)$receiptLine['line_number']===1 && (int)$receiptLine['unit_id']===$unitId, 'M04 genera el número de línea y deriva la unidad base del producto');
    $inventory->postDocument($receiptId);
    $balance=$pdo->prepare('SELECT quantity_on_hand FROM tbl_16_m4_inventory_balances WHERE company_id=:company AND product_id=:product AND warehouse_id=:warehouse');$balance->execute([':company'=>$companyId,':product'=>$productId,':warehouse'=>$warehouseId]);
    $assert($balance->fetchColumn()==='10.250000', 'M04 contabiliza recepción, movimiento y saldo atómicamente');
    $movementCount=(int)$pdo->query('SELECT COUNT(*) FROM tbl_16_m4_inventory_movements')->fetchColumn();
    $issueId=$inventory->save('inventory_documents',['company_id'=>$companyId,'branch_id'=>$branchId,'document_type'=>'ISSUE','document_number'=>'TEST-I-ROLLBACK','document_date'=>'2026-11-17','source_warehouse_id'=>$warehouseId]);
    $inventory->save('inventory_document_lines',['document_id'=>$issueId,'company_id'=>$companyId,'line_number'=>'1','product_id'=>$productId,'unit_id'=>$unitId,'quantity'=>'20']);
    try{$inventory->postDocument($issueId);$assert(false,'M04 rechaza saldo negativo');}catch(\App\Core\Support\ValidationException){$assert(true,'M04 rechaza saldo negativo');}
    $assert((int)$pdo->query('SELECT COUNT(*) FROM tbl_16_m4_inventory_movements')->fetchColumn()===$movementCount && $inventory->find('inventory_documents',$issueId)['status']==='DRAFT', 'rollback de posting deja documento y kardex sin cambios parciales');
    $assert(count($inventory->movementHistory($productId))===1, 'M04 conserva historial cronológico de movimientos');
    $countId=$inventory->save('inventory_count_sessions',['company_id'=>$companyId,'warehouse_id'=>$warehouseId,'notes'=>'Conteo de prueba']);
    $countCode=(string)$inventory->find('inventory_count_sessions',$countId)['session_code'];
    $assert((bool)preg_match('/^COUNT-\d{6}$/',$countCode), 'M04 genera el código de la sesión de conteo');
    $locationOptions=$inventory->options('warehouse_locations',['count_session_id'=>$countId]);
    $assert(in_array($locationId,array_map('intval',array_column($locationOptions,'id')),true), 'M04 limita las ubicaciones disponibles al almacén de la sesión');
    $inventory->startCountSession($countId);
    $countLineId=$inventory->save('inventory_count_lines',['count_session_id'=>$countId,'product_id'=>$productId,'company_id'=>$companyId,'counted_quantity'=>'9.250','notes'=>'Diferencia de prueba']);
    $expectedBeforeEdit=(string)$inventory->find('inventory_count_lines',$countLineId)['expected_quantity'];
    $assert($expectedBeforeEdit==='10.250000', 'M04 calcula automáticamente la cantidad esperada de la línea');
    $inventory->reconcileCountSession($countId);
    $balance->execute([':company'=>$companyId,':product'=>$productId,':warehouse'=>$warehouseId]);
    $assert($balance->fetchColumn()==='9.250000' && $inventory->find('inventory_count_sessions',$countId)['status']==='RECONCILED', 'M04 reconcilia conteos con ajuste compensatorio atómico');
    $lotProductId=$inventory->save('products',['company_id'=>$companyId,'sku'=>'TEST-LOT-001','product_name'=>'Producto con lote','base_unit_id'=>$unitId,'tracks_lot'=>'1','status'=>'ACTIVE']);
    $lotReceiptId=$inventory->save('inventory_documents',['company_id'=>$companyId,'branch_id'=>$branchId,'document_type'=>'RECEIPT','document_number'=>'TEST-R-LOT-001','document_date'=>'2026-11-17','destination_warehouse_id'=>$warehouseId]);
    $lotLineId=$inventory->save('inventory_document_lines',['document_id'=>$lotReceiptId,'company_id'=>$companyId,'line_number'=>'99','product_id'=>$lotProductId,'unit_id'=>$unitId,'quantity'=>'2','new_lot_code'=>'LOT-TEST-001']);
    $lotLine=$pdo->prepare('SELECT line_number,lot_id FROM tbl_16_m4_inventory_document_lines WHERE id=:id');$lotLine->execute([':id'=>$lotLineId]);$lotLineData=$lotLine->fetch(PDO::FETCH_ASSOC);
    $lotRow=$pdo->prepare('SELECT lot_code,warehouse_id FROM tbl_16_m4_inventory_lots WHERE id=:id');$lotRow->execute([':id'=>(int)$lotLineData['lot_id']]);$lotData=$lotRow->fetch(PDO::FETCH_ASSOC);
    $assert((int)$lotLineData['line_number']===1 && $lotData['lot_code']==='LOT-TEST-001' && (int)$lotData['warehouse_id']===$warehouseId, 'M04 genera el número de línea y crea el lote dentro de una recepción');
    try{$inventory->save('inventory_lots',['company_id'=>$companyId,'product_id'=>$lotProductId,'lot_code'=>'LOT-MANUAL','status'=>'ACTIVE']);$assert(false,'M04 bloquea el alta manual independiente de lotes');}catch(\App\Core\Support\ValidationException){$assert(true,'M04 bloquea el alta manual independiente de lotes');}
    $inventory->postDocument($lotReceiptId);
    $lotBalance=$pdo->prepare('SELECT quantity_on_hand FROM tbl_16_m4_inventory_balances WHERE company_id=:company AND product_id=:product AND warehouse_id=:warehouse AND lot_id=:lot');$lotBalance->execute([':company'=>$companyId,':product'=>$lotProductId,':warehouse'=>$warehouseId,':lot'=>(int)$lotLineData['lot_id']]);
    $assert($lotBalance->fetchColumn()==='2.000000', 'M04 contabiliza el lote creado por la recepción en el saldo');

    $planning=new PlanningService($pdo);
    $calendarForm=RecordPage::render(
        module:'M07',title:'Planificación',path:'/modules/m7',entities:$planning->entities(),
        entity:'operational_calendars',definition:$planning->entity('operational_calendars'),
        listing:['rows'=>[],'total'=>0,'page'=>1,'pages'=>1],record:null,mode:'form',error:null,
        options:static fn(string $lookup,array $context=[]):array=>[],query:['entity'=>'operational_calendars'],
    );
    $assert(str_contains($calendarForm,'data-weekday-picker')&&str_contains($calendarForm,'data-weekday-json')&&str_contains($calendarForm,'value="1" data-weekday-option checked'), 'M07 permite elegir manualmente los días laborables con valores JSON predeterminados');
    $assert(str_contains($calendarForm,'data-exception-calendar')&&str_contains($calendarForm,'type="month"')&&!str_contains($calendarForm,'<textarea name="working_days_json"')&&!str_contains($calendarForm,'<textarea name="exception_dates_json"'), 'M07 presenta un calendario interactivo para fechas especiales en vez de campos JSON editables');
    $calendarId=$planning->save('operational_calendars',['company_id'=>$companyId,'calendar_code'=>'WEEKDAY','calendar_name'=>'Semana laboral','timezone'=>'America/Lima','week_start_day'=>'1','working_days_json'=>'[1,2,3,4,5]','exception_dates_json'=>'[]','status'=>'ACTIVE']);
    $shiftId=$planning->save('operational_shifts',['calendar_id'=>$calendarId,'shift_code'=>'DAY','shift_name'=>'Diurno','start_local_time'=>'08:00','end_local_time'=>'17:00','crosses_midnight'=>'0','break_minutes'=>'60','status'=>'ACTIVE']);
    $assetId=$planning->save('assets',['company_id'=>$companyId,'branch_id'=>$branchId,'asset_code'=>'ASSET-TEST','asset_name'=>'Activo para programación','asset_type'=>'EQUIPMENT','status'=>'ACTIVE']);
    $scheduleId=$planning->save('operational_schedules',['company_id'=>$companyId,'branch_id'=>$branchId,'calendar_id'=>$calendarId,'shift_id'=>$shiftId,'schedule_code'=>'SCHED-TEST','period_start'=>'2026-11-17','period_end'=>'2026-11-17','notes'=>'Prueba de planificación']);
    $assignmentId=$planning->save('schedule_assignments',['schedule_id'=>$scheduleId,'user_id'=>$userId,'asset_id'=>$assetId,'assignment_start'=>'2026-11-17 08:00','assignment_end'=>'2026-11-17 17:00','assignment_role'=>'Operador','status'=>'ACTIVE']);
    $planning->transitionSchedule($scheduleId,'publish');
    $assert($assignmentId>0 && $planning->find('operational_schedules',$scheduleId)['status']==='PUBLISHED', 'M07 persiste asignación real de usuario/activo y valida transición');
    if($otherCompanyId>0){
        $foreignTenant=TenantContext::fromIdentity(['id'=>$adminId,'company_id'=>$otherCompanyId]);
        $inventory->setTenantContext($foreignTenant);
        $assert(count($inventory->movementHistory($productId))===0, 'M04 no expone movimientos de otra empresa');
        $assert($inventory->stockSummary()['Documentos pendientes']===0, 'M04 calcula métricas dentro del tenant');
        $planning->setTenantContext($foreignTenant);
        $assert($planning->dashboardSummary()['Programaciones activas']===0, 'M07 calcula métricas dentro del tenant');
        try{$planning->save('operational_schedules',['company_id'=>$otherCompanyId,'branch_id'=>$branchId,'calendar_id'=>$calendarId,'schedule_code'=>'CROSS-TENANT','period_start'=>'2026-11-17','period_end'=>'2026-11-17']);$assert(false,'M07 rechaza referencias de otro tenant');}catch(\App\Core\Support\ValidationException){$assert(true,'M07 rechaza referencias de otro tenant');}
        $planning->setTenantContext(null);$inventory->setTenantContext(null);
    }
    $assert($audit->list(['module'=>'M04'])['total']>0, 'M06 consulta eventos emitidos transaccionalmente por M04');
    $assert($otherCompanyId>0 && $audit->dashboardSummary($otherCompanyId)['Eventos hoy']===0, 'M06 limita sus métricas a la empresa activa');
    $event=(int)$pdo->query("SELECT id FROM tbl_16_m6_audit_events WHERE module_code='M04' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $immutable=false;try{$pdo->prepare('UPDATE tbl_16_m6_audit_events SET summary=\'alterado\' WHERE id=:id')->execute([':id'=>$event]);}catch(PDOException){$immutable=true;}
    $assert($immutable, 'M06 impide modificar eventos de auditoría');
    $assert($pdo->query('PRAGMA foreign_key_check')->fetchAll()===[] && $pdo->query('PRAGMA integrity_check')->fetchColumn()==='ok', 'integridad referencial y física tras CRUD y transiciones');
    $assert($auth->authenticate('test.admin','test-admin-password-2026',$companyId), 'M05 permite una nueva sesión después del restablecimiento');
    $latestSession=(int)$pdo->query("SELECT MAX(id) FROM tbl_16_m5_user_sessions WHERE user_id=$adminId")->fetchColumn();$auth->logout();
    $revoked=$pdo->prepare('SELECT revoked_at FROM tbl_16_m5_user_sessions WHERE id=:id');$revoked->execute([':id'=>$latestSession]);
    $assert(is_string($revoked->fetchColumn()), 'M05 revoca la sesión actual al cerrar acceso');
    if(is_dir($sessionDirectory)){foreach(new DirectoryIterator($sessionDirectory) as $entry)if(!$entry->isDot())unlink($entry->getPathname());rmdir($sessionDirectory);}

    echo 'OK: ' . $assertions . " verificaciones M05/M04/M06/M07 sobre copia temporal.\n";
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) { session_unset(); session_destroy(); }
    if (isset($statement)) {
        $statement->closeCursor();
    }
    unset($statement, $migration, $branchStmt, $permissionStmt, $balance, $lotLine, $lotRow, $lotBalance, $lockout, $storedToken, $revoked, $insertCompany, $insertBranch, $renderInventoryForm, $audit, $auth, $users, $inventory, $planning, $identity, $userView, $pdo);
    gc_collect_cycles();
    foreach ([$temporaryPath, $temporaryPath . '-wal', $temporaryPath . '-shm', $temporaryPath . '-journal'] as $file) {
        if (is_file($file)) unlink($file);
    }
    if(is_string($sessionDirectory)&&is_dir($sessionDirectory)){foreach(new DirectoryIterator($sessionDirectory) as $entry)if(!$entry->isDot())unlink($entry->getPathname());rmdir($sessionDirectory);}
}
