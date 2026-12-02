<?php
declare(strict_types=1);

use App\Core\Database\DatabaseManager;
use App\Core\Config\EnvironmentConfig;
use App\Core\Support\ValidationException;
use App\Modules\M01_CoreConfig\Services\CoreConfigService;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M06_Audit\Services\AuditService;
use App\Modules\M14_Documents\Services\DocumentsService;

$root = dirname(__DIR__);
require $root . DIRECTORY_SEPARATOR . 'bootstrap.php';

$source = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'system16.sqlite';
$temporary = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sistema16-onboarding-' . bin2hex(random_bytes(8)) . '.sqlite';
$pdoSource = new PDO('sqlite:' . $source);
$pdoSource->exec('PRAGMA foreign_keys=ON');
$pdoSource->exec('VACUUM INTO ' . $pdoSource->quote($temporary));
unset($pdoSource);
$pdo = new PDO('sqlite:' . $temporary, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys=ON');
$audit = new AuditService($pdo);
$auth = new AuthService($pdo, audit: $audit);
$core = new CoreConfigService($pdo, $auth);
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException('Prueba de incorporación falló: ' . $message);
};

$makeBranches = static function (string $prefix, int $count): array {
    $rows = [];
    for ($i = 1; $i <= $count; $i++) {
        $rows[] = [
            'branch_code' => $prefix . '-S' . $i,
            'branch_name' => 'Sucursal ' . $i,
            'branch_type' => 'STORE',
            'status' => 'ACTIVE',
            'timezone' => 'UTC',
        ];
    }
    return $rows;
};

$companyA = $core->registerCompany([
    'company_code' => 'TEST-A-' . bin2hex(random_bytes(3)),
    'legal_name' => 'Empresa Temporal A',
    'trade_name' => 'A',
    'tax_identifier' => 'A-TAX',
    'country_code' => 'PA',
    'default_currency_code' => 'PAB',
    'default_timezone' => 'America/Panama',
    'status' => 'ACTIVE',
], $makeBranches('A', 3), [
    'username' => 'admin.a',
    'email' => 'admin.a@example.invalid',
    'display_name' => 'Administrador A',
    'password' => 'Empresa-A-password-2026',
]);
$companyB = $core->registerCompany([
    'company_code' => 'TEST-B-' . bin2hex(random_bytes(3)),
    'legal_name' => 'Empresa Temporal B',
    'trade_name' => 'B',
    'tax_identifier' => 'B-TAX',
    'country_code' => 'PA',
    'default_currency_code' => 'PAB',
    'default_timezone' => 'America/Panama',
    'status' => 'ACTIVE',
], $makeBranches('B', 2), [
    'username' => 'admin.b',
    'email' => 'admin.b@example.invalid',
    'display_name' => 'Administrador B',
    'password' => 'Empresa-B-password-2026',
]);
$companyAId = (int) $companyA['company_id'];
$companyBId = (int) $companyB['company_id'];
$adminA = (int) $companyA['admin_user_id'];
$adminB = (int) $companyB['admin_user_id'];
$assert(count($companyA['branches']) === 3, 'Empresa A crea tres sucursales');
$assert(count($companyB['branches']) === 2, 'Empresa B crea sus sucursales');
$assert($adminA > 0 && $adminB > 0, 'Cada empresa crea su administrador dentro del registro');
$assert((int) $pdo->query("SELECT COUNT(*) FROM tbl_16_m5_users WHERE company_id IN ($companyAId,$companyBId)")->fetchColumn() === 2, 'Cada nueva empresa queda vinculada a un único administrador inicial');
$assert((int) $pdo->query("SELECT COUNT(*) FROM rel_16_m5_user_branch_access WHERE user_id=$adminA AND company_id=$companyAId")->fetchColumn() === 3,
    'el administrador inicial recibe acceso únicamente a las sucursales activas de su empresa');

