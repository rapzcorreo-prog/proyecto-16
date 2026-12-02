<?php
declare(strict_types=1);

namespace App\Modules\M06_Audit\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Support\ValidationException;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M06_Audit\Services\AuditService;
use App\Presentation\Shared\Components\ModuleIdentity;
use App\Presentation\Shared\Components\UiText;
use App\Presentation\Shared\Views\BaseLayout;
use Throwable;

final readonly class AuditController
{
    public function __construct(private AuditService $audit, private AuthService $auth) {}

    public function handle(Request $request): Response
    {
        $context = $this->auth->companyContext();
        if ($context === null) {
            return new Response('', 303, ['Location' => '/access?next=%2Fmodules%2Fm6']);
        }
        if (!$context->allows('M06:audit:read')) {
            return $this->page('Acceso denegado', '<p class="error-message">No tiene permiso para consultar la auditoría.</p>', 403);
        }

        $e = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $companyId = $context->companyId;
        $branches = $this->audit->accessibleBranches($companyId, $context->userId);
        $branchIds = array_column($branches, 'id');
        try {
            $summary = $this->audit->dashboardSummary($companyId, $branchIds);
            $html = '<section class="module-summary"><p class="eyebrow">M06 · Auditoría</p><h2>Historial de actividad</h2><p>Eventos inmutables de la empresa activa, limitados a sucursales accesibles.</p></section><section class="metric-grid" aria-label="Indicadores de auditoría">';
            foreach ($summary as $label => $value) {
                $html .= '<article class="metric-card"><span>' . $e($label) . '</span><strong>' . $e($value) . '</strong></article>';
            }
            $html .= '</section>';

            $eventId = (int)($request->query['id'] ?? 0);
            if ($eventId > 0) {
                $event = $this->audit->find($eventId, $companyId, $branchIds);
                if ($event === null) {
                    return $this->page('Evento no encontrado', $html . '<section class="module-panel"><p class="empty-state">No existe un evento disponible para esta empresa y sus sucursales.</p><a class="button button-secondary" href="/modules/m6">Volver al historial</a></section>', 404);
                }
                $html .= $this->renderEvent($event, $companyId, $branchIds, $context->permissions);
                return $this->page('M06 · Evento de auditoría', $html);
            }

            $options = $this->audit->filterOptions($companyId, $branchIds);
            $html .= $this->renderFilters($request->query, $options, $branches, $e);
            $data = $this->audit->list($request->query, $companyId, $branchIds);
            $html .= '<section class="module-panel"><header class="panel-heading"><h2>Eventos de auditoría</h2></header>';
            if ($data['rows'] === []) {
                $html .= '<div class="empty-state"><h3>Sin eventos</h3><p>No hay registros para los filtros seleccionados.</p></div>';
            } else {
                $html .= '<div class="table-wrap"><table><thead><tr><th>Fecha y hora</th><th>Módulo</th><th>Actividad</th><th>Realizado por</th><th>Registro relacionado</th><th>Resultado</th><th></th></tr></thead><tbody>';
                foreach ($data['rows'] as $row) {
                    $actor = $row['actor_name'] !== null
                        ? $row['actor_name']
                        : ($row['actor_user_id'] === null ? 'Sistema' : 'Usuario no disponible');
                    $action = $this->actionLabel((string)$row['action_code']);
                    $activity = '<strong>' . $e($action) . '</strong>';
                    $summaryText = trim((string)($row['summary'] ?? ''));
                    if ($summaryText !== '' && !$this->containsTechnicalCode($summaryText) && !in_array($row['action_code'], ['ENTITY_CREATED', 'ENTITY_UPDATED'], true)) {
                        $activity .= '<br><small class="muted">' . $e($summaryText) . '</small>';
                    }
                    $module = ModuleIdentity::forCode((string)($row['module_code'] ?? ''));
                    $moduleLabel = is_array($module) ? $module['name'] : 'Actividad del sistema';
                    $entityLabel = $this->entityLabel((string)($row['entity_type'] ?? ''), (string)($row['module_code'] ?? ''));
                    $html .= '<tr><td>' . $e($this->formatTimestamp((string)$row['occurred_at'])) . '</td><td>' . $e($moduleLabel) . '</td><td>' . $activity . '</td><td>' . $e($actor) . '</td><td>' . $e($entityLabel) . '</td><td><span class="status-badge">' . $e((string)UiText::value($row['outcome'])) . '</span></td><td><a href="/modules/m6?id=' . $e($row['id']) . '">Ver detalle</a></td></tr>';
                }
                $html .= '</tbody></table></div><p class="table-count">' . $e($data['total']) . ' eventos · página ' . $e($data['page']) . ' de ' . $e($data['pages']) . '</p>';
                if ($data['pages'] > 1) {
                    $previous = http_build_query(array_merge($request->query, ['page' => max(1, $data['page'] - 1)]));
                    $next = http_build_query(array_merge($request->query, ['page' => min($data['pages'], $data['page'] + 1)]));
                    $html .= '<nav class="pagination"><a href="/modules/m6?' . $e($previous) . '">Anterior</a> · <a href="/modules/m6?' . $e($next) . '">Siguiente</a></nav>';
                }
            }
            return $this->page('M06 · Auditoría', $html . '</section>');
        } catch (ValidationException $exception) {
            return $this->page('Filtro no válido', '<section class="module-panel"><p class="error-message">' . $e($exception->getMessage()) . '</p><a class="button button-secondary" href="/modules/m6">Limpiar filtros</a></section>', 422);
        } catch (Throwable) {
            return $this->page('Sección no disponible', '<section class="module-panel"><p class="error-message">No se pudo consultar la bitácora.</p></section>', 500);
        }
    }

    private function renderFilters(array $filters, array $options, array $branches, callable $e): string
    {
        $html = '<section class="module-panel"><header class="panel-heading"><h2>Buscar y filtrar</h2></header><form class="filter-form" method="get" action="/modules/m6">';
        $html .= '<label>Usuario<select name="actor"><option value="">Todos los usuarios</option>';
        foreach ($options['actors'] as $actor) {
            $selected = (string)($filters['actor'] ?? '') === (string)$actor['id'] ? ' selected' : '';
            $html .= '<option value="' . $e($actor['id']) . '"' . $selected . '>' . $e($actor['display_name']) . '</option>';
        }
        $html .= '</select></label><label>Módulo<select name="module"><option value="">Todos los módulos</option>';
        foreach ($options['modules'] as $module) {
            $selected = ($filters['module'] ?? '') === $module ? ' selected' : '';
            $moduleIdentity = ModuleIdentity::forCode((string)$module);
            $moduleLabel = is_array($moduleIdentity) ? $moduleIdentity['name'] : 'Actividad del sistema';
            $html .= '<option value="' . $e($module) . '"' . $selected . '>' . $e($moduleLabel) . '</option>';
        }
        $html .= '</select></label><label>Acción<select name="action"><option value="">Todas las acciones</option>';
        foreach ($options['actions'] as $action) {
            $selected = ($filters['action'] ?? '') === $action ? ' selected' : '';
            $html .= '<option value="' . $e($action) . '"' . $selected . '>' . $e($this->actionLabel((string)$action)) . '</option>';
        }
        $html .= '</select></label><label>Sucursal accesible<select name="branch"><option value="">Todas las accesibles</option>';
        foreach ($branches as $branch) {
            $selected = (string)($filters['branch'] ?? '') === (string)$branch['id'] ? ' selected' : '';
            $html .= '<option value="' . $e($branch['id']) . '"' . $selected . '>' . $e($branch['branch_name']) . '</option>';
        }
        $html .= '</select></label><label>Desde<input type="date" name="from" value="' . $e($filters['from'] ?? '') . '"></label><label>Hasta<input type="date" name="to" value="' . $e($filters['to'] ?? '') . '"></label><label>Buscar entidad o texto<input type="search" name="q" value="' . $e($filters['q'] ?? '') . '"></label><label>Resultado<select name="outcome"><option value="">Todos</option>';
        foreach (['SUCCESS', 'FAILURE', 'DENIED'] as $outcome) {
            $selected = ($filters['outcome'] ?? '') === $outcome ? ' selected' : '';
            $html .= '<option value="' . $e($outcome) . '"' . $selected . '>' . $e((string)UiText::value($outcome)) . '</option>';
        }
        return $html . '</select></label><button class="button button-secondary">Aplicar filtros</button><a class="button button-secondary" href="/modules/m6">Limpiar</a></form></section>';
    }

    private function renderEvent(array $event, int $companyId, array $branchIds, array $permissions): string
    {
        $e = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $actor = $event['actor_name'] !== null
            ? $event['actor_name']
            : ($event['actor_user_id'] === null ? 'Sistema' : 'Usuario no disponible');
        $html = '<section class="module-panel audit-event-panel"><header class="panel-heading"><h2>Detalle del evento de auditoría</h2><a class="button button-secondary" href="/modules/m6">Volver al historial</a></header><dl class="audit-event-details">';
        $module = ModuleIdentity::forCode((string)($event['module_code'] ?? ''));
        $moduleLabel = is_array($module) ? $module['name'] : 'Actividad del sistema';
        foreach ([
            'Fecha y hora' => $this->formatTimestamp((string)$event['occurred_at']),
            'Actor' => $actor,
            'Módulo' => $moduleLabel,
            'Acción' => $this->actionLabel((string)$event['action_code']),
            'Registro relacionado' => $this->entityLabel((string)($event['entity_type'] ?? ''), (string)($event['module_code'] ?? '')),
            'Resultado' => UiText::value($event['outcome']),
            'Origen' => UiText::value($event['source']),
            'Resumen' => $this->eventSummary($event),
            'Sucursal' => $event['branch_id'] === null ? 'Toda la empresa' : 'Sucursal asignada',
        ] as $label => $value) {
            $html .= '<div><dt>' . $e($label) . '</dt><dd>' . $e($value) . '</dd></div>';
        }
        $html .= '</dl>';
        $target = $this->audit->safeRecordTarget((string)($event['entity_type'] ?? ''), (string)($event['entity_id'] ?? ''), $companyId, $branchIds);
        if ($target !== null && in_array($target['permission'], $permissions, true)) {
            $href = $target['path'] . '?' . http_build_query(['entity' => $target['entity'], 'action' => 'view', 'id' => $target['id']]);
            $html .= '<p><a class="button button-secondary" href="' . $e($href) . '">Abrir registro relacionado</a></p>';
        }
        $html .= '<h3>Cambios en el registro</h3>';
        if ($event['changes'] === []) {
            $html .= '<p class="empty-state">El esquema no contiene cambios de campo para este evento.</p>';
        } else {
            $html .= '<div class="table-wrap audit-change-table"><table><thead><tr><th>Dato</th><th>Valor anterior</th><th>Valor nuevo</th><th>Protección</th></tr></thead><tbody>';
            foreach ($event['changes'] as $change) {
                $fieldName = (string)$change['field_name'];
                $old = $this->formatChangeValue($change['old_value_json'], (int)$change['is_redacted'] === 1, $fieldName);
                $new = $this->formatChangeValue($change['new_value_json'], (int)$change['is_redacted'] === 1, $fieldName);
                $redaction = trim((string)($change['redaction_reason'] ?? ''));
                if ($redaction !== '' && $this->containsTechnicalCode($redaction)) {
                    $redaction = 'Dato protegido';
                } elseif ($redaction === '') {
                    $redaction = '—';
                } else {
                    $redaction = (string)UiText::value($redaction);
                }
                $html .= '<tr><td>' . $e($this->auditFieldLabel($fieldName)) . '</td><td>' . $e($old) . '</td><td>' . $e($new) . '</td><td>' . $e($redaction) . '</td></tr>';
            }
            $html .= '</tbody></table></div>';
        }
        return $html . '</section>';
    }

    private function actionLabel(string $action): string
    {
        return match ($action) {
            'ENTITY_CREATED' => 'Registro creado',
            'ENTITY_UPDATED' => 'Registro actualizado',
            'INVENTORY_DOCUMENT_POSTED' => 'Documento de inventario contabilizado',
            'COUNT_RECONCILED' => 'Conteo de inventario conciliado',
            'INITIAL_ADMIN_CREATED' => 'Administrador inicial creado',
            'AUTH_LOGIN_FAILURE' => 'Intento de acceso fallido',
            'AUTH_LOGIN_SUCCESS' => 'Inicio de sesión correcto',
            'AUTH_LOGOUT' => 'Cierre de sesión',
            'PASSWORD_RESET' => 'Contraseña restablecida',
            'USER_PERMISSIONS_UPDATED' => 'Permisos de usuario actualizados',
            'PDF_REPORT_GENERATED', 'PDF_COMPANY_REPORT_GENERATED' => 'Informe PDF generado',
            default => 'Actividad registrada',
        };
    }

    private function entityLabel(string $entityType, string $moduleCode): string
    {
        $entityType = trim($entityType);
        if ($entityType === '') {
            return 'Registro del sistema';
        }
        $knownEntities = [
            'inventory_document' => 'Documento de inventario',
            'inventory_count_session' => 'Sesión de conteo de inventario',
            'user_session' => 'Sesión de usuario',
            'password_reset_token' => 'Solicitud de restablecimiento de contraseña',
            'm17_pdf_log' => 'Registro de informe PDF',
        ];
        if (isset($knownEntities[$entityType])) {
            return $knownEntities[$entityType];
        }
        if (preg_match('/^m(\d{1,2})_(.+)$/i', $entityType, $matches) === 1) {
            $moduleCode = 'M' . str_pad($matches[1], 2, '0', STR_PAD_LEFT);
            $entityName = $matches[2];
        } else {
            $entityName = $entityType;
        }
        $label = $moduleCode . ' ' . ucwords(str_replace('_', ' ', $entityName));
        return UiText::label($label);
    }

    private function eventSummary(array $event): string
    {
        $entity = lcfirst($this->entityLabel(
            (string)($event['entity_type'] ?? ''),
            (string)($event['module_code'] ?? ''),
        ));
        $action = (string)($event['action_code'] ?? '');
        $summary = trim((string)($event['summary'] ?? ''));
        if ($summary !== '' && !$this->containsTechnicalCode($summary)) {
            return $summary;
        }
        return match ($action) {
            'ENTITY_CREATED' => 'Se registró ' . $entity,
            'ENTITY_UPDATED' => 'Se actualizaron los datos de ' . $entity,
            'PDF_REPORT_GENERATED', 'PDF_COMPANY_REPORT_GENERATED' => 'Se generó un informe PDF',
            default => $this->actionLabel($action) . ' en ' . $entity,
        };
    }

    private function containsTechnicalCode(string $text): bool
    {
        return preg_match('/\b(?:m\d{2}|m\d{1,2}_[a-z0-9_]+|[A-Z][A-Z0-9]*_[A-Z0-9_]+)\b|[{}\[\]]/i', $text) === 1;
    }

    private function formatTimestamp(string $timestamp): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $timestamp);
        return $date === false ? $timestamp : $date->format('d/m/Y H:i');
    }

    private function auditFieldLabel(string $fieldName): string
    {
        $labels = [
            'financial_document_id' => 'Documento financiero',
            'company_id' => 'Empresa',
            'expense_category_id' => 'Categoría de gasto',
            'cost_center_id' => 'Centro de costo',
            'line_number' => 'Número de línea',
            'description' => 'Descripción',
            'quantity' => 'Cantidad',
            'unit_amount_minor' => 'Importe unitario',
            'amount_minor' => 'Importe',
        ];
        return $labels[$fieldName] ?? UiText::label(ucwords(str_replace(['_', '-'], ' ', $fieldName)));
    }

    private function formatChangeValue(?string $value, bool $redacted, string $fieldName): string
    {
        if ($redacted) {
            return 'Dato protegido';
        }
        if ($value === null) {
            return '—';
        }
        $decoded = json_decode($value, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->humanReadableChangeValue(trim($value), $fieldName);
        }
        if (is_array($decoded)) {
            return $decoded === [] ? 'Sin información' : count($decoded) . ' datos registrados';
        }
        if (is_bool($decoded)) {
            return $decoded ? 'Sí' : 'No';
        }
        if ($decoded === null) {
            return 'Sin información';
        }
        if (is_int($decoded) || is_float($decoded)) {
            return preg_match('/(^|_)id$/i', $fieldName) === 1 ? 'Registro relacionado' : (string)$decoded;
        }
        return $this->humanReadableChangeValue((string)$decoded, $fieldName);
    }

    private function humanReadableChangeValue(string $value, string $fieldName): string
    {
        if ($value === '') {
            return '—';
        }
        if (preg_match('/(^|_)id$/i', $fieldName) === 1 && ctype_digit($value)) {
            return 'Registro relacionado';
        }
        if ($this->containsTechnicalCode($value) || preg_match('/^[A-Z][A-Z0-9_]{2,}$/', $value) === 1) {
            $translated = (string)UiText::value($value);
            return $translated !== $value ? $translated : 'Información registrada';
        }
        return (string)UiText::value($value);
    }

    private function page(string $title, string $html, int $status = 200): Response
    {
        return new Response(BaseLayout::render($title, $html, '/modules/m6', $this->auth->currentIdentity()), $status);
    }
}
