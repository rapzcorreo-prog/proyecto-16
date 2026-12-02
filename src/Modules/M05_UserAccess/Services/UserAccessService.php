<?php
declare(strict_types=1);

namespace App\Modules\M05_UserAccess\Services;

use App\Core\Support\EntityService;
use App\Core\Support\ValidationException;
use App\Modules\M05_UserAccess\Models\ModuleCatalog;
use App\Modules\M05_UserAccess\Repositories\UserAccessRepository;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M06_Audit\Models\AuditEvent;
use App\Modules\M06_Audit\Services\AuditPublisher;
use PDOException;
use Throwable;

final class UserAccessService extends EntityService
{
    private PasswordHasher $hasher;
    public function __construct(\PDO $connection,?PasswordHasher $hasher=null,private readonly ?AuthService $auth=null,private readonly ?AuditPublisher $audit=null)
    {
        $this->hasher=$hasher??new PasswordHasher();
        parent::__construct($connection,ModuleCatalog::load(),new UserAccessRepository($connection));
    }

    public function save(string $entity,array $input,?int $id=null):int
    {
        if($entity==='roles'&&$id!==null&&!array_key_exists('role_code',$input)){
            $current=$this->find($entity,$id);
            if($current===null)throw new ValidationException('El rol solicitado ya no existe.');
            $input['role_code']=$current['role_code'];
        }
        if($entity!=='users')return parent::save($entity,$input,$id);
        if($this->tenantContext===null)throw new ValidationException('Se requiere una empresa autenticada para registrar o modificar usuarios.');
        $input['company_id']=$this->tenantContext->companyId;
        $fields=$this->catalog->get('users')['fields'];$password=(string)($input['password']??'');unset($fields['password']);$values=[];
        foreach($fields as $name=>$field){[$label,$type,$required]=$field;$default=$field[3]??null;$raw=$input[$name]??($default??'');$values[$name]=$this->normalize((string)$name,(string)$label,(string)$type,(bool)$required,$raw);}
        if($id===null&&strlen($password)<12)throw new ValidationException('La contraseña inicial debe tener al menos 12 caracteres.');
        if($password!==''&&strlen($password)<12)throw new ValidationException('La nueva contraseña debe tener al menos 12 caracteres.');
        if($values['default_branch_id']!==null){$s=$this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m1_branches WHERE id=:branch AND company_id=:company');$s->execute([':branch'=>$values['default_branch_id'],':company'=>$values['company_id']]);if((int)$s->fetchColumn()!==1)throw new ValidationException('La sucursal predeterminada debe pertenecer a la empresa del usuario.');}
        $values['updated_at']=gmdate('Y-m-d H:i:s');
        try{$this->connection->beginTransaction();if($id===null){$values['password_hash']=$this->hasher->hash($password);$values['password_changed_at']=gmdate('Y-m-d H:i:s');unset($values['updated_at']);$savedId=$this->repository->insert($entity,$values);}else{if($this->repository->find($entity,$id,$this->tenantContext?->companyId)===null)throw new ValidationException('El usuario ya no existe.');if($password!==''){$values['password_hash']=$this->hasher->hash($password);$values['password_changed_at']=gmdate('Y-m-d H:i:s');$values['must_change_password']=0;}$this->repository->update($entity,$values,$id,$this->tenantContext?->companyId);$savedId=$id;}$this->afterSave($entity,$savedId,$values,$id===null);$this->connection->commit();return $savedId;}catch(PDOException $e){if($this->connection->inTransaction())$this->connection->rollBack();if(str_contains(strtolower($e->getMessage()),'unique'))throw new ValidationException('El usuario o correo ya existe dentro de la empresa.');throw $e;}catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}
    }

    public function entity(string $key):array
    {
        $definition=parent::entity($key);
        if($key==='users'&&$this->tenantContext!==null){
            $definition['formNotice']='El usuario se registrará únicamente en la empresa de esta sesión. No es posible seleccionar otra empresa.';
        }
        return $definition;
    }

    public function options(string $entity,array $context=[]):array
    {
        if(in_array($entity,['companies','branches','users','roles'],true)&&$this->tenantContext===null)return [];
        if($this->tenantContext!==null){
            $context['company_id']=(string)$this->tenantContext->companyId;
            $context['user_id']=(string)$this->tenantContext->userId;
        }
        return parent::options($entity,$context);
    }

