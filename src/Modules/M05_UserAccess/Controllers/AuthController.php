<?php
declare(strict_types=1);

namespace App\Modules\M05_UserAccess\Controllers;

use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\CsrfToken;
use App\Core\Support\PublicBaseUrl;
use App\Core\Support\ValidationException;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M05_UserAccess\Services\UserAccessService;
use App\Modules\M05_UserAccess\Views\RetailAuthView;
use App\Presentation\Shared\Views\BaseLayout;
use PDO;
use Throwable;

final readonly class AuthController
{
    public function __construct(private PDO $connection,private AuthService $auth,private UserAccessService $users,private EnvironmentConfig $environment){}
    public function selector(Request $request): Response
    {
        $identity=$this->auth->currentIdentity();
        if($identity!==null&&$this->value($request->query,'access')==='success'){
            $next=$this->safeNext($this->value($request->query,'next'));
            $companyName=trim((string)($identity['company_trade_name']??''))?:$identity['company_legal_name'];
            return $this->retailPage('Acceso exitoso',RetailAuthView::success($companyName,$next));
        }
        if($identity!==null){
            return $this->retailPage('Sesión activa',RetailAuthView::activeSession($identity));
        }
        $next=$this->safeNext($this->value($request->query,'next'));
        $companies=$this->connection->query("SELECT id,company_code,legal_name,trade_name,tax_identifier,country_code FROM tbl_16_m1_companies WHERE status='ACTIVE' ORDER BY COALESCE(NULLIF(trade_name,''),legal_name)")->fetchAll();
        $rows=[];
        foreach($companies as $company){
            $count=$this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m5_users WHERE company_id=:company');
            $count->execute([':company'=>(int)$company['id']]);
            $company['has_users']=(int)$count->fetchColumn()>0;
            $company['logo_url']=$this->companyLogoUrl((int)$company['id']);
            $rows[]=$company;
        }
        $notice=$this->value($request->query,'expired')==='1'
            ?'Tu sesión expiró o todavía no has iniciado sesión. Identifícate para continuar.'
            :'';
        return $this->retailPage('Selecciona tu empresa',RetailAuthView::selector($rows,CsrfToken::get(),$next,$notice));
    }

    public function selectCompany(Request $request):Response
    {
        if($request->method!=='POST')return new Response('',405,['Allow'=>'POST','Content-Type'=>'text/plain; charset=UTF-8']);
        if(!CsrfToken::verify($request->form['csrf_token']??null)){
            return $this->retailPage('Solicitud no válida',RetailAuthView::notice('Solicitud no válida','No se pudo validar la selección. Actualiza la página e inténtalo nuevamente.'),403);
        }
        $companyId=filter_var($request->form['company_id']??null,FILTER_VALIDATE_INT);
        if(!is_int($companyId)||$companyId<1){
            return $this->retailPage('Empresa no disponible',RetailAuthView::notice('Selecciona una empresa','Elige una empresa activa para continuar.'),422);
        }
        $company=$this->connection->prepare("SELECT id FROM tbl_16_m1_companies WHERE id=:id AND status='ACTIVE'");
        $company->execute([':id'=>$companyId]);
        if($company->fetchColumn()===false){
            unset($_SESSION['retail_selected_company_id']);
            return $this->retailPage('Empresa inactiva',RetailAuthView::notice('Empresa inactiva','La empresa ya no está disponible. Regresa a la lista y selecciona una empresa activa.'),404);
        }
        $_SESSION['retail_selected_company_id']=$companyId;
        $users=$this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m5_users WHERE company_id=:company');
        $users->execute([':company'=>$companyId]);
        $next=$this->safeNext($this->value($request->form,'next'));
        if((int)$users->fetchColumn()===0){
            return new Response('',303,['Location'=>'/modules/m5/setup?company_id='.$companyId.'&next='.rawurlencode($next)]);
        }
        return new Response('',303,['Location'=>'/modules/m5/login?next='.rawurlencode($next)]);
    }

    public function login(Request $request):Response
    {
        $error='';
        if($request->method==='POST'){
            if(!CsrfToken::verify($request->form['csrf_token']??null)){
                return $this->retailPage('Solicitud no válida',RetailAuthView::notice('Solicitud no válida','La protección de seguridad no pudo validar el formulario. Recarga la página e inténtalo de nuevo.'),403);
            }
            $companyId=(int)($_SESSION['retail_selected_company_id']??0);
        }else{
            $csrf=CsrfToken::get();
            $companyId=(int)($_SESSION['retail_selected_company_id']??0);
            if($companyId<1)$companyId=(int)($request->query['company_id']??0);
        }
        if($companyId<1)return new Response('',303,['Location'=>'/access']);
        $company=$this->connection->prepare("SELECT id,company_code,legal_name,trade_name,tax_identifier FROM tbl_16_m1_companies WHERE id=:id AND status='ACTIVE'");
        $company->execute([':id'=>$companyId]);$companyRow=$company->fetch();
        if(!is_array($companyRow)){
            unset($_SESSION['retail_selected_company_id']);
            return $this->retailPage('Empresa inactiva',RetailAuthView::notice('Empresa inactiva','La empresa seleccionada no existe o está inactiva. Regresa a la lista y selecciona una empresa activa.'),404);
        }
        if($request->method==='POST'){
            if(!$this->loginAllowed($request))return $this->retailPage('Acceso local requerido',RetailAuthView::notice('Acceso local requerido','El inicio de sesión está limitado a localhost o a la red privada configurada en esta versión de demostración.'),403);
            $login=$this->value($request->form,'login');$password=$this->secret($request->form,'password');
            if($companyId<1||$login===''||$password===''){$error='No se pudo validar el acceso. Revise los datos e inténtelo nuevamente.';}
            elseif($this->auth->authenticate($login,$password,$companyId)){
                $next=$this->safeNext($this->value($request->query,'next'));
                unset($_SESSION['retail_selected_company_id']);
                return new Response('',303,['Location'=>'/access?access=success&next='.rawurlencode($next)]);
            }else{$error='No se pudo validar el acceso. Revise los datos e inténtelo nuevamente.';}
        }
        if($request->method!=='POST'){
            $_SESSION['retail_selected_company_id']=$companyId;
        }else{
            $csrf=(string)($_SESSION['csrf_token']??'');
        }
        $companyRow['logo_url']=$this->companyLogoUrl($companyId);
        $body=RetailAuthView::login($companyRow,$csrf,$this->safeNext($this->value($request->query,'next')),$error);
        return $this->retailPage('Iniciar sesión',$body);
    }
    public function setup(Request $request):Response
    {
        $companyId=(int)($request->form['company_id']??$request->query['company_id']??0);
        $error='';
        if($companyId<1)return new Response('',303,['Location'=>'/access']);
        $company=$this->connection->prepare("SELECT id,company_code,legal_name FROM tbl_16_m1_companies WHERE id=:id AND status='ACTIVE'");
        $company->execute([':id'=>$companyId]);$companyRow=$company->fetch();
        if(!is_array($companyRow))return $this->page('Empresa no disponible','<p class="error-message">La empresa no existe o está inactiva.</p>',404);
        $count=$this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m5_users WHERE company_id=:company');
        $count->execute([':company'=>$companyId]);
        if((int)$count->fetchColumn()>0)return new Response('',303,['Location'=>'/modules/m5/login?company_id='.$companyId]);
        if($request->method==='POST'){
            if(!$this->local($request))return $this->page('Registro no disponible','<p class="error-message">La creación del primer administrador solo está permitida localmente.</p>',403);
            if(!CsrfToken::verify($request->form['csrf_token']??null))return $this->page('Solicitud no válida','<p class="error-message">Token CSRF no válido.</p>',403);
            $branchId=(int)($request->form['branch_id']??0);
            try{
                $passwordConfirm=$this->secret($request->form,'password_confirm');
                if($passwordConfirm!==$this->secret($request->form,'password'))throw new ValidationException('La confirmación de contraseña no coincide.');
                $this->auth->setupFirstAdmin(
                    $companyId,$branchId>0?$branchId:null,
                    $this->value($request->form,'username'),$this->value($request->form,'email'),
                    $this->value($request->form,'display_name'),$this->secret($request->form,'password')
                );
                if(!$this->auth->authenticate($this->value($request->form,'username'),$this->secret($request->form,'password'),$companyId)){
                    throw new ValidationException('El administrador fue creado, pero no pudo iniciarse la sesión.');
                }
                return new Response('',303,['Location'=>$this->safeNext($this->value($request->query,'next'))]);
            }catch(Throwable $e){$error=$e instanceof ValidationException?$e->getMessage():'No se pudo crear el primer administrador.';}
        }
        $branches=$this->connection->prepare("SELECT id,branch_code,branch_name FROM tbl_16_m1_branches WHERE company_id=:company AND status='ACTIVE' ORDER BY branch_name");
        $branches->execute([':company'=>$companyId]);$branchRows=$branches->fetchAll();
        $options='<option value="">Sin sucursal predeterminada</option>';
        foreach($branchRows as $branch){$options.='<option value="'.(int)$branch['id'].'">'.htmlspecialchars($branch['branch_code'].' · '.$branch['branch_name'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</option>';}
        $body='<section class="module-panel auth-panel"><h2>Primer administrador</h2>'
            .'<p>Empresa: <strong>'.htmlspecialchars($companyRow['company_code'].' · '.$companyRow['legal_name'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</strong></p>'
            .($error!==''?'<p class="error-message" role="alert">'.htmlspecialchars($error,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p>':'')
            .'<form method="post" class="record-form"><input type="hidden" name="csrf_token" value="'.htmlspecialchars(CsrfToken::get(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'"><input type="hidden" name="company_id" value="'.$companyId.'">'
            .'<label class="form-field">Nombre completo<input name="display_name" required maxlength="255"></label>'
            .'<label class="form-field">Usuario<input name="username" required minlength="3" maxlength="100"></label>'
            .'<label class="form-field">Correo electrónico<input name="email" type="email" required maxlength="255"></label>'
            .'<label class="form-field">Contraseña<div class="password-field"><input name="password" type="password" required minlength="12" autocomplete="new-password"></div></label>'
            .'<label class="form-field">Confirmar contraseña<input name="password_confirm" type="password" required minlength="12" autocomplete="new-password"></label>'
            .'<label class="form-field">Sucursal predeterminada<select name="branch_id">'.$options.'</select></label>'
            .'<button class="button">Crear administrador</button></form><p><a href="/access">Cambiar de empresa</a></p></section>';
        return $this->page('M05 · Primer administrador',$body);
    }
    public function logout(Request $request):Response
    {
        if($request->method!=='POST'||!CsrfToken::verify($request->form['csrf_token']??null))return $this->page('Solicitud no válida','<p class="error-message">No se pudo validar el cierre de sesión.</p>',403);$this->auth->logout();return new Response('',303,['Location'=>'/access']);
    }
    public function reset(Request $request):Response
    {
        $error='';if($request->method==='POST'){if(!$this->local($request)||!CsrfToken::verify($request->form['csrf_token']??null))return $this->page('Solicitud no válida','<p class="error-message">La solicitud no es válida.</p>',403);try{$this->auth->resetPassword($this->value($request->form,'token'),$this->secret($request->form,'password'));return new Response('',303,['Location'=>'/modules/m5/login?reset=1']);}catch(Throwable $e){$error=$e instanceof ValidationException?$e->getMessage():'No se pudo completar el restablecimiento.';}}
        $body='<section class="module-panel auth-panel"><h2>Restablecer contraseña</h2>'.($error!==''?'<p class="error-message" role="alert">'.$this->e($error).'</p>':'').'<form method="post" class="record-form"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfToken::get()).'"><label class="form-field">Token de recuperación<input name="token" required autocomplete="one-time-code"></label><label class="form-field">Nueva contraseña<input name="password" type="password" required minlength="12" autocomplete="new-password"></label><button class="button">Cambiar contraseña</button></form><p><a href="/modules/m5/login">Volver al acceso</a></p></section>';return $this->page('M05 · Restablecer contraseña',$body);
    }
    public function issueReset(Request $request):Response
    {
        $identity=$this->auth->currentIdentity();
        if($identity===null)return new Response('',303,['Location'=>'/modules/m5/login']);
        if(!$this->local($request)||!CsrfToken::verify($request->form['csrf_token']??null)||!$this->auth->allows((int)$identity['id'],'M05:users:manage'))return $this->page('Acceso denegado','<p class="error-message">No autorizado.</p>',403);
        $userId=(int)($request->form['user_id']??0);
        try{
            $token=$this->auth->createResetToken($userId,(int)$identity['company_id']);
        }catch(Throwable $e){
            $message=$e instanceof ValidationException?$e->getMessage():'No se pudo emitir el token.';
            return $this->page('Restablecimiento no disponible','<p class="error-message">'.$this->e($message).'</p>',422);
        }
        $body='<section class="module-panel"><h2>Token de recuperación emitido</h2><p>Copie el token ahora; no se guarda en claro ni se volverá a mostrar.</p><code class="one-time-token">'.$this->e($token).'</code><p>Válido durante una hora en este entorno local.</p><a class="button" href="/modules/m5?entity=password_reset_tokens">Ver metadatos del token</a></section>';
        return $this->page('M05 · Token emitido',$body);
    }
    private function page(string $title,string $content,int $status=200):Response{return new Response(BaseLayout::render($title,$content,'/access',$this->auth->currentIdentity()),$status);}
    private function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function value(array $v,string $k):string{return is_scalar($v[$k]??null)?trim((string)$v[$k]):'';}
    private function secret(array $v,string $k):string{return is_string($v[$k]??null)?$v[$k]:'';}
    private function safeNext(string $path):string{return preg_match('~^/modules/m(?:[2-9]|1[0-9]|20)(?:/[^?#]*)?$~',$path)===1?$path:'/';}
    private function loginAllowed(Request $request):bool
    {
        // La demo pública solo habilita el inicio de sesión detrás de HTTPS y
        // cuando APP_DEMO_PUBLIC_ACCESS=1 está definido explícitamente.
        // El alta de empresas y administradores continúa siendo local/CLI.
        if ($this->environment->environment === 'production'
            && getenv('APP_DEMO_PUBLIC_ACCESS') === '1') {
            try { $base = parse_url(PublicBaseUrl::get()); }
            catch (\RuntimeException) { return false; }
            $requestHost = parse_url('http://' . (string)($request->server['HTTP_HOST'] ?? ''));
            if (!is_array($base) || !is_array($requestHost)
                || !isset($base['host'], $requestHost['host'])
                || strtolower((string)$base['host']) !== strtolower((string)$requestHost['host'])) {
                return false;
            }
            $forwardedProto = strtolower(trim(explode(',', (string)($request->server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
            $requestScheme = $forwardedProto !== ''
                ? $forwardedProto
                : ((!empty($request->server['HTTPS']) && strtolower((string)$request->server['HTTPS']) !== 'off') ? 'https' : 'http');
            return strtolower((string)($base['scheme'] ?? '')) === 'https' && $requestScheme === 'https';
        }

        if ($this->environment->environment !== 'development') return false;
        if ($this->local($request)) return true;
        try { $base = parse_url(PublicBaseUrl::get()); }
        catch (\RuntimeException) { return false; }
        $requestHost = parse_url('http://' . (string)($request->server['HTTP_HOST'] ?? ''));
        if (!is_array($base) || !is_array($requestHost) || !isset($base['host'], $requestHost['host'])
            || strtolower((string)$base['host']) !== strtolower((string)$requestHost['host'])) return false;
        $baseScheme = strtolower((string)($base['scheme'] ?? ''));
        $forwardedProto = strtolower(trim(explode(',', (string)($request->server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        $requestScheme = $forwardedProto !== '' ? $forwardedProto
            : ((!empty($request->server['HTTPS']) && strtolower((string)$request->server['HTTPS']) !== 'off') ? 'https' : 'http');
        if ($baseScheme !== $requestScheme) return false;
        $basePort = (int)($base['port'] ?? ($baseScheme === 'https' ? 443 : 80));
        $requestPort = (int)($requestHost['port'] ?? ($requestScheme === 'https' ? 443 : 80));
        return $basePort === $requestPort && $this->privateClientAddress((string)($request->server['REMOTE_ADDR'] ?? ''));
    }
    private function privateClientAddress(string $address):bool
    {
        $packed=@inet_pton($address);
        if(!is_string($packed))return false;
        $octets=unpack('C*',$packed);
        if(!is_array($octets))return false;
        if(strlen($packed)===4)return $octets[1]===10||($octets[1]===172&&$octets[2]>=16&&$octets[2]<=31)||($octets[1]===192&&$octets[2]===168);
        return strlen($packed)===16&&($octets[1]&0xfe)===0xfc;
    }
    private function companyLogoUrl(int $companyId):?string
    {
        $directory=dirname(__DIR__,4).DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR.'assets'.DIRECTORY_SEPARATOR.'company-logos';
        foreach(['svg','webp','png','jpg','jpeg'] as $extension){
            $path=$directory.DIRECTORY_SEPARATOR.$companyId.'.'.$extension;
            if(is_file($path)&&!is_link($path))return '/assets/company-logos/'.$companyId.'.'.$extension;
        }
        return null;
    }
    private function retailPage(string $title,string $content,int $status=200):Response
    {
        return new Response(RetailAuthView::layout($title,$content),$status,['Content-Type'=>'text/html; charset=UTF-8']);
    }
    private function local(Request $r):bool{if($this->environment->environment!=='development')return false;$host=strtolower((string)($r->server['HTTP_HOST']??''));$host=preg_replace('/:\d+$/','',$host)??$host;return in_array($host,['localhost','127.0.0.1','[::1]'],true)&&in_array((string)($r->server['REMOTE_ADDR']??''),['127.0.0.1','::1'],true);}
}