$branchA = (int) $companyA['branches'][0]['id'];
$branchB = (int) $companyB['branches'][0]['id'];
$passwordA = 'Empresa-A-password-2026';
$passwordB = 'Empresa-B-password-2026';
$assert($auth->allows($adminA, 'M01:config:read') && $auth->allows($adminA, 'M01:config:manage'), 'El administrador inicial recibe permisos administrativos de M01');
$assert($auth->allows($adminA, 'M02:operations:read') && $auth->allows($adminA, 'M02:operations:manage'), 'El administrador inicial recibe permisos operativos de M02');
$assert((int) $pdo->query("SELECT COUNT(*) FROM tbl_16_m5_users WHERE company_id=$companyAId")->fetchColumn() === 1, 'A tiene exactamente un usuario inicial');
$rollbackCode = 'ROLLBACK-' . bin2hex(random_bytes(3));
$rolledBack = false;
try {
    $core->registerCompany([
        'company_code' => $rollbackCode,
        'legal_name' => 'Empresa no confirmada',
        'tax_identifier' => 'A-TAX',
    ], $makeBranches('ROLL', 1), [
        'username' => 'rollback.admin',
        'email' => 'rollback@example.invalid',
        'display_name' => 'No debe persistir',
        'password' => 'Rollback-password-2026',
    ]);
} catch (ValidationException) {
    $rolledBack = true;
}
$assert($rolledBack
    && (int) $pdo->query("SELECT COUNT(*) FROM tbl_16_m1_companies WHERE company_code='$rollbackCode'")->fetchColumn() === 0,
    'un identificador fiscal duplicado revierte completamente el alta');
$invalidCode = 'INVALID-' . bin2hex(random_bytes(3));
$invalidAdminRolledBack = false;
try {
    $core->registerCompany([
        'company_code' => $invalidCode,
        'legal_name' => 'Empresa sin administrador',
        'tax_identifier' => 'NEW-TAX-' . bin2hex(random_bytes(3)),
    ], $makeBranches('INVALID', 1), [
        'username' => 'incomplete.admin',
        'email' => 'incomplete@example.invalid',
        'display_name' => 'Administrador incompleto',
        'password' => '',
    ]);
} catch (ValidationException) {
    $invalidAdminRolledBack = true;
}
$assert($invalidAdminRolledBack
    && (int) $pdo->query("SELECT COUNT(*) FROM tbl_16_m1_companies WHERE company_code='$invalidCode'")->fetchColumn() === 0
    && (int) $pdo->query("SELECT COUNT(*) FROM tbl_16_m1_branches WHERE branch_code='INVALID-S1'")->fetchColumn() === 0,
    'la empresa y sus sucursales se revierten si no puede crearse el administrador');
$secondRejected = false;
try {
    $auth->setupFirstAdmin($companyAId, $branchA, 'admin.fake', 'fake.a@example.invalid', 'Falso administrador', $passwordA);
} catch (ValidationException $exception) {
    $secondRejected = true;
}
$assert($secondRejected, 'A no permite reclamar un segundo primer administrador');

$assert($auth->authenticate('admin.a', $passwordA, $companyAId), 'A autentica su cuenta propia');
$identityA = $auth->currentIdentity();
$contextA = $auth->companyContext();
$assert(is_array($identityA) && (int) $identityA['company_id'] === $companyAId
    && $contextA?->companyId === $companyAId && $contextA->userId === $adminA
    && in_array('LOCAL_ADMIN', $contextA->roles, true)
    && $contextA->allows('M12:crm_sales:read'),
    'El contexto empresarial se deriva de la identidad persistida y contiene roles y permisos');
$core->setTenantContext($contextA);
$companyRows = $core->list('companies', ['company_id' => (string) $companyBId]);
$assert($core->find('companies', $companyBId) === null
    && count($companyRows['rows']) === 1 && (int) $companyRows['rows'][0]['id'] === $companyAId,
    'consultas empresariales ignoran identificadores manipulados de otra empresa');
$crossUpdateRejected = false;
try {
    $core->save('companies', ['company_code' => 'SHOULD-NOT-SAVE', 'legal_name' => 'Manipulada'], $companyBId);
} catch (ValidationException) {
    $crossUpdateRejected = true;
}
$assert($crossUpdateRejected
    && (string) $pdo->query("SELECT legal_name FROM tbl_16_m1_companies WHERE id=$companyBId")->fetchColumn() === 'Empresa Temporal B',
    'el contexto de A no puede modificar los datos de B');

