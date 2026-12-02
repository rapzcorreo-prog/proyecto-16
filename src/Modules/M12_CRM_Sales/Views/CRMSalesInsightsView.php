<?php
declare(strict_types=1);

namespace App\Modules\M12_CRM_Sales\Views;


use App\Presentation\Shared\Components\UiText;
final class CRMSalesInsightsView
{
    public static function render(array $data,string $view):string
    {
        $e=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $f=$data['filters'];
        if(in_array($view,['queries','relations','analysis'],true))$view='overview';
        $html='<section class="module-summary"><p class="eyebrow">M12 · CRM y ventas</p><h2>Consulta y análisis comercial</h2><nav class="entity-nav" aria-label="Consultas de ventas">';
        $html.='<a class="entity-nav-link is-active" href="?view=overview" aria-current="page">Panel general</a>';
        $html.='<a class="entity-nav-link" href="?entity=m12_sales">Registrar y modificar</a></nav></section>';
        $html.='<form class="filter-form" method="get" action="/modules/m12"><input type="hidden" name="view" value="'.$e($view).'">'
            .'<label>Buscar venta o cliente<input type="search" name="q" value="'.$e($f['q']).'" maxlength="100"></label>'
            .'<label>Sucursal<select name="branch_id"><option value="">Todas las autorizadas</option>';
        foreach($data['branches'] as $branch)$html.='<option value="'.(int)$branch['id'].'"'.((int)$f['branch_id']===(int)$branch['id']?' selected':'').'>'.$e($branch['branch_code'].' · '.$branch['branch_name']).'</option>';
        $html.='</select></label><label>Estado<select name="status"><option value="">Todos</option>';
        foreach(['DRAFT'=>'Borrador','COMPLETED'=>'Completada','VOIDED'=>'Anulada','PARTIALLY_REFUNDED'=>'Reembolso parcial','REFUNDED'=>'Reembolsada'] as $key=>$label)$html.='<option value="'.$key.'"'.($f['status']===$key?' selected':'').'>'.$label.'</option>';
        $html.='</select></label><label>Desde<input type="date" name="from" value="'.$e($f['from']??'').'"></label>'
            .'<label>Hasta<input type="date" name="to" value="'.$e($f['to']??'').'"></label><button class="button button-secondary">Aplicar filtros</button></form>';
        if($data['detail']!==null){$html.=self::detail($data['detail'],$e);return $html;}
        $html.='<section class="metric-grid" aria-label="Indicadores de ventas">';
        foreach($data['summary'] as $label=>$value){
            if(in_array($label,['totals_by_currency','refunds_by_currency','average_by_currency'],true))continue;
            $html.='<article class="metric-card"><span>'.$e($label).'</span><strong>'.$e($value).'</strong></article>';
        }
        $html.='</section>';
        $html.='<section class="module-panel"><h2>Importe de ventas completadas por moneda</h2>'.self::currencyTotals($data['summary']['totals_by_currency'],$e)
            .'<h3>Ticket promedio por moneda</h3>'.self::currencyAverages($data['summary']['average_by_currency'],$e)
            .'<h3>Devoluciones reembolsadas</h3>'.self::currencyTotals($data['summary']['refunds_by_currency'],$e).'</section>';
        $html.='<section class="module-panel"><h2>Historial de ventas</h2>'.self::sales($data['sales'],$e).'</section>'
            .'<section class="module-panel"><h2>Devoluciones y reembolsos</h2>'.self::returns($data['returns'],$e).'</section>'
            .'<section class="module-panel"><h2>Ventas por período y moneda</h2>'.self::periods($data['periods'],$e).'</section>'
            .'<section class="module-panel"><h2>Ventas por sucursal</h2>'.self::branchSales($data['branch_sales'],$e).'</section>'
            .'<section class="module-panel"><h2>Métodos de pago</h2>'.self::payments($data['payments'],$e).'</section>'
            .'<section class="module-panel"><h2>Productos vendidos</h2>'.self::products($data['products'],$e).'</section>'
            .'<section class="module-panel"><h2>Clientes frecuentes y compras</h2>'.self::customers($data['customers'],$e).'</section>'
            .'<section class="module-panel"><h2>Sesiones de caja</h2>'.self::cashSessions($data['cash_sessions'],$e).'</section>'
            .'<section class="module-panel"><h2>Movimientos de caja</h2>'.self::cashMovements($data['cash_movements'],$e).'</section>'
            .'<section class="module-panel"><h2>Clientes registrados</h2>'.self::customerDirectory($data['customer_directory'],$e).'</section>';
        return $html;
    }

