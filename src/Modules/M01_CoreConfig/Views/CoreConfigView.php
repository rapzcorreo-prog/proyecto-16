<?php
declare(strict_types=1);

namespace App\Modules\M01_CoreConfig\Views;

use App\Presentation\Shared\Components\RecordPage;
use App\Presentation\Shared\Components\UiText;

final class CoreConfigView
{
    public static function render(
        string $module,
        string $title,
        array $entities,
        string $entity,
        ?array $definition,
        array $listing,
        ?array $record,
        string $mode,
        ?string $error,
        callable $options,
        array $related = [],
        array $query = [],
    ): string {
        $description = null;
        $createLabel = null;
        $createUrl = null;
        if ($entity === 'settings') {
            $description = 'Consulta y administra parámetros globales, por empresa o por sucursal. Cada cambio queda guardado en SQLite.';
            $createLabel = '+ Registrar parámetro';
            if ($definition !== null) {
                $definition['title'] = 'Parámetros del sistema';
            }
        } elseif ($entity === 'companies') {
            $description = 'Administra cada empresa junto con sus sucursales.';
            $createLabel = '+ Registrar empresa / sucursal';
            $createUrl = '/modules/m1/register';
        } elseif ($entity === 'module_registry') {
            $description = 'Consulta el estado de implementación y habilitación de los módulos del sistema.';
            $createUrl = '';
        } elseif ($entity === 'branches') {
            $createUrl = '';
        }

        return RecordPage::render(
            $module,
            $title,
            '/modules/m1',
            self::visibleEntities($entities),
            $entity === 'branches' ? 'companies' : $entity,
            $definition,
            $listing,
            $record,
            $mode,
            $error,
            $options,
            $related,
            $description,
            $createLabel,
            $createUrl,
            $query,
        );
    }

