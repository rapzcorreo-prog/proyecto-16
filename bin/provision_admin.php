<?php
declare(strict_types=1);

use App\Core\Config\EnvironmentConfig;
use App\Core\Database\DatabaseManager;
use App\Core\Support\ValidationException;
use App\Modules\M05_UserAccess\Services\PasswordHasher;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este comando solo puede ejecutarse desde PHP CLI.\n");
    exit(1);
}
$root = dirname(__DIR__);
require $root . DIRECTORY_SEPARATOR . 'bootstrap.php';
$options = getopt('', ['company:', 'branch::', 'username:', 'email:', 'name:']);
$companyId = isset($options['company']) ? (int) $options['company'] : 0;
if ($companyId < 1) {
    fwrite(STDERR, "Uso: php bin/provision_admin.php --company=<id> [--branch=<id>] [--username=<usuario>] [--email=<correo>] [--name=<nombre>]\n");
    exit(1);
}

function cliPrompt(string $label): string
{
    fwrite(STDOUT, $label . ': ');
    $value = fgets(STDIN);
    return $value === false ? '' : trim($value);
}

function cliPassword(): string
{
    $fromEnvironment = getenv('S16_ADMIN_PASSWORD');
    if (is_string($fromEnvironment) && $fromEnvironment !== '') {
        return $fromEnvironment;
    }

    if (PHP_OS_FAMILY === 'Windows') {
        $powershell = 'C:\Windows\System32\WindowsPowerShell\v1.0\powershell.exe';
        if (!is_file($powershell)) {
            throw new RuntimeException('No se pudo iniciar la entrada segura de contraseña.');
        }
        $command = escapeshellarg($powershell) . ' -NoProfile -Command "$s=Read-Host \'Contraseña\' -AsSecureString;$b=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($s);[Runtime.InteropServices.Marshal]::PtrToStringBSTR($b)"';
        $password = shell_exec($command);
        return $password === null ? '' : rtrim((string) $password, "\r\n");
    }

    if (!function_exists('shell_exec') || !function_exists('stream_isatty') || !stream_isatty(STDIN)) {
        throw new RuntimeException('Use una terminal interactiva o defina S16_ADMIN_PASSWORD para esta ejecución.');
    }
    $mode = trim((string) shell_exec('stty -g 2>/dev/null'));
    if ($mode === '') {
        throw new RuntimeException('No se pudo proteger la entrada de contraseña con stty.');
    }
    fwrite(STDOUT, 'Contraseña: ');
    shell_exec('stty -echo');
    try {
        $password = fgets(STDIN);
    } finally {
        shell_exec('stty ' . escapeshellarg($mode));
        fwrite(STDOUT, PHP_EOL);
    }
    return $password === false ? '' : rtrim($password, "\r\n");
}