    public function find(string $entity,int $id):?array
    {
        if($entity==='users'&&$this->tenantContext===null)return null;
        if (in_array($entity, ['user_sessions', 'password_reset_tokens'], true)) {
            if ($this->tenantContext === null) {
                return null;
            }
            $table = $entity === 'user_sessions' ? 'tbl_16_m5_user_sessions' : 'tbl_16_m5_password_reset_tokens';
            $columns = $entity === 'user_sessions'
                ? 't.id,t.user_id,t.created_at,t.last_seen_at,t.expires_at,t.revoked_at,t.revocation_reason'
                : 't.id,t.user_id,t.created_at,t.expires_at,t.used_at,t.revoked_at';
            [$visibleUsers, $params] = $this->visibleUserScope('u');
            $params[':id'] = $id;
            $sql = 'SELECT ' . $columns . ' FROM ' . $table . ' t JOIN tbl_16_m5_users u ON u.id=t.user_id WHERE t.id=:id AND u.company_id=:company AND ' . $visibleUsers;
            $statement = $this->connection->prepare($sql);
            $statement->execute($params);
            $row = $statement->fetch();
            return is_array($row) ? $row : null;
        }
        $row = parent::find($entity,$id);
        if($entity==='users'&&$row!==null)unset($row['password_hash']);
        return $row;
    }