    private static function detail(array $detail,callable $e):string
    {
        if($detail['type']==='customer'){
            $c=$detail['customer'];$html='<section class="module-panel"><h2>'.$e($c['display_name']).' · '.$e($c['customer_code']).'</h2>'
                .'<p>Estado: '.$e(UiText::value($c['status'])).' · Correo: '.$e($c['email']??'').'</p><h3>Historial de compras</h3>';
            return $html.self::sales($detail['sales'],$e).'</section>';
        }
        $s=$detail['sale'];
        $html='<section class="module-panel"><h2>Venta '.$e($s['sale_number']).'</h2>'
            .'<dl class="record-details"><dt>Cliente</dt><dd>'.$e($s['customer_name']).'</dd><dt>Sucursal</dt><dd>'.$e($s['branch_name']).'</dd>'
            .'<dt>Canal</dt><dd>'.$e($s['channel_name']).'</dd><dt>Terminal</dt><dd>'.$e($s['terminal_code']??'').'</dd>'
            .'<dt>Fecha</dt><dd>'.$e($s['occurred_at']).'</dd><dt>Estado</dt><dd>'.$e(UiText::value($s['status'])).'</dd>'
            .'<dt>Subtotal</dt><dd>'.$e($s['currency_code'].' '.self::money((int)$s['subtotal_minor'])).'</dd>'
            .'<dt>Descuentos</dt><dd>'.$e($s['currency_code'].' '.self::money((int)$s['discount_minor'])).'</dd>'
            .'<dt>Impuestos</dt><dd>'.$e($s['currency_code'].' '.self::money((int)$s['tax_minor'])).'</dd>'
            .'<dt>Total</dt><dd>'.$e($s['currency_code'].' '.self::money((int)$s['total_minor'])).'</dd></dl>'
            .'<h3>Productos y precios</h3>'.self::saleLines($detail['lines'],$e)
            .'<h3>Pagos</h3>'.self::salePayments($detail['payments'],$e)
            .'<h3>Devoluciones</h3>'.self::returns($detail['returns'],$e)
            .'<h3>Movimientos de caja</h3>'.self::cashMovements($detail['cash_movements'],$e).'</section>';
        return $html;
    }

