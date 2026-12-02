<?php
declare(strict_types=1);

namespace App\Modules\M11_Purchasing\Views;


use App\Presentation\Shared\Components\UiText;
final class PurchasingInsightsView
{
    public static function render(array $data,string $view):string
    {
        $e=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $f=$data['filters'];
        $html='<section class="module-summary"><p class="eyebrow">M11 · Compras</p><h2>Seguimiento y análisis de compras</h2><nav class="entity-nav" aria-label="Consultas de compras">';
        foreach(['purchases'=>'Compras','relations'=>'Relaciones','analysis'=>'Análisis'] as $key=>$label){
            $active=$view===$key;
            $html.='<a class="entity-nav-link'.($active?' is-active':'').'" href="?view='.$key.'"'.($active?' aria-current="page"':'').'>'.$label.'</a>';
        }
        $html.='<a class="entity-nav-link" href="?entity=m11_suppliers">Registrar y modificar</a></nav></section>';
        if($view!=='home'){
            $html.='<form class="filter-form" method="get" action="/modules/m11"><input type="hidden" name="view" value="'.$e($view).'">'
                .'<label>Buscar proveedor u orden<input type="search" name="q" value="'.$e($f['q']).'" maxlength="100"></label>'
                .'<label>Sucursal<select name="branch_id"><option value="">Todas las autorizadas</option>';
            foreach($data['branches'] as $branch)$html.='<option value="'.(int)$branch['id'].'"'.((int)$f['branch_id']===(int)$branch['id']?' selected':'').'>'.$e($branch['branch_code'].' · '.$branch['branch_name']).'</option>';
            $html.='</select></label><label>Estado de orden<select name="status"><option value="">Todos</option>';
            foreach(['DRAFT'=>'Borrador','ISSUED'=>'Emitida','PARTIALLY_RECEIVED'=>'Parcialmente recibida','CLOSED'=>'Cerrada','CANCELLED'=>'Cancelada'] as $key=>$label)$html.='<option value="'.$key.'"'.($f['status']===$key?' selected':'').'>'.$label.'</option>';
            $html.='</select></label><label>Recepción<select name="receipt_status"><option value="">Todos</option>';
            foreach(['DRAFT'=>'Pendiente','POSTED'=>'Recibida','CANCELLED'=>'Cancelada'] as $key=>$label)$html.='<option value="'.$key.'"'.($f['receipt_status']===$key?' selected':'').'>'.$label.'</option>';
            $html.='</select></label><button class="button button-secondary">Aplicar filtros</button></form>';
        }
        if($data['detail']!==null){$html.=self::detail($data['detail'],$e);return $html;}
        $html.='<section class="metric-grid" aria-label="Indicadores de compras">';
        foreach($data['summary'] as $label=>$value)$html.='<article class="metric-card"><span>'.$e($label).'</span><strong>'.$e($value).'</strong></article>';
        $html.='</section>';
        if($view==='purchases'){
            $html.='<section class="module-panel purchasing-panel"><h2>Órdenes y costo registrado</h2>'.self::orders($data['orders'],$e).'</section>';
            $html.='<section class="module-panel purchasing-panel"><h2>Recepciones pendientes y completadas</h2>'.self::receipts($data['receipts'],$e).'<p class="form-hint">Al registrar una recepción, M11 contabiliza una sola vez el documento relacionado en M04 mediante el servicio operativo de inventario.</p></section>';
        }
        if($view==='relations'){
            $html.='<section class="module-panel purchasing-panel"><h2>Proveedores e historial de compras</h2>'.self::suppliers($data['suppliers'],$e).'</section>';
            $html.='<section class="module-panel purchasing-panel"><h2>Productos adquiridos</h2>'.self::products($data['products'],$e).'</section>';
        }
        if($view==='analysis'){
            $html.='<section class="module-panel purchasing-panel"><h2>Compras por período y moneda</h2>'.self::periods($data['periods'],$e).'</section>';
            $html.='<section class="module-panel purchasing-panel"><h2>Proveedores con mayor volumen por moneda</h2>'.self::topSuppliers($data['top_suppliers'],$e).'</section>';
        }
        return $html;
    }

    private static function detail(array $detail,callable $e):string
    {
        if($detail['type']==='supplier'){
            $s=$detail['supplier'];$html='<section class="module-panel"><h2>'.$e($s['supplier_name']).' · '.$e($s['supplier_code']).'</h2>'
                .'<p>Estado: '.$e(UiText::value($s['status'])).' · Identificación: '.$e($s['tax_id']??'').'</p><h3>Compras del proveedor</h3>'.self::orders($detail['orders'],$e)
                .'<h3>Productos suministrados</h3>'.self::supplierProducts($detail['products'],$e).'</section>';
            return $html;
        }
        $p=$detail['product'];return '<section class="module-panel"><h2>'.$e($p['product_name']).' · '.$e($p['sku']).'</h2><h3>Precios de compra registrados</h3>'.self::prices($detail['prices'],$e).'</section>';
    }

