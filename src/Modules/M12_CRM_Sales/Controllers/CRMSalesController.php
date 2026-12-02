<?php
declare(strict_types=1);
namespace App\Modules\M12_CRM_Sales\Controllers;
use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Modules\M12_CRM_Sales\Models\ModuleCatalog;
use App\Modules\M12_CRM_Sales\Services\CRMSalesService;
use App\Modules\M12_CRM_Sales\Views\CRMSalesInsightsView;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Core\Support\ValidationException;
use App\Presentation\Shared\Controllers\RecordModuleController;
use App\Presentation\Shared\Views\BaseLayout;
final readonly class CRMSalesController
{
    private RecordModuleController $records;

    public function __construct(private CRMSalesService $service,private AuthService $auth,EnvironmentConfig $environment,Logger $logger)
    {
        $this->records=new RecordModuleController($this->service,$this->auth,$environment,$logger,'M12','CRM y ventas','/modules/m12','M12:crm_sales:read','M12:crm_sales:manage',ModuleCatalog::navigationGroups(),'/modules/m12?view=overview');
    }

    public function handle(Request $request):Response
    {
        if($request->method==='GET'&&(!isset($request->query['entity'])||trim((string)$request->query['entity'])==='')){
            $identity=$this->auth->currentIdentity();
            if($identity===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm12']);
            $context=$this->auth->companyContext();
            if($context===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm12']);
            if(!$context->allows('M12:crm_sales:read'))return new Response(BaseLayout::render('Acceso denegado','<p class="error-message">No tiene permiso para consultar ventas.</p>','/modules/m12',$identity),403);
            $this->service->setTenantContext($context);
            try{
                $view=trim((string)($request->query['view']??'overview'));
                if(!in_array($view,['overview','queries','relations','analysis'],true))throw new ValidationException('La consulta solicitada no está disponible.');
                if($view!=='overview')$view='overview';
                $data=$this->service->analyticsData($request->query);
                return new Response(BaseLayout::render('M12 · CRM y ventas',CRMSalesInsightsView::render($data,$view),'/modules/m12',$identity));
            }catch(ValidationException $exception){
                return new Response(BaseLayout::render('Consulta no válida','<p class="error-message">'.htmlspecialchars($exception->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a href="/modules/m12?view=overview">Volver al panel general</a>','/modules/m12',$identity),422);
            }
        }
        return $this->records->handle($request);
    }
}
