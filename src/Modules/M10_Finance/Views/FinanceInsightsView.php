<?php
declare(strict_types=1);

namespace App\Modules\M10_Finance\Views;


use App\Presentation\Shared\Components\UiText;
final class FinanceInsightsView
{
    public static function render(array $data):string
    {
        $e=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $f=$data['filters'];
        $html='<section class="module-summary"><p class="eyebrow">M10 · Finanzas</p><h2>Documentos, pagos y análisis financiero</h2>'
            .'<div class="button-row"><a class="button button-primary" href="?entity=m10_financial_documents">Registrar y modificar</a></div></section>';
        $html.='<form class="filter-form" method="get" action="/modules/m10">'
            .'<label>Buscar documento<input type="search" name="q" value="'.$e($f['q']).'" maxlength="100"></label>'
            .'<label>Sucursal<select name="branch_id"><option value="0">Todas las autorizadas</option>';
        foreach($data['branches'] as $branch)$html.='<option value="'.(int)$branch['id'].'"'.((int)$f['branch_id']===(int)$branch['id']?' selected':'').'>'.$e($branch['branch_code'].' · '.$branch['branch_name']).'</option>';
        $html.='</select></label><label>Tipo<select name="type"><option value="">Todos</option>';
        foreach(['EXPENSE'=>'Egreso','INCOME'=>'Ingreso','PAYABLE'=>'Documento por pagar','RECEIVABLE'=>'Documento por cobrar','ADJUSTMENT'=>'Ajuste'] as $key=>$label)$html.='<option value="'.$key.'"'.($f['type']===$key?' selected':'').'>'.$label.'</option>';
        $html.='</select></label><label>Estado<select name="status"><option value="">Todos</option>';
        foreach(['DRAFT'=>'Borrador','POSTED'=>'Contabilizado','CANCELLED'=>'Anulado'] as $key=>$label)$html.='<option value="'.$key.'"'.($f['status']===$key?' selected':'').'>'.$label.'</option>';
        $html.='</select></label><label>Moneda<input name="currency" value="'.$e($f['currency']).'" maxlength="8"></label>'
            .'<button class="button button-secondary">Aplicar filtros</button></form>';
        $html.='<section class="module-panel finance-summary-panel"><h2>Resumen por tipo, estado y moneda</h2>'.self::summary($data['summary'],$e).'</section>';
        $html.='<section class="module-panel finance-documents-panel"><h2>Documentos financieros</h2>'.self::documents($data['documents'],$e).'</section>'
            .'<section class="module-panel finance-payments-panel"><h2>Pagos registrados</h2><p>Solo incluye registros de pago presentes en M10; los anulados se muestran aparte y no reducen el saldo derivado. No representa conciliación bancaria.</p>'.self::payments($data['payments'],$e).'</section>';
        $html.='<section class="module-panel finance-period-panel"><h2>Documentos contabilizados por período</h2><p class="finance-chart-caption">Importes registrados agrupados por mes, tipo y moneda. Cada moneda se compara por separado.</p>'.self::periods($data['periods'],$e).'</section>';
        $html.='<p class="form-hint finance-note">El esquema conserva documentos y pagos registrados, pero no un libro contable, bancos, conciliaciones, facturas de proveedores/cliente ni costos operativos. PAYABLE/RECEIVABLE son tipos documentales disponibles, no submayores de cuentas por pagar/cobrar.</p>';
        return $html;
    }

    private static function summary(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay documentos para estos filtros.</p>';
        $html='<div class="finance-overview-stats">'.self::financialStats($rows,$e).'<div class="table-wrap"><table><thead><tr><th>Tipo</th><th>Estado</th><th>Moneda</th><th>Documentos</th><th>Importe documentado</th><th>Saldo derivado</th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td>'.$e($row['document_type']).'</td><td>'.$e(UiText::value($row['status'])).'</td><td>'.$e($row['currency_code']).'</td><td>'.$e($row['document_count']).'</td><td>'.$e(self::money((int)$row['total_minor'])).'</td><td>'.$e(self::money((int)$row['balance_minor'])).'</td></tr>';
        return $html.'</tbody></table></div></div>';
    }

    private static function financialStats(array $rows,callable $e):string
    {
        $totals=[];
        foreach($rows as $row){
            if($row['status']!=='POSTED'||!in_array($row['document_type'],['INCOME','EXPENSE'],true))continue;
            $currency=(string)$row['currency_code'];
            $type=(string)$row['document_type'];
            $totals[$currency][$type]['amount']=($totals[$currency][$type]['amount']??0)+(int)$row['total_minor'];
            $totals[$currency][$type]['count']=($totals[$currency][$type]['count']??0)+(int)$row['document_count'];
        }
        if($totals===[])return '<p class="empty-state finance-empty-stat">No hay ingresos o egresos contabilizados para calcular estadísticas.</p>';
        $html='<div class="finance-stat-grid" aria-label="Estadísticas financieras">';
        foreach($totals as $currency=>$types){
            foreach(['INCOME'=>'Ingresos contabilizados','EXPENSE'=>'Egresos contabilizados'] as $type=>$label){
                if(!isset($types[$type]))continue;
                $html.='<article class="finance-stat-card finance-stat-card--'.strtolower($type).'"><span>'.$e($label).' · '.$e($currency).'</span>'
                    .'<strong>'.$e(self::money((int)$types[$type]['amount'])).'</strong>'
                    .'<small>'.$e($types[$type]['count']).' documento(s) contabilizado(s)</small></article>';
            }
        }
        return $html.'</div>';
    }

