<?php
declare(strict_types=1);

use App\Core\Config\EnvironmentConfig;
use App\Core\Database\DatabaseManager;
use App\Core\Database\MigrationRunner;
use App\Core\Http\AuthenticationMiddleware;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Core\Logging\Logger;
use App\Core\Security\CsrfToken;
use App\Modules\M01_CoreConfig\Controllers\CoreConfigController;
use App\Modules\M01_CoreConfig\Routes\ModuleRoutes as CoreConfigRoutes;
use App\Modules\M01_CoreConfig\Services\CoreConfigService;
use App\Modules\M02_Operations\Controllers\OperationsController;
use App\Modules\M02_Operations\Routes\ModuleRoutes as OperationsRoutes;
use App\Modules\M02_Operations\Services\OperationsService;
use App\Modules\M03_Telemetry\Controllers\TelemetryController;
use App\Modules\M03_Telemetry\Routes\ModuleRoutes as TelemetryRoutes;
use App\Modules\M03_Telemetry\Services\TelemetryService;
use App\Modules\M05_UserAccess\Controllers\AuthController;
use App\Modules\M05_UserAccess\Controllers\UserAccessController;
use App\Modules\M05_UserAccess\Routes\ModuleRoutes as UserAccessRoutes;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M05_UserAccess\Services\UserAccessService;
use App\Presentation\Dashboard\Controllers\DashboardController;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

putenv('APP_ENV=development');
putenv('APP_PUBLIC_BASE_URL=http://10.10.0.1:8000');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "Falta pdo_sqlite.\n");
    exit(1);
}

$temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sistema16-public-flow-' . bin2hex(random_bytes(6));
if (!mkdir($temporaryDirectory, 0700)) {
    throw new RuntimeException('No se pudo crear el directorio temporal.');
}
session_save_path($temporaryDirectory);
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Flujo público fallido: ' . $message);
    }
};

