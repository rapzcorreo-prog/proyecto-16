<?php
declare(strict_types=1);
namespace App\Modules\M10_Finance\Controllers;
use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Modules\M10_Finance\Services\FinanceService;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M10_Finance\Views\FinanceInsightsView;
use App\Core\Support\ValidationException;
use App\Presentation\Shared\Views\BaseLayout;
use App\Presentation\Shared\Controllers\RecordModuleController;
final readonly class FinanceController
{
    private RecordModuleController $records;

    public function __construct(private FinanceService $service,private AuthService $auth,EnvironmentConfig $environment,Logger $logger)
    {
        $this->records=new RecordModuleController($service,$auth,$environment,$logger,'M10','Finanzas operativas','/modules/m10','M10:finance:read','M10:finance:manage',[],'/modules/m10?view=overview');
    }

    public function handle(Request $request):Response
    {
        if($request->method==='GET'&&(!isset($request->query['entity'])||trim((string)$request->query['entity'])==='')){
            $identity=$this->auth->currentIdentity();
            if($identity===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm10']);
            $context=$this->auth->companyContext();
            if($context===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm10']);
            if(!$context->allows('M10:finance:read'))return new Response(BaseLayout::render('Acceso denegado','<p class="error-message">No tiene permiso para consultar finanzas.</p>','/modules/m10',$identity),403);
            $this->service->setTenantContext($context);
            try{
                $view=trim((string)($request->query['view']??'overview'));
                if(in_array($view,['documents','periods','relations'],true)){
                    $redirectQuery=$request->query;
                    $redirectQuery['view']='overview';
                    return new Response('',303,['Location'=>'/modules/m10?'.http_build_query($redirectQuery)]);
                }
                if($view!=='overview')throw new ValidationException('La consulta solicitada no está disponible.');
                $data=$this->service->analyticsData($request->query);
                return new Response(BaseLayout::render('M10 · Finanzas',FinanceInsightsView::render($data),'/modules/m10',$identity));
            }catch(ValidationException $exception){
                return new Response(BaseLayout::render('Consulta no válida','<p class="error-message">'.htmlspecialchars($exception->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a href="/modules/m10?view=overview">Volver al panel</a>','/modules/m10',$identity),422);
            }
        }
        return $this->records->handle($request);
    }
}
