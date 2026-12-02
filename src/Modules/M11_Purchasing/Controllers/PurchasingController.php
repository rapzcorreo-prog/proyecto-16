<?php
declare(strict_types=1);
namespace App\Modules\M11_Purchasing\Controllers;
use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Modules\M11_Purchasing\Services\PurchasingService;
use App\Modules\M11_Purchasing\Models\ModuleCatalog;
use App\Modules\M11_Purchasing\Views\PurchasingInsightsView;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Presentation\Shared\Controllers\RecordModuleController;
use App\Core\Support\ValidationException;
use App\Presentation\Shared\Views\BaseLayout;
final readonly class PurchasingController
{
    private RecordModuleController $records;

    public function __construct(private PurchasingService $service,private AuthService $auth,EnvironmentConfig $environment,Logger $logger)
    {
        $this->records=new RecordModuleController($this->service,$this->auth,$environment,$logger,'M11','Proveedores y compras','/modules/m11','M11:purchasing:read','M11:purchasing:manage',ModuleCatalog::navigationGroups(),'/modules/m11');
    }

    public function handle(Request $request):Response
    {
        if($request->method==='GET'&&(!isset($request->query['entity'])||trim((string)$request->query['entity'])==='')){
            $identity=$this->auth->currentIdentity();
            if($identity===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm11']);
            $context=$this->auth->companyContext();
            if($context===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm11']);
            if(!$context->allows('M11:purchasing:read'))return new Response(BaseLayout::render('Acceso denegado','<p class="error-message">No tiene permiso para consultar compras.</p>','/modules/m11',$identity),403);
            $this->service->setTenantContext($context);
            try{
                $view=trim((string)($request->query['view']??'home'));
                if($view==='overview')$view='home';
                if(!in_array($view,['home','purchases','relations','analysis'],true))throw new ValidationException('La consulta solicitada no está disponible.');
                $data=$this->service->analyticsData($request->query);
                return new Response(BaseLayout::render('M11 · Compras',PurchasingInsightsView::render($data,$view),'/modules/m11',$identity));
            }catch(ValidationException $exception){
                return new Response(BaseLayout::render('Consulta no válida','<p class="error-message">'.htmlspecialchars($exception->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a href="/modules/m11">Volver a compras</a>','/modules/m11',$identity),422);
            }
        }
        return $this->records->handle($request);
    }
}
