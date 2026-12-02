<?php
declare(strict_types=1);

namespace App\Modules\M02_Operations\Views;


use App\Presentation\Shared\Components\UiText;
final class OperationsInsightsView
{
    public static function render(array $data, string $view): string
    {
        $e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $filters = $data['filters'];
        $html = '<section class="module-summary"><p class="eyebrow">M02 · Operaciones</p><h2>Procesos, ejecuciones y tareas</h2><nav class="entity-nav" aria-label="Secciones de operaciones">';
        $overviewActive = $view === 'overview' || $view === 'queries' || $view === 'analysis';
        $html .= '<a class="entity-nav-link' . ($overviewActive ? ' is-active' : '') . '" href="?view=overview"' . ($overviewActive ? ' aria-current="page"' : '') . '>Panel general</a>'
            . '<a class="entity-nav-link" href="?entity=process_definitions">Administrar procesos</a></nav></section>';
        $metrics = '<section class="metric-grid" aria-label="Indicadores operacionales">';
        foreach ($data['summary'] as $label => $value) {
            $metrics .= '<article class="metric-card"><span>' . $e($label) . '</span><strong>' . $e($value) . '</strong></article>';
        }
        $metrics .= '</section>';
        if ($view === 'dashboard') {
            return $html . $metrics;
        }
        $html .= '<form class="filter-form" method="get" action="/modules/m2"><input type="hidden" name="view" value="' . $e($view) . '">'
            . '<label>Tipo de consulta<select name="dataset">';
        foreach (['processes' => 'Procesos', 'instances' => 'Ejecuciones', 'tasks' => 'Tareas', 'history' => 'Historial de tareas'] as $key => $label) {
            $html .= '<option value="' . $key . '"' . ($filters['dataset'] === $key ? ' selected' : '') . '>' . $label . '</option>';
        }
        $html .= '</select></label><label>Buscar<input type="search" name="q" value="' . $e($filters['q']) . '" maxlength="100"></label>'
            . '<label>Sucursal<select name="branch_id"><option value="">Todas las autorizadas</option>';
        foreach ($data['branches'] as $branch) {
            $html .= '<option value="' . (int) $branch['id'] . '"' . ((int) $filters['branch_id'] === (int) $branch['id'] ? ' selected' : '') . '>' . $e($branch['branch_code'] . ' · ' . $branch['branch_name']) . '</option>';
        }
        $html .= '</select></label><label>Estado / evento<select name="status"><option value="">Todos</option>';
        $statuses = match ($filters['dataset']) {
            'processes' => ['DRAFT', 'ACTIVE', 'INACTIVE', 'ARCHIVED'],
            'instances' => ['PENDING', 'IN_PROGRESS', 'PAUSED', 'COMPLETED', 'CANCELLED', 'FAILED'],
            'tasks' => ['PENDING', 'ASSIGNED', 'IN_PROGRESS', 'BLOCKED', 'COMPLETED', 'CANCELLED'],
            default => ['CREATED', 'ASSIGNED', 'STATUS_CHANGED', 'COMMENTED', 'STARTED', 'COMPLETED', 'BLOCKED', 'REOPENED'],
        };
        foreach ($statuses as $status) {
            $html .= '<option value="' . $status . '"' . ($filters['status'] === $status ? ' selected' : '') . '>' . $e($status) . '</option>';
        }
        $html .= '</select></label><button class="button button-secondary">Aplicar filtros</button></form>' . $metrics;
        if ($view === 'analysis' || $view === 'overview') {
            $html .= '<section class="module-panel"><h2>Seguimiento operativo</h2><p>Los indicadores y listados se calculan con definiciones, ejecuciones, tareas e historial almacenados en esta empresa. Las asignaciones se presentan como referencia textual, según el esquema vigente.</p>'
                . '<p><a href="?view=queries&amp;dataset=tasks&amp;status=BLOCKED">Consultar tareas bloqueadas</a> · <a href="?view=queries&amp;dataset=tasks">Consultar responsables y vencimientos</a></p></section>';
        }
        if ($data['detail'] !== null && ($view === 'relations' || $view === 'overview')) {
            $html .= self::detail($data['detail'], $e);
        }
        if ($view !== 'analysis' || $data['detail'] === null) {
            $html .= '<section class="module-panel"><h2>' . $e(match ($filters['dataset']) {
                'processes' => 'Definiciones y pasos de procesos',
                'instances' => 'Ejecuciones',
                'tasks' => 'Tareas y responsables',
                default => 'Historial de tareas',
            }) . '</h2>' . self::rows($filters['dataset'], $data['rows'], $e) . self::pagination($data['pagination'], $filters, $e) . '</section>';
        }
        $html .= '<section class="module-panel"><h2>Relaciones y administración</h2><div class="button-row">'
            . '<a class="button" href="?entity=process_definitions">Definiciones</a>'
            . '<a class="button button-secondary" href="?entity=process_steps">Pasos</a>'
            . '<a class="button button-secondary" href="?entity=process_instances">Ejecuciones</a>'
            . '<a class="button button-secondary" href="?entity=process_tasks">Tareas</a>'
            . '<a class="button button-secondary" href="?entity=task_history">Historial</a></div></section>';
        return $html;
    }

