<?php
declare(strict_types=1);

namespace App\Presentation\Shared\Components;

use App\Core\Security\CsrfToken;

final class RecordPage
{
    public static function renderNavigation(
        string $module,
        string $title,
        string $path,
        array $entities,
        string $entity,
        array $query = [],
        array $navigationGroups = [],
    ): string {
        $e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $query = $query !== [] ? $query : $_GET;
        $html = '<section class="module-summary"><p class="eyebrow">' . $e(UiText::label($module)) . '</p><h2>' . $e(UiText::label($title)) . '</h2><nav class="entity-nav" aria-label="Secciones">';
        if ($navigationGroups !== []) {
            $section = (string) ($query['section'] ?? '');
            if ($section === '') {
                foreach ($navigationGroups as $key => $group) {
                    if (in_array($entity, $group['entities'] ?? [], true)
                        || in_array($entity, $group['relatedEntities'] ?? [], true)) {
                        $section = (string) $key;
                        break;
                    }
                }
            }
            foreach ($navigationGroups as $key => $group) {
                $active = (string) $key === $section;
                $target = (string) ($group['defaultEntity'] ?? '');
                $html .= '<a class="entity-nav-link' . ($active ? ' is-active' : '') . '" href="'
                    . $e($path) . '?entity=' . $e($target) . '&amp;section=' . $e($key) . '"'
                    . ($active ? ' aria-current="page"' : '') . '>' . $e(UiText::label((string) $group['title'])) . '</a>';
            }
            if (isset($navigationGroups[$section]['entities'])) {
                $html .= '</nav><nav class="entity-subnav" aria-label="' . $e($navigationGroups[$section]['title']) . '">';
                foreach ($navigationGroups[$section]['entities'] as $key) {
                    if (!isset($entities[$key])) continue;
                    $active = $key === $entity;
                    $html .= '<a class="entity-nav-link' . ($active ? ' is-active' : '') . '" href="'
                        . $e($path) . '?entity=' . $e($key) . '&amp;section=' . $e($section) . '"'
                        . ($active ? ' aria-current="page"' : '') . '>' . $e(UiText::label((string) $entities[$key]['title'])) . '</a>';
                }
                $html .= '</nav>';
            } else {
                $html .= '</nav>';
            }
        } else {
            foreach ($entities as $key => $item) {
                $active = (string) $key === $entity;
                $html .= '<a class="entity-nav-link' . ($active ? ' is-active' : '') . '" href="'
                    . $e($path) . '?entity=' . $e($key) . '"' . ($active ? ' aria-current="page"' : '') . '>'
                    . $e(UiText::label((string) $item['title'])) . '</a>';
            }
            $html .= '</nav>';
        }
        return $html . '</section>';
    }

