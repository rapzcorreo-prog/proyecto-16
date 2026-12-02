<?php
declare(strict_types=1);

use App\Core\Config\EnvironmentConfig;
use App\Core\Database\DatabaseManager;
use App\Core\Security\CompanyContext;
use App\Core\Support\EntityService;
use App\Core\Support\ValidationException;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M05_UserAccess\Services\PasswordHasher;
use App\Modules\M05_UserAccess\Services\UserAccessService;
use App\Modules\M06_Audit\Services\AuditService;
use App\Presentation\Shared\Components\RecordPage;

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
$suffix = bin2hex(random_bytes(5));

$createUser = static function(int $company, int $branch, string $username, string $email, string $password) use ($pdo, $hasher, $suffix): int {
    $pdo->beginTransaction();
    $insert = $pdo->prepare("INSERT INTO tbl_16_m5_users(company_id,default_branch_id,username,email,display_name,password_hash,status,must_change_password,password_changed_at) VALUES(:company,:branch,:username,:email,:name,:hash,'ACTIVE',0,CURRENT_TIMESTAMP)");
    $insert->execute([':company'=>$company,':branch'=>$branch,':username'=>$username,':email'=>$email,':name'=>$username,':hash'=>$hasher->hash($password)]);
    $userId=(int)$pdo->lastInsertId();
    $role=$pdo->prepare("INSERT INTO tbl_16_m5_roles(company_id,role_code,role_name,is_system,status) VALUES(:company,:code,'Administrador de prueba',0,'ACTIVE')");
    $role->execute([':company'=>$company,':code'=>'TEST-'.$suffix.'-'.$company]);$roleId=(int)$pdo->lastInsertId();
    $link=$pdo->prepare('INSERT INTO rel_16_m5_user_roles(user_id,role_id,company_id) VALUES(:user,:role,:company)');
    $link->execute([':user'=>$userId,':role'=>$roleId,':company'=>$company]);
    $pdo->exec("INSERT INTO rel_16_m5_role_permissions(role_id,permission_id) SELECT $roleId,id FROM tbl_16_m5_permissions WHERE is_active=1");
    $branchLink=$pdo->prepare('INSERT INTO rel_16_m5_user_branch_access(user_id,branch_id,company_id) VALUES(:user,:branch,:company)');
    $branchLink->execute([':user'=>$userId,':branch'=>$branch,':company'=>$company]);
    $pdo->commit();
    return $userId;
};

$userA = $createUser($companyA, $branches[$companyA], 'tenant.shared.'.$suffix, 'shared.a.'.$suffix.'@example.invalid', $passwordA);
$userB = $createUser($companyB, $branches[$companyB], 'tenant.shared.'.$suffix, 'shared.b.'.$suffix.'@example.invalid', $passwordB);
$assertions = 0;
$assert = static function(bool $condition,string $message) use (&$assertions): void {
    $assertions++;
    if(!$condition) throw new RuntimeException('Prueba multitenant falló: '.$message);
};