    public function list(string $entity,array $query):array
    {
        if($entity==='users'&&$this->tenantContext===null)return ['rows'=>[],'total'=>0,'page'=>1,'pages'=>1];
        if (in_array($entity, ['user_sessions', 'password_reset_tokens'], true)) {
            if ($this->tenantContext === null) {
                return ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
            }
            $table = $entity === 'user_sessions' ? 'tbl_16_m5_user_sessions' : 'tbl_16_m5_password_reset_tokens';
            $columns = $entity === 'user_sessions'
                ? 't.id,t.user_id,t.created_at,t.last_seen_at,t.expires_at,t.revoked_at,t.revocation_reason'
                : 't.id,t.user_id,t.created_at,t.expires_at,t.used_at,t.revoked_at';
            [$visibleUsers, $params] = $this->visibleUserScope('u');
            $condition = 'u.company_id=:company AND ' . $visibleUsers;
            $count = $this->connection->prepare('SELECT COUNT(*) FROM ' . $table . ' t JOIN tbl_16_m5_users u ON u.id=t.user_id WHERE ' . $condition);
            $count->execute($params);
            $total = (int)$count->fetchColumn();
            $page = max(1, (int)($query['page'] ?? 1));
            $limit = 25;
            $statement = $this->connection->prepare('SELECT ' . $columns . ' FROM ' . $table . ' t JOIN tbl_16_m5_users u ON u.id=t.user_id WHERE ' . $condition . ' ORDER BY t.created_at DESC,t.id DESC LIMIT :limit OFFSET :offset');
            foreach ($params as $key => $value) {
                $statement->bindValue($key, $value);
            }
            $statement->bindValue(':limit', $limit, \PDO::PARAM_INT);
            $statement->bindValue(':offset', ($page - 1) * $limit, \PDO::PARAM_INT);
            $statement->execute();
            return ['rows' => $statement->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / $limit))];
        }
        $result=parent::list($entity,$query);
        if($entity==='users')foreach($result['rows'] as &$row)unset($row['password_hash']);
        return $result;
    }

    public function archive(string $entity,int $id):void
    {
        if($entity==='users'&&$this->tenantContext===null)throw new ValidationException('Se requiere una empresa autenticada para modificar usuarios.');
        parent::archive($entity,$id);
    }

    protected function prepareDomainValues(string $entity,array &$values,?int $id):void
    {
        if($entity==='user_roles'){$u=$this->scope('tbl_16_m5_users',(int)$values['user_id']);$r=$this->scope('tbl_16_m5_roles',(int)$values['role_id']);if($u['company_id']!==$r['company_id'])throw new ValidationException('El usuario y el rol deben pertenecer a la misma empresa.');$values['company_id']=$u['company_id'];}
        if($entity==='user_branch_access'){$u=$this->scope('tbl_16_m5_users',(int)$values['user_id']);$b=$this->scope('tbl_16_m1_branches',(int)$values['branch_id']);if($u['company_id']!==$b['company_id'])throw new ValidationException('La sucursal debe pertenecer a la empresa del usuario.');$values['company_id']=$u['company_id'];}
        if($entity==='role_permissions'){$this->scope('tbl_16_m5_roles',(int)$values['role_id']);$permission=$this->connection->prepare('SELECT id FROM tbl_16_m5_permissions WHERE id=:id AND is_active=1');$permission->execute([':id'=>(int)$values['permission_id']]);if($permission->fetchColumn()===false)throw new ValidationException('El permiso no está disponible.');}
    }

    protected function prepareInsertValues(string $entity,array &$values):void
    {
        if($entity!=='roles'||trim((string)($values['role_code']??''))!=='')return;
        $companyId=(int)$values['company_id'];
        $sequenceQuery=$this->connection->prepare('SELECT COALESCE(MAX(id),0)+1 FROM tbl_16_m5_roles WHERE company_id=:company');
        $sequenceQuery->execute([':company'=>$companyId]);
        $sequence=(int)$sequenceQuery->fetchColumn();
        $exists=$this->connection->prepare('SELECT 1 FROM tbl_16_m5_roles WHERE company_id=:company AND role_code=:code LIMIT 1');
        do{
            $roleCode='ROLE-'.str_pad((string)$sequence,6,'0',STR_PAD_LEFT);
            $exists->execute([':company'=>$companyId,':code'=>$roleCode]);
            $sequence++;
        }while($exists->fetchColumn()!==false);
        $values['role_code']=$roleCode;
    }

    protected function afterSave(string $entity,int $id,array $values,bool $created):void
    {
        $identity=$this->auth?->currentIdentity();$actor=is_array($identity)?(int)$identity['id']:null;$company=isset($values['company_id'])?(int)$values['company_id']:null;if($company===null&&$entity==='role_permissions'&&isset($values['role_id']))$company=$this->scope('tbl_16_m5_roles',(int)$values['role_id'])['company_id'];$branch=isset($values['branch_id'])?(int)$values['branch_id']:(isset($values['default_branch_id'])&&$values['default_branch_id']!==null?(int)$values['default_branch_id']:null);
        $this->audit?->publish(new AuditEvent('M05',$created?'ENTITY_CREATED':'ENTITY_UPDATED',$entity,(string)$id,$actor!==null?(string)$actor:null,['fields'=>array_keys($values)],$company,$branch,'SUCCESS','WEB',($created?'Registro creado: ':'Registro actualizado: ').$entity));
    }

    public function reportingData(array $filters, bool $canManageRoles, bool $canManageUsers = false): array
    {
        if ($this->tenantContext === null) {
            throw new ValidationException('Se requiere una empresa activa para consultar usuarios.');
        }
        $companyId = $this->tenantContext->companyId;
        $branches = $this->accessibleBranches($companyId, $this->tenantContext->userId);
        $branchId = trim((string)($filters['branch_id'] ?? ''));
        if ($branchId !== '' && (!ctype_digit($branchId) || !in_array((int)$branchId, array_column($branches, 'id'), true))) {
            throw new ValidationException('La sucursal solicitada no está disponible.');
        }

        $branchParams = [];
        $branchSql = $this->branchPredicate($branches, 'ua.branch_id', $branchParams, 'visible_branch');
        $userScope = 'u.company_id=:company';
        $params = [':company' => $companyId];
        if ($branchId !== '') {
            $userScope .= " AND EXISTS (SELECT 1 FROM rel_16_m5_user_branch_access ub WHERE ub.user_id=u.id AND ub.company_id=u.company_id AND ub.branch_id=:branch AND ub.granted_at<=CURRENT_TIMESTAMP AND (ub.valid_until IS NULL OR ub.valid_until>CURRENT_TIMESTAMP))";
            $params[':branch'] = (int)$branchId;
        } elseif ($branchSql !== '') {
            $userScope .= " AND (u.default_branch_id IN (" . implode(',', array_map(static fn(array $b): string => (string)$b['id'], $branches)) . ") OR u.default_branch_id IS NULL OR EXISTS (SELECT 1 FROM rel_16_m5_user_branch_access ua WHERE ua.user_id=u.id AND ua.company_id=u.company_id AND $branchSql AND ua.granted_at<=CURRENT_TIMESTAMP AND (ua.valid_until IS NULL OR ua.valid_until>CURRENT_TIMESTAMP)))";
            $params += $branchParams;
        } else {
            $userScope .= ' AND u.default_branch_id IS NULL';
        }

        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $userScope .= ' AND (u.username LIKE :query OR u.email LIKE :query OR u.display_name LIKE :query)';
            $params[':query'] = '%' . $q . '%';
        }
        $status = trim((string)($filters['status'] ?? ''));
        if ($status !== '') {
            if (!in_array($status, ['ACTIVE', 'INACTIVE', 'LOCKED'], true)) {
                throw new ValidationException('El estado solicitado no es válido.');
            }
            $userScope .= ' AND u.status=:status';
            $params[':status'] = $status;
        }

        $count = $this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m5_users u WHERE ' . $userScope);
        $count->execute($params);
        $totalUsers = (int)$count->fetchColumn();
        $sessionScope = "u.company_id=:company AND s.revoked_at IS NULL AND s.expires_at>CURRENT_TIMESTAMP";
        $sessionParams = [':company' => $companyId];
        if ($branchId !== '') {
            $sessionScope .= " AND EXISTS (SELECT 1 FROM rel_16_m5_user_branch_access ub WHERE ub.user_id=u.id AND ub.company_id=u.company_id AND ub.branch_id=:branch AND ub.granted_at<=CURRENT_TIMESTAMP AND (ub.valid_until IS NULL OR ub.valid_until>CURRENT_TIMESTAMP))";
            $sessionParams[':branch'] = (int)$branchId;
        }
        $activeSessions = $this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m5_user_sessions s JOIN tbl_16_m5_users u ON u.id=s.user_id WHERE ' . $sessionScope);
        $activeSessions->execute($sessionParams);
        $summary = [
            'Usuarios de la empresa' => $totalUsers,
            'Usuarios activos' => $this->countCompanyUsers($companyId, "status='ACTIVE'"),
            'Sesiones vigentes' => (int)$activeSessions->fetchColumn(),
            'Sucursales accesibles' => count($branches),
        ];
        if ($canManageRoles) {
            $summary['Roles activos'] = $this->countCompanyRoles($companyId, "status='ACTIVE'");
            $permissions = $this->connection->prepare("SELECT COUNT(DISTINCT p.id) FROM tbl_16_m5_permissions p JOIN rel_16_m5_role_permissions rp ON rp.permission_id=p.id JOIN tbl_16_m5_roles r ON r.id=rp.role_id WHERE r.company_id=:company AND r.status='ACTIVE' AND p.is_active=1");
            $permissions->execute([':company' => $companyId]);
            $summary['Permisos efectivos configurados'] = (int)$permissions->fetchColumn();
        }

        $page = max(1, (int)($filters['page'] ?? 1));
        $limit = 25;
        $visibleBranchIds = $branches === [] ? 'NULL' : implode(',', array_map(static fn(array $b): string => (string)$b['id'], $branches));
        $listing = $this->connection->prepare('SELECT u.id,u.username,u.email,u.display_name,u.status,u.default_branch_id,b.branch_name AS default_branch_name,u.last_login_at,(SELECT COUNT(*) FROM rel_16_m5_user_branch_access ua WHERE ua.user_id=u.id AND ua.company_id=u.company_id AND ua.branch_id IN (' . $visibleBranchIds . ') AND ua.granted_at<=CURRENT_TIMESTAMP AND (ua.valid_until IS NULL OR ua.valid_until>CURRENT_TIMESTAMP)) AS branch_count,(SELECT COUNT(*) FROM rel_16_m5_user_roles ur JOIN tbl_16_m5_roles r ON r.id=ur.role_id AND r.company_id=ur.company_id WHERE ur.user_id=u.id AND ur.company_id=u.company_id AND ur.assigned_at<=CURRENT_TIMESTAMP AND (ur.assigned_until IS NULL OR ur.assigned_until>CURRENT_TIMESTAMP) AND r.status=\'ACTIVE\') AS active_role_count FROM tbl_16_m5_users u LEFT JOIN tbl_16_m1_branches b ON b.id=u.default_branch_id AND b.company_id=u.company_id AND b.id IN (' . $visibleBranchIds . ') AND b.status=\'ACTIVE\' WHERE ' . $userScope . ' ORDER BY u.display_name,u.username LIMIT :limit OFFSET :offset');
        foreach ($params as $key => $value) {
            $listing->bindValue($key, $value);
        }
        $listing->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $listing->bindValue(':offset', ($page - 1) * $limit, \PDO::PARAM_INT);
        $listing->execute();

        $detail = null;
        $selectedId = (int)($filters['user_id'] ?? 0);
        if ($selectedId > 0) {
            $visibility = $branches === []
                ? 'u.default_branch_id IS NULL'
                : '(u.default_branch_id IS NULL OR u.default_branch_id IN (' . $visibleBranchIds . ') OR EXISTS (SELECT 1 FROM rel_16_m5_user_branch_access ua WHERE ua.user_id=u.id AND ua.company_id=u.company_id AND ua.branch_id IN (' . $visibleBranchIds . ') AND ua.granted_at<=CURRENT_TIMESTAMP AND (ua.valid_until IS NULL OR ua.valid_until>CURRENT_TIMESTAMP)))';
            $selected = $this->connection->prepare('SELECT u.id,u.username,u.email,u.display_name,u.status,u.default_branch_id,b.branch_name AS default_branch_name,u.last_login_at,u.created_at,u.updated_at FROM tbl_16_m5_users u LEFT JOIN tbl_16_m1_branches b ON b.id=u.default_branch_id AND b.company_id=u.company_id AND b.id IN (' . $visibleBranchIds . ') AND b.status=\'ACTIVE\' WHERE u.id=:id AND u.company_id=:company AND ' . $visibility);
            $selected->execute([':id' => $selectedId, ':company' => $companyId]);
            $detail = $selected->fetch();
            if (is_array($detail)) {
                $branchQuery = $this->connection->prepare('SELECT b.id,b.branch_code,b.branch_name,a.granted_at,a.valid_until FROM rel_16_m5_user_branch_access a JOIN tbl_16_m1_branches b ON b.id=a.branch_id AND b.company_id=a.company_id WHERE a.user_id=:user AND a.company_id=:company AND a.branch_id IN (' . ($branches === [] ? 'NULL' : implode(',', array_map(static fn(array $b): string => (string)$b['id'], $branches))) . ') ORDER BY b.branch_name');
                $branchQuery->execute([':user' => $selectedId, ':company' => $companyId]);
                $detail['branches'] = $branchQuery->fetchAll();
                $detail['roles'] = [];
                $detail['permissions'] = [];
                if ($canManageRoles) {
                    $roleQuery = $this->connection->prepare("SELECT r.id,r.role_code,r.role_name,ur.assigned_at,ur.assigned_until FROM rel_16_m5_user_roles ur JOIN tbl_16_m5_roles r ON r.id=ur.role_id AND r.company_id=ur.company_id WHERE ur.user_id=:user AND ur.company_id=:company AND ur.assigned_at<=CURRENT_TIMESTAMP AND (ur.assigned_until IS NULL OR ur.assigned_until>CURRENT_TIMESTAMP) AND r.status='ACTIVE' ORDER BY r.role_name");
                    $roleQuery->execute([':user' => $selectedId, ':company' => $companyId]);
                    $detail['roles'] = $roleQuery->fetchAll();
                    $permissionQuery = $this->connection->prepare("SELECT DISTINCT p.permission_code,p.module_code,p.resource_code,p.action_code,p.description FROM rel_16_m5_user_roles ur JOIN tbl_16_m5_users u ON u.id=ur.user_id AND u.company_id=ur.company_id JOIN tbl_16_m5_roles r ON r.id=ur.role_id AND r.company_id=ur.company_id JOIN rel_16_m5_role_permissions rp ON rp.role_id=r.id JOIN tbl_16_m5_permissions p ON p.id=rp.permission_id WHERE ur.user_id=:user AND ur.company_id=:company AND u.status='ACTIVE' AND ur.assigned_at<=CURRENT_TIMESTAMP AND (ur.assigned_until IS NULL OR ur.assigned_until>CURRENT_TIMESTAMP) AND r.status='ACTIVE' AND p.is_active=1 ORDER BY p.module_code,p.resource_code,p.action_code");
                    $permissionQuery->execute([':user' => $selectedId, ':company' => $companyId]);
                    $detail['permissions'] = $permissionQuery->fetchAll();
                }
                $sessionQuery = $this->connection->prepare('SELECT s.id,s.created_at,s.last_seen_at,s.expires_at,s.revoked_at,s.revocation_reason FROM tbl_16_m5_user_sessions s JOIN tbl_16_m5_users u ON u.id=s.user_id WHERE s.user_id=:user AND u.company_id=:company ORDER BY s.created_at DESC,s.id DESC LIMIT 20');
                $sessionQuery->execute([':user' => $selectedId, ':company' => $companyId]);
                $detail['sessions'] = $sessionQuery->fetchAll();
            }
        }

        $roles = [];
        $roleDetail = null;
        if ($canManageRoles) {
            $roleQuery = $this->connection->prepare("SELECT r.id,r.role_code,r.role_name,r.description,r.is_system,r.status,COUNT(DISTINCT CASE WHEN r.status='ACTIVE' AND p.is_active=1 THEN p.id END) AS permission_count,COUNT(DISTINCT CASE WHEN ur.assigned_at<=CURRENT_TIMESTAMP AND (ur.assigned_until IS NULL OR ur.assigned_until>CURRENT_TIMESTAMP) THEN ur.user_id END) AS user_count FROM tbl_16_m5_roles r LEFT JOIN rel_16_m5_role_permissions rp ON rp.role_id=r.id LEFT JOIN tbl_16_m5_permissions p ON p.id=rp.permission_id LEFT JOIN rel_16_m5_user_roles ur ON ur.role_id=r.id AND ur.company_id=r.company_id WHERE r.company_id=:company GROUP BY r.id ORDER BY r.role_name");
            $roleQuery->execute([':company' => $companyId]);
            $roles = $roleQuery->fetchAll();
            $roleId = (int)($filters['role_id'] ?? 0);
            if ($roleId > 0) {
                $roleDetailQuery = $this->connection->prepare('SELECT id,role_code,role_name,description,is_system,status FROM tbl_16_m5_roles WHERE id=:id AND company_id=:company');
                $roleDetailQuery->execute([':id' => $roleId, ':company' => $companyId]);
                $roleDetail = $roleDetailQuery->fetch();
                if (is_array($roleDetail)) {
                    $rolePermissions = $this->connection->prepare('SELECT p.permission_code,p.module_code,p.resource_code,p.action_code,p.description,p.is_active,rp.granted_at FROM rel_16_m5_role_permissions rp JOIN tbl_16_m5_roles r ON r.id=rp.role_id AND r.company_id=:company JOIN tbl_16_m5_permissions p ON p.id=rp.permission_id WHERE rp.role_id=:role ORDER BY p.module_code,p.resource_code,p.action_code');
                    $rolePermissions->execute([':company' => $companyId, ':role' => $roleId]);
                    $roleDetail['permissions'] = $rolePermissions->fetchAll();
                }
            }
        }

        $sessions = [];
        if (($filters['view'] ?? '') === 'sessions') {
            $sessionList = $this->connection->prepare('SELECT s.id,s.created_at,s.last_seen_at,s.expires_at,s.revoked_at,s.revocation_reason,u.id AS user_id,u.username,u.display_name,u.status AS user_status FROM tbl_16_m5_user_sessions s JOIN tbl_16_m5_users u ON u.id=s.user_id WHERE ' . $userScope . ' ORDER BY s.created_at DESC,s.id DESC LIMIT 100');
            $sessionList->execute($params);
            $sessions = $sessionList->fetchAll();
        }

        return [
            'summary' => $summary,
            'branches' => $branches,
            'filters' => $filters,
            'users' => ['rows' => $listing->fetchAll(), 'total' => $totalUsers, 'page' => $page, 'pages' => max(1, (int)ceil($totalUsers / $limit))],
            'detail' => is_array($detail) ? $detail : null,
            'roles' => $roles,
            'role_detail' => is_array($roleDetail) ? $roleDetail : null,
            'sessions' => $sessions,
            'can_manage_roles' => $canManageRoles,
            'can_manage_users' => $canManageUsers,
            'permission_assignment' => $canManageRoles && ($filters['view'] ?? '') === 'roles'
                ? $this->permissionAssignmentData((int)($filters['permission_user_id'] ?? 0))
                : null,
        ];
    }

    public function permissionAssignmentData(int $selectedUserId = 0): array
    {
        if ($this->tenantContext === null) {
            throw new ValidationException('Se requiere una empresa activa para asignar permisos.');
        }
        $companyId = $this->tenantContext->companyId;
        $users = $this->connection->prepare("SELECT id,username,display_name,status FROM tbl_16_m5_users WHERE company_id=:company AND status='ACTIVE' ORDER BY display_name,username");
        $users->execute([':company' => $companyId]);
        $userRows = $users->fetchAll();

        $permissions = $this->connection->query("SELECT id,module_code,resource_code,action_code,permission_code,description FROM tbl_16_m5_permissions WHERE is_active=1 ORDER BY module_code,resource_code,action_code")->fetchAll();
        $modules = [];
        foreach ($permissions as $permission) {
            $modules[(string)$permission['module_code']][] = $permission;
        }

        $selectedUserId = in_array($selectedUserId, array_map(static fn(array $user): int => (int)$user['id'], $userRows), true)
            ? $selectedUserId
            : 0;
        $granted = [];
        if ($selectedUserId > 0) {
            $role = $this->connection->prepare('SELECT id FROM tbl_16_m5_roles WHERE company_id=:company AND role_code=:code AND status=\'ACTIVE\'');
            $role->execute([':company' => $companyId, ':code' => 'USER_PERMS_' . $selectedUserId]);
            $roleId = (int)$role->fetchColumn();
            if ($roleId > 0) {
                $query = $this->connection->prepare('SELECT permission_id FROM rel_16_m5_role_permissions WHERE role_id=:role');
                $query->execute([':role' => $roleId]);
                $granted = array_map('intval', $query->fetchAll(\PDO::FETCH_COLUMN));
            }
        }
        return ['users' => $userRows, 'modules' => $modules, 'selected_user_id' => $selectedUserId, 'granted_permission_ids' => $granted];
    }

    public function saveUserPermissions(int $userId, array $permissionIds): void
    {
        if ($this->tenantContext === null) {
            throw new ValidationException('Se requiere una empresa activa para asignar permisos.');
        }
        $companyId = $this->tenantContext->companyId;
        $userQuery = $this->connection->prepare("SELECT id,username,display_name FROM tbl_16_m5_users WHERE id=:user AND company_id=:company AND status='ACTIVE'");
        $userQuery->execute([':user' => $userId, ':company' => $companyId]);
        $user = $userQuery->fetch();
        if (!is_array($user)) {
            throw new ValidationException('El usuario seleccionado no está activo en la empresa actual.');
        }
        $permissionIds = array_values(array_unique(array_filter(array_map(static function (mixed $value): int {
            if (!is_scalar($value) || filter_var((string)$value, FILTER_VALIDATE_INT) === false) return 0;
            return (int)$value;
        }, $permissionIds), static fn(int $id): bool => $id > 0)));
        if ($permissionIds !== []) {
            $placeholders = implode(',', array_fill(0, count($permissionIds), '?'));
            $valid = $this->connection->prepare('SELECT id FROM tbl_16_m5_permissions WHERE is_active=1 AND id IN (' . $placeholders . ')');
            $valid->execute($permissionIds);
            $validIds = array_map('intval', $valid->fetchAll(\PDO::FETCH_COLUMN));
            if (count($validIds) !== count($permissionIds)) {
                throw new ValidationException('Uno de los permisos seleccionados ya no está disponible.');
            }
        }

        $this->connection->beginTransaction();
        try {
            $roleCode = 'USER_PERMS_' . $userId;
            $roleQuery = $this->connection->prepare('SELECT id FROM tbl_16_m5_roles WHERE company_id=:company AND role_code=:code');
            $roleQuery->execute([':company' => $companyId, ':code' => $roleCode]);
            $roleId = (int)$roleQuery->fetchColumn();
            if ($roleId < 1) {
                $createRole = $this->connection->prepare("INSERT INTO tbl_16_m5_roles(company_id,role_code,role_name,description,is_system,status) VALUES(:company,:code,:name,'Permisos asignados individualmente desde M05.',0,'ACTIVE')");
                $createRole->execute([':company' => $companyId, ':code' => $roleCode, ':name' => 'Acceso individual · ' . $user['display_name']]);
                $roleId = (int)$this->connection->lastInsertId();
            } else {
                $updateRole = $this->connection->prepare("UPDATE tbl_16_m5_roles SET role_name=:name,status='ACTIVE',updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company");
                $updateRole->execute([':name' => 'Acceso individual · ' . $user['display_name'], ':id' => $roleId, ':company' => $companyId]);
            }
            $assignRole = $this->connection->prepare('INSERT INTO rel_16_m5_user_roles(user_id,role_id,company_id) VALUES(:user,:role,:company) ON CONFLICT(user_id,role_id) DO UPDATE SET company_id=excluded.company_id,assigned_at=CURRENT_TIMESTAMP,assigned_until=NULL');
            $assignRole->execute([':user' => $userId, ':role' => $roleId, ':company' => $companyId]);
            $removePermissions = $this->connection->prepare('DELETE FROM rel_16_m5_role_permissions WHERE role_id=:role');
            $removePermissions->execute([':role' => $roleId]);
            $grantPermission = $this->connection->prepare('INSERT INTO rel_16_m5_role_permissions(role_id,permission_id) VALUES(:role,:permission)');
            foreach ($permissionIds as $permissionId) {
                $grantPermission->execute([':role' => $roleId, ':permission' => $permissionId]);
            }
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }

        $identity = $this->auth?->currentIdentity();
        $this->audit?->publish(new AuditEvent('M05', 'USER_PERMISSIONS_UPDATED', 'users', (string)$userId,
            is_array($identity) ? (string)(int)$identity['id'] : null,
            ['permission_ids' => $permissionIds], $companyId, null, 'SUCCESS', 'WEB',
            'Permisos individuales actualizados para un usuario.'));
    }

    public function accessibleBranches(int $companyId, int $userId): array
    {
        $query = $this->connection->prepare("SELECT b.id,b.branch_code,b.branch_name FROM rel_16_m5_user_branch_access a JOIN tbl_16_m1_branches b ON b.id=a.branch_id AND b.company_id=a.company_id WHERE a.company_id=:company AND a.user_id=:user AND a.granted_at<=CURRENT_TIMESTAMP AND (a.valid_until IS NULL OR a.valid_until>CURRENT_TIMESTAMP) AND b.status='ACTIVE' ORDER BY b.branch_name");
        $query->execute([':company' => $companyId, ':user' => $userId]);
        return array_map(static function (array $row): array {
            $row['id'] = (int)$row['id'];
            return $row;
        }, $query->fetchAll());
    }

    public function dashboardSummary(): array
    {
        if ($this->tenantContext === null) {
            return ['Usuarios activos' => 0, 'Roles activos' => 0, 'Sesiones vigentes' => 0, 'Permisos efectivos' => 0];
        }
        $companyId = $this->tenantContext->companyId;
        $sessions = $this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m5_user_sessions s JOIN tbl_16_m5_users u ON u.id=s.user_id WHERE u.company_id=:company AND s.revoked_at IS NULL AND s.expires_at>CURRENT_TIMESTAMP");
        $sessions->execute([':company' => $companyId]);
        $permissions = $this->connection->prepare("SELECT COUNT(DISTINCT p.id) FROM tbl_16_m5_permissions p JOIN rel_16_m5_role_permissions rp ON rp.permission_id=p.id JOIN tbl_16_m5_roles r ON r.id=rp.role_id WHERE r.company_id=:company AND r.status='ACTIVE' AND p.is_active=1");
        $permissions->execute([':company' => $companyId]);
        return [
            'Usuarios activos' => $this->countCompanyUsers($companyId, "status='ACTIVE'"),
            'Roles activos' => $this->countCompanyRoles($companyId, "status='ACTIVE'"),
            'Sesiones vigentes' => (int)$sessions->fetchColumn(),
            'Permisos efectivos' => (int)$permissions->fetchColumn(),
        ];
    }

    private function countCompanyUsers(int $companyId, string $condition): int
    {
        $query = $this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m5_users WHERE company_id=:company AND ' . $condition);
        $query->execute([':company' => $companyId]);
        return (int)$query->fetchColumn();
    }

    private function countCompanyRoles(int $companyId, string $condition): int
    {
        $query = $this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m5_roles WHERE company_id=:company AND ' . $condition);
        $query->execute([':company' => $companyId]);
        return (int)$query->fetchColumn();
    }

    private function branchPredicate(array $branches, string $column, array &$params, string $prefix): string
    {
        if ($branches === []) {
            return '0=1';
        }
        $placeholders = [];
        foreach ($branches as $index => $branch) {
            $key = ':' . $prefix . $index;
            $placeholders[] = $key;
            $params[$key] = (int)$branch['id'];
        }
        return $column . ' IN (' . implode(',', $placeholders) . ')';
    }

    private function visibleUserScope(string $alias): array
    {
        $companyId = $this->tenantContext?->companyId;
        $userId = $this->tenantContext?->userId;
        if ($companyId === null || $userId === null) {
            return ['0=1', [':company' => 0]];
        }
        $branches = $this->accessibleBranches($companyId, $userId);
        if ($branches === []) {
            return [$alias . '.default_branch_id IS NULL', [':company' => $companyId]];
        }
        $ids = implode(',', array_map(static fn(array $branch): string => (string)$branch['id'], $branches));
        $scope = '(' . $alias . '.default_branch_id IS NULL OR ' . $alias . '.default_branch_id IN (' . $ids . ') OR EXISTS (SELECT 1 FROM rel_16_m5_user_branch_access ua WHERE ua.user_id=' . $alias . '.id AND ua.company_id=' . $alias . '.company_id AND ua.branch_id IN (' . $ids . ') AND ua.granted_at<=CURRENT_TIMESTAMP AND (ua.valid_until IS NULL OR ua.valid_until>CURRENT_TIMESTAMP)))';
        return [$scope, [':company' => $companyId]];
    }

    public function revokeUserSessions(int $userId):void
    {
        $companyId=$this->tenantContext?->companyId;
        $sql="UPDATE tbl_16_m5_user_sessions SET revoked_at=CURRENT_TIMESTAMP,revocation_reason='ADMIN_REVOKE' WHERE user_id=:id AND revoked_at IS NULL";
        $params=[':id'=>$userId];
        if($companyId!==null){$sql.=' AND user_id IN (SELECT id FROM tbl_16_m5_users WHERE company_id=:company)';$params[':company']=$companyId;}
        $statement=$this->connection->prepare($sql);$statement->execute($params);
    }
    private function scope(string $table,int $id):array
    {
        $sql='SELECT id,company_id FROM '.$table.' WHERE id=:id';$params=[':id'=>$id];
        if($this->tenantContext!==null){$sql.=' AND company_id=:company';$params[':company']=$this->tenantContext->companyId;}
        $s=$this->connection->prepare($sql);$s->execute($params);$row=$s->fetch();
        if(!is_array($row))throw new ValidationException('La referencia indicada no existe.');
        return ['id'=>(int)$row['id'],'company_id'=>(int)$row['company_id']];
    }
}
