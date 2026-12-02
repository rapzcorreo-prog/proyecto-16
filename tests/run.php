<?php
declare(strict_types=1);

use App\Core\Config\ConfigurationService;
use App\Core\Config\EnvironmentConfig;
use App\Core\Database\DatabaseManager;
use App\Core\Database\MigrationRunner;
use App\Core\Diagnostics\SystemHealthService;
use App\Presentation\Shared\Views\BaseLayout;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Router;
use App\Core\Logging\Logger;
use App\Modules\M12_CRM_Sales\Models\ModuleCatalog as CRMSalesModuleCatalog;
use App\Presentation\Shared\Components\RecordPage;
use App\Presentation\Shared\Components\UiText;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "Falta el controlador PDO SQLite. Cargue pdo_sqlite para ejecutar las pruebas.\n");
    exit(1);
}

$temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sistema16-tests-' . bin2hex(random_bytes(6));
if (!mkdir($temporaryDirectory, 0700)) {
    throw new RuntimeException('No se pudo crear el directorio temporal de pruebas.');
}
$migrationDirectory = $temporaryDirectory . DIRECTORY_SEPARATOR . 'migrations';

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
        'APP_ENV' => 'testing',
        'APP_DB_PATH' => $temporaryDirectory . DIRECTORY_SEPARATOR . 'test.sqlite',
        'APP_BUSY_TIMEOUT_MS' => '2500',
    ]);
    $assert($config->environment === 'testing', 'carga del entorno');
    $assert($config->busyTimeoutMs === 2500, 'carga del timeout');
    try {
        EnvironmentConfig::load($root, ['APP_ENV' => 'unknown']);
        $assert(false, 'rechaza un entorno desconocido');
    } catch (InvalidArgumentException) {
        $assert(true, 'rechaza un entorno desconocido');
    }
    try {
        EnvironmentConfig::load($root, ['APP_DB_PATH' => '..\\outside.sqlite']);
        $assert(false, 'rechaza una ruta fuera del proyecto');
    } catch (InvalidArgumentException) {
        $assert(true, 'rechaza una ruta fuera del proyecto');
    }

    $manager = new DatabaseManager($config);
    $missingDatabaseRejected = false;
    try {
        $manager->connection();
    } catch (RuntimeException) {
        $missingDatabaseRejected = true;
    }
    $assert(
        $missingDatabaseRejected && !is_file($config->databasePath),
        'la conexión normal rechaza y no crea una base de datos ausente',
    );
    $connection = $manager->initialize();
    $assert(is_file($config->databasePath), 'inicializa explícitamente el archivo SQLite');
    $connection = $manager->connection();
    $assert($connection === $manager->connection(), 'reutiliza una sola conexión PDO');
    $assert(strtolower((string) $connection->query('PRAGMA journal_mode')->fetchColumn()) === 'wal', 'activa WAL');
    $assert((int) $connection->query('PRAGMA foreign_keys')->fetchColumn() === 1, 'activa foreign_keys');
    $assert((int) $connection->query('PRAGMA busy_timeout')->fetchColumn() === 2500, 'configura busy_timeout');

    if (!mkdir($migrationDirectory, 0700)) {
        throw new RuntimeException('No se pudo crear el directorio temporal de migraciones.');
    }
    $migrationFile = $migrationDirectory . DIRECTORY_SEPARATOR . '0001_create_test_table.php';
    file_put_contents($migrationFile, <<<'PHP'
<?php
return new class implements \App\Core\Database\Migration {
    public function up(\PDO $connection): void
    {
        $connection->exec('CREATE TABLE migration_test (id INTEGER PRIMARY KEY)');
    }
};
PHP);

    $logger = new Logger($temporaryDirectory . DIRECTORY_SEPARATOR . 'test.log');
    $runner = new MigrationRunner($connection, $migrationDirectory, $logger);
    $runner->initialize();
    $assert(
        (int) $connection->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'schema_migrations'",
        )->fetchColumn() === 1,
        'inicializa únicamente el registro técnico de migraciones',
    );
    $assert(
        (int) $connection->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
        )->fetchColumn() === 1,
        'no crea tablas comerciales durante la inicialización técnica',
    );
    $assert((int) $connection->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 0,
        'el registro inicia sin migraciones de negocio');
    $assert($runner->migrate() === ['0001_create_test_table'], 'aplica una migración versionada');
    $assert($runner->migrate() === [], 'no repite una migración aplicada');
    $assert(
        (int) $connection->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 1,
        'registra la migración aplicada',
    );
    file_put_contents($migrationFile, PHP_EOL, FILE_APPEND);
    $checksumRejected = false;
    try {
        $runner->migrate();
    } catch (RuntimeException) {
        $checksumRejected = true;
    }
    $assert($checksumRejected, 'rechaza un checksum alterado');
    file_put_contents($migrationFile, <<<'PHP'
<?php
return new class implements \App\Core\Database\Migration {
    public function up(\PDO $connection): void
    {
        $connection->exec('CREATE TABLE migration_test (id INTEGER PRIMARY KEY)');
    }
};
PHP);

    $failedMigration = $migrationDirectory . DIRECTORY_SEPARATOR . '0002_fail_transaction.php';
    file_put_contents($failedMigration, <<<'PHP'
<?php
return new class implements \App\Core\Database\Migration {
    public function up(\PDO $connection): void
    {
        $connection->exec('CREATE TABLE migration_should_rollback (id INTEGER)');
        throw new \RuntimeException('expected test failure');
    }
};
PHP);
    try {
        $runner->migrate();
        $assert(false, 'propaga un fallo de migración');
    } catch (\App\Core\Database\MigrationExecutionException) {
        $assert(true, 'propaga un fallo de migración');
    }
    $assert(
        (int) $connection->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'migration_should_rollback'",
        )->fetchColumn() === 0,
        'revierte los cambios de una migración fallida',
    );
    $assert(
        (int) $connection->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 1,
        'no registra una migración fallida',
    );

    $health = (new SystemHealthService($connection, new ConfigurationService($config)))->report();
    $assert($health['status'] === 'ok', 'informa diagnóstico saludable');
    $integrityCheck = array_values(array_filter(
        $health['checks'],
        static fn (array $check): bool => $check['name'] === 'integrity_check',
    ))[0] ?? null;
    $assert($integrityCheck !== null && $integrityCheck['details'] === 'ok', 'comprueba integridad SQLite');

    $router = new Router();
    $router->get('/', static fn (): Response => new Response('inicio'));
    $assert($router->dispatch(new Request('GET', '/'))->status === 200, 'ruta inicial disponible');
    $assert($router->dispatch(new Request('POST', '/'))->status === 405, 'rechaza método no permitido');
    $assert($router->dispatch(new Request('GET', '/missing'))->status === 404, 'responde 404');
    $assert(
        str_contains(BaseLayout::render('<Inicio>', '<p>Contenido</p>'), '&lt;Inicio&gt;'),
        'escapa títulos en la interfaz',
    );
    $layout = BaseLayout::render('Inicio', '<p>Contenido</p>', '/', [
        'company_id' => 1,
        'company_code' => 'TEST',
        'company_legal_name' => 'Empresa de prueba',
        'company_trade_name' => 'Comercial',
        'display_name' => 'Usuario de prueba',
        'username' => 'test.user',
        'default_branch_id' => null,
    ]);
    preg_match('/<nav class="main-nav".*?<\\/nav>/s', $layout, $mainNavigation);
    $assert(
        isset($mainNavigation[0]) && !preg_match('/\\bM\\d{1,2}\\s*[·]/u', $mainNavigation[0]),
        'la navegación principal muestra solo el nombre de cada módulo',
    );
    $assert(UiText::label('M12 Customer Claims') === 'Reclamos de clientes', 'las pestañas omiten el código del módulo');

    $m12Entities = CRMSalesModuleCatalog::load()->all();
    $m12Groups = CRMSalesModuleCatalog::navigationGroups();
    $m12GroupedEntities = array_merge(...array_values(array_map(
        static fn (array $group): array => $group['entities'],
        $m12Groups,
    )));
    $assert(
        count($m12GroupedEntities) === count($m12Entities)
            && count(array_unique($m12GroupedEntities)) === count($m12Entities)
            && array_diff(array_keys($m12Entities), $m12GroupedEntities) === [],
        'M12 conserva todas sus secciones al agruparlas',
    );
    $m12Page = RecordPage::render(
        module: 'M12',
        title: 'Clientes y ventas',
        path: '/modules/m12',
        entities: $m12Entities,
        entity: 'm12_sales',
        definition: $m12Entities['m12_sales'],
        listing: ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1],
        record: null,
        mode: 'list',
        error: null,
        options: static fn (string $lookup, array $context = []): array => [],
        query: ['entity' => 'm12_sales'],
        navigationGroups: $m12Groups,
    );
    preg_match('/<nav class="entity-nav" aria-label="Secciones">(.*?)<\\/nav>/s', $m12Page, $m12PrimaryNav);
    preg_match('/<nav class="entity-subnav".*?>(.*?)<\\/nav>/s', $m12Page, $m12Subnav);
    $assert(
        count($m12Groups) === 4 && isset($m12PrimaryNav[1])
            && substr_count($m12PrimaryNav[1], 'class="entity-nav-link') === 4
            && isset($m12Subnav[1]) && substr_count($m12Subnav[1], 'class="entity-nav-link') === 5,
        'M12 agrupa sus trece pestañas en cuatro secciones y muestra solo las subsecciones activas',
    );
    $assert(
        isset($m12PrimaryNav[1], $m12Subnav[1])
            && !preg_match('/\\bM\\d{1,2}\\s*[·]/u', $m12PrimaryNav[1] . $m12Subnav[1]),
        'las pestañas de M12 muestran únicamente sus nombres',
    );

    echo 'OK: ' . $assertions . " verificaciones.\n";
} finally {
    unset($health, $connection, $manager, $runner);
    if (is_dir($migrationDirectory)) {
        foreach (new DirectoryIterator($migrationDirectory) as $entry) {
            if (!$entry->isDot()) {
                if ($entry->isDir()) {
                    throw new RuntimeException('La limpieza encontró una carpeta de migración inesperada.');
                }
                unlink($entry->getPathname());
            }
        }
        rmdir($migrationDirectory);
    }
    foreach (new DirectoryIterator($temporaryDirectory) as $entry) {
        if ($entry->isDot()) {
            continue;
        }
        if ($entry->isDir()) {
            throw new RuntimeException('La limpieza encontró un directorio no esperado.');
        }
        unlink($entry->getPathname());
    }
    rmdir($temporaryDirectory);
}
