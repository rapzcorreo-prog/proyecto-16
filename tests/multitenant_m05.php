<?php
declare(strict_types=1);

use App\Core\Config\EnvironmentConfig;
use App\Core\Database\DatabaseManager;
use App\Core\Support\EntityService;
use App\Core\Support\ValidationException;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M05_UserAccess\Services\PasswordHasher;
use App\Modules\M06_Audit\Services\AuditService;

$root = dirname(__DIR__);
require $root . DIRECTORY_SEPARATOR . 'bootstrap.php';
$source = $root . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'system16.sqlite';
$temporary = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sistema16-multitenant-' . bin2hex(random_bytes(8)) . '.sqlite';
$pdoSource = new PDO('sqlite:' . $source);
$pdoSource->exec('PRAGMA foreign_keys=ON');
$pdoSource->exec('VACUUM INTO ' . $pdoSource->quote($temporary));
unset($pdoSource);
$pdo = new PDO('sqlite:' . $temporary, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys=ON');
$pdo->exec('PRAGMA foreign_keys=OFF');
foreach (['tbl_16_m5_password_reset_tokens','tbl_16_m5_user_sessions','rel_16_m5_user_branch_access','rel_16_m5_user_roles','rel_16_m5_role_permissions','tbl_16_m5_users','tbl_16_m5_roles'] as $table) {
    $pdo->exec('DELETE FROM ' . $table);
}
$pdo->exec('PRAGMA foreign_keys=ON');

$companies = $pdo->query("SELECT id FROM tbl_16_m1_companies WHERE status='ACTIVE' ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
if (count($companies) !== 2) throw new RuntimeException('Se requieren dos empresas activas.');
[$companyA, $companyB] = array_map('intval', $companies);
$branches = [];
foreach ([$companyA, $companyB] as $company) {
    $stmt = $pdo->prepare("SELECT id FROM tbl_16_m1_branches WHERE company_id=:company AND status='ACTIVE' ORDER BY id LIMIT 1");
    $stmt->execute([':company' => $company]);
    $branch = (int) $stmt->fetchColumn();
    if ($branch < 1) throw new RuntimeException('Cada empresa necesita una sucursal activa.');
    $branches[$company] = $branch;
}

$audit = new AuditService($pdo);
$auth = new AuthService($pdo, audit: $audit);
$hasher = new PasswordHasher();
$passwordA = 'Tenant-A-password-2026';
$passwordB = 'Tenant-B-password-2026';

$createUser = static function(int $company, int $branch, string $username, string $email, string $password) use ($pdo, $hasher): int {
    $pdo->beginTransaction();
    $insert = $pdo->prepare("INSERT INTO tbl_16_m5_users(company_id,default_branch_id,username,email,display_name,password_hash,status,must_change_password,password_changed_at) VALUES(:company,:branch,:username,:email,:name,:hash,'ACTIVE',0,CURRENT_TIMESTAMP)");
    $insert->execute([':company'=>$company,':branch'=>$branch,':username'=>$username,':email'=>$email,':name'=>$username,':hash'=>$hasher->hash($password)]);
    $userId=(int)$pdo->lastInsertId();
    $role=$pdo->prepare("INSERT INTO tbl_16_m5_roles(company_id,role_code,role_name,is_system,status) VALUES(:company,'ADMIN','Administrador',1,'ACTIVE')");
    $role->execute([':company'=>$company]);$roleId=(int)$pdo->lastInsertId();
    $link=$pdo->prepare('INSERT INTO rel_16_m5_user_roles(user_id,role_id,company_id) VALUES(:user,:role,:company)');
    $link->execute([':user'=>$userId,':role'=>$roleId,':company'=>$company]);
    $pdo->exec("INSERT INTO rel_16_m5_role_permissions(role_id,permission_id) SELECT $roleId,id FROM tbl_16_m5_permissions WHERE is_active=1");
    $branchLink=$pdo->prepare('INSERT INTO rel_16_m5_user_branch_access(user_id,branch_id,company_id) VALUES(:user,:branch,:company)');
    $branchLink->execute([':user'=>$userId,':branch'=>$branch,':company'=>$company]);
    $pdo->commit();
    return $userId;
};

$userA = $createUser($companyA, $branches[$companyA], 'tenant.shared', 'shared@example.invalid', $passwordA);
$userB = $createUser($companyB, $branches[$companyB], 'tenant.shared', 'shared@example.invalid', $passwordB);
$assertions = 0;
$assert = static function(bool $condition,string $message) use (&$assertions): void {
    $assertions++;
    if(!$condition) throw new RuntimeException('Prueba multitenant falló: '.$message);
};

$assert($auth->authenticate('tenant.shared',$passwordA,$companyA),'A autentica su cuenta propia');
$sessionA=$auth->currentIdentity();
$assert(is_array($sessionA)&&(int)$sessionA['company_id']===$companyA,'la sesión A conserva company_id');
$auth->logout();
$assert($auth->currentIdentity()===null,'cerrar sesión destruye el contexto');
$assert($auth->authenticate('tenant.shared',$passwordB,$companyB),'B autentica su cuenta independiente');
$sessionB=$auth->currentIdentity();
$assert(is_array($sessionB)&&(int)$sessionB['company_id']===$companyB,'la sesión B conserva company_id');
$assert(!$auth->authenticate('tenant.shared',$passwordA,$companyB),'A no puede usar su contraseña en B');
$auth->logout();
$assert(!$auth->authenticate('tenant.shared',$passwordB,$companyA),'B no puede usar su cuenta en A');
$assert($pdo->query('PRAGMA foreign_key_check')->fetchAll()===[], 'las cuentas cruzadas mantienen FKs válidas');
$assert($pdo->query('PRAGMA integrity_check')->fetchColumn()==='ok','integridad física tras el escenario cruzado');

echo 'OK: ' . $assertions . " verificaciones multitenant M05 sobre copia temporal.\n";

foreach ([$temporary, $temporary.'-wal', $temporary.'-shm'] as $file) if(is_file($file)) unlink($file);