try {
    $root = dirname(__DIR__);
    $environment = EnvironmentConfig::load($root, [
        'APP_ENV' => 'development',
        'APP_DB_PATH' => $temporaryDirectory . DIRECTORY_SEPARATOR . 'public-flow.sqlite',
    ]);
    $connection = (new DatabaseManager($environment))->initialize();
    $logger = new Logger($temporaryDirectory . DIRECTORY_SEPARATOR . 'public-flow.log');
    $runner = new MigrationRunner($connection, $root . DIRECTORY_SEPARATOR . 'migrations', $logger);
    $applied = $runner->migrate();
    $assert(count($applied) === 16, 'aplica las dieciséis migraciones vigentes en SQLite temporal');

    $auth = new AuthService($connection);
    $coreService = new CoreConfigService($connection, $auth);
    $core = new CoreConfigController($coreService, $environment, $logger, $auth);
    $productionEnvironment = EnvironmentConfig::load($root, [
        'APP_ENV' => 'production',
        'APP_DB_PATH' => $environment->databasePath,
    ]);
    $productionCore = new CoreConfigController($coreService, $productionEnvironment, $logger, $auth);
    $company = $coreService->registerCompany([
        'company_code' => 'PUB-A', 'legal_name' => 'Empresa privada A', 'default_timezone' => 'UTC', 'status' => 'ACTIVE',
    ], [[
        'branch_code' => 'HQ', 'branch_name' => 'Principal', 'branch_type' => 'HEAD_OFFICE', 'status' => 'ACTIVE',
    ]]);
    $branchId = (int) $company['branches'][0]['id'];

    $operations = new OperationsController(new OperationsService($connection), $environment, $logger, $auth);
    $telemetry = new TelemetryController(new TelemetryService($connection), $environment, $logger, $auth);
    $userAccess = new UserAccessService($connection, auth: $auth);
    $authController = new AuthController($connection, $auth, $userAccess, $environment);
    $userController = new UserAccessController($userAccess, $auth, $environment, $logger);
    $router = new Router();
    $router->addMiddleware(new AuthenticationMiddleware($auth));
    $router->get('/', static fn (): \App\Core\Http\Response => (new DashboardController($auth))->index());
    CoreConfigRoutes::register($router, $core);
    OperationsRoutes::register($router, $operations);
    TelemetryRoutes::register($router, $telemetry);
    UserAccessRoutes::register($router, $userController, $authController);

    $home = $router->dispatch(new Request('GET', '/'));
    $assert($home->status === 303 && ($home->headers['Location'] ?? '') === '/access', 'la pantalla inicial dirige a la selección de empresa');

    $local = ['HTTP_HOST' => 'localhost:8000', 'REMOTE_ADDR' => '127.0.0.1'];
    $m1 = $router->dispatch(new Request('GET', '/modules/m1', [], [], $local));
    $assert($m1->status === 200 && str_contains($m1->body, 'Empresas y sucursales'), 'la administración local de M01 abre sin sesión');
    $assert(str_contains($m1->body, 'Empresa privada A') && str_contains($m1->body, 'Principal'), 'Empresas muestra datos persistidos con sucursales asociadas');
    preg_match('/<nav class="entity-nav".*?<\\/nav>/s', $m1->body, $navigation);
    $assert(isset($navigation[0]) && substr_count($navigation[0], 'entity-nav-link') === 3
        && !str_contains($navigation[0], 'Sucursales') && !str_contains($navigation[0], 'Secuencias'),
        'M01 presenta únicamente Empresas, Parámetros y Registro de módulos');
    $assert(!str_contains($m1->body, 'Secuencias documentales'), 'secuencias documentales no aparecen en la interfaz M01');
    $remoteM1 = $router->dispatch(new Request('GET', '/modules/m1', [], [], ['HTTP_HOST' => 'erp.example.test', 'REMOTE_ADDR' => '203.0.113.8']));
    $assert($remoteM1->status === 200 && !str_contains($remoteM1->body, 'Empresa privada A'), 'M01 remoto sin sesión no expone registros privados');
    $forbiddenWrite = $router->dispatch(new Request('POST', '/modules/m1', [], [], $local));
    $assert($forbiddenWrite->status === 403 && str_contains($forbiddenWrite->body, 'CSRF'), 'M01 exige CSRF incluso en administración local sin login');

    $registrationChoice = $router->dispatch(new Request('GET', '/modules/m1/register'));
    $assert($registrationChoice->status === 200 && str_contains($registrationChoice->body, 'Crear empresa y sucursal'), 'el flujo de alta ofrece crear empresa con su primera sucursal');
    $remoteBranchForm = $router->dispatch(new Request('GET', '/modules/m1/register', ['mode' => 'branch'], [], ['HTTP_HOST' => 'erp.example.test', 'REMOTE_ADDR' => '203.0.113.8']));
    $assert($remoteBranchForm->status === 403, 'el formulario para administrar sucursales solo se abre desde localhost');
    $registrationPage = $router->dispatch(new Request('GET', '/modules/m1/register', ['mode' => 'company'], [], $local));
    $assert($registrationPage->status === 200 && str_contains($registrationPage->body, 'Registrar empresa y administrador inicial'), 'el formulario de alta empresarial solicita el administrador inicial');
    $csrf = CsrfToken::get();
    $registered = $router->dispatch(new Request('POST', '/modules/m1/register', [], [
        'csrf_token' => $csrf,
        'mode' => 'company',
        'company_code' => 'PUB-B',
        'legal_name' => 'Empresa pública B',
        'trade_name' => 'Comercial B',
        'tax_identifier' => 'PUB-B-TAX',
        'default_timezone' => 'UTC',
        'admin_name' => 'Administrador de B',
        'admin_username' => 'public-admin-b',
        'admin_email' => 'admin-b@example.test',
        'password' => 'ClaveSegura-Temporal-B-2026',
        'password_confirm' => 'ClaveSegura-Temporal-B-2026',
        'branch_code' => ['HQ'],
        'branch_name' => ['Principal'],
        'branch_type' => ['HEAD_OFFICE'],
        'branch_status' => ['ACTIVE'],
    ], $local));
    $assert($registered->status === 200 && str_contains($registered->body, 'Empresa pública B')
        && str_contains($registered->body, 'Principal') && str_contains($registered->body, 'public-admin-b'),
        'el formulario registra empresa, sucursal y administrador inicial');
    $companyB = (int) $connection->query("SELECT id FROM tbl_16_m1_companies WHERE company_code='PUB-B'")->fetchColumn();
    $registeredAdminId = (int) $connection->query("SELECT id FROM tbl_16_m5_users WHERE company_id=$companyB AND username='public-admin-b'")->fetchColumn();
    $assert($companyB > 0 && $registeredAdminId > 0
        && (int) $connection->query("SELECT COUNT(*) FROM rel_16_m5_user_roles WHERE user_id=$registeredAdminId")->fetchColumn() === 1,
        'el registro persiste el usuario y el rol inicial junto con la empresa');
    putenv('APP_ENV=production');
    putenv('APP_PUBLIC_BASE_URL=https://erp.example.test');
    $demoHttpForm = $productionCore->register(new Request('GET', '/modules/m1/register', ['mode' => 'company'], [], [
        'HTTP_HOST' => 'erp.example.test',
        'REMOTE_ADDR' => '203.0.113.8',
    ]));
    $assert($demoHttpForm->status === 403, 'el aprovisionamiento inicial remoto no entrega el formulario por HTTP');
    $demoHttpsForm = $productionCore->register(new Request('GET', '/modules/m1/register', ['mode' => 'company'], [], [
        'HTTP_HOST' => 'erp.example.test',
        'HTTPS' => 'on',
        'REMOTE_ADDR' => '203.0.113.8',
    ]));
    $assert($demoHttpsForm->status === 200 && str_contains($demoHttpsForm->body, 'Registrar empresa y administrador inicial'),
        'el aprovisionamiento inicial acepta el origen HTTPS público configurado');
    $demoForm = [
        'csrf_token' => CsrfToken::get(),
        'mode' => 'company',
        'company_code' => 'PUB-DEMO',
        'legal_name' => 'Empresa de demostración HTTPS',
        'trade_name' => 'Demo HTTPS',
        'tax_identifier' => 'PUB-DEMO-TAX',
        'country_code' => 'PE',
        'default_currency_code' => 'PEN',
        'default_timezone' => 'UTC',
        'admin_name' => 'Administrador de demostración',
        'admin_username' => 'demo-admin',
        'admin_email' => 'demo-admin@example.test',
        'password' => 'ClaveSegura-Demo-HTTPS-2026',
        'password_confirm' => 'ClaveSegura-Demo-HTTPS-2026',
        'branch_code' => ['HQ'],
        'branch_name' => ['Principal'],
        'branch_type' => ['HEAD_OFFICE'],
        'branch_status' => ['ACTIVE'],
    ];
    $demoHttpRegister = $productionCore->register(new Request('POST', '/modules/m1/register', [], $demoForm, [
        'HTTP_HOST' => 'erp.example.test',
        'REMOTE_ADDR' => '203.0.113.8',
    ]));
    $assert($demoHttpRegister->status === 403
        && (int) $connection->query("SELECT COUNT(*) FROM tbl_16_m1_companies WHERE company_code='PUB-DEMO'")->fetchColumn() === 0,
        'un POST HTTP no crea una empresa de demostración');
    $demoHttpsRegister = $productionCore->register(new Request('POST', '/modules/m1/register', [], $demoForm, [
        'HTTP_HOST' => 'erp.example.test',
        'HTTPS' => 'on',
        'REMOTE_ADDR' => '203.0.113.8',
    ]));
    $demoCompanyId = (int) $connection->query("SELECT id FROM tbl_16_m1_companies WHERE company_code='PUB-DEMO'")->fetchColumn();
    $demoAdminId = (int) $connection->query("SELECT id FROM tbl_16_m5_users WHERE company_id=$demoCompanyId AND username='demo-admin'")->fetchColumn();
    $assert($demoHttpsRegister->status === 200 && str_contains($demoHttpsRegister->body, 'Empresa de demostración HTTPS')
        && $demoCompanyId > 0 && $demoAdminId > 0,
        'HTTPS aprovisiona una empresa demo, su sucursal y administrador inicial');
    putenv('APP_ENV=development');
    putenv('APP_PUBLIC_BASE_URL=http://10.10.0.1:8000');
    $branchPage = $router->dispatch(new Request('GET', '/modules/m1/register', ['mode' => 'branch', 'company_id' => (string) $companyB], [], $local));
    $assert($branchPage->status === 200 && str_contains($branchPage->body, 'Empresa pública B'), 'el flujo de nueva sucursal permite seleccionar una empresa existente');
    $addedBranch = $router->dispatch(new Request('POST', '/modules/m1/register', [], [
        'csrf_token' => $csrf,
        'mode' => 'branch',
        'company_id' => (string) $companyB,
        'branch_code' => ['SOUTH'],
        'branch_name' => ['Sucursal Sur'],
        'branch_type' => ['STORE'],
        'branch_status' => ['ACTIVE'],
        'city' => ['Lima'],
    ], $local));
    $branchB = (int) $connection->query("SELECT id FROM tbl_16_m1_branches WHERE company_id=$companyB AND branch_code='SOUTH'")->fetchColumn();
    $assert($addedBranch->status === 303 && $branchB > 0
        && (int) $connection->query("SELECT company_id FROM tbl_16_m1_branches WHERE id=$branchB")->fetchColumn() === $companyB,
        'la sucursal nueva persiste con la empresa seleccionada');

    $companyEdit = $router->dispatch(new Request(
        'GET',
        '/modules/m1',
        ['entity' => 'companies', 'action' => 'edit', 'id' => (string) $companyB],
        [],
        $local,
    ));
    $assert($companyEdit->status === 200 && str_contains($companyEdit->body, 'Empresa pública B'), 'la edición de empresa carga sus datos');
    $companyUpdate = $router->dispatch(new Request('POST', '/modules/m1', [], [
        'csrf_token' => $csrf,
        'entity' => 'companies',
        'action' => 'save',
        'id' => (string) $companyB,
        'company_code' => 'PUB-B',
        'legal_name' => 'Empresa pública B actualizada',
        'trade_name' => 'Comercial B',
        'tax_identifier' => 'PUB-B-TAX',
        'default_timezone' => 'UTC',
        'status' => 'ACTIVE',
    ], $local));
    $assert($companyUpdate->status === 303
        && (string) $connection->query("SELECT legal_name FROM tbl_16_m1_companies WHERE id=$companyB")->fetchColumn() === 'Empresa pública B actualizada',
        'la edición de empresa persiste en la tabla existente');
    $branchUpdate = $router->dispatch(new Request('POST', '/modules/m1', [], [
        'csrf_token' => $csrf,
        'entity' => 'branches',
        'action' => 'save',
        'id' => (string) $branchB,
        'company_id' => (string) $companyB,
        'branch_code' => 'SOUTH',
        'branch_name' => 'Sucursal Sur actualizada',
        'branch_type' => 'STORE',
        'city' => 'Lima',
        'timezone' => 'UTC',
        'status' => 'ACTIVE',
    ], $local));
    $assert($branchUpdate->status === 303
        && (string) $connection->query("SELECT branch_name FROM tbl_16_m1_branches WHERE id=$branchB")->fetchColumn() === 'Sucursal Sur actualizada',
        'la edición de sucursal persiste y vuelve al listado unificado');

    $parameterForm = $router->dispatch(new Request('GET', '/modules/m1', [
        'entity' => 'settings',
        'action' => 'new',
    ], [], $local));
    $assert($parameterForm->status === 200 && str_contains($parameterForm->body, 'Parámetros del sistema')
        && str_contains($parameterForm->body, '+ Registrar parámetro'), 'Parámetros explica su alcance y permite alta real');
    $parameterPost = $router->dispatch(new Request('POST', '/modules/m1', [], [
        'csrf_token' => $csrf,
        'entity' => 'settings',
        'action' => 'save',
        'company_id' => (string) $companyB,
        'branch_id' => (string) $branchB,
        'parameter_key' => 'm01.demo.integer',
        'value_type' => 'INTEGER',
        'value_text' => '7',
        'description' => 'Límite operativo de prueba',
        'is_secret' => '0',
        'version' => '1',
        'is_active' => '1',
    ], $local));
    $parameterId = (int) $connection->query("SELECT id FROM tbl_16_m1_settings WHERE company_id=$companyB AND branch_id=$branchB AND parameter_key='m01.demo.integer'")->fetchColumn();
    $assert($parameterPost->status === 303 && $parameterId > 0
        && (string) $connection->query("SELECT value_text FROM tbl_16_m1_settings WHERE id=$parameterId")->fetchColumn() === '7',
        'el parámetro tipado se guarda en la tabla M01 existente');
    $parameterList = $router->dispatch(new Request('GET', '/modules/m1', [
        'entity' => 'settings',
        'company_id' => (string) $companyB,
        'branch_id' => (string) $branchB,
    ], [], $local));
    $assert($parameterList->status === 200 && str_contains($parameterList->body, 'm01.demo.integer')
        && str_contains($parameterList->body, 'Límite operativo de prueba')
        && str_contains($parameterList->body, 'Empresa pública B actualizada')
        && str_contains($parameterList->body, 'Sucursal Sur actualizada'),
        'el listado filtra por empresa/sucursal y presenta valor, descripción y ámbito');
    $parameterUpdate = $router->dispatch(new Request('POST', '/modules/m1', [], [
        'csrf_token' => $csrf,
        'entity' => 'settings',
        'action' => 'save',
        'id' => (string) $parameterId,
        'company_id' => (string) $companyB,
        'branch_id' => (string) $branchB,
        'parameter_key' => 'm01.demo.integer',
        'value_type' => 'INTEGER',
        'value_text' => '9',
        'description' => 'Límite operativo actualizado',
        'is_secret' => '0',
        'version' => '2',
        'is_active' => '1',
    ], $local));
    $assert($parameterUpdate->status === 303
        && (string) $connection->query("SELECT value_text FROM tbl_16_m1_settings WHERE id=$parameterId")->fetchColumn() === '9',
        'editar un parámetro persiste el nuevo valor');
    $invalidParameter = $router->dispatch(new Request('POST', '/modules/m1', [], [
        'csrf_token' => $csrf,
        'entity' => 'settings',
        'action' => 'save',
        'id' => (string) $parameterId,
        'company_id' => (string) $companyB,
        'branch_id' => (string) $branchB,
        'parameter_key' => 'm01.demo.integer',
        'value_type' => 'INTEGER',
        'value_text' => 'no-es-entero',
        'description' => 'Valor inválido',
        'is_secret' => '0',
        'version' => '2',
        'is_active' => '1',
    ], $local));
    $assert($invalidParameter->status === 200 && str_contains($invalidParameter->body, 'no coincide con el tipo')
        && (string) $connection->query("SELECT value_text FROM tbl_16_m1_settings WHERE id=$parameterId")->fetchColumn() === '9',
        'rechaza valor que no coincide con su tipo sin alterar el valor guardado');
    $duplicateParameter = $router->dispatch(new Request('POST', '/modules/m1', [], [
        'csrf_token' => $csrf,
        'entity' => 'settings',
        'action' => 'save',
        'company_id' => (string) $companyB,
        'branch_id' => (string) $branchB,
        'parameter_key' => 'm01.demo.integer',
        'value_type' => 'INTEGER',
        'value_text' => '10',
        'description' => 'Duplicado',
        'is_secret' => '0',
        'version' => '1',
        'is_active' => '1',
    ], $local));
    $assert($duplicateParameter->status === 200 && str_contains($duplicateParameter->body, 'Ya existe un registro')
        && (int) $connection->query("SELECT COUNT(*) FROM tbl_16_m1_settings WHERE company_id=$companyB AND branch_id=$branchB AND parameter_key='m01.demo.integer'")->fetchColumn() === 1,
        'rechaza claves duplicadas dentro del mismo ámbito');

    $registry = $router->dispatch(new Request('GET', '/modules/m1', ['entity' => 'module_registry'], [], $local));
    $assert($registry->status === 200 && str_contains($registry->body, 'Registro de módulos')
        && str_contains($registry->body, 'implementation_status')
        && !str_contains($registry->body, 'Registrar empresa / sucursal'),
        'Registro de módulos conserva búsqueda/filtro y no muestra controles de empresas');
    $sequences = $router->dispatch(new Request('GET', '/modules/m1', ['entity' => 'document_sequences'], [], $local));
    $assert($sequences->status === 404 && !str_contains($sequences->body, 'Secuencias documentales'),
        'la pantalla de secuencias documentales ya no es accesible en M01');

    foreach (range(2, 20) as $module) {
        $path = '/modules/m' . $module;
        $response = $router->dispatch(new Request('GET', $path));
        $expected = '/access?expired=1&next=' . rawurlencode($path);
        $assert($response->status === 303 && ($response->headers['Location'] ?? '') === $expected, $path . ' redirige al acceso central sin sesión');
    }
    $access = $router->dispatch(new Request('GET', '/access'));
    $assert($access->status === 200 && str_contains($access->body, 'Selecciona tu empresa')
        && str_contains($access->body, 'data-company-search') && str_contains($access->body, 'RETAIL ERP'),
        'el selector RETAIL ERP aparece con búsqueda y marca local');
    $accessForM02 = $router->dispatch(new Request('GET', '/access', ['next' => '/modules/m2']));
    $assert(str_contains($accessForM02->body, 'name="next" value="/modules/m2"'), 'el selector conserva la ruta protegida de retorno');
    $expiredAccess = $router->dispatch(new Request('GET', '/access', ['expired' => '1']));
    $assert(str_contains($expiredAccess->body, 'Tu sesión expiró o todavía no has iniciado sesión'),
        'el selector informa cuando una ruta protegida requiere autenticación');

    $auth->setupFirstAdmin((int) $company['company_id'], $branchId, 'public-admin', 'admin-a@example.test', 'Admin local A', 'ClaveSegura-Temporal-2026');
    $assert($auth->authenticate('public-admin', 'ClaveSegura-Temporal-2026', (int) $company['company_id']), 'se inicia sesión en la empresa de prueba');
    $remoteTenant = ['HTTP_HOST' => 'erp.example.test', 'REMOTE_ADDR' => '203.0.113.8'];
    $tenantCompanies = $router->dispatch(new Request('GET', '/modules/m1', ['entity' => 'companies'], [], $remoteTenant));
    $assert($tenantCompanies->status === 200 && str_contains($tenantCompanies->body, 'Empresa privada A')
        && !str_contains($tenantCompanies->body, 'Empresa pública B actualizada'),
        'una sesión empresarial solo consulta su propia empresa en M01');
    $tenantParameters = $router->dispatch(new Request('GET', '/modules/m1', [
        'entity' => 'settings',
        'company_id' => (string) $companyB,
        'branch_id' => (string) $branchB,
    ], [], $remoteTenant));
    $assert($tenantParameters->status === 200 && !str_contains($tenantParameters->body, 'm01.demo.integer'),
        'los parámetros privados de otra empresa no se filtran mediante query string');
    $crossCompanyEdit = $router->dispatch(new Request('GET', '/modules/m1', [
        'entity' => 'companies',
        'action' => 'edit',
        'id' => (string) $companyB,
    ], [], $remoteTenant));
    $assert($crossCompanyEdit->status === 403, 'la sesión empresarial no puede editar empresas ni cambiar el ID para acceder a otra');
    $authenticatedM02 = $router->dispatch(new Request('GET', '/modules/m2'));
    $authenticatedM03 = $router->dispatch(new Request('GET', '/modules/m3'));
    $assert($authenticatedM02->status === 200, 'M02 carga con una sesión válida sin pedir credenciales otra vez');
    $assert($authenticatedM03->status === 200, 'M03 carga con una sesión válida y su tenant asociado');
    $assert(str_contains($authenticatedM03->body, 'Indicadores de telemetría')
        && str_contains($authenticatedM03->body, 'Alertas de mayor severidad')
        && str_contains($authenticatedM03->body, 'Todas las alertas')
        && str_contains($authenticatedM03->body, 'Panel general')
        && str_contains($authenticatedM03->body, 'Reglas y alertas')
        && !str_contains($authenticatedM03->body, 'Lecturas y eventos</a>')
        && !str_contains($authenticatedM03->body, '>Relaciones</a>')
        && !str_contains($authenticatedM03->body, '>Análisis</a>')
        && !str_contains($authenticatedM03->body, 'name="from"')
        && !str_contains($authenticatedM03->body, 'name="to"'),
        'M03 abre con métricas y paneles de alertas, con dos accesos y sin fechas');
    $authenticatedM03Overview = $router->dispatch(new Request('GET', '/modules/m3', [
        'view' => 'overview',
        'from' => 'fecha-invalida-ignorada',
        'to' => 'fecha-invalida-ignorada',
    ]));
    $assert($authenticatedM03Overview->status === 200
        && str_contains($authenticatedM03Overview->body, 'Lectura de los indicadores')
        && str_contains($authenticatedM03Overview->body, 'Panel general')
        && !str_contains($authenticatedM03Overview->body, 'name="from"')
        && !str_contains($authenticatedM03Overview->body, 'name="to"'),
        'M03 muestra el panel general sin controles de fecha e ignora rangos antiguos');
    $assert(str_contains($authenticatedM02->body, 'Indicadores operacionales')
        && str_contains($authenticatedM02->body, 'Tareas vencidas')
        && str_contains($authenticatedM02->body, 'Panel general')
        && str_contains($authenticatedM02->body, 'Administrar procesos')
        && !str_contains($authenticatedM02->body, 'Seguimiento operativo')
        && !str_contains($authenticatedM02->body, 'name="from"')
        && !str_contains($authenticatedM02->body, 'name="to"')
        && !str_contains($authenticatedM02->body, '>Consultas</a>')
        && !str_contains($authenticatedM02->body, '>Relaciones</a>')
        && !str_contains($authenticatedM02->body, '>Análisis</a>'),
        'M02 abre con indicadores, conserva dos accesos y elimina pestañas y fechas de consulta');
    $authenticatedM02Overview = $router->dispatch(new Request('GET', '/modules/m2', [
        'view' => 'overview',
        'from' => 'fecha-invalida-ignorada',
        'to' => 'fecha-invalida-ignorada',
    ]));
    $assert($authenticatedM02Overview->status === 200
        && str_contains($authenticatedM02Overview->body, 'Seguimiento operativo')
        && str_contains($authenticatedM02Overview->body, 'Ejecuciones')
        && !str_contains($authenticatedM02Overview->body, 'name="from"')
        && !str_contains($authenticatedM02Overview->body, 'name="to"'),
        'M02 muestra el panel completo al seleccionarlo e ignora fechas antiguas');
    $assert(str_contains($authenticatedM02->body, 'Empresa privada A')
        && str_contains($authenticatedM02->body, 'public-admin'),
        'el encabezado identifica la empresa y el usuario autenticado');

    $switch = $router->dispatch(new Request('GET', '/access'));
    $assert($switch->status === 200 && str_contains($switch->body, 'Sesión activa')
        && $auth->currentIdentity() !== null, 'consultar el selector no cierra una sesión mediante GET');
    $getLogout = $router->dispatch(new Request('GET', '/modules/m5/logout'));
    $assert($getLogout->status === 405 && $auth->currentIdentity() !== null, 'el cierre de sesión no admite GET');
    $logout = $router->dispatch(new Request('POST', '/modules/m5/logout', [], ['csrf_token' => $csrf], $remoteTenant));
    $assert($logout->status === 303 && ($logout->headers['Location'] ?? '') === '/access'
        && $auth->currentIdentity() === null, 'el cierre de sesión requiere POST y token CSRF');
    $assert($router->dispatch(new Request('GET', '/'))->status === 303, 'el panel redirige a la selección tras cerrar sesión');
    $companySelection = $router->dispatch(new Request('GET', '/access'));
    $assert(str_contains($companySelection->body, 'Comercial B')
        && str_contains($companySelection->body, 'PUB-B-TAX')
        && str_contains($companySelection->body, 'Acceso disponible')
        && !str_contains($companySelection->body, 'public-admin-b'),
        'el selector presenta datos distintivos y acceso sin revelar nombres de usuario');
    $afterLogout = $router->dispatch(new Request('GET', '/modules/m1'));
    $assert($afterLogout->status === 200 && str_contains($afterLogout->body, 'Menú de configuraciones'), 'M01 continúa público tras cerrar sesión');
    $lan = ['HTTP_HOST' => '10.10.0.1:8000', 'REMOTE_ADDR' => '10.10.0.25'];
    $connection->prepare("UPDATE tbl_16_m1_companies SET status='INACTIVE' WHERE id=:id")->execute([':id' => $companyB]);
    $inactiveCompany = $router->dispatch(new Request('POST', '/access/select', [], [
        'company_id' => (string) $companyB,
        'csrf_token' => CsrfToken::get(),
        'next' => '/modules/m2',
    ], $lan));
    $assert($inactiveCompany->status === 404 && str_contains($inactiveCompany->body, 'Empresa inactiva'),
        'rechaza y explica la selección de una empresa inactiva');
    $connection->prepare("UPDATE tbl_16_m1_companies SET status='ACTIVE' WHERE id=:id")->execute([':id' => $companyB]);
    $selectedCompany = $router->dispatch(new Request('POST', '/access/select', [], [
        'company_id' => (string) $company['company_id'],
        'csrf_token' => CsrfToken::get(),
        'next' => '/modules/m2',
    ], $lan));
    $assert($selectedCompany->status === 303
        && ($selectedCompany->headers['Location'] ?? '') === '/modules/m5/login?next=%2Fmodules%2Fm2'
        && (int) ($_SESSION['retail_selected_company_id'] ?? 0) === (int) $company['company_id'],
        'valida la empresa activa en el servidor y la guarda en la sesión antes del login');
    $loginPage = $router->dispatch(new Request('GET', '/modules/m5/login', ['next' => '/modules/m2'], [], $lan));
    $assert($loginPage->status === 200 && str_contains($loginPage->body, 'Empresa privada A')
        && str_contains($loginPage->body, 'autocomplete="username"')
        && !str_contains($loginPage->body, 'name="company_id"'),
        'el formulario muestra la empresa validada y no acepta su identificador desde el cliente');
    $externalLogin = $router->dispatch(new Request('POST', '/modules/m5/login', ['next' => '/modules/m2'], [
        'company_id' => (string) $companyB,
        'csrf_token' => CsrfToken::get(),
        'login' => 'public-admin',
        'password' => 'ClaveSegura-Temporal-2026',
    ], ['HTTP_HOST' => '10.10.0.1:8000', 'REMOTE_ADDR' => '203.0.113.8']));
    $assert($externalLogin->status === 403 && str_contains($externalLogin->body, 'origen HTTPS público configurado'),
        'rechaza el inicio de sesión desde direcciones públicas aunque el host coincida');
    $invalidLogin = $router->dispatch(new Request('POST', '/modules/m5/login', ['next' => '/modules/m2'], [
        'company_id' => (string) $companyB,
        'csrf_token' => CsrfToken::get(),
        'login' => 'public-admin',
        'password' => 'incorrecta',
    ], $lan));
    $assert($invalidLogin->status === 200 && str_contains($invalidLogin->body, 'No se pudo validar el acceso')
        && (int) ($_SESSION['retail_selected_company_id'] ?? 0) === (int) $company['company_id'],
        'muestra credenciales incorrectas sin cambiar la empresa validada');
    putenv('APP_ENV=production');
    putenv('APP_PUBLIC_BASE_URL=https://erp.example.test');
    $productionAuthController = new AuthController($connection, $auth, $userAccess, $productionEnvironment);
    $publicHttpLogin = $productionAuthController->login(new Request('POST', '/modules/m5/login', ['next' => '/modules/m2'], [
        'company_id' => (string) $companyB,
        'csrf_token' => CsrfToken::get(),
        'login' => 'public-admin',
        'password' => 'ClaveSegura-Temporal-2026',
    ], ['HTTP_HOST' => 'erp.example.test', 'REMOTE_ADDR' => '203.0.113.8']));
    $assert($publicHttpLogin->status === 403, 'rechaza credenciales remotas si el origen configurado no llega por HTTPS');
    $wrongPublicHost = $productionAuthController->login(new Request('POST', '/modules/m5/login', ['next' => '/modules/m2'], [
        'company_id' => (string) $companyB,
        'csrf_token' => CsrfToken::get(),
        'login' => 'public-admin',
        'password' => 'ClaveSegura-Temporal-2026',
    ], ['HTTP_HOST' => 'otro.example.test', 'HTTPS' => 'on', 'REMOTE_ADDR' => '203.0.113.8']));
    $assert($wrongPublicHost->status === 403, 'rechaza credenciales remotas si el host no coincide con el origen HTTPS configurado');
    $publicHttpsLogin = $productionAuthController->login(new Request('POST', '/modules/m5/login', ['next' => '/modules/m2'], [
        'company_id' => (string) $companyB,
        'csrf_token' => CsrfToken::get(),
        'login' => 'public-admin',
        'password' => 'ClaveSegura-Temporal-2026',
    ], ['HTTP_HOST' => 'erp.example.test', 'HTTPS' => 'on', 'REMOTE_ADDR' => '203.0.113.8']));
    $assert($publicHttpsLogin->status === 303
        && ($publicHttpsLogin->headers['Location'] ?? '') === '/access?access=success&next=%2Fmodules%2Fm2'
        && (int) $auth->currentIdentity()['company_id'] === (int) $company['company_id'],
        'autentica al usuario únicamente contra la empresa seleccionada y validada');
    $remoteUserForm = [
        'csrf_token' => CsrfToken::get(),
        'entity' => 'users',
        'action' => 'save',
        'company_id' => (string) $companyB,
        'default_branch_id' => (string) $branchId,
        'username' => 'remote-user',
        'email' => 'remote-user@example.test',
        'display_name' => 'Usuario remoto',
        'password' => 'ClaveSegura-Remote-User-2026',
        'status' => 'ACTIVE',
    ];
    $httpsRequestServer = [
        'HTTP_HOST' => 'erp.example.test',
        'HTTPS' => 'on',
        'REMOTE_ADDR' => '203.0.113.8',
    ];
    $wrongOriginWrite = $userController->handle(new Request('POST', '/modules/m5', [], $remoteUserForm, [
        'HTTP_HOST' => 'otro.example.test',
        'HTTPS' => 'on',
        'REMOTE_ADDR' => '203.0.113.8',
    ]));
    $assert($wrongOriginWrite->status === 403, 'M05 no acepta escrituras autenticadas desde un origen HTTPS distinto');
    $httpWrite = $userController->handle(new Request('POST', '/modules/m5', [], $remoteUserForm, [
        'HTTP_HOST' => 'erp.example.test',
        'REMOTE_ADDR' => '203.0.113.8',
    ]));
    $wrongPortWrite = $userController->handle(new Request('POST', '/modules/m5', [], $remoteUserForm, [
        'HTTP_HOST' => 'erp.example.test:8443',
        'HTTPS' => 'on',
        'REMOTE_ADDR' => '203.0.113.8',
    ]));
    $invalidCsrfForm = $remoteUserForm;
    $invalidCsrfForm['csrf_token'] = 'invalid';
    $invalidCsrfWrite = $userController->handle(new Request('POST', '/modules/m5', [], $invalidCsrfForm, $httpsRequestServer));
    $assert($httpWrite->status === 403 && $wrongPortWrite->status === 403 && $invalidCsrfWrite->status === 403,
        'M05 rechaza HTTP, puerto no configurado y CSRF inválido incluso con sesión autenticada');
    $publicUserWrite = $userController->handle(new Request('POST', '/modules/m5', [], $remoteUserForm, $httpsRequestServer));
    $remoteUserId = (int) $connection->query("SELECT id FROM tbl_16_m5_users WHERE username='remote-user'")->fetchColumn();
    $remoteUserCompany = (int) $connection->query("SELECT company_id FROM tbl_16_m5_users WHERE username='remote-user'")->fetchColumn();
    $assert($publicUserWrite->status === 303 && $remoteUserId > 0 && $remoteUserCompany === (int) $company['company_id'],
        'M05 permite alta autorizada por HTTPS y mantiene el tenant de la sesión aunque se falsifique company_id');
    $resetToken = $auth->createResetToken($remoteUserId, (int) $company['company_id']);
    $resetForm = ['csrf_token' => CsrfToken::get(), 'token' => $resetToken, 'password' => 'ClaveRestablecida-Publica-2026'];
    $httpPasswordReset = $productionAuthController->reset(new Request('POST', '/modules/m5/reset', [], $resetForm, [
        'HTTP_HOST' => 'erp.example.test',
        'REMOTE_ADDR' => '203.0.113.8',
    ]));
    $publicPasswordReset = $productionAuthController->reset(new Request('POST', '/modules/m5/reset', [], $resetForm, $httpsRequestServer));
    $assert($httpPasswordReset->status === 403
        && $publicPasswordReset->status === 303
        && (int) $connection->query("SELECT COUNT(*) FROM tbl_16_m5_password_reset_tokens WHERE user_id=$remoteUserId AND used_at IS NOT NULL")->fetchColumn() === 1,
        'el restablecimiento con token de un solo uso permite HTTPS y mantiene bloqueado HTTP');
    putenv('APP_ENV=development');
    putenv('APP_PUBLIC_BASE_URL=http://10.10.0.1:8000');
    $successPage = $router->dispatch(new Request('GET', '/access', ['access' => 'success', 'next' => '/modules/m2']));
    $assert(str_contains($successPage->body, 'Acceso exitoso')
        && str_contains($successPage->body, 'data-success-redirect="/modules/m2"'),
        'confirma el acceso y continúa al destino solicitado');
    $assert($connection->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'la base temporal pasa integrity_check');
    $assert($connection->query('PRAGMA foreign_key_check')->fetchAll() === [], 'la base temporal pasa foreign_key_check');

    $connection = null;
    echo 'OK: ' . $assertions . " comprobaciones del panel y acceso público/protegido.\n";
} finally {
    unset($auth, $coreService, $core, $productionCore, $productionEnvironment, $productionAuthController, $operations, $telemetry, $userAccess, $authController, $userController, $router, $runner);
    $connection = null;
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    gc_collect_cycles();
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporaryDirectory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) {
        if ($entry->isDir()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($temporaryDirectory);
}
