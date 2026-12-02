<?php
declare(strict_types=1);

namespace App\Presentation\Shared\Views;

use App\Core\Security\CsrfToken;
use App\Presentation\Shared\Components\ModuleIdentity;

final class BaseLayout
{
    public static function render(string $title, string $content, ?string $activePath = null, ?array $identity = null): string
    {
        $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $module = ModuleIdentity::forPath($activePath);
        $navigation = [
            '/' => 'Panel principal',
            '/modules/m1' => 'Núcleo y configuración',
            '/modules/m2' => 'Operaciones',
            '/modules/m3' => 'Supervisión y monitoreo',
            '/modules/m4' => 'Inventario',
            '/modules/m5' => 'Usuarios y acceso',
            '/modules/m6' => 'Auditoría',
            '/modules/m7' => 'Planificación',
            '/modules/m8' => 'Mantenimiento',
            '/modules/m9' => 'Seguridad, salud, ambiente y calidad',
            '/modules/m10' => 'Finanzas',
            '/modules/m11' => 'Compras',
            '/modules/m12' => 'Clientes y ventas',
            '/modules/m13' => 'Internet de las cosas',
            '/modules/m14' => 'Documentos',
            '/modules/m15' => 'Flujos de trabajo',
            '/modules/m16' => 'Facturación electrónica',
            '/modules/m17' => 'Informes PDF',
            '/modules/m18' => 'Impresión térmica',
            '/modules/m19' => 'Trazabilidad QR',
            '/modules/m20' => 'Analítica',
        ];
        $navigationPermissions = [
            '/modules/m1' => 'M01:config:read', '/modules/m2' => 'M02:operations:read',
            '/modules/m3' => 'M03:telemetry:read', '/modules/m4' => 'M04:inventory:read',
            '/modules/m5' => 'M05:users:read', '/modules/m6' => 'M06:audit:read',
            '/modules/m7' => 'M07:planning:manage', '/modules/m8' => 'M08:maintenance:read',
            '/modules/m9' => 'M09:hseq:read', '/modules/m10' => 'M10:finance:read',
            '/modules/m11' => 'M11:purchasing:read', '/modules/m12' => 'M12:crm_sales:read',
            '/modules/m13' => 'M13:iot:read', '/modules/m14' => 'M14:documents:read',
            '/modules/m15' => 'M15:workflows:read', '/modules/m16' => 'M16:einvoicing:read',
            '/modules/m17' => 'M17:pdf_reports:read', '/modules/m18' => 'M18:printing:read',
            '/modules/m19' => 'M19:qr_traceability:read', '/modules/m20' => 'M20:analytics:read',
        ];
        $links = '';
        if ($identity !== null) {
            $permissionCodes = is_array($identity['permission_codes'] ?? null) ? $identity['permission_codes'] : null;
            foreach ($navigation as $path => $label) {
                $requiredPermission = $navigationPermissions[$path] ?? null;
                if ($permissionCodes !== null && $requiredPermission !== null && !in_array($requiredPermission, $permissionCodes, true)) {
                    continue;
                }
                $current = $path === $activePath ? ' aria-current="page"' : '';
                $links .= '<a href="' . htmlspecialchars($path, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"' . $current . '>'
                    . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>';
            }
        }

        $sessionInfo = '';
        if ($identity !== null) {
            $companyName = trim((string) ($identity['company_trade_name'] ?? '')) ?: (string) ($identity['company_legal_name'] ?? '');
            $userName = htmlspecialchars((string) $identity['display_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $sessionInfo = '<div class="session-info">'
                . '<span class="environment-badge">Empresa: ' . htmlspecialchars($companyName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . ' (' . htmlspecialchars((string) $identity['company_code'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ')</span>'
                . '<span class="environment-badge">Usuario: ' . $userName . ' (' . htmlspecialchars((string) $identity['username'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ')</span>'
                . (!empty($identity['branch_name'])
                    ? '<span class="environment-badge">Sucursal: ' . htmlspecialchars((string) $identity['branch_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                        . ' (' . htmlspecialchars((string) $identity['branch_code'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ')</span>'
                    : '')
                . '<form method="post" action="/modules/m5/logout" class="logout-form">'
                . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(CsrfToken::get(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                . '<button class="button button-secondary">Cerrar sesión</button></form></div>';
        }

        $modulePresentation = '';
        $moduleAttribute = '';
        if ($module !== null) {
            $moduleCode = htmlspecialchars($module['code'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $moduleAttribute = ' data-module="' . $moduleCode . '"';
            $modulePresentation = '<section class="module-masthead" aria-label="' . $moduleCode . ' · '
                . htmlspecialchars($module['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                . '<span class="module-masthead-symbol" aria-hidden="true">'
                . htmlspecialchars($module['symbol'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>'
                . '<div class="module-masthead-copy"><p class="eyebrow">'
                . htmlspecialchars($module['code'] . ' · ' . $module['area'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</p><p>' . htmlspecialchars($module['description'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p></div>'
                . '<span class="module-code">' . $moduleCode . '</span></section>';
        }

        return '<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>' . $safeTitle . ' | RETAIL ERP</title>
    <link rel="stylesheet" href="/assets/app.css">
    <script src="/assets/app.js" defer></script>
</head>
<body' . $moduleAttribute . '>
    <header class="site-header">
        <div class="brand-lockup"><a class="brand" href="/" aria-label="RETAIL ERP, panel principal"><svg viewBox="0 0 32 32" aria-hidden="true"><path d="M3 25h5V17H3zm8 0h5V12h-5zm8 0h5V7h-5zm8 0h3V3h-3z"/></svg></a><div><strong>RETAIL ERP</strong><span>Gestión inteligente, crecimiento real</span></div></div>
        ' . $sessionInfo . '<span class="environment-badge">Entorno empresarial</span>
    </header>
    <div class="app-shell">
        ' . ($identity !== null ? '<nav class="main-nav" aria-label="Navegación principal"><div class="nav-links">' . $links . '</div></nav>' : '') . '
        <div class="app-content">
            <main' . $moduleAttribute . '>
                <h1>' . $safeTitle . '</h1>
                ' . ($module !== null ? $modulePresentation . '<div class="module-content">' . $content . '</div>' : $content) . '
            </main>
            <footer><span>RETAIL ERP · Gestión empresarial</span><span>Operación, control y crecimiento</span></footer>
        </div>
    </div>
</body>
</html>';
    }
}
