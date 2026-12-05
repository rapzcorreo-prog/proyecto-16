<?php
declare(strict_types=1);

use App\Core\Config\EnvironmentConfig;
use App\Core\Database\DatabaseManager;
use App\Modules\M01_CoreConfig\Services\CoreConfigService;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M06_Audit\Services\AuditService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este comando solo puede ejecutarse desde PHP CLI.\n");
    exit(1);
}

$root = dirname(__DIR__);
require $root . DIRECTORY_SEPARATOR . 'bootstrap.php';

function promptValue(string $label, string $default = ''): string
{
    $suffix = $default !== '' ? " [$default]" : '';
    fwrite(STDOUT, $label . $suffix . ': ');
    $value = fgets(STDIN);
    $value = $value === false ? '' : trim($value);
    return $value !== '' ? $value : $default;
}

function promptPassword(): string
{
    $fromEnvironment = getenv('S16_ADMIN_PASSWORD');
    if (is_string($fromEnvironment) && $fromEnvironment !== '') {
        return $fromEnvironment;
    }
    if (PHP_OS_FAMILY === 'Windows' || !function_exists('shell_exec') || !function_exists('stream_isatty') || !stream_isatty(STDIN)) {
        throw new RuntimeException('Ejecute el comando desde una terminal interactiva para introducir la contraseña de forma segura.');
    }
    $mode = trim((string) shell_exec('stty -g 2>/dev/null'));
    if ($mode === '') {
        throw new RuntimeException('No se pudo proteger la entrada de contraseña.');
    }
    fwrite(STDOUT, 'Contraseña del administrador (mínimo 12 caracteres): ');
    shell_exec('stty -echo');
    try {
        $password = fgets(STDIN);
    } finally {
        shell_exec('stty ' . escapeshellarg($mode));
        fwrite(STDOUT, PHP_EOL);
    }
    return $password === false ? '' : rtrim($password, "\r\n");
}

try {
    $configuration = EnvironmentConfig::load($root);
    $connection = (new DatabaseManager($configuration))->connection();
    $audit = new AuditService($connection);
    $auth = new AuthService($connection, audit: $audit);
    $service = new CoreConfigService($connection, $auth);

    fwrite(STDOUT, "ALTA INICIAL DE EMPRESA Y ADMINISTRADOR — RETAIL ERP\n");
    fwrite(STDOUT, "Los datos se guardarán en la base de datos de esta instalación.\n\n");

    $company = [
        'company_code' => strtoupper(promptValue('Código interno de empresa (ej. EMPRESA-01)')),
        'legal_name' => promptValue('Razón social'),
        'trade_name' => promptValue('Nombre comercial'),
        'tax_identifier' => promptValue('RUC o identificador fiscal'),
        'country_code' => strtoupper(promptValue('País ISO-2', 'PE')),
        'default_currency_code' => strtoupper(promptValue('Moneda ISO-3', 'PEN')),
        'default_timezone' => promptValue('Zona horaria', 'America/Lima'),
    ];

    $branches = [[
        'branch_code' => strtoupper(promptValue('Código de la sucursal principal', 'PRINCIPAL')),
        'branch_name' => promptValue('Nombre de la sucursal principal', 'Sede principal'),
        'branch_type' => 'HEAD_OFFICE',
        'country_code' => $company['country_code'],
        'timezone' => $company['default_timezone'],
        'status' => 'ACTIVE',
    ]];

    $administrator = [
        'username' => promptValue('Usuario administrador'),
        'email' => strtolower(promptValue('Correo del administrador')),
        'display_name' => promptValue('Nombre completo del administrador'),
        'password' => promptPassword(),
    ];

    if ($administrator['password'] === '') {
        throw new RuntimeException('La contraseña no puede estar vacía.');
    }

    $result = $service->registerCompany($company, $branches, $administrator);
    fwrite(STDOUT, "\nEmpresa y primer administrador creados correctamente.\n");
    fwrite(STDOUT, 'Código: ' . $result['company_code'] . PHP_EOL);
    fwrite(STDOUT, 'Identificador de empresa: ' . $result['company_id'] . PHP_EOL);
    fwrite(STDOUT, 'Sucursal principal: ' . $result['branches'][0]['code'] . ' (ID ' . $result['branches'][0]['id'] . ')' . PHP_EOL);
    fwrite(STDOUT, 'Usuario administrador: ' . $result['admin_username'] . PHP_EOL);
    fwrite(STDOUT, "Conserve las credenciales en un gestor seguro; no se muestran ni se guardan en archivos de texto.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'No se pudo crear la empresa: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