$storageRoot = $temporary . '-private';
$documents = new DocumentsService($pdo, $audit, $auth, $storageRoot);
$documentBytes = 'archivo privado de la empresa A';
$documentHash = hash('sha256', $documentBytes);
$documentName = bin2hex(random_bytes(16)) . '.txt';
$documentDirectory = $storageRoot . DIRECTORY_SEPARATOR . $companyAId;
mkdir($documentDirectory, 0700, true);
file_put_contents($documentDirectory . DIRECTORY_SEPARATOR . $documentName, $documentBytes);
$insertDocument = $pdo->prepare("INSERT INTO tbl_16_m14_documents(company_id,branch_id,owner_user_id,document_code,title,mime_type,file_name,file_size_bytes,storage_uri,checksum_sha256) VALUES(:company,:branch,:owner,'PRIVATE-A','Archivo A','text/plain','archivo.txt',:size,:uri,:hash)");
$insertDocument->execute([
    ':company' => $companyAId,
    ':branch' => $branchA,
    ':owner' => $adminA,
    ':size' => strlen($documentBytes),
    ':uri' => $companyAId . '/' . $documentName,
    ':hash' => $documentHash,
]);
$documentAId = (int) $pdo->lastInsertId();
$documents->setTenantContext($contextA);
$assert($documents->download($documentAId)['bytes'] === $documentBytes, 'la empresa A descarga su archivo privado con hash verificado');
$auth->logout();
$assert(!$auth->authenticate('admin.a', $passwordA, $companyBId), 'Usuario de A no autentica en B');
$assert($auth->authenticate('admin.b', $passwordB, $companyBId), 'B autentica su cuenta propia');
$identityB = $auth->currentIdentity();
$contextB = $auth->companyContext();
$assert(is_array($identityB) && (int) $identityB['company_id'] === $companyBId
    && $contextB?->companyId === $companyBId && $contextB->userId === $adminB,
    'La sesión B crea el contexto empresarial correcto desde la base de datos');
$documents->setTenantContext($contextB);
$downloadRejected = false;
try {
    $documents->download($documentAId);
} catch (ValidationException) {
    $downloadRejected = true;
}
$assert($downloadRejected, 'la empresa B no descarga el archivo privado de A manipulando el identificador');
$auth->logout();
$assert(!$auth->authenticate('admin.b', $passwordB, $companyAId), 'Usuario de B no autentica en A');

$stmt = $pdo->prepare('SELECT COUNT(*) FROM rel_16_m5_user_branch_access WHERE user_id=:user AND branch_id=:branch');
$stmt->execute([':user' => $adminA, ':branch' => $branchB]);
$assert((int) $stmt->fetchColumn() === 0, 'Sucursales de B no pueden cruzarse a usuario de A');

$pdo->prepare("UPDATE tbl_16_m1_companies SET status='INACTIVE',updated_at=CURRENT_TIMESTAMP WHERE id=:company")->execute([':company' => $companyBId]);
$assert(!$auth->authenticate('admin.b', $passwordB, $companyBId), 'Una empresa inactiva no permite nuevas sesiones');
$assert($pdo->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'Integridad SQLite después del flujo');
$assert($pdo->query('PRAGMA foreign_key_check')->fetchAll() === [], 'Claves foráneas válidas después del flujo');
$assert((int) $pdo->query("SELECT COUNT(*) FROM sqlite_schema WHERE name NOT LIKE 'sqlite_%'")->fetchColumn() >= 72, 'Se conserva el esquema oficial');

echo 'OK: ' . $assertions . " verificaciones temporales de incorporación y acceso multiempresa.\n";

unset($documents, $insertDocument, $contextA, $contextB, $identityA, $identityB, $auth, $audit, $core, $pdo, $stmt, $branchA, $branchB);
gc_collect_cycles();
foreach ([$temporary, $temporary . '-wal', $temporary . '-shm'] as $file) {
    if (is_file($file)) unlink($file);
}
if (is_dir($storageRoot)) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($storageRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        if ($entry->isDir()) rmdir($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($storageRoot);
}
