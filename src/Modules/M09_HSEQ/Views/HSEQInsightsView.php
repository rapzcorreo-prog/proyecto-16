<?php
declare(strict_types=1);

namespace App\Modules\M09_HSEQ\Views;

final class HSEQInsightsView
{
    public static function render(array $data,string $view):string
    {
        $e=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $filters=$data['filters'];
        $html='<section class="module-summary"><p class="eyebrow">M09 · HSEQ</p><h2>Inspecciones, incidentes y acciones correctivas</h2><nav class="entity-nav" aria-label="Consultas HSEQ">';
        foreach(['overview'=>'Panel general','inspections'=>'Inspecciones y evaluaciones','incidents'=>'Incidentes y riesgos identificados','actions'=>'Acciones correctivas'] as $key=>$label)$html.='<a class="entity-nav-link" href="?view='.$key.'">'.$label.'</a>';
        $html.='<a class="entity-nav-link" href="?entity=m9_hseq_inspections">Gestionar inspecciones</a><a class="entity-nav-link" href="?entity=m9_hseq_incidents">Gestionar incidentes</a><a class="entity-nav-link" href="?entity=m9_hseq_corrective_actions">Gestionar acciones</a></nav></section>';
        $html.='<form class="filter-form" method="get" action="/modules/m9"><input type="hidden" name="view" value="'.$e($view).'"><label>Sucursal<select name="branch_id"><option value="">Todas las autorizadas</option>';
        foreach($data['branches'] as $branch)$html.='<option value="'.(int)$branch['id'].'"'.((int)$filters['branch_id']===(int)$branch['id']?' selected':'').'>'.$e($branch['branch_code'].' · '.$branch['branch_name']).'</option>';
        $html.='</select></label><label>Desde<input type="date" name="from" value="'.$e($filters['from']??'').'"></label><label>Hasta<input type="date" name="to" value="'.$e($filters['to']??'').'"></label><button class="button button-secondary">Aplicar filtros</button></form><section class="metric-grid" aria-label="Indicadores HSEQ">';
        foreach($data['summary'] as $label=>$value)$html.='<article class="metric-card"><span>'.$e($label).'</span><strong>'.$e($value).'</strong></article>';
        $html.='</section>';
        if($view==='overview'||$view==='inspections'){
            $html.='<section class="module-panel"><h2>Inspecciones y evaluación registrada</h2><p class="muted">Los resultados reflejan respuestas almacenadas en listas de verificación. Solo las marcas explícitas passed=1 o passed=0 se cuentan como aprobadas o fallidas.</p>'.self::table($data['inspections'],['Código'=>'inspection_code','Fecha'=>'inspection_date','Sucursal'=>'branch_name','Lista'=>'template_name','Responsable'=>'responsible','Estado'=>'status','Requeridas'=>'required_count','Registradas'=>'recorded_count','Aprobadas'=>'passed_count','Fallidas'=>'failed_count'],$e).'</section>';
        }
        if($view==='overview'||$view==='incidents'){
            $html.='<section class="module-panel"><h2>Incidentes y señales de riesgo registradas</h2><p class="muted">Se priorizan incidentes por su severidad registrada; esta versión del esquema no incluye un registro formal de riesgos, matriz de probabilidad/impacto ni evaluaciones de riesgo.</p>'.self::table($data['incidents'],['Código'=>'incident_code','Tipo'=>'incident_type','Severidad'=>'severity','Estado'=>'status','Ocurrido'=>'occurred_at','Sucursal'=>'branch_name','Activo'=>'asset_code','Reportado por'=>'reported_by','Acciones abiertas'=>'open_action_count'],$e).'</section>';
        }
        if($view==='overview'||$view==='actions'){
            $html.='<section class="module-panel"><h2>Acciones correctivas, responsables y vencimientos</h2>'.self::table($data['actions'],['Acción'=>'action_code','Incidente'=>'incident_code','Severidad'=>'severity','Sucursal'=>'branch_name','Responsable'=>'assigned_user','Vence'=>'due_date','Estado'=>'status','Descripción'=>'description'],$e).'</section>';
        }
        return $html;
    }

    private static function table(array $rows,array $columns,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay registros para los filtros seleccionados.</p>';
        $html='<div class="table-wrap"><table><thead><tr>';foreach($columns as $label=>$field)$html.='<th>'.$e($label).'</th>';$html.='</tr></thead><tbody>';
        foreach($rows as $row){$html.='<tr>';foreach($columns as $field)$html.='<td>'.$e($row[$field]??'').'</td>';$html.='</tr>';}
        return $html.'</tbody></table></div>';
    }
}