    private static function rows(string $dataset, array $rows, callable $e): string
    {
        if ($rows === []) return '<p class="empty-state">No hay registros para los filtros seleccionados.</p>';
        $columns = match ($dataset) {
            'processes' => ['Código' => 'process_code', 'Proceso' => 'process_name', 'Sucursal' => 'branch_name', 'Estado' => 'status', 'Versión' => 'version', 'Pasos activos' => 'step_count', 'Ejecuciones' => 'instance_count'],
            'instances' => ['Código' => 'instance_code', 'Ejecución' => 'instance_name', 'Proceso' => 'process_name', 'Sucursal' => 'branch_name', 'Estado' => 'status', 'Prioridad' => 'priority', 'Tareas' => 'task_count', 'Creada' => 'created_at'],
            'tasks' => ['Código' => 'task_code', 'Tarea' => 'title', 'Proceso' => 'process_name', 'Ejecución' => 'instance_code', 'Sucursal' => 'branch_name', 'Estado' => 'status', 'Prioridad' => 'priority', 'Responsable' => 'assigned_to_reference', 'Vence' => 'due_at'],
            default => ['Fecha' => 'occurred_at', 'Proceso' => 'process_name', 'Ejecución' => 'instance_code', 'Tarea' => 'task_title', 'Evento' => 'event_type', 'Estado anterior' => 'previous_status', 'Estado nuevo' => 'new_status', 'Responsable' => 'actor_reference', 'Notas' => 'notes'],
        };
        $html = '<div class="table-wrap"><table><thead><tr>';
        foreach ($columns as $label => $_) $html .= '<th>' . $e($label) . '</th>';
        $html .= '<th>Detalle</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($columns as $field) $html .= '<td>' . $e($row[$field] ?? '') . '</td>';
            $link = match ($dataset) {
                'processes' => '?view=relations&amp;process_id=' . (int) $row['id'],
                'instances' => '?view=relations&amp;instance_id=' . (int) $row['id'],
                'tasks' => '?view=relations&amp;task_id=' . (int) $row['id'],
                default => '?view=relations&amp;task_id=' . (int) $row['task_id'],
            };
            $html .= '<td><a href="' . $link . '">' . ($dataset === 'history' ? 'Ver tarea e historial' : 'Ver detalle y relaciones') . '</a></td></tr>';
        }
        return $html . '</tbody></table></div>';
    }

    private static function detail(array $detail, callable $e): string
    {
        $row = $detail['record'];
        $html = '<section class="module-panel"><h2>';
        if ($detail['type'] === 'process') {
            $html .= 'Proceso ' . $e($row['process_name']) . ' · ' . $e($row['process_code']) . '</h2><p>' . $e($row['description'] ?? '') . ' · ' . $e(UiText::value($row['status'])) . ' · ' . $e($row['branch_name']) . '</p>';
            $html .= '<h3>Pasos configurados</h3>' . self::simpleTable($detail['steps'], ['step_code' => 'Código', 'step_name' => 'Paso', 'sequence_number' => 'Orden', 'step_type' => 'Tipo', 'status' => 'Estado'], $e);
            $html .= '<h3>Ejecuciones relacionadas</h3>' . self::simpleTable($detail['instances'], ['instance_code' => 'Código', 'instance_name' => 'Ejecución', 'status' => 'Estado', 'priority' => 'Prioridad', 'created_at' => 'Creada'], $e);
        } elseif ($detail['type'] === 'instance') {
            $html .= 'Ejecución ' . $e($row['instance_code']) . ' · ' . $e($row['process_name']) . '</h2><p>' . $e(UiText::value($row['status'])) . ' · ' . $e($row['priority']) . ' · ' . $e($row['branch_name']) . ' · Iniciada: ' . $e($row['started_at'] ?? '—') . ' · Finalizada: ' . $e($row['completed_at'] ?? '—') . '</p>';
            $html .= '<h3>Tareas y responsables</h3>' . self::simpleTable($detail['tasks'], ['task_code' => 'Código', 'title' => 'Tarea', 'status' => 'Estado', 'priority' => 'Prioridad', 'assigned_to_reference' => 'Responsable', 'due_at' => 'Vence'], $e, 'id', 'task_id');
            $html .= '<h3>Alertas de telemetría relacionadas</h3>' . self::alertTable($detail['alerts'], $e);
        } else {
            $html .= 'Tarea ' . $e($row['task_code']) . ' · ' . $e($row['title']) . '</h2><p>Proceso: ' . $e($row['process_name']) . ' · Ejecución: ' . $e($row['instance_code']) . ' · Sucursal: ' . $e($row['branch_name']) . '</p><p>Estado: ' . $e(UiText::value($row['status'])) . ' · Responsable: ' . $e($row['assigned_to_reference'] ?? 'Sin asignar') . ' · Vencimiento: ' . $e($row['due_at'] ?? '—') . '</p>';
            $html .= '<h3>Historial de cambios y notas</h3>' . self::simpleTable($detail['history'], ['occurred_at' => 'Fecha', 'event_type' => 'Evento', 'previous_status' => 'Estado anterior', 'new_status' => 'Estado nuevo', 'actor_reference' => 'Responsable', 'notes' => 'Notas'], $e);
        }
        return $html . '</section>';
    }

    private static function simpleTable(array $rows, array $fields, callable $e, ?string $idField = null, ?string $linkParam = null): string
    {
        if ($rows === []) return '<p class="empty-state">No hay registros relacionados.</p>';
        $html = '<div class="table-wrap"><table><thead><tr>';
        foreach ($fields as $label) $html .= '<th>' . $e($label) . '</th>';
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($fields as $field => $_) {
                $value = $row[$field] ?? '';
                if ($linkParam !== null && $field === array_key_first($fields)) {
                    $value = '<a href="?view=relations&amp;' . $linkParam . '=' . (int) ($row[$idField] ?? 0) . '">' . $e($value) . '</a>';
                    $html .= '<td>' . $value . '</td>';
                } else {
                    $html .= '<td>' . $e($value) . '</td>';
                }
            }
            $html .= '</tr>';
        }
        return $html . '</tbody></table></div>';
    }

    private static function pagination(array $page, array $filters, callable $e): string
    {
        if ($page['pages'] <= 1) return '<p class="muted">Registros: ' . $e($page['total']) . '</p>';
        $params = $filters;
        unset($params['page']);
        $html = '<nav class="pagination" aria-label="Paginación"><span>Página ' . $e($page['page']) . ' de ' . $e($page['pages']) . ' · ' . $e($page['total']) . ' registros</span> ';
        foreach ([max(1, $page['page'] - 1), min($page['pages'], $page['page'] + 1)] as $number) {
            $html .= '<a href="?' . $e(http_build_query($params + ['page' => $number])) . '">' . $number . '</a> ';
        }
        return $html . '</nav>';
    }

    private static function alertTable(array $rows, callable $e): string
    {
        if ($rows === []) return '<p class="empty-state">No hay alertas relacionadas con esta ejecución.</p>';
        $html = '<div class="table-wrap"><table><thead><tr><th>Alerta</th><th>Severidad</th><th>Estado</th><th>Fecha</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr><td><a href="/modules/m3?view=relations&amp;alert_id=' . (int) $row['id'] . '">' . $e($row['alert_code'] . ' · ' . $row['title']) . '</a></td><td>' . $e($row['severity']) . '</td><td>' . $e(UiText::value($row['status'])) . '</td><td>' . $e($row['triggered_at']) . '</td></tr>';
        }
        return $html . '</tbody></table></div>';
    }
}