    public static function render(
        string $module,
        string $title,
        string $path,
        array $entities,
        string $entity,
        ?array $definition,
        array $listing,
        ?array $record,
        string $mode,
        ?string $error,
        callable $options,
        array $related = [],
        ?string $description = null,
        ?string $createLabel = null,
        ?string $createUrl = null,
        array $query = [],
        array $navigationGroups = [],
        array $formValues = [],
        bool $canWrite = true,
        bool $includeNavigation = true,
    ): string
    {
        $e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $query = $query !== [] ? $query : $_GET;
        $html = $includeNavigation ? self::renderNavigation($module, $title, $path, $entities, $entity, $query, $navigationGroups) : '';
        if ($definition === null) {
            $html .= '<section class="empty-state"><h2>Selecciona una sección</h2><p>Elige una sección para consultar información persistida en SQLite.</p></section>';
            return $html;
        }
        $html .= '<section class="module-panel"><header class="panel-heading"><div><p class="eyebrow">' . $e(UiText::label($module)) . '</p><h2>' . $e(UiText::label((string) $definition['title'])) . '</h2>';
        if ($description !== null) $html .= '<p>' . $e(UiText::label($description)) . '</p>'; 
        $html .= '</div>';
        $actionUrl = $createUrl ?? ($path . '?entity=' . rawurlencode($entity) . '&action=new');
        if ($canWrite && !($definition['readOnly'] ?? false) && $actionUrl !== '') {
            $html .= '<a class="button" href="' . $e($actionUrl) . '">' . $e(UiText::label((string) ($createLabel ?? $definition['createLabel'] ?? 'Nuevo registro'))) . '</a>';
        }
        $html .= '</header>';
        if ($error !== null) $html .= '<p class="error-message" role="alert">' . $e($error) . '</p>';
        if ($mode === 'form') {
            if (isset($definition['formNotice']) && is_string($definition['formNotice'])) {
                $html .= '<p class="notice" role="status">' . $e($definition['formNotice']) . '</p>';
            }
            $html .= self::form($path, $entity, $definition, $record, $options, $e, $query, $formValues);
        } elseif ($mode === 'detail' && $record !== null) {
            $html .= '<dl class="record-details">';
            foreach ($record as $key => $value) {
                if (in_array($key, ['id'], true) || in_array($key, $definition['hiddenDetailFields'] ?? [], true)) continue;
                $display = !empty($definition['fields'][$key][1]) && $definition['fields'][$key][1] === 'bool' ? ((int)$value === 1 ? 'Sí' : 'No') : $value;
                if (($key === 'value_text') && !empty($record['is_secret'])) $display = '••••••••';
                $label = $definition['columns'][$key] ?? $definition['fields'][$key][0] ?? $key;
                $html .= '<dt>' . $e(UiText::label((string) $label)) . '</dt><dd>' . $e(UiText::value($display)) . '</dd>';
            }
            $relatedLinks = '';
            foreach (($definition['relatedViews'] ?? []) as $relatedView) {
                $sourceField = (string) ($relatedView['filter'] ?? '');
                $targetField = (string) ($relatedView['filterColumn'] ?? $sourceField);
                if ($sourceField === '' || !array_key_exists($sourceField, $record)) continue;
                $relatedEntity = (string) $relatedView['entity'];
                $params = ['entity' => $relatedEntity, $targetField => (string) $record[$sourceField]];
                $sectionForEntity = self::sectionForEntity($relatedEntity, $navigationGroups);
                if ($sectionForEntity !== null) $params['section'] = $sectionForEntity;
                $relatedLinks .= '<p><a class="button button-secondary" href="' . $e($path . '?' . http_build_query($params)) . '">'
                    . $e(UiText::label((string) $relatedView['label'])) . '</a></p>';
            }
            $html .= '</dl>' . $relatedLinks . '<a class="button button-secondary" href="' . $e($path) . '?entity=' . $e($entity) . '">Volver al listado</a>';
            if ($entity === 'document_sequences') $html .= self::postButton($path, $entity, (int)$record['id'], 'issue', 'Emitir siguiente número');
            if ($entity === 'monitoring_rules') $html .= self::evaluateForm($path, $entity, (int)$record['id']);
            if (in_array($entity, ['process_tasks','process_instances','monitoring_alerts'], true)) $html .= self::transitionForm($path,$entity,(int)$record['id'],(string)($record['status']??''));
            if (isset($definition['archive'])) $html .= self::postButton($path,$entity,(int)$record['id'],'archive','Desactivar');
            if ($entity === 'module_registry') $html .= self::moduleStatusForm($path, (string)$record['module_code'], (string)$record['implementation_status']);
            if ($entity === 'process_tasks') $html .= self::timeline('Historial de tarea', $related, $e);
            if ($entity === 'monitoring_alerts') $html .= self::timeline('Eventos de alerta', $related, $e);
            if ($entity === 'process_definitions' && in_array((string) ($record['status'] ?? ''), ['DRAFT', 'INACTIVE'], true)) {
                $html .= self::postButton($path, $entity, (int) $record['id'], 'transition', 'Activar definición', 'activate');
            }
        } else {
            $html .= '<form class="filter-bar" method="get" action="' . $e($path) . '"><input type="hidden" name="entity" value="' . $e($entity) . '"><label>Buscar<input name="q" value="' . $e($query['q'] ?? '') . '" maxlength="120"></label>';
            foreach (($definition['filters'] ?? []) as $key => $values) {
                $html .= '<label>' . $e(UiText::label((string) $key)) . '<select name="' . $e($key) . '"><option value="">Todos</option>';
                foreach ($values as $value) $html .= '<option value="' . $e($value) . '"' . ((string)($query[$key] ?? '') === (string)$value ? ' selected' : '') . '>' . $e((string) UiText::value((string) $value)) . '</option>';
                $html .= '</select></label>';
            }
            foreach (($definition['referenceFilters'] ?? []) as $key => [$lookup, $label]) {
                $html .= '<label>' . $e(UiText::label((string) $label)) . '<select name="' . $e($key) . '"><option value="">Todas</option>';
                foreach ($options($lookup, $query) as $option) $html .= '<option value="' . $e($option['id']) . '"' . ((string)($query[$key] ?? '') === (string)$option['id'] ? ' selected' : '') . '>' . $e(UiText::label((string) $option['label'])) . '</option>';
                $html .= '</select></label>';
            }
            foreach (($definition['dateFilter'] ?? []) as $key => $_) $html .= '<label>' . $e(UiText::label((string) $key)) . '<input type="datetime-local" name="' . $e($key) . '" value="' . $e($query[$key] ?? '') . '"></label>';
            $html .= '<button class="button button-secondary">Filtrar</button></form>';
            if ($listing['rows'] === []) {
                $html .= '<div class="empty-state"><h3>Sin registros</h3><p>Esta tabla aún no contiene información para los filtros actuales.</p></div>';
            } else {
                $columns = $definition['columns'] ?? [];
                $showId = !($definition['hideIdColumn'] ?? false);
                $html .= '<div class="table-wrap"><table><thead><tr>' . ($showId ? '<th>ID</th>' : '');
                foreach ($columns as $key => $label) $html .= '<th>' . $e(UiText::label((string) $label)) . '</th>'; 
                $html .= '<th>Acciones</th></tr></thead><tbody>';
                foreach ($listing['rows'] as $row) {
                    $rowId = $row['id'] ?? $row['module_code'] ?? '';
                    $html .= '<tr>' . ($showId ? '<td>' . $e($rowId) . '</td>' : '');
                    foreach ($columns as $key => $_) $html .= '<td>' . $e(UiText::value($key === 'value_text' && !empty($row['is_secret']) ? '••••••••' : ($row[$key] ?? ''))) . '</td>';
                    $html .= '<td>';
                    if (array_key_exists('id', $row)) {
                        $html .= '<a href="' . $e($path) . '?entity=' . $e($entity) . '&action=view&id=' . $e($row['id']) . '">Ver</a>';
                        if ($canWrite && !($definition['readOnly'] ?? false)) $html .= ' · <a href="' . $e($path) . '?entity=' . $e($entity) . '&action=edit&id=' . $e($row['id']) . '">Editar</a>';
                    } else {
                        $html .= '<span class="muted">Solo consulta</span>';
                    }
                    $html .= '</td></tr>';
                }
                $html .= '</tbody></table></div><p class="table-count">' . $e($listing['total']) . ' registros · página ' . $e($listing['page']) . ' de ' . $e($listing['pages']) . '</p>';
                if ($listing['pages'] > 1) $html .= '<nav class="pagination">' . self::pagination($path,$entity,$listing,$query,$e) . '</nav>';
            }
        }
        return $html . '</section>';
    }

