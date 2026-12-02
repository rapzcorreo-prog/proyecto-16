<?php
declare(strict_types=1);

namespace App\Modules\M19_QRTraceability\Views;

final class QRTraceabilityView
{
    public static function index(array $rows,string $search=''):string
    {
        $e=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<section class="module-summary"><p class="eyebrow">M19 · Trazabilidad QR</p><h2>Códigos QR de productos</h2>'
            .'<p>Los códigos se crean automáticamente al registrar productos en M04. Desde aquí puede consultarlos, descargarlos o imprimirlos.</p></section>'
            .'<section class="module-panel"><form class="filter-bar" method="get" action="/modules/m19"><label>Buscar producto'
            .'<input name="q" value="'.$e($search).'" maxlength="120"></label><button class="button button-secondary">Buscar</button></form>';
        if($rows===[])return $html.'<div class="empty-state"><h3>No hay códigos QR disponibles</h3><p>Los nuevos productos registrados en M04 aparecerán aquí automáticamente.</p></div></section>';
        $html.='<div class="table-wrap"><table class="qr-product-table"><thead><tr><th>QR</th><th>SKU</th><th>Producto</th><th>Creado</th><th>Acciones</th></tr></thead><tbody>';
        foreach($rows as $row){
            $id=(int)$row['qr_id'];
            $html.='<tr><td><img class="qr-preview" loading="lazy" src="/modules/m19/qr?id='.$id.'" alt="Código QR de '. $e($row['product_name']).'"></td>'
                .'<td>'.$e($row['sku']).'</td><td>'.$e($row['product_name']).'</td><td>'.$e($row['created_at']).'</td><td class="qr-actions">'
                .'<a class="button button-secondary" href="/modules/m19/download?id='.$id.'">Descargar SVG</a>'
                .'<a class="button button-secondary" href="/modules/m19/print?id='.$id.'">Imprimir</a></td></tr>';
        }
        return $html.'</tbody></table></div><p class="table-count">Se muestran hasta 200 códigos QR activos.</p></section>';
    }

    public static function printProduct(string $productName,string $svg):string
    {
        $e=static fn(string $value):string=>htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        return '<section class="qr-print-card"><h2>'.$e($productName).'</h2><div class="qr-print-image">'.$svg.'</div>'
            .'<button class="button button-primary" type="button" data-qr-print>Imprimir código QR</button>'
            .'<p>Escanee este código para consultar la ficha pública del producto.</p></section>';
    }

    public static function productPortal(array $product,?array $privateData=null):string
    {
        $e=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<section class="module-summary public-qr-summary"><p class="eyebrow">Ficha pública de producto</p><h2>'.$e($product['product_name']).'</h2>'
            .'<p>Información del producto registrada en Sistema 16.</p></section><section class="module-panel"><dl class="record-details">'
            .'<dt>SKU</dt><dd>'.$e($product['sku']).'</dd><dt>Categoría</dt><dd>'.$e($product['category']).'</dd>'
            .'<dt>Unidad base</dt><dd>'.$e($product['unit']).'</dd><dt>Estado</dt><dd>'.$e($product['status']).'</dd>';
        if($product['description']!=='')$html.='<dt>Descripción</dt><dd>'.$e($product['description']).'</dd>';
        $html.='</dl>';
        if($privateData!==null)$html.='<section class="qr-private-summary"><h3>Información privada</h3><p>Existencias totales: <strong>'.$e($privateData['stock_units']).'</strong></p></section>';
        else $html.='<p class="field-help">Las existencias y demás datos privados requieren una sesión autorizada de la empresa propietaria.</p><p><a href="/access">Iniciar sesión</a></p>';
        return $html.'</section>';
    }

    public static function companyPortal(array $data):string
    {
        $e=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $company=$data['company'];
        $name=(string)($company['trade_name']?:$company['legal_name']);
        $html='<section class="module-summary public-qr-summary"><p class="eyebrow">Portal empresarial · Sistema 16</p><h2>'.$e($name).'</h2>'
            .'<p>Consulta breve de la empresa y sus sucursales.</p></section>'
            .'<nav class="entity-nav" aria-label="Menú empresarial"><a class="entity-nav-link" href="#empresa">Empresa</a>'
            .'<a class="entity-nav-link" href="#sucursales">Sucursales ('.$e(count($data['branches'])).')</a></nav>'
            .'<section class="module-panel" id="empresa"><h2>Datos de la empresa</h2><dl class="record-details"><dt>Nombre legal</dt><dd>'.$e($company['legal_name'])
            .'</dd><dt>País</dt><dd>'.$e($company['country_code']).'</dd><dt>Moneda</dt><dd>'.$e($company['default_currency_code'])
            .'</dd><dt>Zona horaria</dt><dd>'.$e($company['default_timezone']).'</dd></dl></section>'
            .'<section class="module-panel" id="sucursales"><h2>Sucursales</h2>';
        if($data['branches']===[])$html.='<p class="empty-state">No hay sucursales registradas.</p>';
        else{$html.='<div class="entity-grid">';foreach($data['branches'] as $branch)$html.='<article class="entity-card"><h3>'.$e($branch['branch_name']).'</h3><p>Tipo: '.$e($branch['branch_type']).'</p><p>Estado: '.$e($branch['status']).'</p></article>';$html.='</div>';}
        return $html.'</section>';
    }
}
