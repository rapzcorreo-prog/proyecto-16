<?php
declare(strict_types=1);

namespace App\Modules\M05_UserAccess\Services;

use App\Core\Support\ValidationException;
use App\Core\Security\CompanyContext;
use App\Modules\M06_Audit\Models\AuditEvent;
use App\Modules\M06_Audit\Services\AuditPublisher;
use PDO;
use Throwable;

final readonly class AuthService
{
    public function __construct(private PDO $connection, private PasswordHasher $hasher = new PasswordHasher(), private AuthorizationPolicy $policy = new AuthorizationPolicy(), private ?AuditPublisher $audit = null) {}

    public function hasUsers(): bool
    {
        return (int)$this->connection->query('SELECT COUNT(*) FROM tbl_16_m5_users')->fetchColumn() > 0;
    }

    public function setupFirstAdmin(int $companyId,?int $branchId,string $username,string $email,string $name,string $password):int
    {
        $this->beginImmediateTransaction();
        try{
            $userId=$this->createInitialAdminInTransaction($companyId,$branchId,$username,$email,$name,$password);
            $this->connection->commit();return $userId;
        }catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}
    }

    public function createInitialAdminInTransaction(int $companyId,?int $branchId,string $username,string $email,string $name,string $password):int
    {
        if(!$this->connection->inTransaction())throw new \LogicException('El alta inicial requiere una transacción activa.');
        $username=$this->identifier($username);$email=strtolower(trim($email));$name=trim($name);
        if(filter_var($email,FILTER_VALIDATE_EMAIL)===false||strlen($email)>255)throw new ValidationException('El correo no es válido.');
        if($name===''||strlen($name)>255)throw new ValidationException('El nombre completo es obligatorio y no debe superar 255 caracteres.');
        if(strlen($password)<12||strlen($password)>1024)throw new ValidationException('Use una contraseña de entre 12 y 1024 caracteres.');
        $company=$this->connection->prepare("SELECT id FROM tbl_16_m1_companies WHERE id=:company AND status='ACTIVE'");
        $company->execute([':company'=>$companyId]);
        if((int)$company->fetchColumn()!==$companyId)throw new ValidationException('La empresa no existe o está inactiva.');
        $users=$this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m5_users WHERE company_id=:company');
        $users->execute([':company'=>$companyId]);
        if((int)$users->fetchColumn()!==0)throw new ValidationException('La empresa ya tiene usuarios; no puede crear otro administrador inicial.');
        if($branchId!==null){
            $branch=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m1_branches WHERE id=:branch AND company_id=:company AND status='ACTIVE'");
            $branch->execute([':branch'=>$branchId,':company'=>$companyId]);
            if((int)$branch->fetchColumn()!==1)throw new ValidationException('La sucursal no pertenece a la empresa o está inactiva.');
        }
        $stmt=$this->connection->prepare("INSERT INTO tbl_16_m5_users(company_id,default_branch_id,username,email,display_name,password_hash,status,must_change_password,password_changed_at) VALUES(:company,:branch,:username,:email,:name,:hash,'ACTIVE',0,CURRENT_TIMESTAMP)");
        $stmt->execute([':company'=>$companyId,':branch'=>$branchId,':username'=>$username,':email'=>$email,':name'=>$name,':hash'=>$this->hasher->hash($password)]);
        $userId=(int)$this->connection->lastInsertId();
        $this->ensureModulePermissions();
        $roleLookup=$this->connection->prepare("SELECT id FROM tbl_16_m5_roles WHERE company_id=:company AND role_code='LOCAL_ADMIN' AND status='ACTIVE'");
        $roleLookup->execute([':company'=>$companyId]);$roleId=(int)$roleLookup->fetchColumn();
        if($roleId<1){
            $role=$this->connection->prepare("INSERT INTO tbl_16_m5_roles(company_id,role_code,role_name,is_system,status) VALUES(:company,'LOCAL_ADMIN','Administrador de empresa',1,'ACTIVE')");
            $role->execute([':company'=>$companyId]);$roleId=(int)$this->connection->lastInsertId();
        }
        $grant=$this->connection->prepare('INSERT OR IGNORE INTO rel_16_m5_role_permissions(role_id,permission_id) SELECT :role,id FROM tbl_16_m5_permissions WHERE is_active=1');
        $grant->execute([':role'=>$roleId]);
        $link=$this->connection->prepare('INSERT INTO rel_16_m5_user_roles(user_id,role_id,company_id) VALUES(:user,:role,:company)');
        $link->execute([':user'=>$userId,':role'=>$roleId,':company'=>$companyId]);
        $branches=$this->connection->prepare("SELECT id FROM tbl_16_m1_branches WHERE company_id=:company AND status='ACTIVE' ORDER BY id");
        $branches->execute([':company'=>$companyId]);
        $branchLink=$this->connection->prepare('INSERT INTO rel_16_m5_user_branch_access(user_id,branch_id,company_id) VALUES(:user,:branch,:company)');
        foreach($branches->fetchAll(PDO::FETCH_COLUMN) as $accessibleBranch){
            $branchLink->execute([':user'=>$userId,':branch'=>(int)$accessibleBranch,':company'=>$companyId]);
        }
        $this->audit?->publish(new AuditEvent('M05','INITIAL_ADMIN_CREATED','user',(string)$userId,(string)$userId,[], $companyId,$branchId,'SUCCESS','WEB','Se creó el administrador inicial de la empresa'));
        return $userId;
    }

    public function authenticate(string $login,string $password,?int $companyId=null):bool
    {
        $login=trim($login);if($login===''||$password==='')return false;
        if($companyId===null||$companyId<1)return false;
        $company=$this->connection->prepare("SELECT id FROM tbl_16_m1_companies WHERE id=:company AND status='ACTIVE'");
        $company->execute([':company'=>$companyId]);
        if((int)$company->fetchColumn()!==$companyId)return false;
        $stmt=$this->connection->prepare('SELECT u.* FROM tbl_16_m5_users u WHERE u.company_id=:company AND (u.username=:login OR u.email=:login COLLATE NOCASE) LIMIT 1');
        $stmt->execute([':company'=>$companyId,':login'=>$login]);$user=$stmt->fetch();
        if(!is_array($user)){$this->audit?->publish(new AuditEvent('M05','AUTH_LOGIN_FAILURE','user','',null,['login'=>$login],null,null,'FAILURE','WEB','Intento de acceso rechazado'));return false;}
        if($user['status']!=='ACTIVE'||($user['locked_until']!==null&&strtotime((string)$user['locked_until'].' UTC')>time())){$this->audit?->publish(new AuditEvent('M05','AUTH_LOGIN_FAILURE','user',(string)$user['id'],null,[],(int)$user['company_id'],null,'DENIED','WEB','Cuenta inactiva o temporalmente bloqueada'));return false;}
        if(!$this->hasher->verify($password,(string)$user['password_hash'])){
            $failed=(int)$user['failed_login_count']+1;$locked=$failed>=5?gmdate('Y-m-d H:i:s',time()+900):null;
            $this->connection->beginTransaction();try{$upd=$this->connection->prepare('UPDATE tbl_16_m5_users SET failed_login_count=:failed,locked_until=:locked,updated_at=CURRENT_TIMESTAMP WHERE id=:id');$upd->execute([':failed'=>$failed,':locked'=>$locked,':id'=>(int)$user['id']]);$this->audit?->publish(new AuditEvent('M05','AUTH_LOGIN_FAILURE','user',(string)$user['id'],null,[],(int)$user['company_id'],null,'FAILURE','WEB','Contraseña inválida'));$this->connection->commit();}catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}return false;
        }
        $this->startSession();session_regenerate_id(true);
        $tokenHash=hash('sha256',session_id());$expires=gmdate('Y-m-d H:i:s',time()+43200);
        $this->connection->beginTransaction();
        try{
            $upd=$this->connection->prepare('UPDATE tbl_16_m5_users SET failed_login_count=0,locked_until=NULL,last_login_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=:id');$upd->execute([':id'=>(int)$user['id']]);
            $s=$this->connection->prepare('INSERT INTO tbl_16_m5_user_sessions(user_id,token_hash,expires_at) VALUES(:user,:token,:expires)');$s->execute([':user'=>(int)$user['id'],':token'=>$tokenHash,':expires'=>$expires]);
            $this->audit?->publish(new AuditEvent('M05','AUTH_LOGIN_SUCCESS','user',(string)$user['id'],(string)$user['id'],[],(int)$user['company_id'],isset($user['default_branch_id'])?(int)$user['default_branch_id']:null,'SUCCESS','WEB','Inicio de sesión correcto'));
            $this->connection->commit();
        }catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}
        $_SESSION['m5_auth']=['user_id'=>(int)$user['id'],'session_hash'=>$tokenHash];
        return true;
    }

    public function currentIdentity():?array
    {
        $this->startSession();$auth=$_SESSION['m5_auth']??null;
        if(!is_array($auth)||!isset($auth['user_id'],$auth['session_hash'])||!is_string($auth['session_hash']))return null;
        if(!hash_equals(hash('sha256',session_id()),$auth['session_hash'])){unset($_SESSION['m5_auth']);return null;}
        $stmt=$this->connection->prepare("SELECT u.id,u.company_id,u.default_branch_id,u.username,u.email,u.display_name,u.status,u.must_change_password,c.company_code,c.legal_name AS company_legal_name,c.trade_name AS company_trade_name,b.branch_code,b.branch_name,s.id AS session_id,s.last_seen_at FROM tbl_16_m5_users u JOIN tbl_16_m1_companies c ON c.id=u.company_id AND c.status='ACTIVE' JOIN tbl_16_m5_user_sessions s ON s.user_id=u.id LEFT JOIN tbl_16_m1_branches b ON b.id=u.default_branch_id AND b.company_id=u.company_id AND b.status='ACTIVE' WHERE u.id=:user AND s.token_hash=:token AND s.revoked_at IS NULL AND s.expires_at>CURRENT_TIMESTAMP AND u.status='ACTIVE'");
        $stmt->execute([':user'=>(int)$auth['user_id'],':token'=>$auth['session_hash']]);$identity=$stmt->fetch();
        if(!is_array($identity)){unset($_SESSION['m5_auth']);return null;}
        if(strtotime((string)$identity['last_seen_at'].' UTC')<time()-60){$upd=$this->connection->prepare('UPDATE tbl_16_m5_user_sessions SET last_seen_at=CURRENT_TIMESTAMP WHERE id=:id');$upd->execute([':id'=>(int)$identity['session_id']]);}
        unset($identity['session_id'],$identity['last_seen_at']);
        $identity['permission_codes'] = $this->permissions((int) $identity['id']);
        return $identity;
    }

    public function companyContext():?CompanyContext
    {
        $identity=$this->currentIdentity();
        if($identity===null)return null;
        $userId=(int)$identity['id'];
        return CompanyContext::fromIdentity($identity, $this->roles($userId), is_array($identity['permission_codes'] ?? null) ? $identity['permission_codes'] : $this->permissions($userId));
    }

    public function permissions(int $userId):array
    {
        $stmt=$this->connection->prepare("SELECT DISTINCT p.permission_code FROM rel_16_m5_user_roles ur JOIN tbl_16_m5_roles r ON r.id=ur.role_id AND r.company_id=ur.company_id JOIN rel_16_m5_role_permissions rp ON rp.role_id=r.id JOIN tbl_16_m5_permissions p ON p.id=rp.permission_id WHERE ur.user_id=:user AND ur.assigned_at<=CURRENT_TIMESTAMP AND (ur.assigned_until IS NULL OR ur.assigned_until>CURRENT_TIMESTAMP) AND r.status='ACTIVE' AND p.is_active=1");$stmt->execute([':user'=>$userId]);return array_map('strval',$stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function allows(int $userId,string $permission):bool{return $this->policy->allows($this->permissions($userId),$permission);}

    public function roles(int $userId):array
    {
        $stmt=$this->connection->prepare("SELECT DISTINCT r.role_code FROM rel_16_m5_user_roles ur JOIN tbl_16_m5_roles r ON r.id=ur.role_id AND r.company_id=ur.company_id WHERE ur.user_id=:user AND ur.assigned_at<=CURRENT_TIMESTAMP AND (ur.assigned_until IS NULL OR ur.assigned_until>CURRENT_TIMESTAMP) AND r.status='ACTIVE'");
        $stmt->execute([':user'=>$userId]);
        return array_map('strval',$stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function logout():void
    {
        $identity=$this->currentIdentity();$this->startSession();$auth=$_SESSION['m5_auth']??null;
        if(is_array($auth)&&is_string($auth['session_hash']??null)){$this->connection->beginTransaction();try{$s=$this->connection->prepare('UPDATE tbl_16_m5_user_sessions SET revoked_at=CURRENT_TIMESTAMP,revocation_reason=\'USER_LOGOUT\' WHERE token_hash=:token AND revoked_at IS NULL');$s->execute([':token'=>$auth['session_hash']]);if(is_array($identity))$this->audit?->publish(new AuditEvent('M05','AUTH_LOGOUT','user',(string)$identity['id'],(string)$identity['id'],[],(int)$identity['company_id'],isset($identity['default_branch_id'])?(int)$identity['default_branch_id']:null,'SUCCESS','WEB','Cierre de sesión'));$this->connection->commit();}catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}}
        $_SESSION=[];if(ini_get('session.use_cookies')){$p=session_get_cookie_params();setcookie(session_name(),'',['expires'=>time()-42000,'path'=>$p['path'],'domain'=>$p['domain'],'secure'=>$p['secure'],'httponly'=>$p['httponly'],'samesite'=>'Lax']);}session_destroy();
    }

    public function createResetToken(int $userId,?int $companyId=null):string
    {
        $this->connection->beginTransaction();try{
            $sql='SELECT id,company_id FROM tbl_16_m5_users WHERE id=:id';
            $params=[':id'=>$userId];
            if($companyId!==null){$sql.=' AND company_id=:company';$params[':company']=$companyId;}
            $stmt=$this->connection->prepare($sql);$stmt->execute($params);$row=$stmt->fetch();
            if(!is_array($row))throw new ValidationException('La cuenta no pertenece a la empresa activa.');
            $this->connection->prepare('UPDATE tbl_16_m5_password_reset_tokens SET revoked_at=CURRENT_TIMESTAMP WHERE user_id=:id AND used_at IS NULL AND revoked_at IS NULL')->execute([':id'=>$userId]);
            $token=bin2hex(random_bytes(32));$insert=$this->connection->prepare('INSERT INTO tbl_16_m5_password_reset_tokens(user_id,token_hash,expires_at) VALUES(:id,:hash,:expires)');
            $insert->execute([':id'=>$userId,':hash'=>hash('sha256',$token),':expires'=>gmdate('Y-m-d H:i:s',time()+3600)]);
            $this->connection->commit();return $token;
        }catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}
    }

    public function resetPassword(string $token,string $newPassword):void
    {
        if(strlen($newPassword)<12)throw new ValidationException('Use una contraseña de al menos 12 caracteres.');$this->connection->beginTransaction();try{$s=$this->connection->prepare('SELECT t.id,t.user_id,u.company_id FROM tbl_16_m5_password_reset_tokens t JOIN tbl_16_m5_users u ON u.id=t.user_id WHERE t.token_hash=:hash AND t.used_at IS NULL AND t.revoked_at IS NULL AND t.expires_at>CURRENT_TIMESTAMP');$s->execute([':hash'=>hash('sha256',$token)]);$row=$s->fetch();if(!is_array($row))throw new ValidationException('El enlace no es válido o venció.');$hash=$this->hasher->hash($newPassword);$this->connection->prepare('UPDATE tbl_16_m5_users SET password_hash=:hash,password_changed_at=CURRENT_TIMESTAMP,must_change_password=0,failed_login_count=0,locked_until=NULL,updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute([':hash'=>$hash,':id'=>(int)$row['user_id']]);$this->connection->prepare('UPDATE tbl_16_m5_password_reset_tokens SET used_at=CURRENT_TIMESTAMP WHERE id=:id')->execute([':id'=>(int)$row['id']]);$this->connection->prepare('UPDATE tbl_16_m5_user_sessions SET revoked_at=CURRENT_TIMESTAMP,revocation_reason=\'PASSWORD_RESET\' WHERE user_id=:id AND revoked_at IS NULL')->execute([':id'=>(int)$row['user_id']]);$this->audit?->publish(new AuditEvent('M05','PASSWORD_RESET','user',(string)$row['user_id'],(string)$row['user_id'],[],(int)$row['company_id'],null,'SUCCESS','WEB','Contraseña restablecida'));$this->connection->commit();}catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}
    }

    private function ensureModulePermissions(): void
    {
        $permissions = [
            ['M01:config:read','M01','config','read','Consultar configuración central'],
            ['M01:config:manage','M01','config','manage','Administrar configuración central'],
            ['M02:operations:read','M02','operations','read','Consultar operaciones y procesos'],
            ['M02:operations:manage','M02','operations','manage','Administrar operaciones y procesos'],
        ];
        foreach(['M03:telemetry:read','M03:telemetry:manage','M04:inventory:read','M04:inventory:manage','M06:audit:read','M07:planning:manage'] as $code){[$module,$resource,$action]=explode(':',$code);$permissions[]=[$code,$module,$resource,$action,'Permiso de '.$resource.' para '.$module];}
        foreach(['M08:maintenance','M09:hseq','M10:finance','M11:purchasing','M12:crm_sales','M13:iot','M14:documents','M15:workflows','M16:einvoicing','M17:pdf_reports','M18:printing','M19:qr_traceability','M20:analytics'] as $resource){[$module,$name]=explode(':',$resource);foreach(['read','manage'] as $action){$code=$module.':'.$name.':'.$action;$permissions[]=[$code,$module,$name,$action,($action==='read'?'Consultar ':'Administrar ').$name];}}
        $insert = $this->connection->prepare('INSERT OR IGNORE INTO tbl_16_m5_permissions(permission_code,module_code,resource_code,action_code,description,is_active) VALUES(:code,:module,:resource,:action,:description,1)');
        foreach ($permissions as [$code,$module,$resource,$action,$description]) {
            $insert->execute([':code'=>$code,':module'=>$module,':resource'=>$resource,':action'=>$action,':description'=>$description]);
        }
    }

    private function identifier(string $value):string{$value=trim($value);if(preg_match('/^[A-Za-z0-9._@+-]{3,100}$/',$value)!==1)throw new ValidationException('El usuario debe tener entre 3 y 100 caracteres válidos.');return $value;}
    private function beginImmediateTransaction():void
    {
        if($this->connection->inTransaction())throw new \LogicException('No se puede iniciar el alta dentro de otra transacción.');
        $this->connection->beginTransaction();
    }
    private function startSession():void
    {
        if(session_status()===PHP_SESSION_ACTIVE)return;if(headers_sent())throw new \RuntimeException('No se puede iniciar la sesión después de enviar contenido.');
        session_name('S16DEMO');session_set_cookie_params(['httponly'=>true,'secure'=>(isset($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')||strtolower(trim(explode(',',(string)($_SERVER['HTTP_X_FORWARDED_PROTO']??''))[0]))==='https','samesite'=>'Lax','path'=>'/']);if(!session_start())throw new \RuntimeException('No se pudo iniciar la sesión.');
    }
}
