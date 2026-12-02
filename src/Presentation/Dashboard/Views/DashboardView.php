<?php
declare(strict_types=1);

namespace App\Presentation\Dashboard\Views;

final class DashboardView
{
    public static function renderCompany(array $data): string
    {
        $e = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $company = $data['company'];
        $companyName = trim((string)($company['trade_name'] ?? '')) ?: (string)$company['legal_name'];
        $html = '<section class="company-dashboard-hero"><div><p class="eyebrow">Panel de inteligencia empresarial</p>'
            . '<h2>' . $e($companyName) . '</h2><p>Datos actuales consultados de la empresa seleccionada y de las sucursales autorizadas para su cuenta.</p>'
            . '<span class="environment-badge">Código empresarial: ' . $e($company['company_code']) . '</span></div>'
            . '<div class="dashboard-hero-note"><strong>Datos de su empresa</strong><span>Las consultas respetan su empresa, permisos y acceso a sucursales.</span></div></section>';

        $html .= '<section class="module-panel global-search-panel"><div class="panel-heading"><div><p class="eyebrow">Consulta transversal</p><h2>Buscar en el sistema</h2><p>Localice productos, clientes, ventas, proveedores, órdenes, sucursales y documentos relacionados.</p></div></div>'
            . '<form method="get" action="/" class="global-search-form"><label for="dashboard-search">¿Qué desea consultar?</label><div><input id="dashboard-search" type="search" name="q" maxlength="100" minlength="2" value="' . $e($data['query']) . '" placeholder="Ejemplo: código, nombre, número de venta..." required><button class="button">Buscar</button></div></form>';
        if ($data['has_search']) {
            $html .= '<div class="search-results"><h3>Resultados de búsqueda</h3>';
            if ($data['search_results'] === []) {
                $html .= '<p class="empty-state">No se encontraron coincidencias con sus permisos y sucursales actuales.</p>';
            } else {
                $html .= '<div class="search-result-grid">';
                foreach ($data['search_results'] as $result) {
                    $html .= '<a class="search-result" href="' . $e($result['path']) . '"><span class="eyebrow">' . $e($result['type']) . '</span><strong>' . $e($result['label']) . '</strong><span>' . $e($result['detail']) . '</span><small>Consultar registro →</small></a>';
                }
                $html .= '</div>';
            }
            $html .= '</div>';
        }
        $html .= '</section>';

        $selectedFilters = $data['filters'] ?? ['branch_id' => 0, 'date_from' => '', 'date_to' => ''];
        $html .= '<section class="module-panel dashboard-filter-panel"><div class="panel-heading"><div><p class="eyebrow">Alcance de consulta</p><h2>Filtrar indicadores</h2><p>Elija una sucursal autorizada y un período. Los permisos y la empresa activa se mantienen en todas las consultas.</p></div></div>'
            . '<form method="get" action="/" class="dashboard-filter-form">'
            . '<input type="hidden" name="q" value="' . $e($data['query']) . '">'
            . '<label>Sucursal<select name="branch_id"><option value="0">Todas las sucursales autorizadas</option>';
        foreach ($data['branches'] as $branch) {
            $selected = (int) $selectedFilters['branch_id'] === (int) $branch['id'] ? ' selected' : '';
            $html .= '<option value="' . (int) $branch['id'] . '"' . $selected . '>' . $e($branch['branch_name']) . '</option>';
        }
        $html .= '</select></label><label>Desde<input type="date" name="date_from" value="' . $e($selectedFilters['date_from']) . '"></label>'
            . '<label>Hasta<input type="date" name="date_to" value="' . $e($selectedFilters['date_to']) . '"></label>'
            . '<div class="form-actions"><button class="button">Aplicar filtros</button><a class="button button-secondary" href="/">Limpiar</a></div></form></section>';

        $html .= '<section class="dashboard-metrics" aria-label="Indicadores de la empresa">';
        foreach ($data['metrics'] as $metric) {
            $html .= '<a class="dashboard-metric" href="' . $e($metric['path']) . '"><span>' . $e($metric['label']) . '</span><strong>' . $e($metric['value']) . '</strong><small>' . $e($metric['detail']) . '</small></a>';
        }
        if ($data['metrics'] === []) {
            $html .= '<p class="empty-state">Su cuenta no tiene permisos de consulta para mostrar indicadores. Solicite al administrador de la empresa la asignación de permisos.</p>';
        }
        $html .= '</section>';

        $html .= '<div class="dashboard-columns"><section class="module-panel"><div class="panel-heading"><div><p class="eyebrow">Seguimiento</p><h2>Alertas y pendientes</h2></div></div>';
        if ($data['alerts'] === []) {
            $html .= '<p class="empty-state">No hay alertas pendientes en las áreas que puede consultar.</p>';
        } else {
            $html .= '<div class="dashboard-alert-list">';
            foreach ($data['alerts'] as $alert) {
                $html .= '<a class="dashboard-alert ' . $e($alert['level']) . '" href="' . $e($alert['path']) . '"><strong>' . $e($alert['value']) . '</strong><span>' . $e($alert['label']) . '</span><small>Revisar →</small></a>';
            }
            $html .= '</div>';
        }
        $html .= '</section><section class="module-panel"><div class="panel-heading"><div><p class="eyebrow">Actividad</p><h2>Movimientos recientes</h2></div>' . ($data['can']['audit'] ? '<a href="/modules/m6">Ver auditoría</a>' : '') . '</div>'; 
        if ($data['recent_activity'] === []) {
            $html .= '<p class="empty-state">No hay actividad reciente disponible o su cuenta no tiene permiso de auditoría.</p>';
        } else {
            $html .= '<div class="table-wrap"><table><thead><tr><th>Fecha</th><th>Módulo</th><th>Acción</th><th>Detalle</th><th>Resultado</th></tr></thead><tbody>';
            foreach ($data['recent_activity'] as $event) {
                $html .= '<tr><td>' . $e($event['occurred_at']) . '</td><td>' . $e($event['module_code']) . '</td><td>' . $e($event['action_code']) . '</td><td>' . $e($event['summary']) . '</td><td>' . $e($event['outcome']) . '</td></tr>';
            }
            $html .= '</tbody></table></div>';
        }
        $html .= '</section></div>';

        if ($data['can']['sales']) {
            $hasDateFilter = (($data['filters']['date_from'] ?? '') !== '' || ($data['filters']['date_to'] ?? '') !== '');
            $salesTitle = $hasDateFilter ? 'Ventas del período por moneda' : 'Ventas del mes por moneda';
            $trendTitle = $hasDateFilter ? 'Evolución de ventas · período seleccionado' : 'Evolución de ventas · últimos seis meses';
            $branchTitle = $hasDateFilter ? 'Rendimiento por sucursal · período seleccionado' : 'Rendimiento por sucursal · mes actual';
            $emptySalesMessage = $hasDateFilter ? 'No existen ventas completadas dentro del período seleccionado.' : 'Todavía no hay ventas completadas durante el mes actual.';
            $html .= '<section class="module-panel"><div class="panel-heading"><div><p class="eyebrow">M12 · Clientes y ventas</p><h2>' . $e($salesTitle) . '</h2><p>Los importes se mantienen separados por moneda para evitar sumar valores incompatibles.</p></div><a href="/modules/m12?view=analysis">Abrir análisis de ventas</a></div>';
            if ($data['currency_totals'] === []) {
                $html .= '<p class="empty-state">' . $e($emptySalesMessage) . '</p>';
            } else {
                $html .= '<div class="dashboard-currency-grid">';
                foreach ($data['currency_totals'] as $total) {
                    $html .= '<article><span>' . $e($total['currency_code']) . '</span><strong>' . $e(self::money((int)$total['total_minor'])) . '</strong><small>' . $e($total['sale_count']) . ' ventas completadas</small></article>';
                }
                $html .= '</div>';
            }
            $html .= '<div class="dashboard-columns dashboard-chart-columns"><div><h3>' . $e($trendTitle) . '</h3>' . self::bars($data['sales_trend'], 'period', 'total_minor', 'currency_code', 'sale_count', $e) . '</div><div><h3>' . $e($branchTitle) . '</h3>' . self::branchTable($data['branch_performance'], $e, $hasDateFilter ? 'No hay ventas por sucursal en el período seleccionado.' : 'No hay ventas por sucursal durante el mes actual.') . '</div></div></section>';
        }

        if ($data['can']['finance'] && $data['finance_totals'] !== []) {
            $html .= '<section class="module-panel"><div class="panel-heading"><div><p class="eyebrow">M10 · Finanzas</p><h2>Documentos financieros contabilizados</h2></div><a href="/modules/m10">Consultar finanzas</a></div><div class="table-wrap"><table><thead><tr><th>Tipo</th><th>Moneda</th><th>Documentos</th><th>Importe registrado</th></tr></thead><tbody>';
            foreach ($data['finance_totals'] as $row) {
                $html .= '<tr><td>' . $e($row['document_type']) . '</td><td>' . $e($row['currency_code']) . '</td><td>' . $e($row['document_count']) . '</td><td>' . $e(self::money((int)$row['total_minor'])) . '</td></tr>';
            }
            $html .= '</tbody></table></div></section>';
        }

        $shortcuts = [
            'company' => ['M01', 'Empresa y sucursales', '/modules/m1'],
            'operations' => ['M02', 'Operaciones', '/modules/m2'],
            'telemetry' => ['M03', 'Supervisión', '/modules/m3'],
            'inventory' => ['M04', 'Inventario', '/modules/m4'],
            'users' => ['M05', 'Usuarios y acceso', '/modules/m5'],
            'audit' => ['M06', 'Auditoría', '/modules/m6'],
            'planning' => ['M07', 'Planificación', '/modules/m7'],
            'maintenance' => ['M08', 'Mantenimiento', '/modules/m8'],
            'hseq' => ['M09', 'Seguridad y calidad', '/modules/m9'],
            'finance' => ['M10', 'Finanzas', '/modules/m10'],
            'purchasing' => ['M11', 'Compras', '/modules/m11'],
            'sales' => ['M12', 'Clientes y ventas', '/modules/m12'],
            'iot' => ['M13', 'Dispositivos', '/modules/m13'],
            'documents' => ['M14', 'Documentos', '/modules/m14'],
            'workflows' => ['M15', 'Flujos de trabajo', '/modules/m15'],
            'einvoicing' => ['M16', 'Facturación', '/modules/m16'],
            'reports' => ['M17', 'Informes PDF', '/modules/m17'],
            'printing' => ['M18', 'Impresión', '/modules/m18'],
            'qr' => ['M19', 'Trazabilidad QR', '/modules/m19'],
            'analytics' => ['M20', 'Analítica', '/modules/m20'],
        ];
        $shortcutHtml = '';
        foreach ($shortcuts as $permission => [$code, $label, $path]) {
            if (!empty($data['can'][$permission])) {
                $shortcutHtml .= self::shortcut($code, $label, $path);
            }
        }
        $html .= '<section class="module-panel"><div class="panel-heading"><div><p class="eyebrow">Accesos directos</p><h2>Consultar áreas empresariales</h2><p>Se muestran únicamente las áreas que su cuenta está autorizada a consultar. Las acciones de registro están disponibles dentro de cada módulo.</p></div></div><div class="dashboard-shortcuts">'
            . ($shortcutHtml !== '' ? $shortcutHtml : '<p class="empty-state">No tiene permisos de consulta asignados.</p>')
            . '</div></section>';

        return $html;
    }

