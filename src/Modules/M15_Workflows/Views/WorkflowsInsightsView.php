<?php
declare(strict_types=1);

namespace App\Modules\M15_Workflows\Views;


use App\Presentation\Shared\Components\UiText;
final class WorkflowsInsightsView
{
    public static function render(array $data,string $view):string
    {
        $e=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $f=$data['filters'];
        $html='<section class="module-summary"><p class="eyebrow">M15 · Flujos de trabajo</p><h2>Definiciones, ejecuciones y pendientes</h2><nav class="entity-nav" aria-label="Consultas de flujos">';
        foreach(['definitions'=>'Definiciones y etapas','tasks'=>'Pendientes y aprobaciones','history'=>'Historial y atascos'] as $key=>$label){
            $active=$view===$key;
            $html.='<a class="entity-nav-link'.($active?' is-active':'').'" href="?view='.$key.'"'.($active?' aria-current="page"':'').'>'.$label.'</a>';
        }
        $html.='<a class="entity-nav-link" href="?entity=m15_workflow_definitions">Administrar flujos</a></nav></section>';
        if($view!=='home'){
            $html.='<form class="filter-form" method="get" action="/modules/m15"><input type="hidden" name="view" value="'.$e($view).'">'
                .'<label>Buscar flujo o instancia<input type="search" name="q" value="'.$e($f['q']).'" maxlength="100"></label>'
                .'<label>Sucursal de origen<select name="branch_id"><option value="0">Todas las autorizadas / globales</option>';
            foreach($data['branches'] as $branch)$html.='<option value="'.(int)$branch['id'].'"'.((int)$f['branch_id']===(int)$branch['id']?' selected':'').'>'.$e($branch['branch_code'].' · '.$branch['branch_name']).'</option>';
            $html.='</select></label><label>Módulo de origen<select name="module"><option value="">Todos</option>';
            foreach(['M10'=>'Finanzas','M11'=>'Compras','M12'=>'Ventas','M14'=>'Documentos'] as $key=>$label)$html.='<option value="'.$key.'"'.($f['module']===$key?' selected':'').'>'.$key.' · '.$label.'</option>';
            $html.='</select></label><label>Estado<select name="status"><option value="">Todos</option>';
            foreach(['RUNNING','COMPLETED','REJECTED','CANCELLED','FAILED'] as $status)$html.='<option value="'.$status.'"'.($f['status']===$status?' selected':'').'>'.$status.'</option>';
            $html.='</select></label>';
            if($view==='tasks')$html.='<label class="checkbox-label"><input type="checkbox" name="mine" value="1"'.($f['mine']===1?' checked':'').'> Solo mis aprobaciones</label>';
            $html.='<button class="button button-secondary">Aplicar filtros</button></form>';
        }
        $html.='<section class="metric-grid" aria-label="Estado de flujos">';
        $statusCounts=array_fill_keys(['RUNNING','COMPLETED','REJECTED','CANCELLED','FAILED'],0);
        foreach($data['status_counts'] as $row)if(array_key_exists((string)$row['status'],$statusCounts))$statusCounts[(string)$row['status']]=(int)$row['amount'];
        foreach($statusCounts as $status=>$amount)$html.='<article class="metric-card"><span>'.$e(UiText::value($status)).'</span><strong>'.$e($amount).'</strong></article>';
        $html.='<article class="metric-card"><span>Mis aprobaciones pendientes</span><strong>'.$e($data['my_pending_approvals']).'</strong></article>'
            .'<article class="metric-card"><span>Instancias con paso activo &gt;72 h</span><strong>'.$e(count($data['stalled'])).'</strong></article></section>';
        if($view==='definitions')$html.='<section class="module-panel workflow-panel"><h2>Definiciones y versiones</h2>'.self::definitions($data['definitions'],$e).'<h3>Etapas definidas</h3>'.self::stages($data['stages'],$e).'</section>';
        if($view==='tasks'){
            $html.='<section class="module-panel workflow-panel"><h2>Instancias y etapa actual</h2>'.self::instances($data['instances'],$e).'</section>'
                .'<section class="module-panel workflow-panel"><h2>Tareas pendientes y responsables registrados</h2><p>El esquema asigna responsables de aprobación. Las tareas TASK sin aprobadores configurados se muestran sin responsable, porque no hay una asignación de tarea independiente.</p>'.self::tasks($data['tasks'],$e).'</section>';
        }
        if($view==='history'){
            $html.='<section class="module-panel workflow-panel"><h2>Atascos operativos (&gt;72 horas)</h2><p>Indicador de antigüedad del paso activo, no una política SLA configurada.</p>'.self::stalled($data['stalled'],$e).'</section>'
                .'<section class="module-panel workflow-panel"><h2>Historial de aprobaciones</h2>'.self::approvals($data['approvals'],$e).'</section>'
                .'<section class="module-panel workflow-panel"><h2>Historial de eventos</h2>'.self::events($data['events'],$e).'</section>';
        }
        if($view!=='home')$html.='<p class="form-hint">El esquema M15 no almacena una sucursal en la instancia. El filtro y el permiso de sucursal se resuelven desde la entidad de origen para M10, M11, M12 y M14; flujos globales se muestran como tales. Otros módulos de origen sin relación de sucursal declarada se excluyen para no filtrar registros ajenos.</p>';
        return $html;
    }

