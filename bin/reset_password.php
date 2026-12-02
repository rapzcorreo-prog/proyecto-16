<?php
declare(strict_types=1);

use App\Core\Database\DatabaseManager;
use App\Core\Config\EnvironmentConfig;
use App\Core\Support\ValidationException;
use App\Modules\M05_UserAccess\Services\PasswordHasher;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este comando solo puede ejecutarse desde PHP CLI.\n");
    exit(1);
}
$root = dirname(__DIR__);
require $root . DIRECTORY_SEPARATOR . 'bootstrap.php';
$options = getopt('', ['company:', 'login:']);
$companyId = isset($options['company']) ? (int) $options['company'] : 0;
$login = isset($options['login']) ? trim((string) $options['login']) : '';
if ($companyId < 1 || $login === '') {
    fwrite(STDERR, "Uso: php bin/reset_password.php --company=<id> --login=<usuario_o_correo>\n");
    exit(1);
}

function resetPasswordPrompt(): string
{
    $powershell = 'C:\\Windows\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
    $command = escapeshellarg($powershell) . ' -NoProfile -Command "$s=Read-Host \'Nueva contraseña\' -AsSecureString;$b=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($s);[Runtime.InteropServices.Marshal]::PtrToStringBSTR($b)"';
    $password = shell_exec($command);
    return $password === null ? '' : rtrim((string) $password, "\r\n");
}

$password = resetPasswordPrompt();
if (strlen($password) < 12) throw new ValidationException('La contraseña debe tener al menos 12 caracteres.');

try {
    $connection = (new DatabaseManager(EnvironmentConfig::load($root)))->connection();
    $connection->exec('PRAGMA foreign_keys=ON');
    $find = $connection->prepare("SELECT u.id,u.company_id FROM tbl_16_m5_users u JOIN tbl_16_m1_companies c ON c.id=u.company_id AND c.status='ACTIVE' WHERE u.company_id=:company AND (u.username=:login OR u.email=:login COLLATE NOCASE)");
    $find->execute([':company' => $companyId, ':login' => $login]);
    $row = $find->fetch();
    if (!is_array($row)) throw new ValidationException('La cuenta no existe en la empresa indicada.');
    $connection->beginTransaction();
    $hash = (new PasswordHasher())->hash($password);
    $update = $connection->prepare("UPDATE tbl_16_m5_users SET password_hash=:hash,password_changed_at=CURRENT_TIMESTAMP,must_change_password=0,failed_login_count=0,locked_until=NULL,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company");
    $update->execute([':hash' => $hash, ':id' => (int) $row['id'], ':company' => $companyId]);
    $connection->prepare("UPDATE tbl_16_m5_password_reset_tokens SET revoked_at=CURRENT_TIMESTAMP WHERE user_id=:id AND used_at IS NULL AND revoked_at IS NULL")->execute([':id' => (int) $row['id']]);
    $connection->prepare("UPDATE tbl_16_m5_user_sessions SET revoked_at=CURRENT_TIMESTAMP,revocation_reason='PASSWORD_RESET' WHERE user_id=:id AND revoked_at IS NULL")->execute([':id' => (int) $row['id']]);
    $connection->commit();
    fwrite(STDOUT, "Contraseña restablecida para la cuenta de la empresa $companyId.\n");
} catch (Throwable $exception) {
    if (isset($connection) && $connection->inTransaction()) $connection->rollBack();
    fwrite(STDERR, 'Error: ' . $exception->getMessage() . "\n");
    exit(1);
}
