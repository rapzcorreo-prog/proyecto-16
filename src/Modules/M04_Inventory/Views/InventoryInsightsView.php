<?php
declare(strict_types=1);

namespace App\Modules\M04_Inventory\Views;


use App\Presentation\Shared\Components\UiText;
final class InventoryInsightsView
{
    public static function render(array $data, string $view): string
    {
        $e=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $filters=$data['filters'];
        $html='<section class="module-summary"><p class="eyebrow">M04 · Inventario</p><h2>Consulta y análisis de inventario</h2>'
            .'<nav class="entity-nav" aria-label="Secciones de inventario">';
        $overviewActive=$view==='overview';
        $html.='<a class="entity-nav-link'.($overviewActive?' is-active':'').'" href="?view=overview"'.($overviewActive?' aria-current="page"':'').'>Panel general</a>'
            .'<a class="entity-nav-link" href="?entity=products">Registrar y modificar</a></nav></section>';
        $html.='<form class="filter-form" method="get" action="/modules/m4"><input type="hidden" name="view" value="'.$e($view).'">'
            .'<label>Buscar producto<input type="search" name="q" value="'.$e($filters['q']).'" maxlength="100"></label>'
            .'<label>Sucursal<select name="branch_id"><option value="">Todas las autorizadas</option>';
        foreach($data['branches'] as $branch)$html.='<option value="'.(int)$branch['id'].'"'.((int)$filters['branch_id']===(int)$branch['id']?' selected':'').'>'.$e($branch['branch_code'].' · '.$branch['branch_name']).'</option>';
        $html.='</select></label><label>Categoría<select name="category_id"><option value="">Todas</option>';
        foreach($data['categories'] as $category)$html.='<option value="'.(int)$category['id'].'"'.((int)$filters['category_id']===(int)$category['id']?' selected':'').'>'.$e($category['category_name']).'</option>';
        $html.='</select></label><label>Estado<select name="status"><option value="">Todos</option>';
        foreach(['ACTIVE'=>'Activo','INACTIVE'=>'Inactivo'] as $key=>$label)$html.='<option value="'.$key.'"'.($filters['status']===$key?' selected':'').'>'.$label.'</option>';
        $html.='</select></label><button class="button button-secondary">Aplicar filtros</button></form>';
        if(isset($data['profile'])){
            $html.=self::profile($data['profile'],$e);
            return $html;
        }
        $html.='<section class="metric-grid" aria-label="Indicadores de inventario">';
        foreach($data['summary'] as $label=>$value)$html.='<article class="metric-card"><span>'.$e($label).'</span><strong>'.$e($label==='Valor con costo disponible'?self::money((int)$value):$value).'</strong></article>';
        $html.='</section>';
        if($view==='analysis'||$view==='overview'){
            $html.='<section class="module-panel"><h2>Rotación en los últimos 30 días</h2><p class="muted">Salidas contabilizadas en movimientos reales; no se estima demanda sin historial.</p>'
                .self::bars($data['rotation'],'quantity_out_30d',$e).'</section>'
                .'<section class="module-panel"><h2>Productos con menor rotación y saldo</h2>'.self::productTable($data['least_rotation'],$e).'</section>';
            $html.='<section class="module-panel"><h2>Disponibilidad y valoración</h2>'
                .'<p>La cobertura estimada usa las salidas de los últimos 30 días y un horizonte de 7 días. La valoración solo incluye productos con costo contabilizado disponible.</p>'
                .self::productTable($data['products'],$e).'</section>';
        }
        if($view==='queries'||$view==='relations'||$view==='overview'){
            $html.='<section class="module-panel"><h2>Existencias por sucursal y almacén</h2>'.self::stockTable($data['stock_by_warehouse'],$e).'</section>';
            $html.='<section class="module-panel"><h2>Productos, compras y ventas relacionadas</h2>'.self::productTable($data['products'],$e).'</section>';
            $html.='<section class="module-panel"><h2>Kardex y entradas/salidas recientes</h2>'.self::movementTable($data['movements'],$e).'</section>';
            $html.='<section class="module-panel"><h2>Conteos cíclicos</h2><p>Sesiones visibles: '.$e($data['counts']).'</p>'
                .'<a href="?entity=inventory_count_sessions">Consultar conteos y diferencias</a></section>';
        }
        $html.='<section class="module-panel"><h2>Operaciones</h2><div class="button-row">'
            .'<a class="button" href="?entity=inventory_documents">Documentos, entradas, salidas y transferencias</a>'
            .'<a class="button button-secondary" href="?entity=inventory_lots">Lotes</a>'
            .'<a class="button button-secondary" href="?entity=warehouse_locations">Ubicaciones</a>'
            .'<a class="button button-secondary" href="?entity=products">Catálogo de productos</a></div></section>';
        return $html;
    }

