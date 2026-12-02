<?php
declare(strict_types=1);
namespace App\Modules\M20_Analytics\Controllers;
use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M20_Analytics\Services\AnalyticsService;
use App\Presentation\Shared\Controllers\RecordModuleController;
use App\Presentation\Shared\Views\BaseLayout;
use Throwable;
final readonly class AnalyticsController
{
    private RecordModuleController $records;
    public function __construct(private AnalyticsService $service,private AuthService $auth,EnvironmentConfig $environment,Logger $logger)
    { $this->records=new RecordModuleController($service,$auth,$environment,$logger,'M20','Analítica y tableros','/modules/m20','M20:analytics:read','M20:analytics:manage'); }
    public function handle(Request $request):Response
    { if($request->path==='/modules/m20/download'&&$request->method==='GET')return $this->download($request);return $this->records->handle($request); }
    private function download(Request $request):Response
    {
        $identity=$this->auth->currentIdentity();if($identity===null)return new Response('',303,['Location'=>'/modules/m5/login']);if(!$this->auth->allows((int)$identity['id'],'M20:analytics:read'))return $this->message('Acceso denegado','No tiene permiso para descargar exportaciones.',403);
        $context=$this->auth->companyContext();if($context===null)return new Response('',303,['Location'=>'/access']);$this->service->setTenantContext($context);
        try{$file=$this->service->download((int)($request->query['id']??0));$name=str_replace(["\r","\n",'"'],'_',basename((string)$file['name']));return new Response($file['bytes'],200,['Content-Type'=>(string)$file['mime'],'Content-Length'=>(string)strlen($file['bytes']),'Content-Disposition'=>'attachment; filename="'.$name.'"','Cache-Control'=>'private, no-store']);}
        catch(Throwable){return $this->message('Exportación no disponible','El archivo solicitado no existe o no está autorizado.',404);}
    }
    private function message(string $title,string $message,int $status):Response
    {return new Response(BaseLayout::render($title,'<section class="module-panel"><p class="error-message">'.htmlspecialchars($message,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a class="button button-secondary" href="/modules/m20">Volver a analítica</a></section>','/modules/m20',$this->auth->currentIdentity()),$status);}
}