    private static function documents(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay documentos financieros para estos filtros.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Documento</th><th>Fecha</th><th>Tipo</th><th>Sucursal</th><th>Estado</th><th>Categoría / centro</th><th>Actor</th><th>Moneda</th><th>Total</th><th>Pagado</th><th>Saldo derivado</th><th></th></tr></thead><tbody>';
        foreach($rows as $row){
            $balance=$row['balance_minor']===null?'—':self::money((int)$row['balance_minor']);
            $html.='<tr><td>'.$e($row['document_number']).'</td><td>'.$e($row['document_date']).'</td><td>'.$e($row['document_type']).'</td><td>'.$e($row['branch_name']).'</td><td>'.$e(UiText::value($row['status'])).'</td>'
                .'<td>'.$e(trim(($row['category_name']??'').' / '.($row['cost_center_name']??''),' /')).'</td><td>'.$e($row['actor_name']??'').'</td><td>'.$e($row['currency_code']).'</td>'
                .'<td>'.$e(self::money((int)$row['total_minor'])).'</td><td>'.$e(self::money((int)$row['paid_minor'])).'</td><td>'.$e($balance).'</td>'
                .'<td><a href="?entity=m10_financial_documents&amp;action=view&amp;id='.(int)$row['id'].'">Ver</a></td></tr>';
        }
        return $html.'</tbody></table></div>';
    }

    private static function payments(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay pagos registrados en el período.</p>';
        $html=self::paymentBars($rows,$e).'<div class="table-wrap"><table><thead><tr><th>Moneda</th><th>Método</th><th>Estado</th><th>Registros</th><th>Importe</th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td>'.$e($row['currency_code']).'</td><td>'.$e($row['payment_method']).'</td><td>'.$e(UiText::value($row['status'])).'</td><td>'.$e($row['payment_count']).'</td><td>'.$e(self::money((int)$row['total_minor'])).'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function paymentBars(array $rows,callable $e):string
    {
        $byCurrency=[];
        foreach($rows as $row)$byCurrency[(string)$row['currency_code']][]=$row;
        $html='<div class="finance-payment-charts">';
        foreach($byCurrency as $currency=>$currencyRows){
            $maximum=max(array_map(static fn(array $row):int=>(int)$row['total_minor'],$currencyRows));
            $html.='<section class="finance-currency-chart"><h3>'.$e($currency).'</h3><div class="finance-chart">';
            foreach($currencyRows as $row){
                $amount=(int)$row['total_minor'];
                $width=$maximum>0?max(0,min(100,(int)round($amount/$maximum*100))):0;
                $html.='<div class="finance-chart-row finance-chart-row--payment"><div class="finance-chart-label"><strong>'.$e(UiText::value($row['payment_method'])).'</strong><span>'
                    .$e(UiText::value($row['status'])).' · '.$e($row['payment_count']).' registro(s)</span></div>'
                    .'<meter class="finance-chart-meter" min="0" max="100" value="'.$width.'" aria-label="Proporción relativa del importe">'.$width.'%</meter><strong class="finance-chart-value">'.$e(self::money($amount)).'</strong></div>';
            }
            $html.='</div></section>';
        }
        return $html.'</div>';
    }

    private static function periods(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay documentos contabilizados en el período.</p>';
        $byCurrency=[];
        foreach($rows as $row)$byCurrency[(string)$row['currency_code']][]=$row;
        $html='<div class="finance-period-charts">';
        foreach($byCurrency as $currency=>$currencyRows){
            $maximum=max(array_map(static fn(array $row):int=>(int)$row['total_minor'],$currencyRows));
            $html.='<section class="finance-currency-chart"><h3>'.$e($currency).'</h3><div class="finance-chart">';
            foreach($currencyRows as $row){
                $amount=(int)$row['total_minor'];
                $width=$maximum>0?max(0,min(100,(int)round($amount/$maximum*100))):0;
                $type=strtolower((string)$row['document_type']);
                $html.='<div class="finance-chart-row finance-chart-row--'.$e($type).'"><div class="finance-chart-label"><strong>'.$e($row['period']).' · '.$e(UiText::value($row['document_type'])).'</strong><span>'
                    .$e($row['document_count']).' documento(s)</span></div>'
                    .'<meter class="finance-chart-meter" min="0" max="100" value="'.$width.'" aria-label="Proporción relativa del importe">'.$width.'%</meter><strong class="finance-chart-value">'.$e(self::money($amount)).'</strong></div>';
            }
            $html.='</div></section>';
        }
        return $html.'</div>';
    }

    private static function money(int $minor):string{return number_format($minor/100,2,'.',',');}
}
