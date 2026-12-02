<?php
declare(strict_types=1);
namespace App\Modules\M16_EInvoicing\Controllers;
use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Core\Security\CsrfToken;
use App\Core\Support\ValidationException;
use App\Modules\M16_EInvoicing\Services\EInvoicingService;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Presentation\Shared\Controllers\RecordModuleController;
use App\Presentation\Shared\Views\BaseLayout;
use Throwable;

final readonly class EInvoicingController
{
    private RecordModuleController $records;

    public function __construct(
        private EInvoicingService $service,
        private AuthService $auth,
        private EnvironmentConfig $environment,
        private Logger $logger,
    ) {
        $this->records=new RecordModuleController($service,$auth,$environment,$logger,'M16','Facturación electrónica','/modules/m16','M16:einvoicing:read','M16:einvoicing:manage');
    }

    public function handle(Request $request):Response
    {
        if($request->method==='POST'&&($request->form['action']??'')==='simulate_from_m12_sale')return $this->simulateFromSale($request);
        $response=$this->records->handle($request);
        if($request->method==='GET'&&($request->query['entity']??'')==='m16_electronic_invoices'&&($request->query['action']??'')===''){
            if($response->status===200&&($identity=$this->auth->currentIdentity())!==null&&$this->auth->allows((int)$identity['id'],'M16:einvoicing:manage')){
                $context=$this->auth->companyContext();
                if($context!==null){
                    $this->service->setTenantContext($context);
                    try{
                        return new Response($this->insertIntoMain($response->body,$this->simulationForm()),$response->status,$response->headers);
                    }catch(Throwable $exception){
                        $this->logger->error('m16','No se pudo cargar el formulario de emisión simulada.',['exception'=>$exception::class]);
                        return new Response(BaseLayout::render('Emisión no disponible','<p class="error-message">No se pudo cargar el formulario de emisión simulada.</p>','/modules/m16',$identity),500);
                    }
                }
            }
        }
        if($request->method==='GET'&&$response->status===200&&($request->query['action']??'')==='view'&&($request->query['simulated']??'')==='1'&&($identity=$this->auth->currentIdentity())!==null){
            $notice='<p class="notice" role="status">Comprobante y respuesta simulados generados. No se envió información a SUNAT ni a otro operador.</p>';
            return new Response($this->insertIntoMain($response->body,$notice),$response->status,$response->headers);
        }
        return $response;
    }

    private function simulateFromSale(Request $request):Response
    {
        $identity=$this->auth->currentIdentity();
        if($identity===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm16']);
        $context=$this->auth->companyContext();
        if($context===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm16']);
        if(!$this->auth->allows((int)$identity['id'],'M16:einvoicing:manage'))return new Response(BaseLayout::render('Acceso denegado','<p class="error-message">No tiene permiso para emitir comprobantes.</p>','/modules/m16',$identity),403);
        if(!$this->localWriteAllowed($request))return new Response(BaseLayout::render('Escritura local deshabilitada','<p class="notice">Las escrituras de demostración solo se permiten desde localhost.</p>','/modules/m16',$identity),403);
        if(!CsrfToken::verify($request->form['csrf_token']??null))return new Response(BaseLayout::render('Solicitud no válida','<p class="error-message">El token CSRF no es válido. Recargue la página.</p>','/modules/m16',$identity),403);

        $this->service->setTenantContext($context);
        try{
            $rawSaleId=$request->form['sale_id']??null;
            $saleId=is_scalar($rawSaleId)?filter_var((string)$rawSaleId,FILTER_VALIDATE_INT):false;
            if($saleId===false||$saleId<1)throw new ValidationException('Seleccione una venta completada.');
            $rawKind=$request->form['document_kind']??'';
            $documentKind=is_scalar($rawKind)?(string)$rawKind:'';
            $invoiceId=$this->service->createFromSale((int)$saleId,$documentKind);
            return new Response('',303,['Location'=>'/modules/m16?entity=m16_electronic_invoices&action=view&id='.$invoiceId.'&simulated=1']);
        }catch(ValidationException $exception){
            $content='<p class="error-message" role="alert">'.htmlspecialchars($exception->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p>'.$this->simulationForm($request->form);
            return new Response(BaseLayout::render('Revisa la emisión','<a class="button button-secondary" href="/modules/m16?entity=m16_electronic_invoices">Volver a comprobantes</a>'.$content,'/modules/m16',$identity),422);
        }catch(Throwable $exception){
            $this->logger->error('m16','No se pudo completar la emisión simulada.',['exception'=>$exception::class]);
            return new Response(BaseLayout::render('Emisión no completada','<p class="error-message" role="alert">No se pudo generar el comprobante simulado. No se transmitió información a SUNAT.</p><a class="button button-secondary" href="/modules/m16?entity=m16_electronic_invoices">Volver a comprobantes</a>','/modules/m16',$identity),500);
        }
    }

    private function simulationForm(array $values=[]):string
    {
        $escape=static fn(mixed $value):string=>htmlspecialchars(is_scalar($value)?(string)$value:'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $sales=$this->service->eligibleSalesForSimulation();
        $selectedSale=is_scalar($values['sale_id']??null)?(string)$values['sale_id']:'';
        $defaultKind=is_scalar($values['document_kind']??null)?(string)$values['document_kind']:(string)($sales[0]['default_document_kind']??'BOLETA');
        $html='<section class="module-panel simulated-invoice-panel"><header class="panel-heading"><div><p class="eyebrow">Desde M12 · Clientes y ventas</p><h2>Generar comprobante simulado</h2><p>Recupera cliente, productos, cantidades, descuentos e impuestos de una venta completada y registra la respuesta local de prueba.</p></div></header>';
        $html.='<p class="notice">Modo de demostración: no se conecta con SUNAT ni con otro operador y el comprobante no tiene validez tributaria.</p>';
        if($sales===[])return $html.'<div class="empty-state"><h3>No hay ventas disponibles</h3><p>Se muestran ventas completadas de las sucursales autorizadas que aún no tienen comprobante.</p><a class="button button-secondary" href="/modules/m12">Ir a Clientes y ventas</a></div></section>';
        $html.='<form class="record-form simulated-invoice-form" method="post" action="/modules/m16?entity=m16_electronic_invoices">'
            .'<input type="hidden" name="csrf_token" value="'.$escape(CsrfToken::get()).'">'
            .'<input type="hidden" name="entity" value="m16_electronic_invoices">'
            .'<input type="hidden" name="action" value="simulate_from_m12_sale">'
            .'<label class="form-field">Venta completada<select name="sale_id" required><option value="">Seleccione una venta</option>';
        foreach($sales as $sale){
            $saleId=(string)$sale['id'];
            $amount=(string)$sale['currency_code'].' '.number_format(((int)$sale['total_minor'])/100,2,'.',',');
            $label=(string)$sale['sale_number'].' · '.(string)$sale['customer_name'].' · '.(string)$sale['occurred_at'].' · '.$amount;
            $html.='<option value="'.$escape($saleId).'"'.($selectedSale===$saleId?' selected':'').'>'.$escape($label).'</option>';
        }
        $html.='</select></label><label class="form-field">Tipo de comprobante<select name="document_kind" required>'
            .'<option value="FACTURA"'.($defaultKind==='FACTURA'?' selected':'').'>Factura simulada</option>'
            .'<option value="BOLETA"'.($defaultKind==='BOLETA'?' selected':'').'>Boleta de venta simulada</option>'
            .'</select></label><div class="workflow-builder-actions"><button class="button button-primary">Generar y validar (simulado)</button></div></form></section>';
        return $html;
    }

    private function insertIntoMain(string $body,string $content):string
    {
        $position=strrpos($body,'</main>');
        if($position===false)throw new \RuntimeException('La estructura de la página de M16 no contiene el contenedor principal.');
        return substr_replace($body,$content,$position,0);
    }

    private function localWriteAllowed(Request $request):bool
    {
        if($this->environment->environment!=='development')return false;
        $host=strtolower((string)($request->server['HTTP_HOST']??''));
        $host=preg_replace('/:\d+$/','',$host)??$host;
        return in_array($host,['localhost','127.0.0.1','[::1]'],true)&&in_array((string)($request->server['REMOTE_ADDR']??''),['127.0.0.1','::1'],true);
    }
}
