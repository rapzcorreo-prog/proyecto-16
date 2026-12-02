<?php
declare(strict_types=1);

namespace App\Modules\M03_Telemetry\Controllers;

use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Core\Security\CsrfToken;
use App\Core\Support\ValidationException;
use App\Modules\M03_Telemetry\Services\TelemetryService;
use App\Modules\M03_Telemetry\Views\TelemetryView;
use App\Modules\M03_Telemetry\Views\TelemetryInsightsView;
use App\Presentation\Shared\Views\BaseLayout;
use App\Modules\M05_UserAccess\Services\AuthService;
use Throwable;

final readonly class TelemetryController
{
    public function __construct(private TelemetryService $service,private EnvironmentConfig $environment,private Logger $logger,private ?AuthService $auth=null){}
    public function handle(Request $request):Response
    {
        $identity=$this->auth?->currentIdentity();
        if($identity===null)return new Response('',303,['Location'=>'/access']);
        $tenant=$this->auth?->companyContext();
        if($tenant===null)return new Response('',303,['Location'=>'/access']);
        $this->service->setTenantContext($tenant);
        if(!$this->auth->allows((int)$identity['id'],'M03:telemetry:read'))return $this->page($request,'Acceso denegado','<p class="error-message">No tiene el permiso de consulta requerido para M03.</p>',403);
        if($request->method==='GET'&&(!isset($request->query['entity'])||trim((string)$request->query['entity'])==='')){
            try{
                $view=$this->string($request->query,'view')?:'dashboard';
                if(!in_array($view,['dashboard','overview','queries','relations','analysis'],true))throw new ValidationException('La consulta solicitada no está disponible.');
                $filters=$view==='dashboard'?[]:$request->query;
                $data=$this->service->analyticsData($filters);
                return $this->page($request,'M03 · Telemetría',TelemetryInsightsView::render($data,$view));
            }catch(ValidationException $exception){
                return $this->page($request,'Consulta no válida','<p class="error-message">'.htmlspecialchars($exception->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a href="/modules/m3?view=overview">Volver al panel</a>',422);
            }
        }
        $source=$request->method==='POST'?$request->form:$request->query;$entity=$this->string($source,'entity');$error=null;
        if($request->method==='POST'){
            if(!$this->auth->allows((int)$identity['id'],'M03:telemetry:manage'))return $this->page($request,'Acceso denegado','<p class="error-message">No tiene autorización para modificar monitoreo.</p>',403);
            if(!$this->localWriteAllowed($request))return $this->page($request,'Escritura local deshabilitada','<p class="notice">Las escrituras requieren entorno development y conexión loopback.</p>',403);
            if(!CsrfToken::verify($request->form['csrf_token']??null))return $this->page($request,'Solicitud no válida','<p class="notice">CSRF rechazado. Recargue el formulario.</p>',403);
            try{$action=$this->string($request->form,'action');$id=(int)($request->form['id']??0);if($action==='save')$this->service->save($entity,$request->form,$id>0?$id:null);elseif($action==='archive')$this->service->archive($entity,$id);elseif($action==='transition')$this->service->transition($entity,$id,$this->string($request->form,'transition'),$this->string($request->form,'notes'));elseif($action==='evaluate')$this->service->evaluateRule($id,$this->string($request->form,'observed_value'),$this->string($request->form,'source_reference')?:null);else throw new ValidationException('La acción solicitada no está disponible.');return new Response('',303,['Location'=>$request->path.'?entity='.$entity]);}
            catch(Throwable $exception){$error=$exception instanceof ValidationException?$exception->getMessage():'La operación no pudo completarse.';if(!$exception instanceof ValidationException)$this->logger->error('m03','Falló una operación de monitoreo.',['exception'=>$exception::class]);}
        }
        try {
            $entities=$this->service->entities();
            $definition=$entity!==''?$this->service->entity($entity):null;
            $mode=$this->string($request->query,'action');
            $record=null;$listing=['rows'=>[],'total'=>0,'page'=>1,'pages'=>1];
            if($definition!==null){$id=(int)($request->query['id']??0);if(in_array($mode,['edit','view'],true)&&$id>0)$record=$this->service->find($entity,$id);if($mode==='edit'&&$record===null)$mode='new';if($mode==='new')$record=null;if(!in_array($mode,['edit','new','view'],true))$listing=$this->service->list($entity,$request->query);}
            $related=[];if($mode==='view'&&$entity==='monitoring_alerts'&&$record!==null)$related=$this->service->alertEvents((int)$record['id']);
            $content=TelemetryView::render('M03 · Telemetría','Telemetría y monitoreo',$entities,$entity,$definition,$listing,$record,$mode==='edit'||$mode==='new'?'form':($mode==='view'?'detail':'list'),$error,fn(string $lookup,array $context=[]):array=>$this->service->options($lookup,$context),$related);
            return $this->page($request,'M03 · Telemetría',$content);
        }
        catch(Throwable $exception){$this->logger->error('m03','No se pudo cargar la pantalla de monitoreo.',['exception'=>$exception::class]);return $this->page($request,'Sección no disponible','<p class="notice">La sección solicitada no existe.</p>',404);}
    }
    private function page(Request $request,string $title,string $content,int $status=200):Response{return new Response(BaseLayout::render($title,$content,$request->path,$this->auth?->currentIdentity()),$status);}
    private function localWriteAllowed(Request $request):bool{if($this->environment->environment!=='development')return false;$host=strtolower((string)($request->server['HTTP_HOST']??''));$remote=(string)($request->server['REMOTE_ADDR']??'');$host=preg_replace('/:\d+$/','',$host)??$host;return in_array($host,['localhost','127.0.0.1','[::1]'],true)&&in_array($remote,['127.0.0.1','::1'],true);}
    private function string(array $values,string $key):string{$value=$values[$key]??'';return is_scalar($value)?trim((string)$value):'';}
}