    private static function sales(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay ventas para los filtros seleccionados.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Venta</th><th>Fecha</th><th>Cliente</th><th>Sucursal</th><th>Estado</th><th>Líneas</th><th>Pagado</th><th>Total</th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td><a href="?view=queries&amp;sale_id='.(int)$r['id'].'">'.$e($r['sale_number']).'</a></td><td>'.$e($r['occurred_at']).'</td>'
            .'<td>'.($r['customer_id']!==null?'<a href="?view=relations&amp;customer_id='.(int)$r['customer_id'].'">'.$e($r['customer_name']).'</a>':$e($r['customer_name'])).'</td>'
            .'<td>'.$e($r['branch_name']).'</td><td>'.$e(UiText::value($r['status'])).'</td><td>'.$e($r['line_count']).'</td>'
            .'<td>'.$e($r['currency_code'].' '.self::money((int)$r['paid_minor'])).'</td><td>'.$e($r['currency_code'].' '.self::money((int)$r['total_minor'])).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function saleLines(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay líneas de venta.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Producto</th><th>Cantidad</th><th>Precio unitario</th><th>Descuento</th><th>Impuesto</th><th>Total línea</th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td><a href="/modules/m4?view=relations&amp;product_id='.(int)$r['product_id'].'">'.$e($r['sku'].' · '.$r['product_name']).'</a></td>'
            .'<td>'.$e($r['quantity'].' '.$r['symbol']).'</td><td>'.$e(self::money((int)$r['unit_price_minor'])).'</td><td>'.$e(self::money((int)$r['discount_minor'])).'</td>'
            .'<td>'.$e(self::money((int)$r['tax_minor'])).'</td><td>'.$e(self::money((int)$r['line_total_minor'])).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function salePayments(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay pagos registrados.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Método</th><th>Importe</th><th>Estado</th><th>Referencia</th><th>Fecha de pago</th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td>'.$e($r['payment_method']).'</td><td>'.$e($r['currency_code'].' '.self::money((int)$r['amount_minor'])).'</td><td>'.$e(UiText::value($r['status'])).'</td><td>'.$e($r['payment_reference']??'').'</td><td>'.$e($r['paid_at']??'').'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function returns(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay devoluciones registradas.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Devolución</th><th>Venta</th><th>Cliente</th><th>Sucursal</th><th>Fecha</th><th>Estado</th><th>Importe</th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td><a href="?entity=m12_sales_returns&amp;action=view&amp;id='.(int)$r['id'].'">'.$e($r['return_number']).'</a></td>'
            .'<td><a href="?view=queries&amp;sale_id='.(int)$r['sale_id'].'">'.$e($r['sale_number']).'</a></td><td>'.$e($r['customer_name']??'Consumidor final').'</td>'
            .'<td>'.$e($r['branch_name']??'').'</td><td>'.$e($r['occurred_at']).'</td><td>'.$e(UiText::value($r['status'])).'</td><td>'.$e(($r['currency_code']??'').' '.self::money((int)$r['total_minor'])).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function periods(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay ventas en el período seleccionado.</p>';
        $max=0;foreach($rows as $row)$max=max($max,(int)$row['total_minor']);$html='<div class="report-bars">';
        foreach($rows as $r){$label=$r['period'].' · '.$r['currency_code'].' ('.$r['sale_count'].' ventas)';$html.='<p><span>'.$e($label).'</span> <meter min="0" max="'.$e($max).'" value="'.$e($r['total_minor']).'">'.$e($r['total_minor']).'</meter> '.$e(self::money((int)$r['total_minor'])).'</p>';}
        return $html.'</div>';
    }

    private static function branchSales(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay ventas por sucursal en el período.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Sucursal</th><th>Moneda</th><th>Ventas</th><th>Total</th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td>'.$e($r['branch_name']).'</td><td>'.$e($r['currency_code']).'</td><td>'.$e($r['sale_count']).'</td><td>'.$e(self::money((int)$r['total_minor'])).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function payments(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay pagos confirmados.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Método</th><th>Moneda</th><th>Operaciones</th><th>Total pagado</th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td>'.$e($r['payment_method']).'</td><td>'.$e($r['currency_code']).'</td><td>'.$e($r['payment_count']).'</td><td>'.$e(self::money((int)$r['total_minor'])).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function customers(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay clientes con ventas en el período.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Cliente</th><th>Compras</th><th>Moneda</th><th>Total</th><th>Última compra</th><th></th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td>'.$e($r['display_name']).'</td><td>'.$e($r['sale_count']).'</td><td>'.$e($r['currency_code']).'</td><td>'.$e(self::money((int)$r['total_minor'])).'</td><td>'.$e($r['last_sale']).'</td><td><a href="?view=relations&amp;customer_id='.(int)$r['id'].'">Historial</a></td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function customerDirectory(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay clientes registrados para esta empresa.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Cliente</th><th>Código</th><th>Correo</th><th>Teléfono</th><th>Estado</th><th></th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td>'.$e($row['display_name']).'</td><td>'.$e($row['customer_code']).'</td><td>'.$e($row['email']??'').'</td><td>'.$e($row['phone']??'').'</td><td>'.$e(UiText::value($row['status'])).'</td><td><a href="?view=relations&amp;customer_id='.(int)$row['id'].'">Historial</a></td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function products(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay productos vendidos en el período.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Producto</th><th>Unidades</th><th>Moneda</th><th>Venta bruta registrada</th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td><a href="/modules/m4?view=relations&amp;product_id='.(int)$r['id'].'">'.$e($r['sku'].' · '.$r['product_name']).'</a></td><td>'.$e($r['quantity_sold']).'</td><td>'.$e($r['currency_code']).'</td><td>'.$e(self::money((int)$r['total_minor'])).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function cashSessions(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay sesiones de caja para el período.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Sucursal</th><th>Terminal</th><th>Apertura</th><th>Cierre</th><th>Estado</th><th>Fondo inicial</th><th>Entradas/salidas netas</th><th></th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td>'.$e($r['branch_name']).'</td><td>'.$e($r['terminal_code'].' · '.$r['terminal_name']).'</td><td>'.$e($r['opened_at']).'</td><td>'.$e($r['closed_at']??'').'</td><td>'.$e(UiText::value($r['status'])).'</td><td>'.$e(self::money((int)$r['opening_amount_minor'])).'</td><td>'.$e(self::money((int)$r['net_movement_minor'])).'</td><td><a href="?entity=m12_cash_register_sessions&amp;action=view&amp;id='.(int)$r['id'].'">Ver caja</a></td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function cashMovements(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay movimientos de caja en el período.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Fecha</th><th>Sucursal</th><th>Terminal</th><th>Sesión</th><th>Tipo</th><th>Importe</th><th>Referencia / detalle</th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td>'.$e($r['occurred_at']).'</td><td>'.$e($r['branch_name']).'</td><td>'.$e($r['terminal_code']).'</td><td><a href="?entity=m12_cash_register_sessions&amp;action=view&amp;id='.(int)$r['session_id'].'">#'.$e($r['session_id']).'</a></td><td>'.$e($r['movement_type']).'</td><td>'.$e(self::money((int)$r['amount_minor'])).'</td><td>'.$e(trim(($r['reference']??'').' '.($r['description']??''))).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function currencyTotals(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay importes para mostrar.</p>';
        $html='<ul class="summary-list">';
        foreach($rows as $r)$html.='<li><strong>'.$e($r['currency_code']).'</strong>: '.$e(self::money((int)($r['total_minor']??$r['refund_minor']??0))).'</li>';
        return $html.'</ul>';
    }

    private static function currencyAverages(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay ventas completadas para calcular el promedio.</p>';
        $html='<ul class="summary-list">';
        foreach($rows as $row)$html.='<li><strong>'.$e($row['currency_code']).'</strong>: '.$e(self::money((int)round((float)$row['average_minor']))).'</li>';
        return $html.'</ul>';
    }

    private static function money(int $minor):string
    {
        return number_format($minor/100,2,'.',',');
    }
}
