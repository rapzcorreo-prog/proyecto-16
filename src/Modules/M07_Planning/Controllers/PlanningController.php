<?php
declare(strict_types=1);
namespace App\Modules\M07_Planning\Controllers;
use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M07_Planning\Services\PlanningService;
use App\Presentation\Shared\Controllers\RecordModuleController;
use App\Core\Support\ValidationException;
use App\Modules\M07_Planning\Views\PlanningInsightsView;
use App\Presentation\Shared\Views\BaseLayout;
final readonly class PlanningController
{
    private RecordModuleController $records;
    public function __construct(private PlanningService $service,private AuthService $auth,EnvironmentConfig $environment,Logger $logger){$this->records=new RecordModuleController($service,$auth,$environment,$logger,'M07','Planificación','/modules/m7','M07:planning:manage','M07:planning:manage',[], '/modules/m7');}
    public function handle(Request $request):Response
    {
        if($request->method==='GET'&&(!isset($request->query['entity'])||trim((string)$request->query['entity'])==='')){
            $identity=$this->auth->currentIdentity();
            if($identity===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm7']);
            $context=$this->auth->companyContext();
            if($context===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm7']);
            if(!$context->allows('M07:planning:manage'))return new Response(BaseLayout::render('Acceso denegado','<p class="error-message">No tiene permiso para consultar planificación.</p>','/modules/m7',$identity),403);
            $this->service->setTenantContext($context);
            try{
                $view=trim((string)($request->query['view']??'home'));
                if($view==='overview')$view='home';
                if(!in_array($view,['home','calendars','assignments'],true))throw new ValidationException('La consulta solicitada no está disponible.');
                $data=$this->service->analyticsData($request->query);
                return new Response(BaseLayout::render('M07 · Planificación',PlanningInsightsView::render($data,$view),'/modules/m7',$identity));
            }catch(ValidationException $exception){
                return new Response(BaseLayout::render('Consulta no válida','<p class="error-message">'.htmlspecialchars($exception->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a href="/modules/m7">Volver a planificación</a>','/modules/m7',$identity),422);
            }
        }
        return $this->records->handle($request);
    }
}
