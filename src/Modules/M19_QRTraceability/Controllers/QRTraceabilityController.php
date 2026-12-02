<?php
declare(strict_types=1);

namespace App\Modules\M19_QRTraceability\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\CompanyContext;
use App\Core\Support\ValidationException;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M19_QRTraceability\Services\QRTraceabilityService;
use App\Modules\M19_QRTraceability\Views\QRTraceabilityView;
use App\Presentation\Shared\Views\BaseLayout;

final readonly class QRTraceabilityController
{
    public function __construct(private QRTraceabilityService $service,private AuthService $auth) {}

    public function handle(Request $request):Response
    {
        return match($request->path){
            '/modules/m19'=>$this->index($request),
            '/modules/m19/qr'=>$this->qrImage($request,false),
            '/modules/m19/download'=>$this->qrImage($request,true),
            '/modules/m19/print'=>$this->printQr($request),
            '/qr/product'=>$this->productPortal($request),
            '/qr/company'=>$this->companyPortal($request),
            default=>new Response('Página no encontrada.',404,['Content-Type'=>'text/plain; charset=UTF-8']),
        };
    }

    private function index(Request $request):Response
    {
        $identity=$this->auth->currentIdentity();
        if($identity===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm19']);
        if(!$this->auth->allows((int)$identity['id'],'M19:qr_traceability:read'))return $this->message('Acceso denegado','No tiene permiso para consultar los códigos QR.',403);
        $context=$this->auth->companyContext();
        if(!$context instanceof CompanyContext)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm19']);
        $this->service->setTenantContext($context);
        $search=is_scalar($request->query['q']??null)?trim((string)$request->query['q']):'';
        return $this->page('M19 · Trazabilidad QR',QRTraceabilityView::index($this->service->productIdentifiers(['q'=>$search]),$search),$identity);
    }

    private function qrImage(Request $request,bool $download):Response
    {
        $identity=$this->auth->currentIdentity();
        if($identity===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm19']);
        if(!$this->auth->allows((int)$identity['id'],'M19:qr_traceability:read'))return $this->message('Acceso denegado','No tiene permiso para descargar códigos QR.',403);
        $context=$this->auth->companyContext();
        if(!$context instanceof CompanyContext)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm19']);
        $this->service->setTenantContext($context);
        $id=is_scalar($request->query['id']??null)?(int)$request->query['id']:0;
        try{$svg=$this->service->productQrSvg($id);}
        catch(ValidationException){return $this->message('Código QR no disponible','El código no existe para la empresa activa o ya no está disponible.',404);}
        $headers=['Content-Type'=>'image/svg+xml; charset=UTF-8','Content-Length'=>(string)strlen($svg),'Cache-Control'=>'private, no-store'];
        if($download)$headers['Content-Disposition']='attachment; filename="producto-qr.svg"';
        else $headers['Content-Disposition']='inline';
        return new Response($svg,200,$headers);
    }

    private function printQr(Request $request):Response
    {
        $identity=$this->auth->currentIdentity();
        if($identity===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm19']);
        if(!$this->auth->allows((int)$identity['id'],'M19:qr_traceability:read'))return $this->message('Acceso denegado','No tiene permiso para imprimir códigos QR.',403);
        $context=$this->auth->companyContext();
        if(!$context instanceof CompanyContext)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm19']);
        $this->service->setTenantContext($context);
        $id=is_scalar($request->query['id']??null)?(int)$request->query['id']:0;
        try{
            $svg=$this->service->productQrSvg($id);
            $product=$this->service->productQrDetails($id);
            return $this->page('Imprimir código QR',QRTraceabilityView::printProduct((string)$product['product_name'],$svg),$identity);
        }catch(ValidationException){return $this->message('Código QR no disponible','El código no existe para la empresa activa o ya no está disponible.',404);}
    }

    private function productPortal(Request $request):Response
    {
        try{$product=$this->service->resolveProductToken(is_scalar($request->query['t']??null)?(string)$request->query['t']:'');}
        catch(ValidationException){return $this->publicUnavailable();}
        $identity=$this->privateAccess((int)$product['company_id']);
        $privateData=$identity===null?null:$this->service->productPrivateData((int)$product['company_id'],(int)$product['product_id'],(int)$identity['id']);
        $content=QRTraceabilityView::productPortal($product,$privateData);
        return new Response(BaseLayout::render('Ficha de producto', $content, null, $identity),200,['Cache-Control'=>'private, no-store']);
    }

    private function companyPortal(Request $request):Response
    {
        try{$companyId=$this->service->resolveCompanyToken(is_scalar($request->query['t']??null)?(string)$request->query['t']:'');}
        catch(ValidationException){return $this->publicUnavailable();}
        $data=$this->service->companyPortalData($companyId);
        return new Response(BaseLayout::render('Consulta empresarial',QRTraceabilityView::companyPortal($data)),200,['Cache-Control'=>'no-store','X-Robots-Tag'=>'noindex, nofollow']);
    }

    private function privateAccess(int $companyId):?array
    {
        $identity=$this->auth->currentIdentity();
        $context=$identity===null?null:$this->auth->companyContext();
        $this->service->setTenantContext($context);
        if(!$identity||!$context instanceof CompanyContext||$context->companyId!==$companyId||!$this->auth->allows((int)$identity['id'],'M04:inventory:read'))return null;
        return $identity;
    }

    private function publicUnavailable():Response
    {
        $content='<section class="module-panel"><p class="error-message">El código QR no es válido o la información ya no está disponible.</p></section>';
        return new Response(BaseLayout::render('Información no disponible',$content),404,['Cache-Control'=>'no-store']);
    }

    private function message(string $title,string $message,int $status):Response
    {
        $content='<section class="module-panel"><p class="error-message">'.htmlspecialchars($message,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a class="button button-secondary" href="/modules/m19">Volver a trazabilidad QR</a></section>';
        return new Response(BaseLayout::render($title,$content,'/modules/m19',$this->auth->currentIdentity()),$status);
    }

    private function page(string $title,string $content,array $identity):Response
    {
        return new Response(BaseLayout::render($title,$content,'/modules/m19',$identity));
    }
}
