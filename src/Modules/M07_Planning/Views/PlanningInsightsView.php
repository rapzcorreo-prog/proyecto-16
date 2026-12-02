<?php
declare(strict_types=1);

namespace App\Modules\M07_Planning\Views;

use App\Presentation\Shared\Components\UiText;

final class PlanningInsightsView
{
    public static function render(array $data,string $view):string
    {
        $e=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $filters=$data['filters'];
        $html='<section class="module-summary"><p class="eyebrow">M07 · Planificación</p><h2>Calendarios, programaciones y asignaciones</h2><nav class="entity-nav" aria-label="Consultas de planificación">';
        foreach(['calendars'=>'Calendarios y turnos','assignments'=>'Asignaciones y seguimiento'] as $key=>$label){
            $active=$view===$key;
            $html.='<a class="entity-nav-link'.($active?' is-active':'').'" href="?view='.$key.'"'.($active?' aria-current="page"':'').'>'.$label.'</a>';
        }
        $html.='<a class="entity-nav-link" href="?entity=operational_schedules">Gestionar programación</a><a class="entity-nav-link" href="?entity=schedule_assignments">Gestionar asignaciones</a></nav></section>';
        if($view==='assignments'){
            $html.='<form class="filter-form" method="get" action="/modules/m7"><input type="hidden" name="view" value="assignments"><label>Sucursal<select name="branch_id"><option value="">Todas las autorizadas</option>';
            foreach($data['branches'] as $branch)$html.='<option value="'.(int)$branch['id'].'"'.((int)$filters['branch_id']===(int)$branch['id']?' selected':'').'>'.$e($branch['branch_code'].' · '.$branch['branch_name']).'</option>';
            $html.='</select></label><label>Estado<select name="status"><option value="">Todos</option>';
            foreach(['DRAFT'=>'Borrador','PUBLISHED'=>'Publicada','CLOSED'=>'Cerrada','CANCELLED'=>'Cancelada'] as $key=>$label)$html.='<option value="'.$key.'"'.($filters['status']===$key?' selected':'').'>'.$label.'</option>';
            $html.='</select></label><button class="button button-secondary">Aplicar filtros</button></form>';
        }
        $html.='<section class="metric-grid" aria-label="Indicadores de planificación">';
        foreach($data['summary'] as $label=>$value)$html.='<article class="metric-card"><span>'.$e($label).'</span><strong>'.$e($value).'</strong></article>';
        $html.='</section>';
        if($view==='calendars'){
            $html.='<section class="module-panel"><h2>Calendarios de la empresa</h2>'.self::table($data['calendars'],['Código'=>'calendar_code','Calendario'=>'calendar_name','Zona horaria'=>'timezone','Estado'=>'status'],$e).'<p class="muted">Los calendarios son corporativos; no se asignan a una sucursal hasta crear una programación.</p><a class="button button-secondary" href="?entity=operational_calendars">Administrar calendarios</a></section>';
            $html.='<section class="module-panel"><h2>Turnos configurados</h2>'.self::table($data['shifts'],['Turno'=>'shift_name','Código'=>'shift_code','Calendario'=>'calendar_name','Hora de inicio'=>'start_local_time','Hora de fin'=>'end_local_time','Cruza medianoche'=>'crosses_midnight','Estado'=>'status'],$e).'<a class="button button-secondary" href="?entity=operational_shifts">Administrar turnos</a></section>';
        }
        if($view==='assignments'){
            $html.='<section class="module-panel"><h2>Programaciones</h2><p class="muted">El atraso indica programaciones publicadas cuyo período ya terminó. Las fechas del período se conservan en cada registro de programación.</p>'.self::table($data['schedules'],['Código'=>'schedule_code','Sucursal'=>'branch_name','Calendario'=>'calendar_name','Turno'=>'shift_name','Desde'=>'period_start','Hasta'=>'period_end','Estado'=>'status','Asignaciones activas'=>'active_assignments','Completadas'=>'completed_assignments'],$e,'id').'</section>';
            $html.='<section class="module-panel"><h2>Asignaciones y avance disponible</h2><p class="muted">El estado completado es el registro de cumplimiento disponible para cada asignación.</p>'.self::table($data['assignments'],['Programación'=>'schedule_code','Sucursal'=>'branch_name','Responsable'=>'user_name','Función'=>'assignment_role','Activo'=>'asset_code','Desde'=>'assignment_start','Hasta'=>'assignment_end','Estado'=>'status'],$e).'</section>';
        }
        return $html;
    }

    private static function table(array $rows,array $columns,callable $e,?string $detail=null):string
    {
        if($rows===[])return '<p class="empty-state">No hay registros para los filtros seleccionados.</p>';
        $html='<div class="table-wrap"><table><thead><tr>';
        foreach($columns as $label=>$field)$html.='<th>'.$e($label).'</th>';
        $html.='</tr></thead><tbody>';
        foreach($rows as $row){$html.='<tr>';foreach($columns as $label=>$field){$value=$row[$field]??'';if($field==='id'&&$detail!==null)$value='<a href="?entity=operational_schedules&amp;action=view&amp;id='.(int)$row[$field].'">Ver</a>';elseif($field==='crosses_midnight')$value=(int)$value===1?'Sí':'No';else$value=$e(UiText::value($value));$html.='<td>'.$value.'</td>';}$html.='</tr>';}
        return $html.'</tbody></table></div>';
    }
}
