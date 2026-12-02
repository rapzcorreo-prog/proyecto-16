<?php
declare(strict_types=1);

namespace App\Http;

use App\Config\EnvironmentConfig;
use App\Modules\RetailModuleService;
use App\Core\Support\ValidationException;
use App\Logging\Logger;
use InvalidArgumentException;
use Throwable;

final readonly class RetailModuleController
{
    public function __construct(
        private RetailModuleService $modules,
        private EnvironmentConfig $configuration,
        private Logger $logger,
    ) {
    }

    public function handle(string $module, Request $request): Response
    {
        try {
            return $this->dispatch($module, $request);
        } catch (ValidationException|InvalidArgumentException $exception) {
            return $this->page(
                $module,
                'Solicitud no válida',
                $this->notice($exception->getMessage()),
                422,
            );
        }
    }

    private function dispatch(string $module, Request $request): Response
    {
        $definitions = $this->modules->entities($module);
        if ($request->method === 'POST') {
            return $this->submit($module, $request, $definitions);
        }

        $entity = $this->requestString($request->query, 'entity');
        if ($entity === '') {
            return $this->overview($module, $definitions);
        }
        if (!isset($definitions[$entity])) {
            return $this->page($module, 'Sección no disponible', $this->notice('La sección solicitada no existe.'), 404);
        }

        $action = $this->requestString($request->query, 'action');
        if (in_array($action, ['new', 'edit'], true)) {
            $record = null;
            if ($action === 'edit') {
                $id = $this->queryId($request->query['id'] ?? null);
                $record = $this->modules->find($entity, $id);
                if ($record === null) {
                    return $this->page($module, 'Registro no encontrado', $this->notice('El registro solicitado no existe.'), 404);
                }
            }
            return $this->formPage($module, $entity, $record, $request);
        }
        if ($action === 'view') {
            $id = $this->queryId($request->query['id'] ?? null);
            $record = $this->modules->find($entity, $id);
            if ($record === null) {
                return $this->page($module, 'Registro no encontrado', $this->notice('El registro solicitado no existe.'), 404);
            }
            return $this->detailPage($module, $entity, $record, $request);
        }

        return $this->listPage($module, $entity, $request);
    }

    private function submit(string $module, Request $request, array $definitions): Response
    {
        if (!$this->localDemoAllowed($request)) {
            return $this->page(
                $module,
                'Escritura deshabilitada',
                $this->notice('Las operaciones de escritura solo están habilitadas en desarrollo y desde localhost. No hay autenticación del Módulo 5.'),
                403,
            );
        }
        if (!CsrfToken::verify($request->form['csrf_token'] ?? null)) {
            return $this->page($module, 'Solicitud no válida', $this->notice('La protección CSRF rechazó la solicitud. Recargue el formulario.'), 403);
        }

        $entity = $this->requestString($request->form, 'entity');
        if (!isset($definitions[$entity])) {
            return $this->page($module, 'Sección no disponible', $this->notice('La sección solicitada no existe.'), 404);
        }
        try {
            $id = isset($request->form['id']) && $request->form['id'] !== ''
                ? $this->queryId($request->form['id'])
                : null;
        } catch (InvalidArgumentException) {
            return $this->page($module, 'Solicitud no válida', $this->notice('El identificador no es válido.'), 422);
        }
        $action = $this->requestString($request->form, 'action');

        try {
            if ($action === 'module_status' && $entity === 'module_registry') {
                $this->modules->setModuleStatus(
                    $this->requestString($request->form, 'module_code'),
                    $this->requestString($request->form, 'implementation_status'),
                );
            } elseif ($action === 'save') {
                $id = $this->modules->save($entity, $request->form, $id);
            } elseif ($action === 'issue_number' && $entity === 'document_sequences' && $id !== null) {
                $number = $this->modules->issueDocumentNumber($id);
                return new Response('', 303, [
                    'Location' => '/modules/' . $module . '?entity=document_sequences&action=view&id=' . $id
                        . '&issued=' . rawurlencode($number),
                ]);
            } elseif ($action === 'archive' && $id !== null) {
                $this->modules->archive($entity, $id);
            } elseif ($action === 'transition' && $id !== null) {
                $this->modules->transition(
                    $entity,
                    $id,
                    $this->requestString($request->form, 'transition'),
                    trim($this->requestString($request->form, 'notes')),
                    trim($this->requestString($request->form, 'assigned_to_reference')) ?: null,
                );
            } elseif ($action === 'evaluate' && $entity === 'monitoring_rules' && $id !== null) {
                $processInstanceValue = trim($this->requestString($request->form, 'process_instance_id'));
                $processInstanceId = null;
                if ($processInstanceValue !== '') {
                    $processInstanceId = filter_var(
                        $processInstanceValue,
                        FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 1]],
                    );
                    if ($processInstanceId === false) {
                        throw new ValidationException('El identificador de ejecución no es válido.');
                    }
                }
                $alertId = $this->modules->evaluateRule(
                    $id,
                    trim($this->requestString($request->form, 'observed_value')),
                    trim($this->requestString($request->form, 'source_reference')) ?: null,
                    $processInstanceId,
                );
                $result = $alertId === null ? 'clear' : 'alert';
                return new Response('', 303, [
                    'Location' => '/modules/' . $module . '?entity=monitoring_rules&action=view&id=' . $id
                        . '&evaluated=' . $result,
                ]);
            } else {
                throw new ValidationException('La acción solicitada no está disponible.');
            }
            return new Response('', 303, [
                'Location' => '/modules/' . $module . '?entity=' . rawurlencode($entity) . '&saved=1',
            ]);
        } catch (ValidationException $exception) {
            $record = $action === 'save' ? $request->form : null;
            return $this->formPage($module, $entity, $record, $request, $exception->getMessage(), $id, 422);
        } catch (Throwable $exception) {
            $this->logger->error('modules', 'Una operación de módulo terminó con error.', [
                'module' => $module,
                'entity' => $entity,
                'exception' => $exception::class,
            ]);
            return $this->page(
                $module,
                'No se pudo guardar',
                $this->notice('La operación no pudo completarse. Verifique los datos y las relaciones, y vuelva a intentarlo.'),
                500,
            );
        }
    }

    private function overview(string $module, array $definitions): Response
    {
        $titles = [
            'm1' => 'Módulo 1 · Core y Configuración Central',
            'm2' => 'Módulo 2 · Operaciones y Procesos de Negocio',
            'm3' => 'Módulo 3 · Telemetría y Monitoreo',
        ];
        $cards = '';
        foreach ($this->modules->summary()[$module] as $label => $value) {
            $cards .= '<article class="metric-card"><span>' . $this->e($label) . '</span><strong>'
                . $this->e((string) $value) . '</strong></article>';
        }
        $content = '<section class="page-intro"><p class="eyebrow">Sistema 16 / ' . strtoupper($module) . '</p>'
            . '<p>Indicadores calculados directamente desde SQLite. No se muestran datos de demostración como actividad real.</p></section>'
            . '<section class="metric-grid" aria-label="Indicadores">' . $cards . '</section>'
            . $this->entityNavigation($module, $definitions)
            . $this->moduleCaveat($module);
        if ($module === 'm1') {
            $content .= '<p class="notice">Las secuencias documentales se consultan sin consumir números. El registro no habilita módulos incompletos.</p>';
        }
        return $this->page($module, $titles[$module], $content);
    }

    private function listPage(string $module, string $entity, Request $request): Response
    {
        $query = $request->query;
        $definition = $this->modules->entity($entity);
        $listing = $this->modules->list($entity, $query);
        $filters = '';
        foreach ($definition['filters'] as $name => $values) {
            $filters .= '<label>' . $this->e($name) . '<select name="' . $this->e($name) . '"><option value="">Todos</option>';
            foreach ($values as $value) {
                $selected = (string) ($query[$name] ?? '') === $value ? ' selected' : '';
                $filters .= '<option value="' . $this->e($value) . '"' . $selected . '>' . $this->e($value) . '</option>';
            }
            $filters .= '</select></label>';
        }
        foreach ($definition['referenceFilters'] ?? [] as $name => [$reference, $label]) {
            $filters .= '<label>' . $this->e($label) . '<select name="' . $this->e($name)
                . '"><option value="">Todas</option>';
            foreach ($this->modules->options($reference) as $option) {
                $selected = (string) ($query[$name] ?? '') === (string) $option['id'] ? ' selected' : '';
                $filters .= '<option value="' . (int) $option['id'] . '"' . $selected . '>'
                    . $this->e((string) $option['label']) . '</option>';
            }
            $filters .= '</select></label>';
        }
        foreach (['from' => 'Desde', 'to' => 'Hasta'] as $key => $label) {
            if (isset($definition['dateFilter'][$key])) {
                $filters .= '<label>' . $label . '<input type="date" name="' . $key . '" value="'
                    . $this->e((string) ($query[$key] ?? '')) . '"></label>';
            }
        }

        $content = '<div class="section-heading"><div><p class="eyebrow">Inventario y seguimiento</p><h2>'
            . $this->e($definition['title']) . '</h2></div>';
        if (!($definition['readOnly'] ?? false)) {
            $content .= '<a class="button button-primary" href="/modules/' . $module . '?entity='
                . rawurlencode($entity) . '&amp;action=new">Nuevo registro</a>';
        }
        $content .= '</div><form class="filter-form" method="get" action="/modules/' . $module . '">'
            . '<input type="hidden" name="entity" value="' . $this->e($entity) . '">'
            . '<label>Buscar<input name="q" value="' . $this->e((string) ($query['q'] ?? '')) . '" maxlength="120"></label>'
            . $filters . '<button class="button" type="submit">Filtrar</button></form>';
        if (($query['saved'] ?? '') === '1') {
            $content .= '<p class="success-message" role="status">Cambios guardados.</p>';
        }
        if ($entity === 'monitoring_alerts') {
            $content .= '<p class="notice">Integración de sensores pendiente — Módulo 13. Las alertas que se creen aquí quedan identificadas como manuales; no son lecturas en vivo.</p>';
        }
        if ($entity === 'process_tasks') {
            $content .= '<p class="notice">La asignación es una referencia textual pendiente de vinculación con usuarios del Módulo 5.</p>';
        }

        $content .= '<div class="table-wrap"><table><thead><tr>';
        foreach ($definition['columns'] as $label) {
            $content .= '<th scope="col">' . $this->e($label) . '</th>';
        }
        $content .= '<th scope="col">Acciones</th></tr></thead><tbody>';
        if ($listing['rows'] === []) {
            $content .= '<tr><td class="empty-state" colspan="' . (count($definition['columns']) + 1)
                . '">No hay registros que coincidan. Puede crear uno si la sección admite escritura.</td></tr>';
        }
        foreach ($listing['rows'] as $row) {
            $content .= '<tr>';
            foreach ($definition['columns'] as $column => $label) {
                $displayValue = $column === 'value_text' && (int) ($row['is_secret'] ?? 0) === 1
                    ? '••••••••'
                    : $this->displayValue($column, $row[$column] ?? null);
                $content .= '<td>' . $this->e($displayValue) . '</td>';
            }
            $content .= '<td class="row-actions">';
            $keyColumn = isset($row['id']) ? 'id' : (isset($row['module_code']) ? 'module_code' : null);
            if ($keyColumn === 'id') {
                $content .= '<a href="/modules/' . $module . '?entity=' . rawurlencode($entity)
                    . '&amp;action=view&amp;id=' . (int) $row['id'] . '">Ver</a>';
                if (!($definition['readOnly'] ?? false)) {
                    $content .= ' <a href="/modules/' . $module . '?entity=' . rawurlencode($entity)
                        . '&amp;action=edit&amp;id=' . (int) $row['id'] . '">Editar</a>';
                }
                if (isset($definition['archive']) && $this->localDemoAllowed($request)) {
                    $content .= $this->archiveForm($module, $entity, (int) $row['id']);
                }
            } elseif ($keyColumn === 'module_code') {
                if ($this->localDemoAllowed($request)) {
                    $content .= '<form class="inline-form module-status-form" method="post" action="/modules/'
                        . $module . '"><input type="hidden" name="csrf_token" value="'
                        . $this->e(CsrfToken::get()) . '"><input type="hidden" name="entity" value="module_registry">'
                        . '<input type="hidden" name="action" value="module_status"><input type="hidden" name="module_code" value="'
                        . $this->e((string) $row['module_code']) . '"><select name="implementation_status" aria-label="Estado de '
                        . $this->e((string) $row['module_code']) . '">';
                    foreach (['PLANNED', 'IN_PROGRESS', 'BLOCKED', 'DISABLED'] as $status) {
                        $selected = (string) $row['implementation_status'] === $status ? ' selected' : '';
                        $content .= '<option value="' . $status . '"' . $selected . '>' . $status . '</option>';
                    }
                    $content .= '</select><button class="link-button" type="submit">Guardar estado</button></form>';
                } else {
                    $content .= '<span class="muted">Solo lectura</span>';
                }
            }
            $content .= '</td></tr>';
        }
        $content .= '</tbody></table></div>'
            . '<p class="result-count">' . $listing['total'] . ' registro(s) · página ' . $listing['page']
            . ' de ' . $listing['pages'] . '</p>'
            . $this->pagination($module, $entity, $query, $listing['page'], $listing['pages']);
        return $this->page($module, $definition['title'], $content);
    }

    private function formPage(
        string $module,
        string $entity,
        ?array $record,
        Request $request,
        ?string $error = null,
        ?int $id = null,
        int $status = 200,
    ): Response {
        $definition = $this->modules->entity($entity);
        if (($definition['readOnly'] ?? false) || $definition['fields'] === []) {
            return $this->page($module, $definition['title'], $this->notice('Esta sección es de solo lectura.'), 403);
        }
        if (!$this->localDemoAllowed($request)) {
            return $this->page(
                $module,
                'Escritura deshabilitada',
                $this->notice('Los formularios de escritura solo están disponibles en desarrollo y desde localhost.'),
                403,
            );
        }
        $context = array_merge($record ?? [], $request->query, $request->form);
        $fields = '';
        foreach ($definition['fields'] as $name => $field) {
            [$label, $type, $required] = $field;
            $default = $field[3] ?? '';
            $value = $record[$name] ?? $record[strtolower($name)] ?? $default;
            $maskedSetting = $entity === 'settings' && $name === 'value_text' && $record !== null
                && (int) ($record['is_secret'] ?? 0) === 1;
            if ($maskedSetting) {
                $label = 'Valor nuevo (vacío conserva el valor guardado)';
                $value = '';
            }
            if (isset($request->form[$name])) {
                $value = $request->form[$name];
            }
            if (is_array($value)) {
                $value = '';
            }
            $fields .= '<label class="form-field">' . $this->e($label);
            if (str_starts_with($type, 'enum:')) {
                $fields .= '<select name="' . $this->e($name) . '"' . ($required ? ' required' : '') . '>';
                foreach (explode('|', substr($type, 5)) as $option) {
                    $selected = (string) $value === $option ? ' selected' : '';
                    $fields .= '<option value="' . $this->e($option) . '"' . $selected . '>' . $this->e($option) . '</option>';
                }
                $fields .= '</select>';
            } elseif (str_starts_with($type, 'ref:')) {
                $lookup = substr($type, 4);
                $fields .= '<select name="' . $this->e($name) . '"' . ($required ? ' required' : '') . '>'
                    . '<option value="">Seleccione…</option>';
                foreach ($this->modules->options($lookup, $context) as $option) {
                    $selected = (string) $value === (string) $option['id'] ? ' selected' : '';
                    $fields .= '<option value="' . (int) $option['id'] . '"' . $selected . '>'
                        . $this->e((string) $option['label']) . '</option>';
                }
                $fields .= '</select>';
            } elseif ($type === 'bool') {
                $fields .= '<select name="' . $this->e($name) . '"><option value="1"'
                    . ((string) $value === '1' ? ' selected' : '') . '>Sí</option><option value="0"'
                    . ((string) $value !== '1' ? ' selected' : '') . '>No</option></select>';
            } elseif ($type === 'json' || $name === 'description' || $name === 'message' || $name === 'instructions') {
                $fields .= '<textarea name="' . $this->e($name) . '" rows="3"'
                    . ($required ? ' required' : '') . '>' . $this->e((string) $value) . '</textarea>';
            } else {
                $inputType = match ($type) {
                    'email' => 'email',
                    'integer', 'decimal' => 'number',
                    'datetime' => 'datetime-local',
                    default => 'text',
                };
                $step = $type === 'decimal' ? ' step="any"' : ($type === 'integer' ? ' step="1"' : '');
                $inputValue = $type === 'datetime' ? str_replace(' ', 'T', substr((string) $value, 0, 16)) : (string) $value;
                $fields .= '<input type="' . $inputType . '" name="' . $this->e($name) . '" value="'
                    . $this->e($inputValue) . '"' . $step . ($required ? ' required' : '') . ' maxlength="500">';
            }
            $fields .= '</label>';
        }
        $title = $record === null ? 'Nuevo · ' . $definition['title'] : 'Editar · ' . $definition['title'];
        $content = '<p><a href="/modules/' . $module . '?entity=' . rawurlencode($entity) . '">← Volver al listado</a></p>';
        if ($error !== null) {
            $content .= '<p class="error-message" role="alert">' . $this->e($error) . '</p>';
        }
        $content .= '<form class="record-form" method="post" action="/modules/' . $module . '">'
            . '<input type="hidden" name="csrf_token" value="' . $this->e(CsrfToken::get()) . '">'
            . '<input type="hidden" name="entity" value="' . $this->e($entity) . '">'
            . '<input type="hidden" name="action" value="save">';
        if ($id !== null) {
            $content .= '<input type="hidden" name="id" value="' . $id . '">';
        }
        $content .= '<div class="form-grid">' . $fields . '</div><div class="form-actions">'
            . '<button class="button button-primary" type="submit">Guardar</button>'
            . '<a class="button button-secondary" href="/modules/' . $module . '?entity=' . rawurlencode($entity) . '">Cancelar</a>'
            . '</div></form>';
        if ($entity === 'process_tasks') {
            $content .= '<p class="notice">Las personas asignadas se registran solo como referencia textual; autenticación y usuarios corresponden a Módulo 5.</p>';
        }
        if ($entity === 'monitoring_alerts') {
            $content .= '<p class="notice">El origen se fija como MANUAL y se registra el evento TRIGGERED en la misma transacción. No representa telemetría real.</p>';
        }
        return $this->page($module, $title, $content, $status);
    }

    private function detailPage(string $module, string $entity, array $record, Request $request): Response
    {
        $definition = $this->modules->entity($entity);
        $content = '<p><a href="/modules/' . $module . '?entity=' . rawurlencode($entity) . '">← Volver al listado</a></p>'
            . '<dl class="detail-grid">';
        foreach ($record as $column => $value) {
            $displayValue = $entity === 'settings' && $column === 'value_text'
                && (int) ($record['is_secret'] ?? 0) === 1
                ? '••••••••'
                : $this->displayValue($column, $value);
            $content .= '<dt>' . $this->e($column) . '</dt><dd>' . $this->e($displayValue) . '</dd>';
        }
        $content .= '</dl>';
        if (!($definition['readOnly'] ?? false) && !isset($definition['archive'])) {
            $content .= '<a class="button button-secondary" href="/modules/' . $module . '?entity=' . rawurlencode($entity)
                . '&amp;action=edit&amp;id=' . (int) ($record['id'] ?? 0) . '">Editar</a>';
        }
        if ($entity === 'process_tasks') {
            $content .= '<p class="notice">Asignación de usuario pendiente de Módulo 5.</p>';
            $content .= $this->transitionPanel($module, $entity, (int) $record['id'], $this->taskActions((string) $record['status']), $request);
            $content .= $this->relatedTimeline($module, 'task_history', 'task_id', (int) $record['id']);
        } elseif ($entity === 'process_instances') {
            $content .= $this->transitionPanel($module, $entity, (int) $record['id'], $this->instanceActions((string) $record['status']), $request);
        } elseif ($entity === 'monitoring_alerts') {
            $content .= '<p class="notice">Origen: ' . $this->e((string) $record['source_type'])
                . '. Integración de sensores pendiente — Módulo 13.</p>';
            $content .= $this->transitionPanel($module, $entity, (int) $record['id'], $this->alertActions((string) $record['status']), $request);
            $content .= $this->relatedTimeline($module, 'alert_events', 'alert_id', (int) $record['id']);
        } elseif ($entity === 'monitoring_rules') {
            if (($request->query['evaluated'] ?? '') === 'alert') {
                $content .= '<p class="success-message" role="status">La evaluación generó o consolidó una alerta manual.</p>';
            } elseif (($request->query['evaluated'] ?? '') === 'clear') {
                $content .= '<p class="success-message" role="status">El valor evaluado no supera los umbrales configurados.</p>';
            }
            $content .= $this->ruleEvaluationPanel($module, (int) $record['id'], $request);
        } elseif ($entity === 'document_sequences') {
            $issuedNumber = $this->requestString($request->query, 'issued');
            if ($issuedNumber !== '') {
                $content .= '<p class="success-message" role="status">Número reservado: <strong>'
                    . $this->e($issuedNumber) . '</strong></p>';
            }
            $content .= $this->sequenceIssuePanel($module, (int) $record['id'], $request);
        }
        return $this->page($module, $definition['title'] . ' · Detalle', $content);
    }

    private function relatedTimeline(string $module, string $entity, string $filter, int $id): string
    {
        $definition = $this->modules->entity($entity);
        $items = $this->modules->list($entity, [$filter => (string) $id]);
        $html = '<section class="timeline"><h2>' . $this->e($definition['title']) . '</h2>';
        if ($items['rows'] === []) {
            return $html . '<p class="empty-state">Todavía no hay eventos registrados.</p></section>';
        }
        $html .= '<ol>';
        foreach ($items['rows'] as $row) {
            $html .= '<li><strong>' . $this->e((string) $row['event_type']) . '</strong><time>'
                . $this->e((string) ($row['occurred_at'] ?? '')) . '</time><p>'
                . $this->e((string) ($row['event_message'] ?? $row['notes'] ?? '')) . '</p></li>';
        }
        return $html . '</ol></section>';
    }

    private function transitionPanel(string $module, string $entity, int $id, array $actions, Request $request): string
    {
        if ($actions === [] || !$this->localDemoAllowed($request)) {
            return '';
        }
        $html = '<section class="action-panel"><h2>Acciones disponibles</h2><form method="post" action="/modules/' . $module . '">'
            . '<input type="hidden" name="csrf_token" value="' . $this->e(CsrfToken::get()) . '">'
            . '<input type="hidden" name="entity" value="' . $this->e($entity) . '">'
            . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="action" value="transition">';
        if ($entity === 'process_tasks' && in_array('assign', array_keys($actions), true)) {
            $html .= '<label>Referencia textual de asignación (Módulo 5 pendiente)'
                . '<input name="assigned_to_reference" maxlength="255" placeholder="Ej.: operador-turno-a"></label>';
        }
        if ($entity !== 'process_instances') {
            $html .= '<label>Nota del evento (opcional)<input name="notes" maxlength="500"></label>';
        }
        $html .= '<div class="form-actions">';
        foreach ($actions as $action => $label) {
            $html .= '<button class="button button-secondary" type="submit" name="transition" value="'
                . $this->e($action) . '">' . $this->e($label) . '</button>';
        }
        return $html . '</div></form></section>';
    }

    private function ruleEvaluationPanel(string $module, int $id, Request $request): string
    {
        if (!$this->localDemoAllowed($request)) {
            return '<p class="notice">La evaluación manual solo está disponible en el entorno local de demostración.</p>';
        }
        return '<section class="action-panel"><h2>Evaluar un valor manual</h2>'
            . '<p>Esta entrada usa la regla configurada y queda etiquetada como MANUAL; no procede de sensores reales.</p>'
            . '<form method="post" action="/modules/' . $module . '">'
            . '<input type="hidden" name="csrf_token" value="' . $this->e(CsrfToken::get()) . '">'
            . '<input type="hidden" name="entity" value="monitoring_rules">'
            . '<input type="hidden" name="id" value="' . $id . '">'
            . '<input type="hidden" name="action" value="evaluate">'
            . '<div class="form-grid"><label class="form-field">Valor observado'
            . '<input type="number" name="observed_value" step="any" required></label>'
            . '<label class="form-field">Referencia de origen (opcional)'
            . '<input name="source_reference" maxlength="255"></label>'
            . '<label class="form-field">ID de ejecución M2 (opcional)'
            . '<input type="number" name="process_instance_id" min="1" step="1"></label></div>'
            . '<div class="form-actions"><button class="button button-primary" type="submit">Evaluar regla</button></div>'
            . '</form></section>';
    }

    private function sequenceIssuePanel(string $module, int $id, Request $request): string
    {
        if (!$this->localDemoAllowed($request)) {
            return '<p class="notice">La reserva de números solo está disponible en el entorno local de demostración.</p>';
        }
        return '<section class="action-panel"><h2>Reservar siguiente número</h2>'
            . '<p>La reserva consume el siguiente consecutivo dentro de una transacción SQLite.</p>'
            . '<form method="post" action="/modules/' . $module . '">'
            . '<input type="hidden" name="csrf_token" value="' . $this->e(CsrfToken::get()) . '">'
            . '<input type="hidden" name="entity" value="document_sequences">'
            . '<input type="hidden" name="id" value="' . $id . '">'
            . '<input type="hidden" name="action" value="issue_number">'
            . '<button class="button button-primary" type="submit">Reservar consecutivo</button>'
            . '</form></section>';
    }

    private function taskActions(string $status): array
    {
        return match ($status) {
            'PENDING' => ['assign' => 'Asignar referencia', 'start' => 'Iniciar', 'block' => 'Bloquear', 'cancel' => 'Cancelar'],
            'ASSIGNED' => ['start' => 'Iniciar', 'block' => 'Bloquear', 'cancel' => 'Cancelar'],
            'IN_PROGRESS' => ['block' => 'Bloquear', 'complete' => 'Completar', 'cancel' => 'Cancelar'],
            'BLOCKED' => ['start' => 'Reanudar', 'cancel' => 'Cancelar'],
            'COMPLETED', 'CANCELLED' => ['reopen' => 'Reabrir'],
            default => [],
        };
    }

    private function instanceActions(string $status): array
    {
        return match ($status) {
            'PENDING' => ['start' => 'Iniciar', 'cancel' => 'Cancelar'],
            'IN_PROGRESS' => ['pause' => 'Pausar', 'complete' => 'Completar', 'cancel' => 'Cancelar', 'fail' => 'Marcar fallida'],
            'PAUSED' => ['start' => 'Reanudar', 'cancel' => 'Cancelar'],
            'COMPLETED', 'CANCELLED', 'FAILED' => ['reopen' => 'Reabrir'],
            default => [],
        };
    }

    private function alertActions(string $status): array
    {
        return match ($status) {
            'OPEN' => ['acknowledge' => 'Reconocer', 'resolve' => 'Resolver'],
            'ACKNOWLEDGED' => ['resolve' => 'Resolver'],
            'RESOLVED' => ['close' => 'Cerrar', 'reopen' => 'Reabrir'],
            'CLOSED' => ['reopen' => 'Reabrir'],
            default => [],
        };
    }

    private function archiveForm(string $module, string $entity, int $id): string
    {
        return '<form class="inline-form" method="post" action="/modules/' . $module
            . '" data-confirm="¿Desactivar este registro?">'
            . '<input type="hidden" name="csrf_token" value="' . $this->e(CsrfToken::get()) . '">'
            . '<input type="hidden" name="entity" value="' . $this->e($entity) . '">'
            . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="action" value="archive">'
            . '<button class="link-button" type="submit">Desactivar</button></form>';
    }

    private function entityNavigation(string $module, array $definitions): string
    {
        $html = '<section class="entity-grid" aria-label="Secciones del módulo">';
        foreach ($definitions as $key => $definition) {
            $mode = ($definition['readOnly'] ?? false) ? 'Consulta' : 'Gestión';
            $html .= '<a class="entity-card" href="/modules/' . $module . '?entity=' . rawurlencode($key) . '">'
                . '<span class="entity-kicker">' . $this->e($mode) . '</span><strong>'
                . $this->e($definition['title']) . '</strong><span>Ver registros y detalles →</span></a>';
        }
        return $html . '</section>';
    }

    private function moduleCaveat(string $module): string
    {
        return match ($module) {
            'm2' => '<p class="notice">Los usuarios y roles pertenecen al Módulo 5. Las asignaciones son referencias textuales; no se crean cuentas ni permisos.</p>',
            'm3' => '<p class="notice">Integración de sensores pendiente — Módulo 13. No hay lecturas de sensores en vivo; las alertas manuales se etiquetan explícitamente.</p>',
            default => '',
        };
    }

    private function pagination(string $module, string $entity, array $query, int $page, int $pages): string
    {
        if ($pages <= 1) {
            return '';
        }
        $links = '<nav class="pagination" aria-label="Paginación">';
        foreach (array_unique([1, max(1, $page - 1), min($pages, $page + 1), $pages]) as $number) {
            $params = array_merge($query, ['entity' => $entity, 'page' => $number]);
            $links .= '<a' . ($number === $page ? ' aria-current="page"' : '') . ' href="/modules/' . $module . '?'
                . $this->e(http_build_query($params)) . '">' . $number . '</a>';
        }
        return $links . '</nav>';
    }

    private function page(string $module, string $title, string $content, int $status = 200): Response
    {
        return new Response(
            BaseLayout::render($title, $content, '/modules/' . $module),
            $status,
        );
    }

    private function notice(string $message): string
    {
        return '<p class="notice" role="status">' . $this->e($message) . '</p>';
    }

    private function displayValue(string $key, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        if (in_array($key, ['is_enabled', 'is_active', 'is_secret', 'is_required'], true)) {
            return (int) $value === 1 ? 'Sí' : 'No';
        }
        return (string) $value;
    }

    private function localDemoAllowed(Request $request): bool
    {
        if ($this->configuration->environment !== 'development') {
            return false;
        }
        $hostValue = $request->server['HTTP_HOST'] ?? $request->server['SERVER_NAME'] ?? '';
        $host = is_scalar($hostValue) ? strtolower((string) $hostValue) : '';
        $parsed = parse_url('http://' . $host, PHP_URL_HOST);
        $hostName = is_string($parsed) ? trim($parsed, '[]') : '';
        $remoteValue = $request->server['REMOTE_ADDR'] ?? '';
        $remoteAddress = is_scalar($remoteValue) ? (string) $remoteValue : '';
        return in_array($hostName, ['localhost', '127.0.0.1', '::1'], true)
            && in_array($remoteAddress, ['127.0.0.1', '::1'], true);
    }

    private function requestString(array $values, string $key): string
    {
        $value = $values[$key] ?? '';
        if (!is_scalar($value)) {
            throw new ValidationException('Uno de los campos enviados no es válido.');
        }
        return (string) $value;
    }

    private function queryId(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new InvalidArgumentException('El identificador no es válido.');
        }
        return $id;
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