    private static function orders(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay órdenes para los filtros seleccionados.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Orden</th><th>Fecha</th><th>Proveedor</th><th>Sucursal</th><th>Estado</th><th>Líneas</th><th>Importe registrado</th><th></th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td>'.$e($r['order_number']).'</td><td>'.$e($r['order_date']).'</td><td><a href="?view=relations&amp;supplier_id='.(int)($r['supplier_id']??0).'">'.$e($r['supplier_name']).'</a></td><td>'.$e($r['branch_name']).'</td><td>'.$e(UiText::value($r['status'])).'</td><td>'.$e($r['line_count']??'').'</td><td>'.$e($r['currency_code'].' '.self::money((int)$r['total_minor'])).'</td><td><a href="?entity=m11_purchase_orders&amp;action=view&amp;id='.(int)$r['id'].'">Ver orden</a></td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function receipts(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay recepciones para los filtros seleccionados.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Recepción</th><th>Fecha</th><th>Orden</th><th>Proveedor</th><th>Sucursal / almacén</th><th>Estado</th><th>Aceptado</th><th>Rechazado</th><th>Inventario</th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td><a href="?entity=m11_goods_receipts&amp;action=view&amp;id='.(int)$r['id'].'">'.$e($r['receipt_number']).'</a></td><td>'.$e($r['receipt_date']).'</td><td>'.$e($r['order_number']).'</td><td>'.$e($r['supplier_name']).'</td><td>'.$e($r['branch_name'].' · '.$r['warehouse_name']).'</td><td>'.$e(UiText::value($r['status'])).'</td><td>'.$e($r['accepted_quantity']).'</td><td>'.$e($r['rejected_quantity']).'</td><td>'.($r['inventory_document_id']!==null?'<a href="/modules/m4?entity=inventory_documents&amp;action=view&amp;id='.(int)$r['inventory_document_id'].'">Documento M04</a>':'Pendiente de contabilizar').'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function suppliers(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay proveedores disponibles.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Proveedor</th><th>Código</th><th>Estado</th><th>Órdenes visibles</th><th>Última compra</th><th></th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td>'.$e($r['supplier_name']).'</td><td>'.$e($r['supplier_code']).'</td><td>'.$e(UiText::value($r['status'])).'</td><td>'.$e($r['order_count']).'</td><td>'.$e($r['last_order']??'Sin compras').'</td><td><a href="?view=relations&amp;supplier_id='.(int)$r['id'].'">Historial</a></td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function periods(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay compras registradas para los filtros actuales.</p>';
        $max=0;foreach($rows as $row)$max=max($max,(int)$row['total_minor']);$html='<div class="report-bars">';
        foreach($rows as $r){$label=$r['period'].' · '.$r['currency_code'].' ('.$r['order_count'].' órdenes)';$html.='<p><span>'.$e($label).'</span> <meter min="0" max="'.$e($max).'" value="'.$e($r['total_minor']).'">'.$e($r['total_minor']).'</meter> '.$e(self::money((int)$r['total_minor'])).'</p>';}
        return $html.'</div>';
    }

    private static function topSuppliers(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay órdenes registradas.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Proveedor</th><th>Moneda</th><th>Órdenes</th><th>Volumen registrado</th><th></th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td>'.$e($r['supplier_name']).'</td><td>'.$e($r['currency_code']).'</td><td>'.$e($r['order_count']).'</td><td>'.$e(self::money((int)$r['total_minor'])).'</td><td><a href="?view=relations&amp;supplier_id='.(int)$r['id'].'">Ver proveedor</a></td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function supplierProducts(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay productos vinculados a este proveedor.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>SKU</th><th>Producto</th><th>SKU proveedor</th><th>Plazo (días)</th><th>Mínimo pedido</th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td>'.$e($r['sku']).'</td><td><a href="/modules/m4?view=relations&amp;product_id='.(int)$r['id'].'">'.$e($r['product_name']).'</a></td><td>'.$e($r['supplier_sku']??'').'</td><td>'.$e($r['lead_time_days']??'').'</td><td>'.$e($r['min_order_quantity']).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function products(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay productos comprados para los filtros seleccionados.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>SKU</th><th>Producto</th><th>Moneda</th><th>Unidades compradas</th><th>Órdenes</th><th>Última compra</th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td>'.$e($row['sku']).'</td><td><a href="?view=relations&amp;product_id='.(int)$row['id'].'">'.$e($row['product_name']).'</a></td><td>'.$e($row['currency_code']).'</td><td>'.$e($row['quantity_purchased']).'</td><td>'.$e($row['order_count']).'</td><td>'.$e($row['last_purchase']).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function prices(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay precios de compra registrados para este producto.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Fecha</th><th>Orden</th><th>Proveedor</th><th>Sucursal</th><th>Cantidad</th><th>Precio unitario</th><th>Estado</th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td>'.$e($r['order_date']).'</td><td>'.$e($r['order_number']).'</td><td><a href="?view=relations&amp;supplier_id='.(int)$r['supplier_id'].'">'.$e($r['supplier_name']).'</a></td><td>'.$e($r['branch_name']).'</td><td>'.$e($r['quantity']).'</td><td>'.$e($r['currency_code'].' '.self::money((int)$r['unit_price_minor'])).'</td><td>'.$e(UiText::value($r['status'])).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function money(int $minor):string
    {
        return number_format($minor/100,2,'.',',');
    }
}
