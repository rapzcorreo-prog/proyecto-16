<?php
declare(strict_types=1);

namespace App\Modules\M03_Telemetry\Views;


use App\Presentation\Shared\Components\UiText;
final class TelemetryInsightsView
{
    public static function render(array $data, string $view): string
    {
        $e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $f = $data['filters'];
        $html = '<section class="module-summary"><p class="eyebrow">M03 · Telemetría</p><h2>Monitoreo, alertas y actividad de dispositivos</h2><nav class="entity-nav" aria-label="Secciones de telemetría">';
        $overviewActive = $view === 'overview' || $view === 'queries' || $view === 'analysis';
        $html .= '<a class="entity-nav-link' . ($overviewActive ? ' is-active' : '') . '" href="?view=overview"' . ($overviewActive ? ' aria-current="page"' : '') . '>Panel general</a>'
            . '<a class="entity-nav-link" href="?entity=monitoring_rules">Reglas y alertas</a></nav></section>';
        $metrics = '<section class="metric-grid" aria-label="Indicadores de telemetría">';
        foreach ($data['summary'] as $label => $value) $metrics .= '<article class="metric-card"><span>' . $e($label) . '</span><strong>' . $e($value) . '</strong></article>';
        $metrics .= '</section>';
        if ($view === 'dashboard') {
            $html .= $metrics;
            $html .= '<section class="module-panel"><h2>Alertas de mayor severidad</h2><p>Ordenadas por severidad y vigencia.</p>'
                . self::rows('alerts', $data['severeAlerts'], $e) . '</section>';
            $html .= '<section class="module-panel"><h2>Todas las alertas</h2>'
                . self::rows('alerts', $data['rows'], $e) . self::pagination($data['pagination'], $f, $e) . '</section>';
            return $html;
        }
        $html .= '<form class="filter-form" method="get" action="/modules/m3"><input type="hidden" name="view" value="' . $e($view) . '"><label>Consulta<select name="dataset">';
        foreach (['alerts' => 'Alertas', 'rules' => 'Reglas', 'readings' => 'Lecturas de sensores', 'events' => 'Eventos de dispositivos', 'devices' => 'Dispositivos'] as $key => $label) {
            $html .= '<option value="' . $key . '"' . ($f['dataset'] === $key ? ' selected' : '') . '>' . $label . '</option>';
        }
        $html .= '</select></label><label>Buscar<input type="search" name="q" value="' . $e($f['q']) . '" maxlength="100"></label>'
            . '<label>Sucursal<select name="branch_id"><option value="">Todas las autorizadas</option>';
        foreach ($data['branches'] as $branch) {
            $html .= '<option value="' . (int) $branch['id'] . '"' . ((int) $f['branch_id'] === (int) $branch['id'] ? ' selected' : '') . '>' . $e($branch['branch_code'] . ' · ' . $branch['branch_name']) . '</option>';
        }
        $html .= '</select></label><label>Dispositivo<select name="device_id"><option value="">Todos</option>';
        foreach ($data['devices'] as $device) {
            $html .= '<option value="' . (int) $device['id'] . '"' . ((int) $f['device_id'] === (int) $device['id'] ? ' selected' : '') . '>' . $e($device['device_code'] . ' · ' . ($device['device_name'] ?? '')) . '</option>';
        }
        $html .= '</select></label><label>Sensor<select name="sensor_id"><option value="">Todos</option>';
        foreach ($data['sensors'] as $sensor) {
            $html .= '<option value="' . (int) $sensor['id'] . '"' . ((int) $f['sensor_id'] === (int) $sensor['id'] ? ' selected' : '') . '>' . $e($sensor['sensor_code'] . ' · ' . $sensor['measurement_code']) . '</option>';
        }
        $html .= '</select></label><label>Estado / severidad<select name="status"><option value="">Todos</option>';
        $options = match ($f['dataset']) {
            'alerts' => array_map(static fn(string $v): array => [$v, $v], ['OPEN', 'ACKNOWLEDGED', 'RESOLVED', 'CLOSED']),
            'rules' => [['1', 'Habilitada'], ['0', 'Deshabilitada']],
            'events' => array_map(static fn(string $v): array => [$v, $v], ['INFO', 'WARNING', 'ERROR', 'CRITICAL']),
            'devices' => array_map(static fn(string $v): array => [$v, $v], ['ACTIVE', 'INACTIVE', 'RETIRED']),
            default => [],
        };
        foreach ($options as [$key, $label]) {
            $html .= '<option value="' . $e($key) . '"' . ($f['status'] === (string) $key ? ' selected' : '') . '>' . $e($label) . '</option>';
        }
        $html .= '</select></label><button class="button button-secondary">Aplicar filtros</button></form>' . $metrics;
        if ($data['detail'] !== null && ($view === 'relations' || $view === 'overview')) $html .= self::detail($data['detail'], $e);
        if ($view === 'overview' || $view === 'analysis') {
            $html .= '<section class="module-panel"><h2>Lectura de los indicadores</h2><p>El panel no simula telemetría: muestra exclusivamente lecturas, eventos, reglas y alertas persistidas. La actividad de sensores depende de dispositivos y relaciones configurados en el esquema M13.</p>'
                . '<p><a href="?view=queries&amp;dataset=readings">Consultar lecturas</a> · <a href="?view=queries&amp;dataset=events">Consultar actividad de dispositivos</a></p></section>';
        }
        if ($view !== 'analysis' || $data['detail'] === null) {
            $html .= '<section class="module-panel"><h2>' . $e(match ($f['dataset']) {
                'alerts' => 'Alertas y reglas vinculadas',
                'rules' => 'Reglas de monitoreo',
                'readings' => 'Historial de lecturas',
                'events' => 'Eventos y actividad de dispositivos',
                default => 'Dispositivos y sensores',
            }) . '</h2>' . self::rows($f['dataset'], $data['rows'], $e) . self::pagination($data['pagination'], $f, $e) . '</section>';
        }
        $html .= '<section class="module-panel"><h2>Administración existente</h2><div class="button-row">'
            . '<a class="button" href="?entity=monitoring_rules">Reglas</a>'
            . '<a class="button button-secondary" href="?entity=monitoring_alerts">Alertas</a>'
            . '<a class="button button-secondary" href="?entity=alert_events">Historial de alertas</a></div></section>';
        return $html;
    }