    private static function form(string $path,string $entity,array $definition,?array $record,callable $options,callable $e,array $query,array $formValues):string
    {
        $fields = array_merge($definition['fields'] ?? [], $definition['virtualFields'] ?? []);
        if ($fields === []) return '<p class="notice">Esta sección es de solo lectura.</p>';
        $html='<form class="record-form" method="post" action="'.$e($path).'">'.'<input type="hidden" name="csrf_token" value="'.$e(CsrfToken::get()).'">'.'<input type="hidden" name="entity" value="'.$e($entity).'">'.'<input type="hidden" name="action" value="save">';
        if($record!==null)$html.='<input type="hidden" name="id" value="'.$e($record['id']??'').'">';
        $context = array_merge($query, $record ?? [], $formValues, $_POST);
        $advancedOpen = false;
        foreach($fields as $name=>$field){
            if (in_array($name, $definition['hiddenFields'] ?? [], true)) continue;
            if ($name === 'new_lot_code' && $record !== null) continue;
            [$label,$type,$required]=$field;
            $advanced = in_array($name, $definition['advancedFields'] ?? [], true);
            if ($advanced && !$advancedOpen) {
                $html .= '<details class="advanced-fields"><summary>Configuración avanzada (opcional)</summary>';
                $advancedOpen = true;
            }
            $value=$formValues[$name]??($record[$name]??($query[$name]??($field[3]??'')));
            $secretValue=$name==='value_text'&&$record!==null&&!empty($record['is_secret']);
            if($secretValue)$value='';
            $valueText=is_scalar($value)?(string)$value:'';
            $req=$required&&!$secretValue?' required':'';
            $editor=$definition['fieldEditors'][$name]??null;
            if($editor==='weekdays'){
                $selectedDays=json_decode($valueText,true);
                if(!is_array($selectedDays))$selectedDays=[];
                $selectedDays=array_values(array_unique(array_filter($selectedDays,static fn(mixed $day):bool=>is_int($day)&&$day>=0&&$day<=6)));
                $html.='<fieldset class="form-field calendar-editor-field"><legend>'.$e(UiText::label((string)$label)).'</legend>'
                    .'<input type="hidden" name="'.$e($name).'" value="'.$e(json_encode($selectedDays,JSON_THROW_ON_ERROR)).'" data-weekday-json>'
                    .'<div class="weekday-picker" role="group" aria-label="'.$e(UiText::label((string)$label)).'" data-weekday-picker>';
                foreach([1=>'Lun',2=>'Mar',3=>'Mié',4=>'Jue',5=>'Vie',6=>'Sáb',0=>'Dom'] as $day=>$dayLabel){
                    $checked=in_array($day,$selectedDays,true)?' checked':'';
                    $html.='<label class="weekday-option"><input type="checkbox" value="'.$day.'" data-weekday-option'.$checked.'><span>'.$dayLabel.'</span></label>';
                }
                $html.='</div></fieldset>';
            }elseif($editor==='date_calendar'){
                $selectedDates=json_decode($valueText,true);
                if(!is_array($selectedDates))$selectedDates=[];
                $selectedDates=array_values(array_unique(array_filter($selectedDates,static fn(mixed $date):bool=>is_string($date)&&preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)===1)));
                $html.='<fieldset class="form-field calendar-editor-field"><legend>'.$e(UiText::label((string)$label)).'</legend>'
                    .'<input type="hidden" name="'.$e($name).'" value="'.$e(json_encode($selectedDates,JSON_THROW_ON_ERROR)).'" data-exception-json>'
                    .'<div class="exception-calendar" data-exception-calendar>'
                    .'<div class="calendar-controls"><button type="button" class="button button-secondary" data-calendar-prev aria-label="Mes anterior">‹</button>'
                    .'<input type="month" data-calendar-month aria-label="Mes del calendario">'
                    .'<button type="button" class="button button-secondary" data-calendar-next aria-label="Mes siguiente">›</button></div>'
                    .'<div class="calendar-weekdays" data-calendar-weekdays aria-hidden="true"></div>'
                    .'<div class="calendar-days" data-calendar-days role="group" aria-label="Fechas especiales"></div>'
                    .'<p class="calendar-selection-note" data-calendar-selection-note aria-live="polite"></p>'
                    .'</div></fieldset>';
            }elseif($editor==='weekday_start'){
                $html.='<label class="form-field">'.$e(UiText::label((string)$label)).'<select name="'.$e($name).'"'.$req.' data-week-start-day>';
                foreach([0=>'Domingo',1=>'Lunes',2=>'Martes',3=>'Miércoles',4=>'Jueves',5=>'Viernes',6=>'Sábado'] as $day=>$dayLabel)$html.='<option value="'.$day.'"'.((string)$valueText===(string)$day?' selected':'').'>'.$dayLabel.'</option>';
                $html.='</select>';
            }else{
                $html.='<label class="form-field">'.$e(UiText::label((string) $label));
                if(str_starts_with($type,'enum:')){$html.='<select name="'.$e($name).'"'.$req.'>';foreach(explode('|',substr($type,5)) as $option)$html.='<option value="'.$e($option).'"'.($valueText===$option?' selected':'').'>'.$e((string) UiText::value($option)).'</option>';$html.='</select>';}
                elseif(str_starts_with($type,'ref:')){$lookup=substr($type,4);$html.='<select name="'.$e($name).'"'.$req.'><option value="">Seleccione…</option>';foreach($options($lookup,$context) as $option)$html.='<option value="'.$e($option['id']).'"'.($valueText===(string)$option['id']?' selected':'').'>'.$e(UiText::label((string) $option['label'])).'</option>';$html.='</select>';}
                elseif($type==='bool'){$html.='<select name="'.$e($name).'"><option value="1"'.($valueText==='1'?' selected':'').'>Sí</option><option value="0"'.($valueText!=='1'?' selected':'').'>No</option></select>';}
                elseif($type==='json'){$html.='<textarea name="'.$e($name).'" rows="5"'.$req.'>'.$e($valueText).'</textarea>';}
                else{$input=$type==='datetime'?'datetime-local':($type==='time'?'time':(str_contains($type,'integer')?'number':($type==='decimal'?'number':($type==='email'?'email':(str_contains($type,'date')?'date':'text')))));$step=$type==='time'?' step="60"':($type==='decimal'?' step="any"':(str_contains($type,'integer')?' step="1"':''));if($type==='datetime')$valueText=str_replace(' ','T',substr($valueText,0,16));$html.='<input type="'.$input.'" name="'.$e($name).'" value="'.$e($valueText).'"'.$step.$req.' maxlength="500">';}
            }
            if($secretValue)$html.='<small>Deja vacío para conservar el valor secreto actual.</small>';
            $help = $definition['fieldHelp'][$name] ?? null;
            if ($help !== null) $html .= '<small class="field-help">' . $e(UiText::label((string) $help)) . '</small>';
            if ($required) $html .= '<small class="field-required">Obligatorio</small>';
            elseif ($type !== 'bool') $html .= '<small class="field-optional">Opcional</small>';
            if($editor==='weekday_start'||$editor===null)$html.='</label>';
        }
        if ($advancedOpen) $html .= '</details>';
        return $html.'<div class="form-actions"><button class="button">Guardar</button><a href="'.$e($path).'?entity='.$e($entity).'">Cancelar</a></div></form>';
    }

    private static function postButton(string $path,string $entity,int $id,string $action,string $label,?string $transition=null):string{$extra=$transition===null?'':'<input type="hidden" name="transition" value="'.htmlspecialchars($transition,ENT_QUOTES,'UTF-8').'">';return '<form method="post" class="inline-action" action="'.htmlspecialchars($path,ENT_QUOTES,'UTF-8').'">'.'<input type="hidden" name="csrf_token" value="'.htmlspecialchars(CsrfToken::get(),ENT_QUOTES,'UTF-8').'">'.'<input type="hidden" name="entity" value="'.htmlspecialchars($entity,ENT_QUOTES,'UTF-8').'">'.'<input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="action" value="'.$action.'">'.$extra.'<button class="button button-secondary">'.htmlspecialchars($label,ENT_QUOTES,'UTF-8').'</button></form>';}
    private static function transitionForm(string $path,string $entity,int $id,string $status):string
    {
        $actions=$entity==='process_tasks'?['assign'=>'Asignar','start'=>'Iniciar','block'=>'Bloquear','complete'=>'Completar','cancel'=>'Cancelar','reopen'=>'Reabrir']:($entity==='process_instances'?['start'=>'Iniciar','pause'=>'Pausar','complete'=>'Completar','cancel'=>'Cancelar','fail'=>'Marcar fallida','reopen'=>'Reabrir']:['acknowledge'=>'Reconocer','resolve'=>'Resolver','close'=>'Cerrar','reopen'=>'Reabrir']);
        $html='<form class="inline-action" method="post" action="'.htmlspecialchars($path,ENT_QUOTES,'UTF-8').'"><input type="hidden" name="csrf_token" value="'.htmlspecialchars(CsrfToken::get(),ENT_QUOTES,'UTF-8').'"><input type="hidden" name="entity" value="'.htmlspecialchars($entity,ENT_QUOTES,'UTF-8').'"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="action" value="transition"><label>Acción<select name="transition">';foreach($actions as $key=>$label)$html.='<option value="'.$key.'">'.$label.'</option>';$html.='</select></label>';
        if($entity==='process_tasks')$html.='<label>Referencia de asignación<input name="assigned_to_reference" maxlength="255"></label>';
        $html.='<label>Nota<input name="notes" maxlength="500"></label><button class="button button-secondary">Cambiar estado</button></form>';return $html;
    }
    private static function evaluateForm(string $path,string $entity,int $id):string{return '<form class="inline-action" method="post" action="'.htmlspecialchars($path,ENT_QUOTES,'UTF-8').'"><input type="hidden" name="csrf_token" value="'.htmlspecialchars(CsrfToken::get(),ENT_QUOTES,'UTF-8').'"><input type="hidden" name="entity" value="'.$entity.'"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="action" value="evaluate"><label>Valor observado (manual)<input type="number" step="any" name="observed_value" required></label><label>Referencia de origen<input name="source_reference" maxlength="255"></label><button class="button button-secondary">Evaluar regla</button></form>';}
    private static function timeline(string $title,array $rows,callable $e):string
    {
        $html='<section class="timeline"><h3>'.$e($title).'</h3>';
        if($rows===[])return $html.'<p class="empty-state">Sin eventos registrados.</p></section>';
        $html.='<ol>';foreach($rows as $row){$html.='<li><strong>'.$e(UiText::value($row['event_type']??'')).'</strong><time>'.$e($row['occurred_at']??'').'</time><p>'.$e(UiText::value($row['event_message']??$row['notes']??'')).'</p></li>';}
        return $html.'</ol></section>';
    }
    private static function moduleStatusForm(string $path,string $code,string $status):string
    {
        $html='<form class="inline-action" method="post" action="'.htmlspecialchars($path,ENT_QUOTES,'UTF-8').'"><input type="hidden" name="csrf_token" value="'.htmlspecialchars(CsrfToken::get(),ENT_QUOTES,'UTF-8').'"><input type="hidden" name="entity" value="module_registry"><input type="hidden" name="action" value="status"><input type="hidden" name="module_code" value="'.htmlspecialchars($code,ENT_QUOTES,'UTF-8').'"><label>Estado de implementación<select name="implementation_status">';
        foreach(['PLANNED','IN_PROGRESS','BLOCKED','DISABLED'] as $option)$html.='<option value="'.$option.'"'.($status===$option?' selected':'').'>'.htmlspecialchars((string) UiText::value($option), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</option>';
        return $html.'</select></label><button class="button button-secondary">Actualizar estado</button></form>';
    }
    private static function pagination(string $path,string $entity,array $listing,array $query,callable $e):string{$parts=[];foreach($query as $key=>$value){if(in_array($key,['entity','page','action','id'],true)||!is_scalar($value)||$value==='')continue;$parts[$key]=$value;}$html='';foreach([max(1,$listing['page']-1),min($listing['pages'],$listing['page']+1)] as $page){$params=http_build_query($parts+['entity'=>$entity,'page'=>$page]);$html.='<a href="'.$e($path.'?'.$params).'">'.$page.'</a> ';}return $html;}

    private static function sectionForEntity(string $entity, array $navigationGroups): ?string
    {
        foreach ($navigationGroups as $key => $group) {
            if (in_array($entity, $group['entities'] ?? [], true)
                || in_array($entity, $group['relatedEntities'] ?? [], true)) {
                return (string) $key;
            }
        }
        return null;
    }
}
