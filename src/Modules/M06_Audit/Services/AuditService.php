<?php
declare(strict_types=1);

namespace App\Modules\M06_Audit\Services;

use App\Modules\M06_Audit\Models\AuditEvent;
use App\Core\Support\ValidationException;
use PDO;
use RuntimeException;
use Throwable;

final readonly class AuditService implements AuditPublisher
{
    public function __construct(private PDO $connection) {}

    public function publish(AuditEvent $event):void
    {
        if(!preg_match('/^M\d{2}$/',$event->moduleCode))throw new RuntimeException('Código de módulo de auditoría inválido.');
        if(!in_array($event->outcome,['SUCCESS','FAILURE','DENIED'],true))throw new RuntimeException('Resultado de auditoría inválido.');
        $ownsTransaction=!$this->connection->inTransaction();if($ownsTransaction)$this->connection->beginTransaction();
        try{
            $actor=$event->actorReference!==null&&ctype_digit($event->actorReference)?(int)$event->actorReference:null;
            $stmt=$this->connection->prepare('INSERT INTO tbl_16_m6_audit_events(company_id,branch_id,actor_user_id,module_code,action_code,entity_type,entity_id,outcome,request_id,correlation_id,source,summary,context_json) VALUES(:company,:branch,:actor,:module,:action,:type,:entity,:outcome,:request,:correlation,:source,:summary,:context)');
            $stmt->execute([':company'=>$event->companyId,':branch'=>$event->branchId,':actor'=>$actor,':module'=>$event->moduleCode,':action'=>$event->action,':type'=>$event->entityType!==''?$event->entityType:null,':entity'=>$event->entityReference!==''?$event->entityReference:null,':outcome'=>$event->outcome,':request'=>$event->requestId,':correlation'=>$event->correlationId,':source'=>$event->source,':summary'=>$event->summary,':context'=>$this->safeJson($event->metadata)]);
            $eventId=(int)$this->connection->lastInsertId();$changes=$event->metadata['changes']??[];
            if(is_array($changes)){$insert=$this->connection->prepare('INSERT INTO tbl_16_m6_audit_event_changes(audit_event_id,field_name,change_sequence,old_value_json,new_value_json,is_redacted,redaction_reason) VALUES(:event,:field,:seq,:old,:new,:redacted,:reason)');foreach($changes as $field=>$change){if(!is_string($field)||!is_array($change)||preg_match('/password|secret|token|credential|private|key/i',$field))continue;$old=$this->jsonValue($change['old']??null);$new=$this->jsonValue($change['new']??null);$insert->execute([':event'=>$eventId,':field'=>substr($field,0,150),':seq'=>1,':old'=>$old,':new'=>$new,':redacted'=>0,':reason'=>null]);}}
            if($ownsTransaction)$this->connection->commit();
        }catch(Throwable $e){if($ownsTransaction&&$this->connection->inTransaction())$this->connection->rollBack();throw $e;}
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

    public function list(array $filters = [], ?int $companyId = null, array $accessibleBranchIds = []): array
    {
        if ($companyId === null) {
            $tenant = $this->currentTenantScope();
            if ($tenant !== null) {
                [$companyId, $accessibleBranchIds] = $tenant;
            }
        }
        if ($companyId === null || $companyId < 1) {
            return ['rows' => [], 'total' => 0, 'page' => max(1, (int)($filters['page'] ?? 1)), 'pages' => 1];
        }
        $where = ['e.company_id=:company'];
        $params = [':company' => $companyId];
        $this->applyBranchScope($where, $params, 'e.branch_id', $accessibleBranchIds);
        foreach (['module' => 'module_code', 'action' => 'action_code', 'outcome' => 'outcome'] as $key => $column) {
            $value = trim((string)($filters[$key] ?? ''));
            if ($value !== '') {
                $where[] = 'e.' . $column . '=:' . $key;
                $params[':' . $key] = $value;
            }
        }
        $actor = trim((string)($filters['actor'] ?? ''));
        if ($actor !== '') {
            if (!ctype_digit($actor)) {
                throw new ValidationException('El actor seleccionado no es válido.');
            }
            $where[] = 'e.actor_user_id=:actor';
            $params[':actor'] = (int)$actor;
        }
        $branch = trim((string)($filters['branch'] ?? ''));
        if ($branch !== '') {
            if (!ctype_digit($branch) || !in_array((int)$branch, $accessibleBranchIds, true)) {
                throw new ValidationException('La sucursal solicitada no está disponible.');
            }
            $where[] = 'e.branch_id=:branch';
            $params[':branch'] = (int)$branch;
        }
        foreach (['from' => ['>=', false], 'to' => ['<=', true]] as $key => [$operator, $endOfDay]) {
            $value = trim((string)($filters[$key] ?? ''));
            if ($value !== '') {
                if (!$this->validDate($value)) {
                    throw new ValidationException('La fecha indicada no es válida.');
                }
                $where[] = 'e.occurred_at ' . $operator . ' :' . $key;
                $params[':' . $key] = $value . ($endOfDay ? ' 23:59:59' : ' 00:00:00');
            }
        }
        $needle = trim((string)($filters['q'] ?? ''));
        if ($needle !== '') {
            $where[] = '(e.action_code LIKE :q OR e.summary LIKE :q OR e.entity_type LIKE :q OR e.entity_id LIKE :q)';
            $params[':q'] = '%' . $needle . '%';
        }
        $condition = ' WHERE ' . implode(' AND ', $where);
        $count = $this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m6_audit_events e' . $condition);
        $count->execute($params);
        $total = (int)$count->fetchColumn();
        $page = max(1, (int)($filters['page'] ?? 1));
        $limit = 25;
        $stmt = $this->connection->prepare('SELECT e.id,e.occurred_at,e.company_id,e.branch_id,e.actor_user_id,u.display_name AS actor_name,u.username AS actor_username,e.module_code,e.action_code,e.entity_type,e.entity_id,e.outcome,e.source,e.summary FROM tbl_16_m6_audit_events e LEFT JOIN tbl_16_m5_users u ON u.id=e.actor_user_id AND u.company_id=e.company_id' . $condition . ' ORDER BY e.occurred_at DESC,e.id DESC LIMIT :limit OFFSET :offset');
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', ($page - 1) * $limit, PDO::PARAM_INT);
        $stmt->execute();
        return ['rows' => $stmt->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / $limit))];
    }

    public function filterOptions(int $companyId, array $accessibleBranchIds): array
    {
        $where = ['e.company_id=:company'];
        $params = [':company' => $companyId];
        $this->applyBranchScope($where, $params, 'e.branch_id', $accessibleBranchIds);
        $condition = ' WHERE ' . implode(' AND ', $where);
        $modules = $this->connection->prepare('SELECT DISTINCT e.module_code FROM tbl_16_m6_audit_events e' . $condition . ' AND e.module_code IS NOT NULL ORDER BY e.module_code');
        $modules->execute($params);
        $actions = $this->connection->prepare('SELECT DISTINCT e.action_code FROM tbl_16_m6_audit_events e' . $condition . ' ORDER BY e.action_code');
        $actions->execute($params);
        $actors = $this->connection->prepare('SELECT DISTINCT u.id,u.display_name,u.username FROM tbl_16_m6_audit_events e JOIN tbl_16_m5_users u ON u.id=e.actor_user_id AND u.company_id=e.company_id' . $condition . ' ORDER BY u.display_name,u.username');
        $actors->execute($params);
        return ['modules' => $modules->fetchAll(PDO::FETCH_COLUMN), 'actions' => $actions->fetchAll(PDO::FETCH_COLUMN), 'actors' => $actors->fetchAll()];
    }

    public function find(int $id, ?int $tenantCompanyId = null, array $accessibleBranchIds = []): ?array
    {
        if ($tenantCompanyId === null) {
            $tenant = $this->currentTenantScope();
            if ($tenant !== null) {
                [$tenantCompanyId, $accessibleBranchIds] = $tenant;
            }
        }
        if ($tenantCompanyId === null || $tenantCompanyId < 1) {
            return null;
        }
        $where = ['e.id=:id', 'e.company_id=:company'];
        $params = [':id' => $id, ':company' => $tenantCompanyId];
        $this->applyBranchScope($where, $params, 'e.branch_id', $accessibleBranchIds);
        $statement = $this->connection->prepare('SELECT e.*,u.display_name AS actor_name,u.username AS actor_username FROM tbl_16_m6_audit_events e LEFT JOIN tbl_16_m5_users u ON u.id=e.actor_user_id AND u.company_id=e.company_id WHERE ' . implode(' AND ', $where));
        $statement->execute($params);
        $event = $statement->fetch();
        if (!is_array($event)) {
            return null;
        }
        $changes = $this->connection->prepare('SELECT field_name,change_sequence,old_value_json,new_value_json,is_redacted,redaction_reason FROM tbl_16_m6_audit_event_changes WHERE audit_event_id=:id ORDER BY field_name,change_sequence');
        $changes->execute([':id' => $id]);
        $event['changes'] = $changes->fetchAll();
        return $event;
    }

    public function safeRecordTarget(string $entityType, string $entityId, int $companyId, array $accessibleBranchIds): ?array
    {
        if (!ctype_digit($entityId) || (int)$entityId < 1) {
            return null;
        }
        $targets = [
            'user' => ['tbl_16_m5_users', 'users', '/modules/m5', 'M05:users:read'],
            'users' => ['tbl_16_m5_users', 'users', '/modules/m5', 'M05:users:read'],
            'role' => ['tbl_16_m5_roles', 'roles', '/modules/m5', 'M05:roles:manage'],
            'roles' => ['tbl_16_m5_roles', 'roles', '/modules/m5', 'M05:roles:manage'],
            'product' => ['tbl_16_m4_products', 'products', '/modules/m4', 'M04:inventory:read'],
            'inventory_document' => ['tbl_16_m4_inventory_documents', 'inventory_documents', '/modules/m4', 'M04:inventory:read'],
        ];
        if (!isset($targets[$entityType])) {
            return null;
        }
        [$table, $entity, $path, $permission] = $targets[$entityType];
        $sql = 'SELECT id' . ($entityType === 'inventory_document' ? ',branch_id' : '') . ' FROM ' . $table . ' WHERE id=:id AND company_id=:company';
        $query = $this->connection->prepare($sql);
        $query->execute([':id' => (int)$entityId, ':company' => $companyId]);
        $row = $query->fetch();
        if (!is_array($row)) {
            return null;
        }
        if ($entityType === 'inventory_document' && $row['branch_id'] !== null && !in_array((int)$row['branch_id'], $accessibleBranchIds, true)) {
            return null;
        }
        return ['entity' => $entity, 'path' => $path, 'permission' => $permission, 'id' => (int)$row['id']];
    }

    public function dashboardSummary(int $companyId, array $accessibleBranchIds = []): array
    {
        $where = ['company_id=:company'];
        $params = [':company' => $companyId];
        $this->applyBranchScope($where, $params, 'branch_id', $accessibleBranchIds);
        $scope = ' WHERE ' . implode(' AND ', $where);
        $today = $this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m6_audit_events' . $scope . " AND occurred_at>=date('now')");
        $today->execute($params);
        $denied = $this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m6_audit_events' . $scope . " AND outcome='DENIED' AND occurred_at>=date('now')");
        $denied->execute($params);
        $modules = $this->connection->prepare('SELECT COUNT(DISTINCT module_code) FROM tbl_16_m6_audit_events' . $scope . " AND occurred_at>=date('now')");
        $modules->execute($params);
        return ['Eventos hoy' => (int)$today->fetchColumn(), 'Denegaciones hoy' => (int)$denied->fetchColumn(), 'Módulos con actividad hoy' => (int)$modules->fetchColumn()];
    }

    private function applyBranchScope(array &$where, array &$params, string $column, array $accessibleBranchIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $accessibleBranchIds), static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            $where[] = $column . ' IS NULL';
            return;
        }
        $placeholders = [];
        foreach ($ids as $index => $id) {
            $key = ':accessible_branch_' . $index;
            $placeholders[] = $key;
            $params[$key] = $id;
        }
        $where[] = '(' . $column . ' IS NULL OR ' . $column . ' IN (' . implode(',', $placeholders) . '))';
    }

    private function validDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function currentTenantScope(): ?array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }
        $auth = $_SESSION['m5_auth'] ?? null;
        if (!is_array($auth) || !isset($auth['user_id'], $auth['session_hash']) || !is_string($auth['session_hash'])
            || !hash_equals(hash('sha256', session_id()), $auth['session_hash'])) {
            return null;
        }
        $identity = $this->connection->prepare("SELECT u.id,u.company_id FROM tbl_16_m5_users u JOIN tbl_16_m1_companies c ON c.id=u.company_id AND c.status='ACTIVE' JOIN tbl_16_m5_user_sessions s ON s.user_id=u.id WHERE u.id=:user AND u.status='ACTIVE' AND s.token_hash=:token AND s.revoked_at IS NULL AND s.expires_at>CURRENT_TIMESTAMP");
        $identity->execute([':user' => (int)$auth['user_id'], ':token' => $auth['session_hash']]);
        $row = $identity->fetch();
        if (!is_array($row)) {
            return null;
        }
        $branches = $this->accessibleBranches((int)$row['company_id'], (int)$row['id']);
        return [(int)$row['company_id'], array_column($branches, 'id')];
    }

    private function safeJson(array $data):string{foreach(array_keys($data) as $key)if(preg_match('/password|secret|token|credential|private|key/i',(string)$key))unset($data[$key]);unset($data['changes']);return json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    private function jsonValue(mixed $value):?string{if($value===null)return null;return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
}