    private static function definitions(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay definiciones disponibles para estos filtros.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Flujo</th><th>Estado</th><th>Versiones</th><th>Versión máxima</th><th>Versiones publicadas</th><th>Etapas</th><th>Creador</th><th></th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td>'.$e($row['workflow_code'].' · '.$row['workflow_name']).'</td><td>'.$e(UiText::value($row['status'])).'</td><td>'.$e($row['version_count']).'</td><td>'.$e($row['latest_version']??'—').'</td>'
            .'<td>'.$e($row['published_versions']).'</td><td>'.$e($row['step_count']).'</td><td>'.$e($row['created_by']??'').'</td><td><a href="?entity=m15_workflow_definitions&amp;action=view&amp;id='.(int)$row['id'].'">Ver</a></td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function instances(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay instancias para estos filtros.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>ID</th><th>Flujo</th><th>Estado</th><th>Etapa actual</th><th>Módulo / entidad origen</th><th>Iniciador</th><th>Inicio</th><th></th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td>#'.$e($row['instance_id']).'</td><td>'.$e($row['workflow_name']).' · v'.$e($row['version_number']).'</td><td>'.$e(UiText::value($row['status'])).'</td>'
            .'<td>'.$e(($row['current_step']??'—').' '.($row['current_step_type']??'' )).'</td><td>'.$e(($row['module_code']??'Global').' · '.($row['source_entity_id']??'')).'</td><td>'.$e($row['started_by']??'').'</td><td>'.$e($row['started_at']).'</td>'
            .'<td><a href="?entity=m15_workflow_instances&amp;action=view&amp;id='.(int)$row['instance_id'].'">Ver acciones</a></td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function stages(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay etapas definidas.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Flujo</th><th>Versión</th><th>Estado de versión</th><th>Orden</th><th>Código de etapa</th><th>Etapa</th><th>Tipo</th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td>'.$e($row['workflow_code'].' · '.$row['workflow_name']).'</td><td>v'.$e($row['version_number']).'</td><td>'.$e($row['version_status']).'</td><td>'.$e($row['step_order']).'</td><td>'.$e($row['step_code']).'</td><td>'.$e($row['step_name']).'</td><td>'.$e($row['step_type']).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function tasks(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay tareas ni aprobaciones pendientes.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Instancia</th><th>Flujo</th><th>Etapa</th><th>Tipo</th><th>Estado</th><th>Responsable registrado</th><th>Decisión</th><th>Ingresó</th><th></th></tr></thead><tbody>';
        foreach($rows as $row){
            $html.='<tr><td><a href="?entity=m15_workflow_instances&amp;action=view&amp;id='.(int)$row['instance_id'].'">#'.$e($row['instance_id']).'</a></td><td>'.$e($row['workflow_name']).'</td><td>'.$e($row['step_name']).' · '.$e($row['step_order']).'</td><td>'.$e($row['step_type']).'</td><td>'.$e($row['step_status']).'</td>'
                .'<td>'.$e($row['responsible_name']??'Sin asignación configurada').'</td><td>'.$e($row['decision']??'').'</td><td>'.$e($row['entered_at']??$row['created_at']).'</td>'
                .'<td><a href="?entity=m15_workflow_instance_steps&amp;action=view&amp;id='.(int)$row['step_instance_id'].'">Gestionar paso</a></td></tr>';
        }
        return $html.'</tbody></table></div>';
    }

    private static function stalled(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay pasos activos con más de 72 horas.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Instancia</th><th>Flujo</th><th>Etapa activa</th><th>Entró</th><th>Horas transcurridas</th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td><a href="?entity=m15_workflow_instances&amp;action=view&amp;id='.(int)$row['instance_id'].'">#'.$e($row['instance_id']).'</a></td><td>'.$e($row['workflow_name']).'</td><td>'.$e($row['step_name']).'</td><td>'.$e($row['entered_at']).'</td><td>'.$e($row['stalled_hours']).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function events(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay eventos históricos para estos filtros.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Fecha</th><th>Instancia</th><th>Flujo</th><th>Evento</th><th>Etapa</th><th>Actor</th><th>Datos</th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td>'.$e($row['event_at']).'</td><td>#'.$e($row['workflow_instance_id']).'</td><td>'.$e($row['workflow_name']).'</td><td>'.$e($row['event_type']).'</td><td>'.$e($row['workflow_instance_step_id']??'').'</td><td>'.$e($row['actor_name']??'').'</td><td><code>'.$e($row['event_payload_json']??'').'</code></td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function approvals(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay aprobaciones registradas para estos filtros.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Fecha</th><th>Instancia</th><th>Flujo</th><th>Etapa</th><th>Responsable</th><th>Decisión</th><th>Comentario</th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td>'.$e($row['decided_at']??$row['created_at']).'</td><td>#'.$e($row['instance_id']).'</td><td>'.$e($row['workflow_name']).'</td><td>'.$e($row['step_name']).'</td><td>'.$e($row['approver_name']??'').'</td><td>'.$e($row['decision']).'</td><td>'.$e($row['comment']??'').'</td></tr>';
        return $html.'</tbody></table></div>';
    }
}
