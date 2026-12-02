<?php
declare(strict_types=1);
namespace App\Modules\M14_Documents\Controllers;
use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Core\Security\CsrfToken;
use App\Core\Support\ValidationException;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M14_Documents\Services\DocumentsService;
use App\Modules\M14_Documents\Views\DocumentsInsightsView;
use App\Presentation\Shared\Controllers\RecordModuleController;
use App\Presentation\Shared\Views\BaseLayout;
use Throwable;
final readonly class DocumentsController
{
    private RecordModuleController $records;
    public function __construct(private DocumentsService $service,private AuthService $auth,private EnvironmentConfig $environment,Logger $logger){$this->records=new RecordModuleController($service,$auth,$environment,$logger,'M14','Gestión documental','/modules/m14','M14:documents:read','M14:documents:manage',[],'/modules/m14');}
    public function handle(Request $request):Response
    {
        if($request->path==='/modules/m14/upload'&&$request->method==='POST')return $this->upload($request);
        if($request->path==='/modules/m14/download'&&$request->method==='GET')return $this->download($request);
        if($request->method==='GET'&&(!isset($request->query['entity'])||trim((string)$request->query['entity'])==='')){
            $identity=$this->auth->currentIdentity();
            if($identity===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm14']);
            $context=$this->auth->companyContext();
            if($context===null)return new Response('',303,['Location'=>'/access?next=%2Fmodules%2Fm14']);
            if(!$context->allows('M14:documents:read'))return $this->message('Acceso denegado','No tiene permiso para consultar documentos.',403);
            $this->service->setTenantContext($context);
            try{
                $view=trim((string)($request->query['view']??'home'));
                if($view==='overview')$view='home';
                if(!in_array($view,['home','documents','history','entities'],true))throw new ValidationException('La consulta solicitada no está disponible.');
                $data=$this->service->analyticsData($request->query);
                $content=DocumentsInsightsView::render($data,$view);
                if($view==='documents'&&$context->allows('M14:documents:manage'))$content.=$this->uploadForm($data['branches']);
                return new Response(BaseLayout::render('M14 · Documentos',$content,'/modules/m14',$identity));
            }catch(ValidationException $exception){
                return new Response(BaseLayout::render('Consulta no válida','<p class="error-message">'.htmlspecialchars($exception->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a href="/modules/m14">Volver a documentos</a>','/modules/m14',$identity),422);
            }
        }
        $response=$this->records->handle($request);if($response->status!==200||$request->method!=='GET')return $response;$identity=$this->auth->currentIdentity();if($identity===null)return $response;$view='';if(($request->query['action']??'')==='view'&&(int)($request->query['id']??0)>0&&$this->auth->allows((int)$identity['id'],'M14:documents:read'))$view='<section class="module-panel"><a class="button button-secondary" href="/modules/m14/download?id='.(int)$request->query['id'].'">Descargar archivo verificado</a></section>';if(!$this->auth->allows((int)$identity['id'],'M14:documents:manage'))return $view!==''?new Response(str_replace('</main>',$view.'</main>',$response->body),$response->status,$response->headers):$response;
        return new Response(str_replace('</main>',$view.$this->uploadForm($this->service->options('m1_branches')).'</main>',$response->body),$response->status,$response->headers);
    }
    private function uploadForm(array $branches):string
    {$html='<section class="module-panel"><h2>Agregar documento</h2><form method="post" enctype="multipart/form-data" action="/modules/m14/upload" class="record-form"><input type="hidden" name="csrf_token" value="'.htmlspecialchars(CsrfToken::get(),ENT_QUOTES,'UTF-8').'"><label>Código<input name="document_code" required maxlength="100" pattern="[A-Za-z0-9._-]{3,100}"></label><label>Título<input name="title" required maxlength="250"></label><label>Descripción<textarea name="description" maxlength="5000"></textarea></label><label>Sucursal<select name="branch_id"><option value="">Toda la empresa</option>';foreach($branches as $branch)$html.='<option value="'.(int)$branch['id'].'">'.htmlspecialchars((string)($branch['branch_name']??$branch['label']??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</option>';$html.='</select></label><label>Archivo PDF, JPEG, PNG o texto<input type="file" name="document" accept="application/pdf,image/jpeg,image/png,text/plain" required></label><button class="button button-primary">Guardar documento</button><p class="form-hint">Máximo 10 MB. Los archivos se guardan en almacenamiento privado fuera del directorio público.</p></form></section>';return $html;}
    private function upload(Request $request):Response
    {$identity=$this->auth->currentIdentity();if($identity===null)return new Response('',303,['Location'=>'/access']);if(!$this->auth->allows((int)$identity['id'],'M14:documents:manage'))return $this->message('Acceso denegado','No tiene permiso para agregar documentos.',403);if(!$this->localWriteAllowed($request))return $this->message('Escritura local deshabilitada','Las escrituras solo se permiten desde localhost en desarrollo.',403);if(!CsrfToken::verify($request->form['csrf_token']??null))return $this->message('Solicitud no válida','El token CSRF no es válido.',403);
        $this->setTenant();try{$file=$request->files['document']??[];$this->service->uploadDocument($request->form,is_array($file)?$file:[]);return new Response('',303,['Location'=>'/modules/m14?saved=1']);}catch(Throwable $e){return $this->message('No se pudo guardar el documento',$e instanceof ValidationException?$e->getMessage():'Error al almacenar el archivo.',422);}}
    private function download(Request $request):Response
    {$identity=$this->auth->currentIdentity();if($identity===null)return new Response('',303,['Location'=>'/access']);if(!$this->auth->allows((int)$identity['id'],'M14:documents:read'))return $this->message('Acceso denegado','No tiene permiso para consultar documentos.',403);$this->setTenant();try{$versionId=isset($request->query['version_id'])?(int)$request->query['version_id']:null;$document=$this->service->download((int)($request->query['id']??0),$versionId);$name=str_replace(["\r","\n",'"'],'_',basename((string)$document['name']));return new Response($document['bytes'],200,['Content-Type'=>(string)$document['mime'],'Content-Length'=>(string)strlen($document['bytes']),'Content-Disposition'=>'attachment; filename="'.$name.'"','Cache-Control'=>'private, no-store']);}catch(Throwable){return $this->message('Documento no disponible','El archivo solicitado no está disponible.',404);}}
    private function setTenant():void{$context=$this->auth->companyContext();if($context===null)throw new \LogicException('Se requiere una empresa autenticada.');$this->service->setTenantContext($context);}
    private function localWriteAllowed(Request $request):bool{if($this->environment->environment!=='development')return false;$host=strtolower((string)($request->server['HTTP_HOST']??''));$host=preg_replace('/:\d+$/','',$host)??$host;return in_array($host,['localhost','127.0.0.1','[::1]'],true)&&in_array((string)($request->server['REMOTE_ADDR']??''),['127.0.0.1','::1'],true);}
    private function message(string $title,string $message,int $status):Response{return new Response(BaseLayout::render($title,'<section class="module-panel"><p class="error-message">'.htmlspecialchars($message,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a class="button button-secondary" href="/modules/m14">Volver a documentos</a></section>','/modules/m14',$this->auth->currentIdentity()),$status);}
}
