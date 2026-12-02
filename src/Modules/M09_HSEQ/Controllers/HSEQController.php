<?php
declare(strict_types=1);
namespace App\Modules\M09_HSEQ\Controllers;
use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Modules\M09_HSEQ\Services\HSEQService;
use App\Modules\M09_HSEQ\Views\HSEQInsightsView;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Core\Support\ValidationException;
use App\Presentation\Shared\Views\BaseLayout;
use App\Presentation\Shared\Controllers\RecordModuleController;
final readonly class HSEQController
{
    private RecordModuleController $records;
    public function __construct(private HSEQService $service,private AuthService $auth,EnvironmentConfig $environment,Logger $logger){$this->records=new RecordModuleController($service,$auth,$environment,$logger,'M09','Seguridad, salud, ambiente y calidad','/modules/m9','M09:hseq:read','M09:hseq:manage',[],'/modules/m9?view=overview');}
    public function handle(Request $request):Response
    {
        if($request->method==='GET'&&(!isset($request->query['entity'])||trim((string)$request->query['entity'])==='')){
            $identity=$this->auth->currentIdentity();
            if($identity===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm9']);
            $context=$this->auth->companyContext();
            if($context===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm9']);
            if(!$context->allows('M09:hseq:read'))return new Response(BaseLayout::render('Acceso denegado','<p class="error-message">No tiene permiso para consultar HSEQ.</p>','/modules/m9',$identity),403);
            $this->service->setTenantContext($context);
            try{
                $view=trim((string)($request->query['view']??'overview'));
                if(!in_array($view,['overview','inspections','incidents','actions'],true))throw new ValidationException('La consulta solicitada no está disponible.');
                $data=$this->service->analyticsData($request->query);
                return new Response(BaseLayout::render('M09 · HSEQ',HSEQInsightsView::render($data,$view),'/modules/m9',$identity));
            }catch(ValidationException $exception){
                return new Response(BaseLayout::render('Consulta no válida','<p class="error-message">'.htmlspecialchars($exception->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a href="/modules/m9?view=overview">Volver al panel</a>','/modules/m9',$identity),422);
            }
        }
        return $this->records->handle($request);
    }
}
