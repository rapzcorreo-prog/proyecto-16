<?php
declare(strict_types=1);

use App\Core\Security\CompanyContext;
use App\Core\Security\TenantContext;
use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Logging\Logger;
use App\Core\Security\CsrfToken;
use App\Core\Support\ValidationException;
use App\Core\Support\QrCodeRenderer;
use App\Modules\M04_Inventory\Services\InventoryService;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M06_Audit\Services\AuditService;
use App\Modules\M17_PDFReports\Controllers\PDFReportsController;
use App\Modules\M17_PDFReports\Models\ReportSelectionCatalog;
use App\Modules\M17_PDFReports\Services\PDFReportsService;
use App\Modules\M19_QRTraceability\Services\QRTraceabilityService;
use App\Modules\M19_QRTraceability\Views\QRTraceabilityView;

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

$temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sistema16-m19-' . bin2hex(random_bytes(8));
if (!mkdir($temporaryDirectory, 0700)) {
    throw new RuntimeException('No se pudo crear el directorio temporal de integración.');
}
$databasePath = $temporaryDirectory . DIRECTORY_SEPARATOR . 'test.sqlite';
$source = new PDO('sqlite:' . $sourcePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$source->exec('VACUUM INTO ' . $source->quote($databasePath));
unset($source);

$sessionDirectory = $temporaryDirectory . DIRECTORY_SEPARATOR . 'sessions';
if (!mkdir($sessionDirectory, 0700)) {
    throw new RuntimeException('No se pudo crear el directorio de sesiones temporal.');
}
session_save_path($sessionDirectory);

putenv('APP_ENV=testing');
putenv('APP_PUBLIC_BASE_URL=http://localhost:8000');
putenv('APP_QR_HMAC_KEY=' . bin2hex(random_bytes(32)));

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException('M19/M17 QR: ' . $message);
    }
};

$removeTree = static function (string $path) use (&$removeTree): void {
    if (!is_dir($path) || is_link($path)) {
        if (file_exists($path) || is_link($path)) unlink($path);
        return;
    }
    foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $entry) {
        $removeTree($entry->getPathname());
    }
    rmdir($path);
};