    private static function rows(string $dataset, array $rows, callable $e): string
    {
        if ($rows === []) return '<p class="empty-state">No hay datos reales para los filtros seleccionados.</p>';
        $columns = match ($dataset) {
            'alerts' => ['Código' => 'alert_code', 'Alerta' => 'title', 'Regla' => 'rule_name', 'Sucursal' => 'branch_name', 'Severidad' => 'severity', 'Estado' => 'status', 'Origen' => 'source_type', 'Valor observado' => 'observed_value', 'Fecha' => 'triggered_at'],
            'rules' => ['Código' => 'rule_code', 'Regla' => 'rule_name', 'Proceso' => 'process_name', 'Sucursal' => 'branch_name', 'Métrica' => 'metric_key', 'Operador' => 'comparison_operator', 'Umbral' => 'threshold_value', 'Severidad' => 'severity', 'Habilitada' => 'is_enabled'],
            'readings' => ['Fecha observada' => 'observed_at', 'Dispositivo' => 'device_code', 'Sensor' => 'sensor_code', 'Medición' => 'measurement_code', 'Valor' => 'value_text', 'Unidad' => 'unit_symbol', 'Calidad' => 'quality_code', 'Sucursal' => 'branch_name'],
            'events' => ['Fecha' => 'occurred_at', 'Dispositivo' => 'device_code', 'Evento' => 'event_type', 'Severidad' => 'severity', 'Mensaje' => 'message', 'Sucursal' => 'branch_name'],
            default => ['Código' => 'device_code', 'Dispositivo' => 'device_name', 'Tipo' => 'device_type', 'Sucursal' => 'branch_name', 'Estado' => 'status', 'Última actividad' => 'last_seen_at', 'Sensores' => 'sensor_count', 'Lecturas' => 'reading_count'],
        };
        $html = '<div class="table-wrap"><table><thead><tr>';
        foreach ($columns as $label => $_) $html .= '<th>' . $e($label) . '</th>';
        $html .= '<th>Detalle</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($columns as $field) $html .= '<td>' . $e($row[$field] ?? '') . '</td>';
            $link = match ($dataset) {
                'alerts' => '?view=relations&amp;alert_id=' . (int) $row['id'],
                'readings' => '?view=relations&amp;sensor_id=' . (int) $row['sensor_id'],
                'events' => '?view=relations&amp;device_id=' . (int) $row['device_id'],
                default => '?entity=monitoring_rules&amp;action=view&amp;id=' . (int) $row['id'],
            };
            if ($dataset === 'devices') $link = '?view=relations&amp;device_id=' . (int) $row['id'];
            $html .= '<td><a href="' . $link . '">' . ($dataset === 'rules' ? 'Ver regla' : 'Ver detalle') . '</a></td></tr>';
        }
        return $html . '</tbody></table></div>';
    }

    private static function detail(array $detail, callable $e): string
    {
        $r = $detail['record'];
        if ($detail['type'] === 'alert') {
            $processLink = $r['process_instance_id'] === null
                ? ''
                : ' · Ejecución: <a href="/modules/m2?view=relations&amp;instance_id=' . (int) $r['process_instance_id'] . '">' . $e($r['instance_code'] ?? $r['process_instance_id']) . '</a>';
            $html = '<section class="module-panel"><h2>Alerta ' . $e($r['alert_code']) . ' · ' . $e($r['title']) . '</h2><p>Regla: ' . $e($r['rule_name']) . ' · Estado: ' . $e(UiText::value($r['status'])) . ' · Severidad: ' . $e($r['severity']) . ' · Origen: ' . $e($r['source_type']) . ' ' . $e($r['source_reference'] ?? '') . $processLink . '</p><p>' . $e($r['message'] ?? '') . '</p><h3>Historial de cambios</h3>';
            return $html . self::table($detail['events'], ['occurred_at' => 'Fecha', 'event_type' => 'Evento', 'previous_status' => 'Estado anterior', 'new_status' => 'Estado nuevo', 'actor_reference' => 'Actor', 'event_message' => 'Detalle'], $e) . '</section>';
        }
        if ($detail['type'] === 'sensor') {
            $html = '<section class="module-panel"><h2>Sensor ' . $e($r['sensor_code']) . ' · ' . $e($r['measurement_code']) . '</h2><p>Dispositivo: <a href="?view=relations&amp;device_id=' . (int) $r['device_id'] . '">' . $e($r['device_code'] . ' · ' . ($r['device_name'] ?? '')) . '</a> · Estado: ' . $e(UiText::value($r['status'])) . ' · Unidad: ' . $e($r['unit_symbol'] ?? '') . '</p><h3>Historial de lecturas</h3>';
            return $html . self::table($detail['readings'], ['observed_at' => 'Fecha observada', 'received_at' => 'Recibida', 'value_text' => 'Valor', 'quality_code' => 'Calidad'], $e) . '</section>';
        }
        $html = '<section class="module-panel"><h2>Dispositivo ' . $e($r['device_code']) . ' · ' . $e($r['device_name'] ?? '') . '</h2><p>Tipo: ' . $e($r['device_type']) . ' · Sucursal: ' . $e($r['branch_name']) . ' · Estado: ' . $e(UiText::value($r['status'])) . ' · Última actividad: ' . $e($r['last_seen_at'] ?? 'Sin actividad registrada') . '</p>'
            . '<h3>Sensores</h3>' . self::linkedTable($detail['sensors'], ['sensor_code' => 'Código', 'sensor_type' => 'Tipo', 'measurement_code' => 'Medición', 'unit_symbol' => 'Unidad', 'status' => 'Estado'], 'sensor_id', $e)
            . '<h3>Relaciones y asignaciones del dispositivo</h3>' . self::table($detail['assignments'], ['valid_from' => 'Desde', 'valid_to' => 'Hasta', 'branch_name' => 'Sucursal', 'asset_name' => 'Activo', 'location_code' => 'Ubicación'], $e)
            . '<h3>Eventos recientes</h3>' . self::table($detail['events'], ['occurred_at' => 'Fecha', 'event_type' => 'Evento', 'severity' => 'Severidad', 'message' => 'Mensaje'], $e)
            . '<h3>Lecturas recientes</h3>' . self::table($detail['readings'], ['observed_at' => 'Fecha', 'sensor_code' => 'Sensor', 'measurement_code' => 'Medición', 'value_text' => 'Valor', 'unit_symbol' => 'Unidad', 'quality_code' => 'Calidad'], $e);
        return $html . '</section>';
    }

    private static function table(array $rows, array $columns, callable $e): string
    {
        if ($rows === []) return '<p class="empty-state">No hay registros relacionados.</p>';
        $html = '<div class="table-wrap"><table><thead><tr>';
        foreach ($columns as $label) $html .= '<th>' . $e($label) . '</th>';
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($columns as $field => $_) $html .= '<td>' . $e($row[$field] ?? '') . '</td>';
            $html .= '</tr>';
        }
        return $html . '</tbody></table></div>';
    }

    private static function linkedTable(array $rows, array $columns, string $idField, callable $e): string
    {
        if ($rows === []) return '<p class="empty-state">No hay sensores asociados.</p>';
        $html = '<div class="table-wrap"><table><thead><tr>';
        foreach ($columns as $label) $html .= '<th>' . $e($label) . '</th>';
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($columns as $field => $_) {
                $value = $e($row[$field] ?? '');
                if ($field === array_key_first($columns)) $value = '<a href="?view=relations&amp;sensor_id=' . (int) $row[$idField] . '">' . $value . '</a>';
                $html .= '<td>' . $value . '</td>';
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
}
