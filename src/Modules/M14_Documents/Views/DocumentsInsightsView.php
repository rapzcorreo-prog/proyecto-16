<?php
declare(strict_types=1);

namespace App\Modules\M14_Documents\Views;


use App\Presentation\Shared\Components\UiText;
final class DocumentsInsightsView
{
    public static function render(array $data,string $view):string
    {
        $e=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $f=$data['filters'];
        $html='<section class="module-summary"><p class="eyebrow">M14 · Documentos</p><h2>Documentos, versiones e historial</h2><nav class="entity-nav" aria-label="Consultas documentales">';
        foreach(['documents'=>'Documentos','history'=>'Versiones e historial','entities'=>'Entidades relacionadas'] as $key=>$label){
            $active=$view===$key;
            $html.='<a class="entity-nav-link'.($active?' is-active':'').'" href="?view='.$key.'"'.($active?' aria-current="page"':'').'>'.$label.'</a>';
        }
        $html.='<a class="entity-nav-link" href="?entity=m14_documents">Registros documentales</a></nav></section>';
        if($view!=='home'){
            $html.='<form class="filter-form" method="get" action="/modules/m14"><input type="hidden" name="view" value="'.$e($view).'">'
                .'<label>Buscar código, título o entidad<input type="search" name="q" value="'.$e($f['q']).'" maxlength="100"></label>'
                .'<label>Sucursal<select name="branch_id"><option value="0">Todas las autorizadas y generales</option>';
            foreach($data['branches'] as $branch)$html.='<option value="'.(int)$branch['id'].'"'.((int)$f['branch_id']===(int)$branch['id']?' selected':'').'>'.$e($branch['branch_code'].' · '.$branch['branch_name']).'</option>';
            $html.='</select></label><label>Estado<select name="status"><option value="">Todos</option>';
            foreach(['ACTIVE'=>'Activo','ARCHIVED'=>'Archivado','DELETED'=>'Eliminado'] as $key=>$label)$html.='<option value="'.$key.'"'.($f['status']===$key?' selected':'').'>'.$label.'</option>';
            $html.='</select></label><button class="button button-secondary">Aplicar filtros</button></form>';
        }
        $html.='<section class="metric-grid" aria-label="Resumen documental">';
        $summaryByStatus=[];
        foreach($data['summary'] as $row)$summaryByStatus[(string)$row['status']]=$row;
        foreach(['ACTIVE'=>'activos','ARCHIVED'=>'archivados','DELETED'=>'eliminados'] as $status=>$label){
            $row=$summaryByStatus[$status]??['document_count'=>0,'size_bytes'=>0];
            $html.='<article class="metric-card"><span>Documentos '.$label.'</span><strong>'.$e($row['document_count']).'</strong><span>'.$e(number_format((int)$row['size_bytes']/1024,1)).' KiB</span></article>';
        }
        $html.='</section>';
        if($view==='documents')$html.='<section class="module-panel"><h2>Documentos</h2>'.self::documents($data['documents'],$e).'</section>';
        if($view==='history')$html.='<section class="module-panel"><h2>Versiones e historial</h2><p>El actor y la fecha provienen del registro de cada versión; la integridad SHA-256 se verifica antes de descargar.</p>'.self::versions($data['versions'],$e).'</section>';
        if($view==='entities')$html.='<section class="module-panel"><h2>Entidades relacionadas</h2>'.self::links($data['links'],$e).'</section>';
        return $html;
    }

    private static function documents(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay documentos para estos filtros.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Código</th><th>Título</th><th>Sucursal</th><th>Estado</th><th>Propietario</th><th>Creado</th><th>Versiones</th><th>SHA-256 actual</th><th>Archivo</th></tr></thead><tbody>';
        foreach($rows as $row){
            $download=$row['status']==='ACTIVE'?'<a href="/modules/m14/download?id='.(int)$row['id'].'">Descargar verificado</a>':'—';
            $html.='<tr><td>'.$e($row['document_code']).'</td><td>'.$e($row['title']).'</td><td>'.$e($row['branch_name']??'Toda la empresa').'</td><td>'.$e(UiText::value($row['status'])).'</td>'
                .'<td>'.$e($row['owner_name']??'').'</td><td>'.$e($row['created_at']).'</td><td>'.$e($row['version_count']??0).' / v'.$e($row['version_number']??'—').'</td>'
                .'<td><code>'.$e($row['checksum_sha256']??'No disponible').'</code></td><td>'.$download.'</td></tr>';
        }
        return $html.'</tbody></table></div>';
    }

    private static function versions(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay versiones para estos filtros.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Documento</th><th>Versión</th><th>Fecha</th><th>Actor</th><th>Cambio</th><th>Archivo</th><th>Tamaño</th><th>SHA-256</th><th></th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td>'.$e($row['document_code'].' · '.$row['title']).'</td><td>v'.$e($row['version_number']).'</td><td>'.$e($row['created_at']).'</td><td>'.$e($row['actor_name']??'').'</td>'
            .'<td>'.$e($row['change_note']??'').'</td><td>'.$e($row['file_name']??'').'</td><td>'.$e(number_format((int)$row['file_size_bytes']/1024,1)).' KiB</td>'
            .'<td><code>'.$e($row['checksum_sha256']).'</code></td><td>'.($row['status']==='ACTIVE'?'<a href="/modules/m14/download?id='.(int)$row['document_id'].'&amp;version_id='.(int)$row['version_id'].'">Descargar</a>':'—').'</td></tr>';
        return $html.'</tbody></table></div>';
    }

    private static function links(array $rows,callable $e):string
    {
        if($rows===[])return '<p class="empty-state">No hay vínculos con otras entidades registrados.</p>';
        $html='<div class="table-wrap"><table><thead><tr><th>Documento</th><th>Módulo</th><th>Entidad</th><th>ID relacionado</th><th>Relación</th><th>Fecha</th></tr></thead><tbody>';
        foreach($rows as $row)$html.='<tr><td>'.$e($row['document_code'].' · '.$row['title']).'</td><td>'.$e($row['module_code']).'</td><td>'.$e($row['entity_type']).'</td><td>'.$e($row['entity_id']).'</td><td>'.$e($row['relationship_code']).'</td><td>'.$e($row['created_at']).'</td></tr>';
        return $html.'</tbody></table></div>';
    }
}