try {
    $db = new PDO('sqlite:' . $databasePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA foreign_keys=OFF');
    foreach ([
        'tbl_16_m5_password_reset_tokens',
        'tbl_16_m5_user_sessions',
        'rel_16_m5_user_branch_access',
        'rel_16_m5_user_roles',
        'rel_16_m5_role_permissions',
        'tbl_16_m5_users',
        'tbl_16_m5_roles',
    ] as $table) {
        $db->exec('DELETE FROM ' . $table);
    }
    $db->exec('PRAGMA foreign_keys=ON');

    $company = (int) $db->query("SELECT id FROM tbl_16_m1_companies WHERE status='ACTIVE' ORDER BY id LIMIT 1")->fetchColumn();
    $branchQuery = $db->prepare("SELECT id FROM tbl_16_m1_branches WHERE company_id=:company AND status='ACTIVE' ORDER BY id LIMIT 1");
    $branchQuery->execute([':company' => $company]);
    $branch = (int) $branchQuery->fetchColumn();
    if ($company < 1 || $branch < 1) {
        throw new RuntimeException('La fixture debe contener una empresa y sucursal activas.');
    }

    $audit = new AuditService($db);
    $auth = new AuthService($db, audit: $audit);
    $userId = $auth->setupFirstAdmin($company, $branch, 'm19.qr.admin', 'm19.qr.admin@example.invalid', 'QR Integration', 'm19-qr-test-password-2026');
    $assert($auth->authenticate('m19.qr.admin', 'm19-qr-test-password-2026', $company), 'autentica administrador de prueba');
    $identity = $auth->currentIdentity();
    if (!is_array($identity)) {
        throw new RuntimeException('No se pudo cargar la identidad de prueba.');
    }
    $tenant = TenantContext::fromIdentity($identity, $auth->roles($userId), $auth->permissions($userId));

    $keyPath = $temporaryDirectory . DIRECTORY_SEPARATOR . 'qr-hmac.key';
    $qr = new QRTraceabilityService($db, $audit, $auth, $keyPath);
    $inventory = new InventoryService($db, $audit, $auth, $qr);
    $inventory->setTenantContext($tenant);
    $qr->setTenantContext($tenant);

    $suffix = strtoupper(bin2hex(random_bytes(5)));
    $unitId = $inventory->save('units_of_measure', [
        'unit_code' => 'Q' . $suffix,
        'unit_name' => 'Unidad QR',
        'symbol' => 'u',
        'dimension_code' => 'COUNT',
        'decimal_places' => '0',
        'is_active' => '1',
    ]);
    $productId = $inventory->save('products', [
        'company_id' => $company,
        'sku' => 'QR-' . $suffix,
        'product_name' => 'Producto QR de prueba',
        'base_unit_id' => $unitId,
        'tracks_lot' => '0',
        'status' => 'ACTIVE',
    ]);
    $identifierQuery = $db->prepare("SELECT id,qr_token_hash FROM tbl_16_m19_qr_identifiers WHERE company_id=:company AND module_code='M04' AND entity_type='products' AND entity_id=:product AND status='ACTIVE'");
    $identifierQuery->execute([':company' => $company, ':product' => $productId]);
    $identifier = $identifierQuery->fetch(PDO::FETCH_ASSOC);
    $assert(is_array($identifier) && preg_match('/^[a-f0-9]{64}$/', (string) $identifier['qr_token_hash']) === 1, 'M04 crea automáticamente el QR persistiendo solo SHA-256');

    $identifierId = (int) $identifier['id'];
    $rows = $qr->productIdentifiers(['q' => 'QR-' . $suffix]);
    $assert(count($rows) === 1 && (int) $rows[0]['product_id'] === $productId, 'M19 lista el QR dentro del tenant activo');
    $listView = QRTraceabilityView::index($rows);
    $assert(str_contains($listView, '/modules/m19/download?id=' . $identifierId)
        && str_contains($listView, '/modules/m19/print?id=' . $identifierId)
        && !str_contains($listView, 'method="post"'), 'M19 muestra consulta, descarga e impresión sin alta manual');
    $url = $qr->productQrUrl($identifierId);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $urlQuery);
    $token = (string) ($urlQuery['t'] ?? '');
    $resolved = $qr->resolveProductToken($token);
    $assert($resolved['product_name'] === 'Producto QR de prueba' && $resolved['company_id'] === $company, 'el token escaneado resuelve la ficha del producto y empresa firmados');
    $invalidTokenRejected = false;
    try {
        $qr->resolveProductToken($token . 'x');
    } catch (ValidationException) {
        $invalidTokenRejected = true;
    }
    $assert($invalidTokenRejected, 'un token QR manipulado no resuelve la ficha pública');
    $svg = $qr->productQrSvg($identifierId);
    $assert(str_contains($svg, '<svg') && str_contains($svg, '</svg>'), 'M19 produce un SVG QR imprimible y descargable');
    $assert(str_contains(QRTraceabilityView::printProduct('Producto QR de prueba', $svg), 'data-qr-print'), 'la vista de impresión muestra el código y su acción de imprimir');
    $assert(count(QrCodeRenderer::matrix($url)) >= 21, 'el QR genera una matriz válida para insertar en PDF');

    $wrongTenant = CompanyContext::fromIdentity(['id' => $userId, 'company_id' => $company + 100000]);
    $qr->setTenantContext($wrongTenant);
    $rejectedCrossTenant = false;
    try {
        $qr->productQrDetails($identifierId);
    } catch (ValidationException) {
        $rejectedCrossTenant = true;
    }
    $assert($rejectedCrossTenant, 'el endpoint interno M19 no entrega el QR de otra empresa');
    $rejectedPrivateData = false;
    try {
        $qr->productPrivateData($company, $productId, $userId);
    } catch (ValidationException) {
        $rejectedPrivateData = true;
    }
    $assert($rejectedPrivateData, 'los datos privados rechazan un contexto de empresa distinto');
    $noPermissionTenant = CompanyContext::fromIdentity(['id' => $userId, 'company_id' => $company]);
    $qr->setTenantContext($noPermissionTenant);
    $rejectedWithoutPermission = false;
    try {
        $qr->productPrivateData($company, $productId, $userId);
    } catch (ValidationException) {
        $rejectedWithoutPermission = true;
    }
    $assert($rejectedWithoutPermission, 'los datos privados requieren el permiso de lectura M04');
    $qr->setTenantContext($tenant);
    $assert($qr->productPrivateData($company, $productId, $userId)['stock_units'] === '0', 'el usuario autorizado obtiene únicamente el total visible de existencias');

    $companyUrl = $qr->companyPortalUrl($company);
    parse_str((string) parse_url($companyUrl, PHP_URL_QUERY), $companyQuery);
    $assert(str_starts_with($companyUrl, 'http://localhost:8000/qr/company?t='), 'el QR usa la URL pública configurada para abrir el portal empresarial');
    $assert($qr->resolveCompanyToken((string) ($companyQuery['t'] ?? '')) === $company, 'el QR empresarial resuelve exclusivamente su empresa');
    $portalData = $qr->companyPortalData($company);
    $assert(count($portalData['branches']) > 0, 'el portal empresarial obtiene sucursales de la empresa');
    $companyPortal = QRTraceabilityView::companyPortal($portalData);
    $assert(str_contains($companyPortal, 'href="#empresa"') && str_contains($companyPortal, 'href="#sucursales"')
        && str_contains($companyPortal, (string) $portalData['branches'][0]['branch_name'])
        && !str_contains($companyPortal, 'Productos'), 'el portal QR muestra un menú breve, la empresa y sus sucursales sin catálogo');
    $assert(str_contains(QRTraceabilityView::productPortal($resolved), 'Producto QR de prueba'), 'la vista pública muestra la ficha del producto');

    $reportsRoot = $temporaryDirectory . DIRECTORY_SEPARATOR . 'reports';
    $reports = new PDFReportsService($db, $audit, $auth, $reportsRoot, $qr);
    $reports->setTenantContext($tenant);
    $reportController = new PDFReportsController(
        $reports,
        $auth,
        EnvironmentConfig::load($root, ['APP_ENV' => 'testing']),
        new Logger($temporaryDirectory . DIRECTORY_SEPARATOR . 'm17.log'),
    );
    $reportPage = $reportController->handle(new Request('GET', '/modules/m17'));
    $reportSections = ReportSelectionCatalog::sections();
    $allSectionsVisible = count($reportSections) > 0;
    foreach ($reportSections as $sectionKey => $_section) {
        $allSectionsVisible = $allSectionsVisible
            && str_contains($reportPage->body, 'name="sections[]" value="' . $sectionKey . '"');
    }
    $assert($reportPage->status === 200
        && str_contains($reportPage->body, 'company-report-wizard')
        && $allSectionsVisible
        && str_contains($reportPage->body, 'Generar y descargar informe en PDF'),
        'M17 muestra todas las secciones seleccionables dentro del marco visual actualizado');

    $generatedResponse = $reportController->handle(new Request('POST', '/modules/m17/generate-company-report', [], [
        'csrf_token' => CsrfToken::get(),
        'sections' => ['company', 'branches'],
    ]));
    $assert($generatedResponse->status === 200
        && ($generatedResponse->headers['Content-Type'] ?? '') === 'application/pdf'
        && str_starts_with($generatedResponse->body, '%PDF-'),
        'M17 genera y devuelve el PDF seleccionado como descarga directa');
    $parametersQuery = $db->prepare("SELECT parameters_json FROM tbl_16_m17_pdf_log WHERE company_id=:company AND status='COMPLETED' ORDER BY id DESC LIMIT 1");
    $parametersQuery->execute([':company' => $company]);
    $generatedParameters = json_decode((string) $parametersQuery->fetchColumn(), true);
    $assert(($generatedParameters['sections'] ?? null) === ['company', 'branches'],
        'M17 persiste únicamente las secciones elegidas en el formulario');

    $companyReport = $reports->generateCompanyReport(['company']);
    $companyPdf = $reports->download((int) $companyReport['artifact_id']);
    $assert(str_contains($companyPdf['bytes'], 'portal empresarial'), 'el informe integral M17 incluye el QR empresarial');
    $assert(str_contains($companyPdf['bytes'], '435.00 50.00 112.00 112.00 re f'), 'el QR del informe tiene un tamaño legible para escaneo móvil');

    $definitionId = $reports->save('m17_report_definitions', [
        'report_code' => 'QR-' . $suffix,
        'report_name' => 'Informe de QR de prueba',
        'module_code' => 'M17',
        'definition_version' => '1',
        'definition_json' => json_encode(['source' => 'sales', 'columns' => ['sale_number', 'status']]),
        'status' => 'ACTIVE',
    ]);
    $reports->performAction('m17_report_definitions', $definitionId, 'generate_pdf');
    $action = $reports->consumeActionResult();
    parse_str((string) parse_url((string) ($action['href'] ?? ''), PHP_URL_QUERY), $artifactQuery);
    $customPdf = $reports->download((int) ($artifactQuery['id'] ?? 0));
    $assert(str_contains($customPdf['bytes'], 'portal empresarial'), 'los informes definidos también incluyen el QR empresarial');

    echo 'OK: ' . $checks . " comprobaciones M04/M17/M19 QR multiempresa.\n";
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_unset();
        session_destroy();
    }
    unset($reportController, $reports, $inventory, $qr, $auth, $audit, $db, $branchQuery, $identifierQuery, $parametersQuery, $identity, $tenant);
    gc_collect_cycles();
    $removeTree($temporaryDirectory);
    putenv('APP_QR_HMAC_KEY');
    putenv('APP_PUBLIC_BASE_URL');
    putenv('APP_ENV');
}