    private static function profile(array $profile,callable $e):string
    {
        $product=$profile['product'];
        $html='<section class="module-panel"><h2>'. $e($product['product_name']).' · '.$e($product['sku']).'</h2>'
            .'<p>Categoría: '.$e($product['category_name']).' · Unidad base: '.$e($product['symbol']).' · '
            .((int)$product['tracks_lot']===1?'Controla lotes':'Sin control de lotes').'</p><h3>Existencias por ubicación</h3>';
        $html.=self::table($profile['stock'],['Sucursal'=>'branch_name','Almacén'=>'warehouse_name','Ubicación'=>'location_code','Lote'=>'lot_code','Disponible'=>'quantity_on_hand'],$e);
        $html.='<h3>Compras y proveedores</h3>';
        $rows=$profile['purchases'];
        if($rows===[])$html.='<p class="empty-state">No hay órdenes de compra registradas para este producto.</p>';
        else{$html.='<div class="table-wrap"><table><thead><tr><th>Orden</th><th>Proveedor</th><th>Fecha</th><th>Estado</th><th>Cantidad</th><th>Precio unitario</th><th></th></tr></thead><tbody>';
            foreach($rows as $row)$html.='<tr><td>'.$e($row['order_number']).'</td><td>'.$e($row['supplier_name']).'</td><td>'.$e($row['order_date']).'</td><td>'.$e(UiText::value($row['status'])).'</td><td>'.$e($row['quantity']).'</td><td>'.$e($row['currency_code'].' '.self::money((int)$row['unit_price_minor'])).'</td><td><a href="/modules/m11?entity=m11_purchase_orders&amp;action=view&amp;id='.(int)$row['id'].'">Ver orden</a></td></tr>';
            $html.='</tbody></table></div>';}
        $html.='<h3>Ventas</h3>';
        if($profile['sales']===[])$html.='<p class="empty-state">No hay ventas registradas para este producto.</p>';
        else{$html.='<div class="table-wrap"><table><thead><tr><th>Venta</th><th>Cliente</th><th>Sucursal</th><th>Fecha</th><th>Estado</th><th>Cantidad</th><th>Precio unitario</th><th>Importe de producto</th><th></th></tr></thead><tbody>';
            foreach($profile['sales'] as $row)$html.='<tr><td>'.$e($row['sale_number']).'</td><td>'.$e($row['customer_name']??'Consumidor final').'</td><td>'.$e($row['branch_name']).'</td><td>'.$e($row['occurred_at']).'</td><td>'.$e(UiText::value($row['status'])).'</td><td>'.$e($row['quantity']).'</td><td>'.$e($row['currency_code'].' '.self::money((int)$row['unit_price_minor'])).'</td><td>'.$e($row['currency_code'].' '.self::money((int)$row['line_total_minor'])).'</td><td><a href="/modules/m12?view=overview&amp;sale_id='.(int)$row['id'].'">Ver venta</a></td></tr>';
            $html.='</tbody></table></div>';}
        $html.='<h3>Kardex reciente</h3>'.self::movementTable($profile['movements'],$e).'</section>';
        return $html;
    }

    private static function productTable(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay productos para los filtros seleccionados.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>SKU</th><th>Producto</th><th>Categoría</th><th>Disponible</th><th>Salidas 30 días</th><th>Cobertura estimada</th><th>Costo unitario</th><th>Estado</th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td>'.$e($row['sku']).'</td><td><a href="?view=relations&amp;product_id='.(int)$row['id'].'">'.$e($row['product_name']).'</a></td><td>'.$e($row['category_name']).'</td><td>'.$e($row['quantity_on_hand']).' '.$e($row['symbol']).'</td><td>'.$e($row['quantity_out_30d']).'</td><td>'.($row['days_cover']===null?'Sin historial suficiente':$e(number_format((float)$row['days_cover'],1).' días')).'</td><td>'.($row['unit_cost_minor']===null?'Sin costo registrado':$e(self::money((int)$row['unit_cost_minor']))).'</td><td>'.$e($row['availability']).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function stockTable(array $rows,callable $e):string
    {
        return self::table($rows,['Producto'=>'product_name','Sucursal'=>'branch_name','Almacén'=>'warehouse_name','Cantidad'=>'quantity_on_hand'],$e,'product_id');
    }

    private static function movementTable(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay movimientos registrados para los filtros seleccionados.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Fecha</th><th>Documento</th><th>Producto</th><th>Tipo</th><th>Variación</th><th>Almacén</th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td>'.$e($row['occurred_at']).'</td><td>'.$e($row['document_number']).'</td><td>'.$e($row['sku'].' · '.$row['product_name']).'</td><td>'.$e($row['movement_type']).'</td><td>'.$e($row['quantity_delta']).'</td><td>'.$e($row['warehouse_name']).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function bars(array $rows,string $field,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay movimiento suficiente para graficar.</p>';
        $max=max(array_map(static fn(array $row):float=>(float)$row[$field],$rows));
        if($max<=0)return '<p class="empty-state">No hay salidas en el período analizado.</p>';
        $html='<div class="report-bars">';
        foreach($rows as $row){$value=(float)$row[$field];$percent=(int)round($value/$max*100);$html.='<p><span>'.$e($row['sku'].' · '.$row['product_name']).'</span> <meter min="0" max="'.$e($max).'" value="'.$e($value).'">'.$e($value).'</meter> '.$e($value).'</p>';}
        return $html.'</div>';
    }

    private static function table(array $rows,array $columns,callable $e,?string $detailId=null):string
    {
        if($rows===[])return '<p class="empty-state">No hay datos disponibles.</p>';
        $html='<div class="table-wrap"><table><thead><tr>';
        foreach($columns as $label=>$field)$html.='<th>'.$e($label).'</th>';
        $html.='</tr></thead><tbody>';
        foreach($rows as $row){$html.='<tr>';foreach($columns as $field){$value=$row[$field]??'';$html.='<td>'.$e($value).'</td>';}$html.='</tr>';}
        return $html.'</tbody></table></div>';
    }

    private static function money(int $minor):string
    {
        return number_format($minor/100,2,'.',',');
    }
}
