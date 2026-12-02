<?php
declare(strict_types=1);
namespace App\Modules\M15_Workflows\Controllers;
use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Core\Security\CsrfToken;
use App\Modules\M15_Workflows\Services\WorkflowsService;
use App\Modules\M15_Workflows\Views\WorkflowsInsightsView;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Core\Support\ValidationException;
use App\Presentation\Shared\Controllers\RecordModuleController;
use App\Presentation\Shared\Views\BaseLayout;
final readonly class WorkflowsController
{
    private RecordModuleController $records;

    public function __construct(
        private WorkflowsService $service,
        private AuthService $auth,
        private EnvironmentConfig $environment,
        private Logger $logger,
    )
    {
        $navigationGroups = [
            'configuration' => [
                'title' => 'Diseño del flujo',
                'defaultEntity' => 'm15_workflow_definitions',
                'entities' => ['m15_workflow_definitions', 'm15_workflow_versions', 'm15_workflow_steps'],
            ],
        ];
        $this->records=new RecordModuleController($service,$auth,$environment,$logger,'M15','Flujos de trabajo','/modules/m15','M15:workflows:read','M15:workflows:manage',$navigationGroups,'/modules/m15');
    }

    public function handle(Request $request):Response
    {
        if($request->method==='POST'&&($request->form['action']??'')==='create_workflow_version')return $this->createWorkflowVersion($request);
        if($request->method==='GET'&&(!isset($request->query['entity'])||trim((string)$request->query['entity'])==='')){
            $identity=$this->auth->currentIdentity();
            if($identity===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm15']);
            $context=$this->auth->companyContext();
            if($context===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm15']);
            if(!$context->allows('M15:workflows:read'))return new Response(BaseLayout::render('Acceso denegado','<p class="error-message">No tiene permiso para consultar flujos de trabajo.</p>','/modules/m15',$identity),403);
            $this->service->setTenantContext($context);
            try{
                $view=trim((string)($request->query['view']??'home'));
                if($view==='overview')$view='home';
                if(!in_array($view,['home','definitions','tasks','history'],true))throw new ValidationException('La consulta solicitada no está disponible.');
                $data=$this->service->analyticsData($request->query);
                return new Response(BaseLayout::render('M15 · Flujos',WorkflowsInsightsView::render($data,$view),'/modules/m15',$identity));
            }catch(ValidationException $exception){
                return new Response(BaseLayout::render('Consulta no válida','<p class="error-message">'.htmlspecialchars($exception->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a href="/modules/m15">Volver a flujos</a>','/modules/m15',$identity),422);
            }
        }
        $response=$this->records->handle($request);
        if($request->method==='GET'
            &&($request->query['entity']??'')==='m15_workflow_versions'
            &&($request->query['action']??'')===''
            &&$response->status===200
            &&($identity=$this->auth->currentIdentity())!==null
            &&$this->auth->allows((int)$identity['id'],'M15:workflows:manage')){
            $context=$this->auth->companyContext();
            if($context!==null){
                $this->service->setTenantContext($context);
                try{
                    $body=$this->insertIntoMain($response->body,$this->versionBuilder());
                    return new Response($body,$response->status,$response->headers);
                }catch(\Throwable $exception){
                    $this->logger->error('m15','No se pudo cargar el formulario de versiones.',['exception'=>$exception::class]);
                    return new Response(BaseLayout::render('Versiones no disponibles','<p class="error-message">No se pudo cargar el formulario para crear una versión.</p><a class="button button-secondary" href="/modules/m15">Volver a flujos</a>','/modules/m15',$identity),500);
                }
            }
        }
        return $response;
    }

    private function createWorkflowVersion(Request $request):Response
    {
        $identity=$this->auth->currentIdentity();
        if($identity===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm15']);
        $context=$this->auth->companyContext();
        if($context===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm15']);
        if(!$this->auth->allows((int)$identity['id'],'M15:workflows:manage'))return new Response(BaseLayout::render('Acceso denegado','<p class="error-message">No tiene permiso para crear versiones de flujos.</p>','/modules/m15',$identity),403);
        if(!$this->localWriteAllowed($request))return new Response(BaseLayout::render('Escritura local deshabilitada','<p class="notice">Las escrituras de demostración solo se permiten desde localhost.</p>','/modules/m15',$identity),403);
        if(!CsrfToken::verify($request->form['csrf_token']??null))return new Response(BaseLayout::render('Solicitud no válida','<p class="error-message">El token CSRF no es válido. Recargue la página.</p>','/modules/m15',$identity),403);

        $this->service->setTenantContext($context);
        try{
            $rawDefinitionId=$request->form['definition_id']??null;
            $definitionId=is_scalar($rawDefinitionId)?filter_var((string)$rawDefinitionId,FILTER_VALIDATE_INT):false;
            if($definitionId===false||$definitionId<1)throw new ValidationException('Seleccione un flujo activo.');
            $submittedSteps=$request->form['steps']??null;
            if(!is_array($submittedSteps)||$submittedSteps===[])throw new ValidationException('Agregue al menos un paso.');
            $validApprovers=[];
            foreach($this->service->activeApprovalUsers() as $user)$validApprovers[(int)$user['id']]=true;
            $steps=[];
            foreach(array_values($submittedSteps) as $index=>$submitted){
                if(!is_array($submitted))throw new ValidationException('Uno de los pasos enviados no es válido.');
                $name=trim(is_scalar($submitted['name']??null)?(string)$submitted['name']:'');
                if($name===''||strlen($name)>500)throw new ValidationException('Cada paso necesita un nombre de hasta 500 caracteres.');
                $type=strtoupper(trim(is_scalar($submitted['type']??null)?(string)$submitted['type']:''));
                if(!in_array($type,['TASK','APPROVAL'],true))throw new ValidationException('Seleccione si cada paso es una tarea o una aprobación.');
                $step=['code'=>'PASO'.str_pad((string)($index+1),3,'0',STR_PAD_LEFT),'name'=>$name,'type'=>$type];
                if($type==='APPROVAL'){
                    $rawApprovers=$submitted['approver_user_ids']??null;
                    if(!is_array($rawApprovers)||$rawApprovers===[])throw new ValidationException('Seleccione al menos un aprobador para cada paso de aprobación.');
                    $approvers=[];
                    foreach($rawApprovers as $approver){
                        if(!is_scalar($approver)||filter_var($approver,FILTER_VALIDATE_INT)===false||(int)$approver<1||!isset($validApprovers[(int)$approver]))throw new ValidationException('Uno de los aprobadores no está activo en esta empresa.');
                        $approvers[]=(int)$approver;
                    }
                    $step['config']=['approver_user_ids'=>array_values(array_unique($approvers))];
                }
                $steps[]=$step;
            }
            $steps[]=['code'=>'FIN','name'=>'Finalizar','type'=>'END'];
            $this->service->createVersion((int)$definitionId,$steps);
            return new Response('',303,['Location'=>'/modules/m15?entity=m15_workflow_versions&saved=1']);
        }catch(ValidationException $exception){
            return new Response(BaseLayout::render('Revisa la versión','<p class="error-message" role="alert">'.htmlspecialchars($exception->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p>'.$this->versionBuilder($request->form),'/modules/m15',$identity),422);
        }catch(\Throwable $exception){
            $this->logger->error('m15','No se pudo crear la versión del flujo.',['exception'=>$exception::class]);
            return new Response(BaseLayout::render('Versión no creada','<p class="error-message" role="alert">No se pudo crear la versión. Revise los datos e inténtelo de nuevo.</p>'.$this->versionBuilder($request->form),'/modules/m15',$identity),500);
        }
    }

    private function versionBuilder(array $values=[]):string
    {
        $escape=static fn(mixed $value):string=>htmlspecialchars(is_scalar($value)?(string)$value:'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $definitions=$this->service->activeWorkflowDefinitions();
        $users=$this->service->activeApprovalUsers();
        $selectedDefinition=is_scalar($values['definition_id']??null)?(string)$values['definition_id']:'';
        $submittedSteps=is_array($values['steps']??null)?array_values($values['steps']):[['name'=>'','type'=>'TASK']];
        if($submittedSteps===[])$submittedSteps=[['name'=>'','type'=>'TASK']];
        $html='<section class="module-panel workflow-builder-panel"><header class="panel-heading"><div><p class="eyebrow">Configuración</p><h2>Nueva versión</h2><p>Elige un flujo y organiza sus tareas y aprobaciones. La numeración, los códigos internos y el cierre se generan automáticamente.</p></div></header>';
        if($definitions===[]){
            return $html.'<p class="notice">Primero crea y activa una definición de flujo.</p><a class="button button-secondary" href="/modules/m15?entity=m15_workflow_definitions&amp;section=configuration">Ir a definiciones</a></section>';
        }
        $html.='<form class="record-form workflow-builder" method="post" action="/modules/m15?entity=m15_workflow_versions" data-workflow-builder>'
            .'<input type="hidden" name="csrf_token" value="'.$escape(CsrfToken::get()).'">'
            .'<input type="hidden" name="entity" value="m15_workflow_versions">'
            .'<input type="hidden" name="action" value="create_workflow_version">'
            .'<label class="form-field workflow-definition-field">Flujo<select name="definition_id" required><option value="">Seleccione un flujo activo</option>';
        foreach($definitions as $definition){
            $id=(string)$definition['id'];
            $html.='<option value="'.$escape($id).'"'.($selectedDefinition===$id?' selected':'').'>'.$escape($definition['workflow_name']).'</option>';
        }
        $html.='</select></label><div class="workflow-steps-heading"><div><h3>Pasos del flujo</h3><p>El sistema añadirá el paso final al guardar.</p></div><button type="button" class="button button-secondary" data-workflow-add>Añadir paso</button></div><div class="workflow-step-list" data-workflow-steps>';
        foreach($submittedSteps as $index=>$step){
            if(!is_array($step))$step=[];
            $name=$escape($step['name']??'');
            $type=($step['type']??'')==='APPROVAL'?'APPROVAL':'TASK';
            $selectedApprovers=[];
            foreach(is_array($step['approver_user_ids']??null)?$step['approver_user_ids']:[] as $approver)if(is_scalar($approver))$selectedApprovers[]=(string)$approver;
            $html.=$this->workflowStepCard($index,$name,$type,$selectedApprovers,$users,$escape);
        }
        $html.='</div>';
        if($users===[])$html.='<p class="field-help">No hay usuarios activos disponibles para asignar aprobaciones.</p>';
        $html.='<template data-workflow-step-template>'.$this->workflowStepCard('__INDEX__','','TASK',[],$users,$escape).'</template><div class="workflow-builder-actions"><button class="button button-primary">Crear versión</button></div></form></section>';
        return $html;
    }

    private function workflowStepCard(int|string $index,string $name,string $type,array $selectedApprovers,array $users,callable $escape):string
    {
        $base='steps['.$index.']';
        $html='<fieldset class="workflow-step-card" data-workflow-step><legend data-workflow-step-title>Paso</legend><div class="workflow-step-fields">'
            .'<label class="form-field">Nombre del paso<input type="text" name="'.$escape($base.'[name]').'" value="'.$name.'" maxlength="500" required></label>'
            .'<label class="form-field">Tipo<select name="'.$escape($base.'[type]').'" data-workflow-step-type required><option value="TASK"'.($type==='TASK'?' selected':'').'>Tarea</option>'
            .'<option value="APPROVAL"'.($type==='APPROVAL'?' selected':'').($users===[]?' disabled':'').'>Aprobación</option></select></label>'
            .'<label class="form-field workflow-approvers" data-workflow-approvers>Personas que deben aprobar<select multiple size="4" name="'.$escape($base.'[approver_user_ids][]').'" data-workflow-approver-select>';
        foreach($users as $user){
            $id=(string)$user['id'];
            $html.='<option value="'.$escape($id).'"'.(in_array($id,$selectedApprovers,true)?' selected':'').'>'.$escape($user['display_name']).'</option>';
        }
        return $html.'</select><small class="field-help">Puedes elegir uno o varios usuarios activos.</small></label></div><button type="button" class="button button-secondary workflow-step-remove" data-workflow-remove>Quitar paso</button></fieldset>';
    }

    private function insertIntoMain(string $body,string $content):string
    {
        $position=strrpos($body,'</main>');
        if($position===false)throw new \RuntimeException('La estructura de la página de M15 no contiene el contenedor principal.');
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
