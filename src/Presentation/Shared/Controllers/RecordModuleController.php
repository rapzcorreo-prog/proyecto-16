<?php
declare(strict_types=1);

namespace App\Presentation\Shared\Controllers;

use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Core\Security\CsrfToken;
use App\Core\Support\EntityService;
use App\Core\Support\ValidationException;
use App\Modules\M04_Inventory\Services\InventoryService;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M05_UserAccess\Services\UserAccessService;
use App\Modules\M07_Planning\Services\PlanningService;
use App\Presentation\Shared\Components\RecordPage;
use App\Presentation\Shared\Views\BaseLayout;
use App\Presentation\Shared\Views\ModuleLandingView;
use App\Presentation\Shared\Views\OperationalInsightsView;
use Throwable;

final readonly class RecordModuleController
{
    public function __construct(
        private EntityService $service,
        private AuthService $auth,
        private EnvironmentConfig $environment,
        private Logger $logger,
        private string $moduleCode,
        private string $moduleTitle,
        private string $path,
        private string $readPermission,
        private string $writePermission,
        private array $navigationGroups = [],
        private ?string $dashboardUrl = null,
    ) {}

    public function handle(Request $request):Response
    {
        $identity=$this->auth->currentIdentity();
        if($identity===null)return new Response('',303,['Location'=>'/modules/m5/login?next='.rawurlencode($request->path)]);
        $tenant=$this->auth->companyContext();
        if($tenant===null)return new Response('',303,['Location'=>'/access?next='.rawurlencode($request->path)]);
        if(method_exists($this->service,'setTenantContext'))$this->service->setTenantContext($tenant);
        $requestedEntity=$this->value($request->method==='POST'?$request->form:$request->query,'entity');
        if(!$this->auth->allows((int)$identity['id'],$this->permissionForEntity($requestedEntity,false)))return $this->page('Acceso denegado','<p class="error-message">No tiene el permiso de consulta requerido.</p>',403);
        $canWrite=$this->auth->allows((int)$identity['id'],$this->permissionForEntity($requestedEntity,true));
        if($request->method==='GET'&&in_array($this->value($request->query,'action'),['new','edit'],true)&&!$canWrite)return $this->page('Acceso denegado','<p class="error-message">No tiene permiso para editar esta secciÃ³n.</p>',403);
        $error=null;
        if($request->method==='POST'){
            if(!$this->localWriteAllowed($request))return $this->page('Escritura local deshabilitada','<p class="notice">Las escrituras de demostración solo se permiten desde localhost.</p>',403);
            if(!$this->auth->allows((int)$identity['id'],$this->permissionForEntity($requestedEntity,true)))return $this->page('Acceso denegado','<p class="error-message">No tiene autorización para modificar esta sección.</p>',403);
            if(!CsrfToken::verify($request->form['csrf_token']??null))return $this->page('Solicitud no válida','<p class="error-message">El token CSRF no es válido. Recargue la página.</p>',403);
            try {
                $action=$this->value($request->form,'action');
                $entity=$this->value($request->form,'entity');
                $id=(int)($request->form['id']??0);
                if($action==='save')$this->service->save($entity,$request->form,$id>0?$id:null);
                elseif($action==='archive')$this->service->archive($entity,$id);
                elseif($action==='post_document'&&$this->service instanceof InventoryService)$this->service->postDocument($id);
                elseif($action==='start_count'&&$this->service instanceof InventoryService)$this->service->startCountSession($id);
                elseif($action==='reconcile_count'&&$this->service instanceof InventoryService)$this->service->reconcileCountSession($id);
                elseif($action==='transition_schedule'&&$this->service instanceof PlanningService)$this->service->transitionSchedule($id,$this->value($request->form,'transition'));
                elseif($action==='revoke_sessions'&&$this->service instanceof UserAccessService)$this->service->revokeUserSessions($id);
                elseif($action==='domain_action'&&method_exists($this->service,'performAction'))$this->service->performAction($entity,$id,$this->value($request->form,'domain_action'),$request->form);
                else throw new ValidationException('La operación solicitada no está disponible.');
                $result=method_exists($this->service,'consumeActionResult')?$this->service->consumeActionResult():null;
                if(is_array($result)&&session_status()===PHP_SESSION_ACTIVE)$_SESSION['_s16_module_result']=$result;
                return new Response('',303,['Location'=>$this->path.'?entity='.rawurlencode($entity).'&saved=1']);
            }catch(Throwable $e){$error=$e instanceof ValidationException?$e->getMessage():'La operación no pudo completarse.';if(!$e instanceof ValidationException)$this->logger->error(strtolower($this->moduleCode),'Falló una operación del módulo.',['exception'=>$e::class]);}
        }
        try{
            $entities=$this->service->entities();
            $entities=array_filter($entities,fn(array $item,string $key):bool=>$this->auth->allows((int)$identity['id'],$this->permissionForEntity($key,false)),ARRAY_FILTER_USE_BOTH);
            $entity=$this->value($request->method==='POST'?$request->form:$request->query,'entity');$definition=$entity!==''?$this->service->entity($entity):null;
            $mode=$request->method==='POST'&&$this->value($request->form,'action')==='save'
                ? ((int)($request->form['id']??0)>0?'edit':'new')
                : $this->value($request->query,'action');
            $record=null;$listing=['rows'=>[],'total'=>0,'page'=>1,'pages'=>1];
            if($definition!==null){$id=(int)($request->method==='POST'?($request->form['id']??0):($request->query['id']??0));if(in_array($mode,['edit','view'],true)&&$id>0)$record=$this->service->find($entity,$id);if($mode==='edit'&&$record===null)$mode='new';if($mode==='new')$record=null;if(!in_array($mode,['new','edit','view'],true))$listing=$this->service->list($entity,$request->query);}
            $dashboardLabel=match($this->moduleCode){
                'M07'=>'Volver a planificación',
                'M11'=>'Volver a compras',
                'M14'=>'Volver a documentos',
                'M15'=>'Volver a flujos de trabajo',
                default=>'Volver al panel general',
            };
            $dashboardLink=$this->dashboardUrl===null?'':'<p class="dashboard-return"><a class="button button-secondary" href="'.htmlspecialchars($this->dashboardUrl,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">'.$dashboardLabel.'</a></p>';
            $insights=method_exists($this->service,'insightsData')?OperationalInsightsView::render($this->moduleCode,$this->service->insightsData($request->query)):'';
            $isLanding=$definition===null&&$entity===''&&$mode==='';
            $recordNavigation=$this->moduleCode==='M13'&&!$isLanding
                ? RecordPage::renderNavigation($this->moduleCode,$this->moduleTitle,$this->path,$entities,$entity,$request->query,$this->navigationGroups)
                : '';
            $recordContent=$isLanding
                ? ModuleLandingView::render($this->moduleCode,$this->path,$entities,$this->navigationGroups)
                : RecordPage::render($this->moduleCode,$this->moduleTitle,$this->path,$entities,$entity,$definition,$listing,$record,$mode==='edit'||$mode==='new'?'form':($mode==='view'?'detail':'list'),$error,fn(string $lookup,array $context=[]):array=>$this->service->options($lookup,$context),query:$request->query,navigationGroups:$this->navigationGroups,formValues:$request->method==='POST'?$request->form:[],canWrite:$canWrite,includeNavigation:$this->moduleCode!=='M13');
            $content=$dashboardLink.$recordNavigation.$this->summary().$insights.$recordContent;
            if($record!==null&&method_exists($this->service,'availableActions'))foreach($this->service->availableActions($entity,$record) as $action=>$label){$fields=method_exists($this->service,'domainActionFields')?$this->service->domainActionFields($entity,$record,(string)$action):[];$content.=$this->domainActionForm($entity,(int)$record['id'],(string)$action,(string)$label,$fields);}
            if(isset($request->query['saved']))$content.='<p class="notice" role="status">Cambios guardados.</p>';
            if(session_status()===PHP_SESSION_ACTIVE&&isset($_SESSION['_s16_module_result'])&&is_array($_SESSION['_s16_module_result'])){
                $flash=$_SESSION['_s16_module_result'];unset($_SESSION['_s16_module_result']);
                $label=htmlspecialchars((string)($flash['label']??'Resultado de la operación'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                $value=htmlspecialchars((string)($flash['value']??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                $content.='<section class="module-panel" role="status"><h2>'.$label.'</h2><p>'.($value!==''?'<code class="token-output">'.$value.'</code>':'').'</p>';
                if(isset($flash['href'])&&is_string($flash['href'])&&str_starts_with($flash['href'],$this->path.'/'))$content.='<a class="button button-primary" href="'.htmlspecialchars($flash['href'],ENT_QUOTES,'UTF-8').'">'.htmlspecialchars((string)($flash['value']??'Abrir archivo'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</a>';
                $content.='</section>';
            }
            if($entity==='inventory_documents'&&$record!==null&&($record['status']??'')==='DRAFT')$content.=$this->actionForm($record['id'],'post_document','Contabilizar documento','POST');
            if($entity==='inventory_count_sessions'&&$record!==null&&($record['status']??'')==='PLANNED')$content.=$this->actionForm($record['id'],'start_count','Iniciar conteo','start_count');
            if($entity==='inventory_count_sessions'&&$record!==null&&($record['status']??'')==='IN_PROGRESS')$content.=$this->actionForm($record['id'],'reconcile_count','Reconciliar y generar ajustes','reconcile_count');
            if($entity==='operational_schedules'&&$record!==null){foreach(['publish'=>'Publicar','close'=>'Cerrar','cancel'=>'Cancelar'] as $action=>$label)$content.=$this->actionForm($record['id'],'transition_schedule',$label,$action);}
            if($entity==='users'&&$record!==null){$content.=$this->actionForm($record['id'],'revoke_sessions','Revocar sesiones','revoke_sessions');$content.='<form class="inline-action" method="post" action="/modules/m5/reset-token"><input type="hidden" name="csrf_token" value="'.htmlspecialchars(CsrfToken::get(),ENT_QUOTES,'UTF-8').'"><input type="hidden" name="user_id" value="'.(int)$record['id'].'"><button class="button button-secondary">Emitir token de restablecimiento</button></form>';}
            return $this->page($this->moduleCode.' · '.$this->moduleTitle,$content);
        }catch(Throwable $e){$this->logger->error(strtolower($this->moduleCode),'No se pudo cargar la pantalla.',['exception'=>$e::class]);return $this->page('Sección no disponible','<p class="error-message">La sección solicitada no está disponible.</p>',404);}
    }

    private function summary():string
    {
        if(!method_exists($this->service,'dashboardSummary'))return '';$summary=$this->service->dashboardSummary();$html='<section class="metric-grid" aria-label="Indicadores '.$this->moduleCode.'">';foreach($summary as $label=>$value)$html.='<article class="metric-card"><span>'.htmlspecialchars((string)$label,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</span><strong>'.htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</strong></article>';return $html.'</section>';
    }
    private function domainActionForm(string $entity,int $id,string $action,string $label,array $fields=[]):string{$html='<form class="inline-action" method="post" action="'.htmlspecialchars($this->path,ENT_QUOTES,'UTF-8').'"><input type="hidden" name="csrf_token" value="'.htmlspecialchars(CsrfToken::get(),ENT_QUOTES,'UTF-8').'"><input type="hidden" name="entity" value="'.htmlspecialchars($entity,ENT_QUOTES,'UTF-8').'"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="action" value="domain_action"><input type="hidden" name="domain_action" value="'.htmlspecialchars($action,ENT_QUOTES,'UTF-8').'">';foreach($fields as $field){$name=htmlspecialchars((string)$field['name'],ENT_QUOTES,'UTF-8');$labelText=htmlspecialchars((string)$field['label'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');if(($field['type']??'')==='select'){$html.='<label>'.$labelText.'<select required name="'.$name.'"><option value="">Seleccione</option>';foreach(($field['options']??[]) as $value=>$option)$html.='<option value="'.(int)$value.'">'.htmlspecialchars((string)$option,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</option>';$html.='</select></label>';}else{$required=($field['required']??true)?' required':'';$html.='<label>'.$labelText.'<input'.$required.' type="'.htmlspecialchars((string)($field['type']??'text'),ENT_QUOTES,'UTF-8').'" name="'.$name.'" min="0" step="1"></label>';}}return $html.'<button class="button button-secondary">'.htmlspecialchars($label,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</button></form>';}
    private function actionForm(int $id,string $action,string $label,string $argument):string
    {
        $extra=$action==='transition_schedule'?'<input type="hidden" name="transition" value="'.htmlspecialchars($argument,ENT_QUOTES,'UTF-8').'">':'';$actionName=match($action){'transition_schedule'=>'schedule_assignments','post_document'=>'inventory_documents','start_count','reconcile_count'=>'inventory_count_sessions',default=>'users'};
        return '<form class="inline-action" method="post" action="'.htmlspecialchars($this->path,ENT_QUOTES,'UTF-8').'"><input type="hidden" name="csrf_token" value="'.htmlspecialchars(CsrfToken::get(),ENT_QUOTES,'UTF-8').'"><input type="hidden" name="entity" value="'.$actionName.'"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="action" value="'.$action.'">'.$extra.'<button class="button button-secondary">'.htmlspecialchars($label,ENT_QUOTES,'UTF-8').'</button></form>';
    }
    private function page(string $title,string $content,int $status=200):Response{return new Response(BaseLayout::render($title,$content,$this->path,$this->auth->currentIdentity()),$status);}
    private function value(array $values,string $key):string{$v=$values[$key]??'';return is_scalar($v)?trim((string)$v):'';}
    private function permissionForEntity(string $entity,bool $write):string
    {
        if($this->service instanceof UserAccessService){
            if(in_array($entity,['roles','permissions','role_permissions'],true))return 'M05:roles:manage';
            return $write?'M05:users:manage':'M05:users:read';
        }
        return $write?$this->writePermission:$this->readPermission;
    }
    private function localWriteAllowed(Request $request):bool{if($this->environment->environment!=='development')return false;$host=strtolower((string)($request->server['HTTP_HOST']??''));$host=preg_replace('/:\d+$/','',$host)??$host;return in_array($host,['localhost','127.0.0.1','[::1]'],true)&&in_array((string)($request->server['REMOTE_ADDR']??''),['127.0.0.1','::1'],true);}
}
