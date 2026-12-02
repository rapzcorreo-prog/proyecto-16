<?php
declare(strict_types=1);
namespace App\Modules\M18_ThermalPrinting\Controllers;
use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Modules\M18_ThermalPrinting\Services\ThermalPrintingService;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Presentation\Shared\Controllers\RecordModuleController;
use App\Presentation\Shared\Views\BaseLayout;
use Throwable;
final readonly class ThermalPrintingController
{
    private RecordModuleController $records;
    public function __construct(private ThermalPrintingService $service,private AuthService $auth,EnvironmentConfig $environment,Logger $logger)
    { $this->records=new RecordModuleController($service,$auth,$environment,$logger,'M18','Impresión térmica','/modules/m18','M18:printing:read','M18:printing:manage'); }
    public function handle(Request $request):Response
    { if($request->path==='/modules/m18/download'&&$request->method==='GET')return $this->download($request);return $this->records->handle($request); }
    private function download(Request $request):Response
    {
        $identity=$this->auth->currentIdentity();
        if($identity===null)return new Response('',303,['Location'=>'/modules/m5/login']);
        if(!$this->auth->allows((int)$identity['id'],'M18:printing:read'))return $this->message('Acceso denegado','No tiene permiso para descargar archivos de impresión.',403);
        $context=$this->auth->companyContext();if($context===null)return new Response('',303,['Location'=>'/access']);$this->service->setTenantContext($context);
        try{
            $file=$this->service->download((int)($request->query['id']??0));
            $name=str_replace(["\r","\n",'"'],'_',basename((string)$file['name']));
            return new Response($file['bytes'],200,['Content-Type'=>(string)$file['mime'],'Content-Length'=>(string)strlen($file['bytes']),'Content-Disposition'=>'attachment; filename="'.$name.'"','Cache-Control'=>'private, no-store']);
        }catch(Throwable){return $this->message('Archivo no disponible','El trabajo solicitado no existe, no está autorizado o no supera la comprobación de integridad.',404);}
    }
    private function message(string $title,string $message,int $status):Response
    {return new Response(BaseLayout::render($title,'<section class="module-panel"><p class="error-message">'.htmlspecialchars($message,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a class="button button-secondary" href="/modules/m18">Volver a impresión</a></section>','/modules/m18',$this->auth->currentIdentity()),$status);}
}