    private static function shortcut(string $code, string $label, string $path): string
    {
        return '<a class="dashboard-shortcut" href="' . $path . '"><span>' . $code . '</span><strong>' . $label . '</strong><small>Consultar →</small></a>';
    }

    private static function bars(array $rows, string $label, string $value, string $currency, string $count, callable $e): string
    {
        if ($rows === []) return '<p class="empty-state">No existen datos para el período seleccionado.</p>';
        $maximum = max(array_map(static fn(array $r): int => (int)$r[$value], $rows));
        $html = '<div class="dashboard-bars">';
        foreach ($rows as $row) {
            $width = $maximum > 0 ? max(2, (int)round(((int)$row[$value] / $maximum) * 100)) : 0;
            $html .= '<div class="dashboard-bar-row"><div><strong>' . $e($row[$label]) . ' · ' . $e($row[$currency]) . '</strong><small>' . $e($row[$count]) . ' operaciones · ' . $e(self::money((int)$row[$value])) . '</small></div><span class="dashboard-bar-track"><i style="width:' . $width . '%"></i></span></div>';
        }
        return $html . '</div>';
    }

    private static function branchTable(array $rows, callable $e, string $emptyMessage): string
    {
        if ($rows === []) return '<p class="empty-state">' . $e($emptyMessage) . '</p>';
        $html = '<div class="table-wrap"><table><thead><tr><th>Sucursal</th><th>Moneda</th><th>Ventas</th><th>Total</th></tr></thead><tbody>';
        foreach ($rows as $row) $html .= '<tr><td>' . $e($row['branch_name']) . '</td><td>' . $e($row['currency_code']) . '</td><td>' . $e($row['sale_count']) . '</td><td>' . $e(self::money((int)$row['total_minor'])) . '</td></tr>';
        return $html . '</tbody></table></div>';
    }

    private static function money(int $minor): string
    {
        return number_format($minor / 100, 2, '.', ',');
    }
}