$assert($auth->authenticate('tenant.shared.'.$suffix,$passwordA,$companyA),'A autentica su cuenta propia');
$sessionA=$auth->currentIdentity();
$assert(is_array($sessionA)&&(int)$sessionA['company_id']===$companyA,'la sesión A conserva company_id');
$auth->logout();
$assert($auth->currentIdentity()===null,'cerrar sesión destruye el contexto');
$assert($auth->authenticate('tenant.shared.'.$suffix,$passwordB,$companyB),'B autentica su cuenta independiente');
$sessionB=$auth->currentIdentity();
$assert(is_array($sessionB)&&(int)$sessionB['company_id']===$companyB,'la sesión B conserva company_id');
$assert(!$auth->authenticate('tenant.shared.'.$suffix,$passwordA,$companyB),'A no puede usar su contraseña en B');
$auth->logout();
$assert(!$auth->authenticate('tenant.shared.'.$suffix,$passwordB,$companyA),'B no puede usar su cuenta en A');
$unscopedAccess=new UserAccessService($pdo,auth:$auth,audit:$audit);
$assert($unscopedAccess->options('companies',['company_id'=>(string)$companyB])===[]&&$unscopedAccess->list('users',[])['rows']===[],'M05 no revela empresas ni usuarios cuando no hay contexto autenticado');
$contextRequired=false;
try{$unscopedAccess->save('users',['company_id'=>$companyA,'default_branch_id'=>$branches[$companyA],'username'=>'tenant.no.context.'.$suffix,'email'=>'tenant.no.context.'.$suffix.'@example.invalid','display_name'=>'Sin contexto','password'=>'Tenant-A-no-context-2026','status'=>'ACTIVE']);}catch(ValidationException){$contextRequired=true;}
$assert($contextRequired,'M05 exige contexto autenticado al guardar usuarios');
$assert($auth->authenticate('tenant.shared.'.$suffix,$passwordA,$companyA),'A vuelve a autenticar para probar el alta M05');
$identityA=$auth->currentIdentity();
$tenantA=CompanyContext::fromIdentity($identityA,$auth->roles($userA),$auth->permissions($userA));
$userAccess=new UserAccessService($pdo,auth:$auth,audit:$audit);
$userAccess->setTenantContext($tenantA);
$companyOptions=$userAccess->options('companies',['company_id'=>(string)$companyB]);
$assert(count($companyOptions)===1&&(int)$companyOptions[0]['id']===$companyA,'las referencias de empresas en M05 solo exponen la empresa de sesión aunque el filtro solicite otra');
$branchOptions=$userAccess->options('branches',['company_id'=>(string)$companyB]);
$assert(count($branchOptions)===1&&(int)$branchOptions[0]['id']===$branches[$companyA],'las sucursales para M05 se limitan a la empresa autenticada');
$visibleUsers=$userAccess->list('users',[])['rows'];
$assert(!in_array($userB,array_map(static fn(array $row):int=>(int)$row['id'],$visibleUsers),true),'el catálogo de usuarios no incluye registros de otra empresa');
$userDefinition=$userAccess->entity('users');
$userForm=RecordPage::render(module:'M05',title:'Usuarios',path:'/modules/m5',entities:$userAccess->entities(),entity:'users',definition:$userDefinition,listing:['rows'=>[],'total'=>0,'page'=>1,'pages'=>1],record:null,mode:'form',error:null,options:fn(string $lookup,array $context=[]):array=>$userAccess->options($lookup,$context),query:['entity'=>'users','action'=>'new','company_id'=>(string)$companyB]);
$assert(!str_contains($userForm,'name="company_id"')&&str_contains($userForm,'únicamente en la empresa de esta sesión'),'el formulario de alta no presenta un selector de empresa y explica el contexto activo');
$createdUser=$userAccess->save('users',['company_id'=>$companyB,'default_branch_id'=>$branches[$companyA],'username'=>'tenant.a.new.'.$suffix,'email'=>'tenant.a.new.'.$suffix.'@example.invalid','display_name'=>'Usuario A','password'=>'Tenant-A-new-password-2026','status'=>'ACTIVE']);
$assert((int)$userAccess->find('users',$createdUser)['company_id']===$companyA,'el servidor ignora el company_id enviado y registra el usuario en la empresa de la sesión');
$foreignBranchRejected=false;
try{$userAccess->save('users',['company_id'=>$companyB,'default_branch_id'=>$branches[$companyB],'username'=>'tenant.a.foreign.'.$suffix,'email'=>'tenant.a.foreign.'.$suffix.'@example.invalid','display_name'=>'Usuario sucursal ajena','password'=>'Tenant-A-foreign-password-2026','status'=>'ACTIVE']);}catch(ValidationException){$foreignBranchRejected=true;}
$assert($foreignBranchRejected,'M05 rechaza una sucursal de otra empresa aunque se manipule el formulario');
$assert($pdo->query('PRAGMA foreign_key_check')->fetchAll()===[], 'las cuentas cruzadas mantienen FKs válidas');
$assert($pdo->query('PRAGMA integrity_check')->fetchColumn()==='ok','integridad física tras el escenario cruzado');

if (session_status() === PHP_SESSION_ACTIVE) $auth->logout();
unset($stmt,$createUser,$userAccess,$unscopedAccess,$auth,$audit,$hasher,$tenantA,$identityA,$visibleUsers,$userDefinition,$companyOptions,$branchOptions,$pdo);
gc_collect_cycles();
foreach ([$temporary, $temporary.'-wal', $temporary.'-shm'] as $file) if(is_file($file)) unlink($file);
echo 'OK: ' . $assertions . " verificaciones multitenant M05 sobre copia temporal.\n";