$username = isset($options['username']) ? (string) $options['username'] : cliPrompt('Usuario');
$email = isset($options['email']) ? (string) $options['email'] : cliPrompt('Correo');
$name = isset($options['name']) ? (string) $options['name'] : cliPrompt('Nombre visible');
try {
    $password = cliPassword();
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
$branchId = isset($options['branch']) && $options['branch'] !== '' ? (int) $options['branch'] : null;

try {
    $connection = (new DatabaseManager(EnvironmentConfig::load($root)))->connection();
    $connection->exec('PRAGMA foreign_keys=ON');
    $company = $connection->prepare("SELECT id FROM tbl_16_m1_companies WHERE id=:id AND status='ACTIVE'");
    $company->execute([':id' => $companyId]);
    if ($company->fetchColumn() === false) throw new RuntimeException('La empresa no existe o está inactiva.');
    $users = $connection->prepare('SELECT COUNT(*) FROM tbl_16_m5_users WHERE company_id=:company');
    $users->execute([':company' => $companyId]);
    if ((int) $users->fetchColumn() !== 0) throw new ValidationException('La empresa ya tiene usuarios; use M05 para gestionar cuentas.');
    if ($branchId !== null) {
        $branch = $connection->prepare('SELECT COUNT(*) FROM tbl_16_m1_branches WHERE id=:branch AND company_id=:company AND status=\'ACTIVE\'');
        $branch->execute([':branch' => $branchId, ':company' => $companyId]);
        if ((int) $branch->fetchColumn() !== 1) throw new ValidationException('La sucursal predeterminada no pertenece a la empresa.');
    }
    $username = trim($username);
    $email = strtolower(trim($email));
    $name = trim($name);
    if (preg_match('/^[A-Za-z0-9._@+-]{3,100}$/', $username) !== 1) throw new ValidationException('Usuario no válido.');
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) throw new ValidationException('Correo no válido.');
    if ($name === '' || strlen($password) < 12) throw new ValidationException('Nombre obligatorio y contraseña de al menos 12 caracteres.');

    $connection->beginTransaction();
    $permissionRows = [
        ['M01:config:read','M01','config','read','Consultar configuración central'],
        ['M01:config:manage','M01','config','manage','Administrar configuración central'],
        ['M02:operations:read','M02','operations','read','Consultar operaciones y procesos'],
        ['M02:operations:manage','M02','operations','manage','Administrar operaciones y procesos'],
    ];
    foreach ([
        'M03:telemetry','M04:inventory','M08:maintenance','M09:hseq','M10:finance','M11:purchasing','M12:crm_sales','M13:iot','M14:documents','M15:workflows',
        'M16:einvoicing','M17:pdf_reports','M18:printing','M19:qr_traceability','M20:analytics',
    ] as $resourceKey) {
        [$module,$resource] = explode(':',$resourceKey,2);
        foreach (['read','manage'] as $action) {
            $permissionRows[] = [$module.':'.$resource.':'.$action,$module,$resource,$action,($action==='read'?'Consultar ':'Administrar ').$resource];
        }
    }
    foreach ([['M06:audit','read'],['M07:planning','manage']] as [$resourceKey,$action]) {
        [$module,$resource] = explode(':',$resourceKey,2);
        $permissionRows[] = [$module.':'.$resource.':'.$action,$module,$resource,$action,'Permiso para '.$resource];
    }
    $insertPermission = $connection->prepare('INSERT OR IGNORE INTO tbl_16_m5_permissions(permission_code,module_code,resource_code,action_code,description,is_active) VALUES(:code,:module,:resource,:action,:description,1)');
    foreach ($permissionRows as [$code,$module,$resource,$action,$description]) {
        $insertPermission->execute([':code'=>$code,':module'=>$module,':resource'=>$resource,':action'=>$action,':description'=>$description]);
    }
    $hasher = new PasswordHasher();
    $insertUser = $connection->prepare("INSERT INTO tbl_16_m5_users(company_id,default_branch_id,username,email,display_name,password_hash,status,must_change_password,password_changed_at) VALUES(:company,:branch,:username,:email,:name,:hash,'ACTIVE',0,CURRENT_TIMESTAMP)");
    $insertUser->execute([':company' => $companyId, ':branch' => $branchId, ':username' => $username, ':email' => $email, ':name' => $name, ':hash' => $hasher->hash($password)]);
    $userId = (int) $connection->lastInsertId();
    $insertRole = $connection->prepare("INSERT INTO tbl_16_m5_roles(company_id,role_code,role_name,is_system,status) VALUES(:company,'LOCAL_ADMIN','Administrador local',1,'ACTIVE')");
    $insertRole->execute([':company' => $companyId]);
    $roleId = (int) $connection->lastInsertId();
    $linkRole = $connection->prepare('INSERT INTO rel_16_m5_user_roles(user_id,role_id,company_id) VALUES(:user,:role,:company)');
    $linkRole->execute([':user' => $userId, ':role' => $roleId, ':company' => $companyId]);
    $connection->exec("INSERT INTO rel_16_m5_role_permissions(role_id,permission_id) SELECT $roleId,id FROM tbl_16_m5_permissions WHERE is_active=1");
    if ($branchId !== null) {
        $linkBranch = $connection->prepare('INSERT INTO rel_16_m5_user_branch_access(user_id,branch_id,company_id) VALUES(:user,:branch,:company)');
        $linkBranch->execute([':user' => $userId, ':branch' => $branchId, ':company' => $companyId]);
    }
    $connection->commit();
    fwrite(STDOUT, "Administrador creado correctamente para la empresa $companyId (usuario ID $userId).\n");
} catch (Throwable $exception) {
    if (isset($connection) && $connection->inTransaction()) $connection->rollBack();
    fwrite(STDERR, 'Error: ' . $exception->getMessage() . "\n");
    exit(1);
}