    public static function renderCompanies(
        array $entities,
        array $listing,
        array $query,
        ?string $error = null,
        ?string $notice = null,
        bool $showCompanyActions = true,
    ): string {
        $e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<section class="module-summary"><p class="eyebrow">M01 · Núcleo y configuración</p>'
            . '<h2>Configuración central</h2>' . self::navigation($entities, 'companies') . '</section>'
            . '<section class="module-panel company-directory"><header class="panel-heading"><div>'
            . '<p class="eyebrow">Empresas y sucursales</p><h2>Empresas</h2>'
            . '<p>Consulta y administra cada empresa y sus sucursales en un solo lugar.</p>'
            . '<p class="muted">Administración local disponible desde este equipo durante el desarrollo.</p>'
            . '</div><a class="button" href="/modules/m1/register">+ Registrar empresa / sucursal</a></header>';
        if ($error !== null) {
            $html .= '<p class="error-message" role="alert">' . $e($error) . '</p>';
        }
        if ($notice !== null) {
            $html .= '<p class="notice" role="status">' . $e($notice) . '</p>';
        }
        $html .= '<form class="filter-bar" method="get" action="/modules/m1">'
            . '<input type="hidden" name="entity" value="companies">'
            . '<label>Buscar empresa<input name="q" value="' . $e($query['q'] ?? '') . '" maxlength="120"></label>'
            . '<label>Estado<select name="status"><option value="">Todos</option>'
            . '<option value="ACTIVE"' . (($query['status'] ?? '') === 'ACTIVE' ? ' selected' : '') . '>Activa</option>'
            . '<option value="INACTIVE"' . (($query['status'] ?? '') === 'INACTIVE' ? ' selected' : '') . '>Inactiva</option>'
            . '</select></label><button class="button button-secondary">Filtrar</button></form>';

        if ($listing['rows'] === []) {
            $html .= '<div class="empty-state"><h3>Sin empresas registradas</h3>'
                . '<p>Registra una empresa y su primera sucursal para comenzar.</p></div>';
        } else {
            $html .= '<div class="company-list">';
            foreach ($listing['rows'] as $company) {
                $companyId = (int) $company['id'];
                $branches = $company['branches'] ?? [];
                $html .= '<article class="company-card"><header class="company-card-heading"><div>'
                    . '<p class="eyebrow">' . $e($company['company_code']) . '</p>'
                    . '<h3>' . $e($company['legal_name']) . '</h3>';
                if (!empty($company['trade_name'])) {
                    $html .= '<p>' . $e($company['trade_name']) . '</p>';
                }
                $html .= '</div><span class="status-badge">' . $e($company['status'] === 'ACTIVE' ? 'Activa' : 'Inactiva') . '</span></header>';
                if ($showCompanyActions) {
                    $html .= '<div class="company-card-actions"><a href="/modules/m1?entity=companies&amp;action=edit&amp;id=' . $companyId . '">Editar empresa</a>'
                        . '<a href="/modules/m1/register?mode=branch&amp;company_id=' . $companyId . '">Agregar sucursal</a></div>';
                } else {
                    $html .= '<div class="company-card-actions" aria-label="Acciones deshabilitadas">'
                        . '<span class="disabled-action" aria-disabled="true">Editar empresa</span>'
                        . '<span class="disabled-action" aria-disabled="true">Agregar sucursal</span></div>';
                }
                $html .= '<details class="company-branches"><summary>Sucursales (' . count($branches) . ')</summary>';
                if ($branches === []) {
                    $html .= '<p>Esta empresa aún no tiene sucursales.</p>';
                } else {
                    $html .= '<div class="table-wrap"><table><thead><tr><th>Código</th><th>Sucursal</th><th>Tipo</th>'
                        . '<th>Ciudad</th><th>Estado</th><th>Acciones</th></tr></thead><tbody>';
                    foreach ($branches as $branch) {
                        $html .= '<tr><td>' . $e($branch['branch_code']) . '</td><td>' . $e($branch['branch_name']) . '</td>'
                            . '<td>' . $e(UiText::value($branch['branch_type'])) . '</td><td>' . $e($branch['city'] ?? '') . '</td>'
                            . '<td>' . $e($branch['status'] === 'ACTIVE' ? 'Activa' : 'Inactiva') . '</td>'
                            . '<td><a href="/modules/m1?entity=branches&amp;action=edit&amp;id=' . (int) $branch['id'] . '">Editar</a></td></tr>';
                    }
                    $html .= '</tbody></table></div>';
                }
                $html .= '</details></article>';
            }
            $html .= '</div><p class="table-count">' . $e($listing['total']) . ' empresas · página '
                . $e($listing['page']) . ' de ' . $e($listing['pages']) . '</p>';
            if ($listing['pages'] > 1) {
                $html .= self::pagination($listing, $query, $e);
            }
        }

        return $html . '</section>';
    }

    public static function visibleEntities(array $entities): array
    {
        $visible = [];
        foreach (['companies', 'settings', 'module_registry'] as $key) {
            if (isset($entities[$key])) {
                $visible[$key] = $entities[$key];
            }
        }
        return $visible;
    }

    private static function navigation(array $entities, string $active): string
    {
        $e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<nav class="entity-nav" aria-label="Secciones">';
        foreach (self::visibleEntities($entities) as $key => $item) {
            $selected = $key === $active;
            $html .= '<a class="entity-nav-link' . ($selected ? ' is-active' : '') . '" href="/modules/m1?entity='
                . $e($key) . '"' . ($selected ? ' aria-current="page"' : '') . '>' . $e(UiText::label((string) $item['title'])) . '</a>'; 
        }
        return $html . '</nav>';
    }

    private static function pagination(array $listing, array $query, callable $escape): string
    {
        $parts = [];
        foreach (['q', 'status'] as $key) {
            if (isset($query[$key]) && is_scalar($query[$key]) && $query[$key] !== '') {
                $parts[$key] = $query[$key];
            }
        }
        $html = '<nav class="pagination" aria-label="Paginación de empresas">';
        foreach ([
            max(1, (int) $listing['page'] - 1),
            min((int) $listing['pages'], (int) $listing['page'] + 1),
        ] as $page) {
            $params = http_build_query($parts + ['entity' => 'companies', 'page' => $page]);
            $html .= '<a href="/modules/m1?' . $escape($params) . '">' . $page . '</a> ';
        }
        return $html . '</nav>';
    }
}
