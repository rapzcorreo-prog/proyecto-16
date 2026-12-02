<?php
declare(strict_types=1);
namespace App\Modules\M04_Inventory\Controllers;
use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Core\Support\ValidationException;
use App\Modules\M04_Inventory\Models\ModuleCatalog;
use App\Modules\M04_Inventory\Services\InventoryService;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M04_Inventory\Views\InventoryInsightsView;
use App\Presentation\Shared\Controllers\RecordModuleController;
use App\Presentation\Shared\Views\BaseLayout;
final readonly class InventoryController
{
    private RecordModuleController $records;
    public function __construct(private InventoryService $service,private AuthService $auth,EnvironmentConfig $environment,Logger $logger)
    {
        $this->records = new RecordModuleController(
            $this->service,
            $this->auth,
            $environment,
            $logger,
            'M04',
            'Inventario',
            '/modules/m4',
            'M04:inventory:read',
            'M04:inventory:manage',
            ModuleCatalog::navigationGroups(),
            '/modules/m4?view=overview',
        );
    }
    public function handle(Request $request):Response
    {
        if($request->method==='GET'&&(!isset($request->query['entity'])||trim((string)$request->query['entity'])==='')){
            $identity=$this->auth->currentIdentity();
            if($identity===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm4']);
            $context=$this->auth->companyContext();
            if($context===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm4']);
            if(!$context->allows('M04:inventory:read'))return new Response(BaseLayout::render('Acceso denegado','<p class="error-message">No tiene permiso para consultar inventario.</p>','/modules/m4',$identity),403);
            $this->service->setTenantContext($context);
            try{
                $view=trim((string)($request->query['view']??'overview'));
                if(!in_array($view,['overview','queries','relations','analysis'],true))throw new ValidationException('La consulta solicitada no está disponible.');
                $data=$this->service->analyticsData($request->query);
                return new Response(BaseLayout::render('M04 · Inventario',InventoryInsightsView::render($data,$view),'/modules/m4',$identity));
            }catch(ValidationException $exception){
                return new Response(BaseLayout::render('Consulta no válida','<p class="error-message">'.htmlspecialchars($exception->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a href="/modules/m4?view=overview">Volver al panel</a>','/modules/m4',$identity),422);
            }
        }
        return $this->records->handle($request);
    }
}
