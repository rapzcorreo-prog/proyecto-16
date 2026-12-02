<?php
declare(strict_types=1);

namespace App\Modules\M08_Maintenance\Views;

final class MaintenanceInsightsView
{
    public static function render(array $data,string $view):string
    {
        $e=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $filters=$data['filters'];
        $html='<section class="module-summary"><p class="eyebrow">M08 · Mantenimiento</p><h2>Activos, mantenimiento y órdenes</h2><nav class="entity-nav" aria-label="Consultas de mantenimiento">';
        foreach(['overview'=>'Panel general','assets'=>'Activos e historial','orders'=>'Órdenes y tareas','parts'=>'Repuestos M04'] as $key=>$label)$html.='<a class="entity-nav-link" href="?view='.$key.'">'.$label.'</a>';
        $html.='<a class="entity-nav-link" href="?entity=m8_assets">Gestionar activos</a><a class="entity-nav-link" href="?entity=m8_maintenance_plans">Gestionar planes</a><a class="entity-nav-link" href="?entity=m8_work_orders">Gestionar órdenes</a></nav></section>';
        $html.='<form class="filter-form" method="get" action="/modules/m8"><input type="hidden" name="view" value="'.$e($view).'"><label>Sucursal<select name="branch_id"><option value="">Todas las autorizadas</option>';
        foreach($data['branches'] as $branch)$html.='<option value="'.(int)$branch['id'].'"'.((int)$filters['branch_id']===(int)$branch['id']?' selected':'').'>'.$e($branch['branch_code'].' · '.$branch['branch_name']).'</option>';
        $html.='</select></label><label>Desde<input type="date" name="from" value="'.$e($filters['from']??'').'"></label><label>Hasta<input type="date" name="to" value="'.$e($filters['to']??'').'"></label><button class="button button-secondary">Aplicar filtros</button></form><section class="metric-grid" aria-label="Indicadores de mantenimiento">';
        foreach($data['summary'] as $label=>$value)$html.='<article class="metric-card"><span>'.$e($label).'</span><strong>'.$e($value).'</strong></article>';
        $html.='</section>';
        if($view==='overview'||$view==='assets'){
            $html.='<section class="module-panel"><h2>Activos e historial de órdenes</h2>'.self::table($data['assets'],['Código'=>'asset_code','Activo'=>'asset_name','Tipo'=>'asset_type','Sucursal'=>'branch_name','Estado'=>'status'],$e).'</section>';
            $html.='<section class="module-panel"><h2>Planes de mantenimiento</h2><p class="muted">Vencido significa que next_due_at ya pasó; los planes sin próxima fecha no se consideran vencidos.</p>'.self::table($data['plans'],['Plan'=>'plan_code','Nombre'=>'plan_name','Activo'=>'asset_code','Sucursal'=>'branch_name','Disparador'=>'trigger_type','Frecuencia'=>'frequency_value','Unidad'=>'frequency_unit','Próximo vencimiento'=>'next_due_at','Estado'=>'status'],$e).'</section>';
        }
        if($view==='overview'||$view==='orders'||$view==='assets'){
            $html.='<section class="module-panel"><h2>Órdenes de trabajo y tareas registradas</h2><p class="muted">Se muestran tareas terminadas y omitidas por separado; el esquema no contiene vencimientos individuales de tareas.</p>'.self::table($data['orders'],['Orden'=>'work_order_number','Tipo'=>'work_type','Prioridad'=>'priority','Activo'=>'asset_code','Sucursal'=>'branch_name','Responsable'=>'assigned_user','Programada'=>'scheduled_at','Estado'=>'status','Tareas terminadas'=>'task_done','Tareas omitidas'=>'task_skipped','Tareas totales'=>'task_count'],$e).'<a href="?entity=m8_work_order_tasks">Consultar tareas de órdenes</a></section>';
        }
        if($view==='overview'||$view==='parts'){
            $html.='<section class="module-panel"><h2>Repuestos descontados de inventario M04</h2><p class="muted">Se muestran las relaciones registradas con movimientos de inventario existentes; las filas sin movimiento vinculado no se presentan como consumo contabilizado.</p>'.self::parts($data['parts'],$e).'</section>';
        }
        if($view==='overview'||$view==='orders')$html.='<section class="module-panel"><h2>Averías e indicadores disponibles</h2><p>El schema no tiene una entidad independiente de averías ni registros de indisponibilidad. Las órdenes de tipo CORRECTIVE se muestran como trabajo correctivo registrado, no como una tasa de fallas ni proyección.</p><a href="?entity=m8_work_order_tasks">Consultar tareas</a></section>';
        return $html;
    }

    private static function parts(array $rows,callable $e):string
    {
        $rows=array_values(array_filter($rows,static fn(array $row):bool=>$row['inventory_movement_id']!==null));
        if($rows===[])return '<p class="empty-state">No hay repuestos con movimiento M04 vinculado en el período.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Orden</th><th>Sucursal</th><th>Activo</th><th>Repuesto</th><th>Cantidad</th><th>Movimiento</th><th>Documento M04</th><th>Fecha</th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td>'.$e($row['work_order_number']).'</td><td>'.$e($row['branch_name']).'</td><td>'.$e($row['asset_code']).'</td><td>'.$e($row['sku'].' · '.$row['product_name']).'</td><td>'.$e($row['quantity']).'</td><td>'.$e($row['movement_type']).' #'.(int)$row['inventory_movement_id'].'</td><td>'.$e($row['document_number']).'</td><td>'.$e($row['occurred_at']).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function table(array $rows,array $columns,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay registros para los filtros seleccionados.</p>';
        $html='<div class="table-wrap"><table><thead><tr>';foreach($columns as $label=>$field)$html.='<th>'.$e($label).'</th>';$html.='</tr></thead><tbody>';
        foreach($rows as $row){$html.='<tr>';foreach($columns as $field)$html.='<td>'.$e($row[$field]??'').'</td>';$html.='</tr>';}
        return $html.'</tbody></table></div>';
    }
}
