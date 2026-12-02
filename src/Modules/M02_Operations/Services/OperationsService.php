<?php
declare(strict_types=1);

namespace App\Modules\M02_Operations\Services;

use App\Core\Support\EntityService;
use App\Core\Support\ValidationException;
use App\Modules\M02_Operations\Models\ModuleCatalog;
use App\Modules\M02_Operations\Repositories\OperationsRepository;
use App\Modules\M01_CoreConfig\Services\CoreConfigService;
use PDO;

final class OperationsService extends EntityService
{
    public function __construct(PDO $connection)
    {
        $catalog = ModuleCatalog::load();
        parent::__construct($connection, $catalog, new OperationsRepository($connection));
    }

    public function options(string $entity, array $context = []): array
    {
        if ($this->tenantContext !== null) {
            $context['company_id'] = $this->tenantContext->companyId;
            $context['user_id'] = $this->tenantContext->userId;
            if ($entity === 'companies') {
                $statement = $this->connection->prepare('SELECT id, company_code || \' — \' || legal_name AS label FROM tbl_16_m1_companies WHERE id = :company');
                $statement->execute([':company' => $this->tenantContext->companyId]);
                return $statement->fetchAll();
            }
            if ($entity === 'branches') {
                $statement = $this->connection->prepare(
                    "SELECT b.id, b.branch_code || ' — ' || b.branch_name AS label
                     FROM tbl_16_m1_branches b
                     JOIN rel_16_m5_user_branch_access a
                       ON a.branch_id = b.id AND a.company_id = b.company_id
                     WHERE b.company_id = :company AND b.status = 'ACTIVE'
                       AND a.user_id = :user AND (a.valid_until IS NULL OR a.valid_until > CURRENT_TIMESTAMP)
                     ORDER BY label LIMIT 500",
                );
                $statement->execute([':company' => $this->tenantContext->companyId, ':user' => $this->tenantContext->userId]);
                return $statement->fetchAll();
            }
        }
        if (in_array($entity, ['companies', 'branches'], true)) {
            return (new CoreConfigService($this->connection))->options($entity, $context);
        }
        return parent::options($entity, $context);
    }

    protected function prepareDomainValues(string $entity, array &$values, ?int $id): void
    {
        if ($entity === 'process_definitions') {
            $this->assertBranchCompany($values['branch_id'] ?? null, (int) $values['company_id']);
            if ($id !== null) {
                $current = $this->find($entity, $id);
                if ($current === null) throw new ValidationException('La definición no existe en la empresa activa.');
                if ($this->tenantContext !== null && ($current['status'] === 'ACTIVE' || $this->definitionHasInstances($id))) {
                    throw new ValidationException('Una definición publicada o utilizada en ejecuciones no se puede editar para conservar su historial.');
                }
                foreach (['process_code', 'process_category', 'version', 'status'] as $systemField) {
                    $values[$systemField] = $current[$systemField];
                }
            } elseif ($this->tenantContext !== null) {
                $values['status'] = 'DRAFT';
                $values['version'] = 1;
                $values['process_category'] = 'GENERAL';
            }
        } elseif ($entity === 'process_instances') {
            $definitionId = (int) $values['process_definition_id'];
            $definition = $this->find('process_definitions', $definitionId);
            if ($definition === null) {
                throw new ValidationException('La definición de proceso no existe.');
            }
            if ($this->tenantContext !== null && $definition['status'] !== 'ACTIVE') {
                throw new ValidationException('Solo se pueden iniciar ejecuciones de definiciones activas.');
            }
            $values['company_id'] = (int) $definition['company_id'];
            $this->assertBranchCompany($values['branch_id'] ?? null, (int) $definition['company_id']);
            if ($id !== null) {
                $current = $this->find($entity, $id);
                if ($current === null) throw new ValidationException('La ejecución no existe en la empresa activa.');
                $values['instance_code'] = $current['instance_code'];
            }
        } elseif ($entity === 'process_tasks') {
            $scope = $this->find('process_instances', (int) $values['instance_id']);
            $step = $this->find('process_steps', (int) $values['process_step_id']);
            if ($scope === null || $step === null || (int) $step['process_definition_id'] !== (int) $scope['process_definition_id']
                || ($this->tenantContext !== null && $step['status'] !== 'ACTIVE')) {
                throw new ValidationException('La tarea debe usar un paso de la definición de su ejecución.');
            }
            $values['company_id'] = (int) $scope['company_id'];
            $values['process_definition_id'] = (int) $scope['process_definition_id'];
            if ($id !== null) {
                $current = $this->find($entity, $id);
                if ($current === null) throw new ValidationException('La tarea no existe en la empresa activa.');
                $values['task_code'] = $current['task_code'];
            }
        } elseif ($entity === 'process_steps') {
            $definition = $this->find('process_definitions', (int) $values['process_definition_id']);
            if ($definition === null) throw new ValidationException('La definición de proceso no existe en la empresa activa.');
            if ($this->tenantContext !== null && ($definition['status'] === 'ACTIVE' || $this->definitionHasInstances((int) $definition['id']))) {
                throw new ValidationException('No se pueden cambiar pasos publicados o utilizados en ejecuciones.');
            }
            if ($id !== null) {
                $current = $this->find($entity, $id);
                if ($current === null) throw new ValidationException('El paso no existe en la empresa activa.');
                $values['step_code'] = $current['step_code'];
                $values['status'] = $current['status'];
            } elseif ($this->tenantContext !== null) {
                $values['status'] = 'ACTIVE';
            }
        }
    }

    protected function prepareInsertValues(string $entity, array &$values): void
    {
        if ($entity === 'process_definitions') {
            if ($this->tenantContext !== null || trim((string) ($values['process_code'] ?? '')) === '') {
                $values['process_code'] = $this->nextCode('tbl_16_m2_process_definitions', 'process_code', 'PROC', 'company_id', (int) $values['company_id']);
            }
        } elseif ($entity === 'process_steps') {
            if ($this->tenantContext !== null || trim((string) ($values['step_code'] ?? '')) === '') {
                $values['step_code'] = $this->nextCode('tbl_16_m2_process_steps', 'step_code', 'STEP', 'process_definition_id', (int) $values['process_definition_id']);
            }
        } elseif ($entity === 'process_instances') {
            if ($this->tenantContext !== null || trim((string) ($values['instance_code'] ?? '')) === '') {
                $values['instance_code'] = $this->nextCode('tbl_16_m2_process_instances', 'instance_code', 'RUN', 'company_id', (int) $values['company_id']);
            }
            $values['status'] = 'PENDING';
        } elseif ($entity === 'process_tasks') {
            if ($this->tenantContext !== null || trim((string) ($values['task_code'] ?? '')) === '') {
                $values['task_code'] = $this->nextCode('tbl_16_m2_process_tasks', 'task_code', 'TASK', 'instance_id', (int) $values['instance_id']);
            }
            $values['status'] = 'PENDING';
        }
    }

    protected function afterInsert(string $entity, int $id, array $values): void
    {
        if ($entity === 'process_tasks') {
            $this->insertTaskHistory($id, 'CREATED', null, 'PENDING', null);
        }
    }

    public function transition(string $entity, int $id, string $action, string $notes = '', ?string $assignedToReference = null): void
    {
        $this->catalog->get($entity);
        $this->connection->beginTransaction();
        try {
            if ($entity === 'process_tasks') {
                $this->transitionTask($id, $action, $notes, $assignedToReference);
            } elseif ($entity === 'process_instances') {
                $this->transitionInstance($id, $action);
            } elseif ($entity === 'process_definitions' && $action === 'activate') {
                $this->activateDefinition($id);
            } else {
                throw new ValidationException('La acción de estado no está disponible.');
            }
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    public function dashboardSummary(): array
    {
        $company = $this->tenantContext?->companyId;
        $scope = $company === null ? '' : ' WHERE company_id = :company';
        $count = function (string $sql) use ($company): int {
            $statement = $this->connection->prepare($sql);
            if ($company !== null) $statement->bindValue(':company', $company, PDO::PARAM_INT);
            $statement->execute();
            return (int) $statement->fetchColumn();
        };
        return [
            'Procesos activos' => $count("SELECT COUNT(*) FROM tbl_16_m2_process_definitions" . $scope . ($scope === '' ? ' WHERE' : ' AND') . " status = 'ACTIVE'"),
            'Ejecuciones pendientes/en curso' => $count("SELECT COUNT(*) FROM tbl_16_m2_process_instances" . $scope . ($scope === '' ? ' WHERE' : ' AND') . " status IN ('PENDING','IN_PROGRESS')"),
            'Tareas vencidas' => $count("SELECT COUNT(*) FROM tbl_16_m2_process_tasks" . $scope . ($scope === '' ? ' WHERE' : ' AND') . " status IN ('PENDING','ASSIGNED','IN_PROGRESS','BLOCKED') AND due_at < CURRENT_TIMESTAMP"),
        ];
    }

    public function taskHistory(int $taskId): array
    {
        if ($this->find('process_tasks', $taskId) === null) {
            return [];
        }
        return $this->list('task_history', ['task_id' => (string) $taskId])['rows'];
    }

    public function analyticsData(array $filters = []): array
    {
        $context = $this->tenantContext;
        if ($context === null) {
            throw new ValidationException('Se requiere el contexto empresarial autenticado.');
        }
        $branchId = (int) ($filters['branch_id'] ?? 0);
        $branches = $this->connection->prepare(
            "SELECT b.id,b.branch_code,b.branch_name FROM tbl_16_m1_branches b
             JOIN rel_16_m5_user_branch_access a ON a.branch_id=b.id AND a.company_id=b.company_id
             WHERE b.company_id=:company AND b.status='ACTIVE' AND a.user_id=:user
               AND (a.valid_until IS NULL OR a.valid_until>CURRENT_TIMESTAMP) ORDER BY b.branch_name",
        );
        $branches->execute([':company' => $context->companyId, ':user' => $context->userId]);
        $branchRows = $branches->fetchAll(PDO::FETCH_ASSOC);
        $allowedBranches = array_map(static fn(array $row): int => (int) $row['id'], $branchRows);
        if ($branchId > 0 && !in_array($branchId, $allowedBranches, true)) {
            throw new ValidationException('La sucursal no está disponible para su usuario.');
        }
        $branchFilter = $branchId > 0 ? $branchId : null;
        $dataset = (string) ($filters['dataset'] ?? 'instances');
        if (!in_array($dataset, ['processes', 'instances', 'tasks', 'history'], true)) {
            $dataset = 'instances';
        }
        $status = trim((string) ($filters['status'] ?? ''));
        $statusOptions = [
            'processes' => ['DRAFT', 'ACTIVE', 'INACTIVE', 'ARCHIVED'],
            'instances' => ['PENDING', 'IN_PROGRESS', 'PAUSED', 'COMPLETED', 'CANCELLED', 'FAILED'],
            'tasks' => ['PENDING', 'ASSIGNED', 'IN_PROGRESS', 'BLOCKED', 'COMPLETED', 'CANCELLED'],
            'history' => ['CREATED', 'ASSIGNED', 'STATUS_CHANGED', 'COMMENTED', 'STARTED', 'COMPLETED', 'BLOCKED', 'REOPENED'],
        ];
        if ($status !== '' && !in_array($status, $statusOptions[$dataset], true)) {
            throw new ValidationException('El estado seleccionado no es válido.');
        }
        $query = trim((string) ($filters['q'] ?? ''));
        if (strlen($query) > 100) {
            throw new ValidationException('La búsqueda supera el límite permitido.');
        }
        $page = max(1, min(100000, (int) ($filters['page'] ?? 1)));
        $limit = 25;
        $allowedBranchSql = ' IN (SELECT branch_id FROM rel_16_m5_user_branch_access
            WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        $visibleBranch = '((i.branch_id IS NULL OR i.branch_id' . $allowedBranchSql . ')
            AND (d.branch_id IS NULL OR d.branch_id' . $allowedBranchSql . '))';
        if ($branchFilter !== null) {
            $visibleBranch = '((i.branch_id IS NULL OR i.branch_id=:instance_branch) AND (d.branch_id IS NULL OR d.branch_id=:definition_branch))';
        }
        $params = [':company' => $context->companyId];
        if ($branchFilter === null || $dataset === 'processes') $params[':user'] = $context->userId;
        if ($branchFilter !== null) {
            if ($dataset === 'processes') $params[':branch'] = $branchFilter;
            else {
                $params[':instance_branch'] = $branchFilter;
                $params[':definition_branch'] = $branchFilter;
            }
        }
        $base = match ($dataset) {
            'processes' => [
                'from' => ' FROM tbl_16_m2_process_definitions d LEFT JOIN tbl_16_m1_branches b ON b.id=d.branch_id AND b.company_id=d.company_id WHERE d.company_id=:company AND (d.branch_id IS NULL OR d.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))',
                'search' => "(d.process_code LIKE :query OR d.process_name LIKE :query OR COALESCE(d.description,'') LIKE :query)",
            ],
            'instances' => [
                'from' => ' FROM tbl_16_m2_process_instances i JOIN tbl_16_m2_process_definitions d ON d.id=i.process_definition_id AND d.company_id=i.company_id LEFT JOIN tbl_16_m1_branches b ON b.id=COALESCE(i.branch_id,d.branch_id) AND b.company_id=i.company_id WHERE i.company_id=:company AND ' . $visibleBranch,
                'search' => "(i.instance_code LIKE :query OR COALESCE(i.instance_name,'') LIKE :query OR d.process_name LIKE :query)",
            ],
            'tasks' => [
                'from' => ' FROM tbl_16_m2_process_tasks t JOIN tbl_16_m2_process_instances i ON i.id=t.instance_id AND i.company_id=t.company_id JOIN tbl_16_m2_process_definitions d ON d.id=t.process_definition_id AND d.company_id=t.company_id LEFT JOIN tbl_16_m1_branches b ON b.id=COALESCE(i.branch_id,d.branch_id) AND b.company_id=t.company_id WHERE t.company_id=:company AND ' . $visibleBranch,
                'search' => "(t.task_code LIKE :query OR t.title LIKE :query OR COALESCE(t.assigned_to_reference,'') LIKE :query OR i.instance_code LIKE :query)",
            ],
            default => [
                'from' => ' FROM tbl_16_m2_process_task_history h JOIN tbl_16_m2_process_tasks t ON t.id=h.task_id JOIN tbl_16_m2_process_instances i ON i.id=t.instance_id AND i.company_id=t.company_id JOIN tbl_16_m2_process_definitions d ON d.id=t.process_definition_id AND d.company_id=t.company_id LEFT JOIN tbl_16_m1_branches b ON b.id=COALESCE(i.branch_id,d.branch_id) AND b.company_id=t.company_id WHERE t.company_id=:company AND ' . $visibleBranch,
                'search' => "(h.event_type LIKE :query OR COALESCE(h.notes,'') LIKE :query OR t.title LIKE :query)",
            ],
        };
        if ($dataset === 'processes' && $branchFilter !== null) {
            $base['from'] .= ' AND (d.branch_id IS NULL OR d.branch_id=:branch)';
        }
        $where = '';
        if ($status !== '') {
            $where .= ' AND ' . ($dataset === 'history' ? 'h.event_type' : ($dataset === 'processes' ? 'd.status' : ($dataset === 'instances' ? 'i.status' : 't.status'))) . '=:status';
            $params[':status'] = $status;
        }
        if ($query !== '') {
            $where .= ' AND ' . $base['search'];
            $params[':query'] = '%' . $query . '%';
        }
        $count = $this->connection->prepare('SELECT COUNT(*)' . $base['from'] . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $limit));
        $page = min($page, $pages);
        $select = match ($dataset) {
            'processes' => 'SELECT d.id,d.process_code,d.process_name,d.status,d.version,d.created_at,COALESCE(b.branch_name,\'Toda la empresa\') branch_name,(SELECT COUNT(*) FROM tbl_16_m2_process_steps s WHERE s.process_definition_id=d.id AND s.status=\'ACTIVE\') step_count,(SELECT COUNT(*) FROM tbl_16_m2_process_instances x WHERE x.process_definition_id=d.id AND x.company_id=d.company_id) instance_count',
            'instances' => 'SELECT i.id,i.instance_code,i.instance_name,i.status,i.priority,i.created_at,i.started_at,i.completed_at,d.id process_definition_id,d.process_code,d.process_name,COALESCE(b.branch_name,\'Toda la empresa\') branch_name,(SELECT COUNT(*) FROM tbl_16_m2_process_tasks t WHERE t.instance_id=i.id AND t.company_id=i.company_id) task_count',
            'tasks' => 'SELECT t.id,t.task_code,t.title,t.status,t.priority,t.assigned_to_reference,t.due_at,t.created_at,i.id instance_id,i.instance_code,d.process_name,COALESCE(b.branch_name,\'Toda la empresa\') branch_name',
            default => 'SELECT h.id,h.task_id,h.event_type,h.previous_status,h.new_status,h.actor_reference,h.notes,h.occurred_at,t.title task_title,t.task_code,i.instance_code,d.process_name,COALESCE(b.branch_name,\'Toda la empresa\') branch_name',
        };
        $order = match ($dataset) {
            'processes' => ' ORDER BY d.process_name,d.id',
            'instances' => ' ORDER BY i.created_at DESC,i.id DESC',
            'tasks' => ' ORDER BY CASE WHEN t.due_at IS NULL THEN 1 ELSE 0 END,t.due_at,t.id DESC',
            default => ' ORDER BY h.occurred_at DESC,h.id DESC',
        };
        $list = $this->connection->prepare($select . $base['from'] . $where . $order . ' LIMIT :limit OFFSET :offset');
        foreach ($params as $key => $value) {
            $list->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $list->bindValue(':limit', $limit, PDO::PARAM_INT);
        $list->bindValue(':offset', ($page - 1) * $limit, PDO::PARAM_INT);
        $list->execute();
        $rows = $list->fetchAll(PDO::FETCH_ASSOC);
        $summary = [];
        foreach ([
            'Definiciones activas' => "SELECT COUNT(*) FROM tbl_16_m2_process_definitions d WHERE d.company_id=:company AND d.status='ACTIVE' AND (d.branch_id IS NULL OR d.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))" . ($branchFilter !== null ? ' AND (d.branch_id IS NULL OR d.branch_id=:branch)' : ''),
            'Ejecuciones pendientes o en curso' => "SELECT COUNT(*) FROM tbl_16_m2_process_instances i JOIN tbl_16_m2_process_definitions d ON d.id=i.process_definition_id AND d.company_id=i.company_id WHERE i.company_id=:company AND i.status IN ('PENDING','IN_PROGRESS','PAUSED') AND $visibleBranch",
            'Tareas pendientes o bloqueadas' => "SELECT COUNT(*) FROM tbl_16_m2_process_tasks t JOIN tbl_16_m2_process_instances i ON i.id=t.instance_id AND i.company_id=t.company_id JOIN tbl_16_m2_process_definitions d ON d.id=t.process_definition_id AND d.company_id=t.company_id WHERE t.company_id=:company AND t.status IN ('PENDING','ASSIGNED','IN_PROGRESS','BLOCKED') AND $visibleBranch",
            'Tareas vencidas' => "SELECT COUNT(*) FROM tbl_16_m2_process_tasks t JOIN tbl_16_m2_process_instances i ON i.id=t.instance_id AND i.company_id=t.company_id JOIN tbl_16_m2_process_definitions d ON d.id=t.process_definition_id AND d.company_id=t.company_id WHERE t.company_id=:company AND t.status IN ('PENDING','ASSIGNED','IN_PROGRESS','BLOCKED') AND t.due_at<CURRENT_TIMESTAMP AND $visibleBranch",
        ] as $label => $sql) {
            $statement = $this->connection->prepare($sql);
            $summaryParams = [':company' => $context->companyId];
            if (str_contains($sql, ':user')) $summaryParams[':user'] = $context->userId;
            if ($branchFilter !== null) {
                if ($label === 'Definiciones activas') $summaryParams[':branch'] = $branchFilter;
                else {
                    $summaryParams[':instance_branch'] = $branchFilter;
                    $summaryParams[':definition_branch'] = $branchFilter;
                }
            }
            $statement->execute($summaryParams);
            $summary[$label] = (int) $statement->fetchColumn();
        }
        $detail = null;
        $processId = (int) ($filters['process_id'] ?? 0);
        $instanceId = (int) ($filters['instance_id'] ?? 0);
        $taskId = (int) ($filters['task_id'] ?? 0);
        if ($processId > 0) {
            $record = $this->connection->prepare("SELECT d.*,COALESCE(b.branch_name,'Toda la empresa') branch_name FROM tbl_16_m2_process_definitions d LEFT JOIN tbl_16_m1_branches b ON b.id=d.branch_id AND b.company_id=d.company_id WHERE d.id=:id AND d.company_id=:company AND (d.branch_id IS NULL OR d.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))");
            $record->execute([':id' => $processId, ':company' => $context->companyId, ':user' => $context->userId]);
            $process = $record->fetch(PDO::FETCH_ASSOC);
            if (!is_array($process)) throw new ValidationException('El proceso no existe en el ámbito autorizado.');
            $steps = $this->connection->prepare('SELECT * FROM tbl_16_m2_process_steps WHERE process_definition_id=:id ORDER BY sequence_number,id');
            $steps->execute([':id' => $processId]);
            $runs = $this->connection->prepare("SELECT i.id,i.instance_code,i.instance_name,i.status,i.priority,i.created_at FROM tbl_16_m2_process_instances i WHERE i.company_id=:company AND i.process_definition_id=:id AND (i.branch_id IS NULL OR i.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))) ORDER BY i.created_at DESC,i.id DESC LIMIT 30");
            $runs->execute([':company' => $context->companyId, ':id' => $processId, ':user' => $context->userId]);
            $detail = ['type' => 'process', 'record' => $process, 'steps' => $steps->fetchAll(PDO::FETCH_ASSOC), 'instances' => $runs->fetchAll(PDO::FETCH_ASSOC)];
        } elseif ($instanceId > 0) {
            $record = $this->connection->prepare("SELECT i.*,d.process_code,d.process_name,COALESCE(b.branch_name,'Toda la empresa') branch_name FROM tbl_16_m2_process_instances i JOIN tbl_16_m2_process_definitions d ON d.id=i.process_definition_id AND d.company_id=i.company_id LEFT JOIN tbl_16_m1_branches b ON b.id=COALESCE(i.branch_id,d.branch_id) AND b.company_id=i.company_id WHERE i.id=:id AND i.company_id=:company AND $visibleBranch");
            $recordParams = [':id' => $instanceId, ':company' => $context->companyId];
            if ($branchFilter === null) $recordParams[':user'] = $context->userId;
            if ($branchFilter !== null) $recordParams += [':instance_branch' => $branchFilter, ':definition_branch' => $branchFilter];
            $record->execute($recordParams);
            $instance = $record->fetch(PDO::FETCH_ASSOC);
            if (!is_array($instance)) throw new ValidationException('La ejecución no existe en el ámbito autorizado.');
            $tasks = $this->connection->prepare('SELECT id,task_code,title,status,priority,assigned_to_reference,due_at FROM tbl_16_m2_process_tasks WHERE instance_id=:id AND company_id=:company ORDER BY due_at,id');
            $tasks->execute([':id' => $instanceId, ':company' => $context->companyId]);
            $alertsSql = "SELECT id,alert_code,title,severity,status,triggered_at FROM tbl_16_m3_monitoring_alerts
                WHERE company_id=:company AND process_instance_id=:instance
                  AND (branch_id IS NULL OR branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access
                    WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))";
            $alertParams = [':company' => $context->companyId, ':instance' => $instanceId, ':user' => $context->userId];
            if ($branchFilter !== null) {
                $alertsSql .= ' AND (branch_id IS NULL OR branch_id=:alert_branch)';
                $alertParams[':alert_branch'] = $branchFilter;
            }
            $alertsSql .= ' ORDER BY triggered_at DESC,id DESC LIMIT 30';
            $alerts = $this->connection->prepare($alertsSql);
            $alerts->execute($alertParams);
            $detail = ['type' => 'instance', 'record' => $instance, 'tasks' => $tasks->fetchAll(PDO::FETCH_ASSOC), 'alerts' => $alerts->fetchAll(PDO::FETCH_ASSOC)];
        } elseif ($taskId > 0) {
            $task = $this->connection->prepare("SELECT t.*,i.instance_code,d.process_name,COALESCE(b.branch_name,'Toda la empresa') branch_name FROM tbl_16_m2_process_tasks t JOIN tbl_16_m2_process_instances i ON i.id=t.instance_id AND i.company_id=t.company_id JOIN tbl_16_m2_process_definitions d ON d.id=t.process_definition_id AND d.company_id=t.company_id LEFT JOIN tbl_16_m1_branches b ON b.id=COALESCE(i.branch_id,d.branch_id) AND b.company_id=t.company_id WHERE t.id=:id AND t.company_id=:company AND $visibleBranch");
            $taskParams = [':id' => $taskId, ':company' => $context->companyId];
            if ($branchFilter === null) $taskParams[':user'] = $context->userId;
            if ($branchFilter !== null) $taskParams += [':instance_branch' => $branchFilter, ':definition_branch' => $branchFilter];
            $task->execute($taskParams);
            $taskRecord = $task->fetch(PDO::FETCH_ASSOC);
            if (!is_array($taskRecord)) throw new ValidationException('La tarea no existe en el ámbito autorizado.');
            $history = $this->connection->prepare('SELECT * FROM tbl_16_m2_process_task_history WHERE task_id=:id ORDER BY occurred_at DESC,id DESC');
            $history->execute([':id' => $taskId]);
            $detail = ['type' => 'task', 'record' => $taskRecord, 'history' => $history->fetchAll(PDO::FETCH_ASSOC)];
        }
        return [
            'filters' => ['dataset' => $dataset, 'branch_id' => $branchFilter, 'status' => $status, 'q' => $query],
            'branches' => $branchRows, 'summary' => $summary, 'rows' => $rows,
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total],
            'detail' => $detail,
        ];
    }

    private function transitionTask(int $id, string $action, string $notes, ?string $assigned): void
    {
        $task = $this->find('process_tasks', $id);
        if ($task === null) throw new ValidationException('La tarea no existe.');
        $map = ['assign'=>['PENDING','ASSIGNED','ASSIGNED'],'start'=>['PENDING|ASSIGNED|BLOCKED','IN_PROGRESS','STARTED'],'block'=>['PENDING|ASSIGNED|IN_PROGRESS','BLOCKED','BLOCKED'],'complete'=>['IN_PROGRESS','COMPLETED','COMPLETED'],'cancel'=>['PENDING|ASSIGNED|IN_PROGRESS|BLOCKED','CANCELLED','STATUS_CHANGED'],'reopen'=>['COMPLETED|CANCELLED','PENDING','REOPENED']];
        if (!isset($map[$action])) throw new ValidationException('La transición de tarea no es válida.');
        [$allowed,$next,$event]=$map[$action];
        if (!in_array($task['status'], explode('|',$allowed), true)) throw new ValidationException('La tarea no puede cambiar a ese estado desde su estado actual.');
        if ($action === 'assign' && trim((string)$assigned) === '') throw new ValidationException('Indique una referencia textual de asignación hasta que exista Módulo 5.');
        if ($assigned !== null && strlen($assigned) > 255) throw new ValidationException('La referencia de asignación supera 255 caracteres.');
        $started = $next === 'IN_PROGRESS' ? ($task['started_at'] ?? gmdate('Y-m-d H:i:s')) : $task['started_at'];
        $completed = $next === 'COMPLETED' ? gmdate('Y-m-d H:i:s') : null;
        $sql = 'UPDATE tbl_16_m2_process_tasks SET status=:status,started_at=:started,completed_at=:completed';
        $params = [':status'=>$next,':started'=>$started,':completed'=>$completed,':id'=>$id];
        if ($action === 'assign') { $sql .= ', assigned_to_reference=:assigned'; $params[':assigned']=trim((string)$assigned); }
        $statement=$this->connection->prepare($sql.',updated_at=CURRENT_TIMESTAMP WHERE id=:id'); $statement->execute($params);
        $this->insertTaskHistory($id,$event,(string)$task['status'],$next,$notes);
    }

    private function transitionInstance(int $id, string $action): void
    {
        $instance = $this->find('process_instances', $id);
        if ($instance === null) throw new ValidationException('La ejecución no existe.');
        $map=['start'=>['PENDING|PAUSED','IN_PROGRESS'],'pause'=>['IN_PROGRESS','PAUSED'],'complete'=>['IN_PROGRESS','COMPLETED'],'cancel'=>['PENDING|IN_PROGRESS|PAUSED','CANCELLED'],'fail'=>['IN_PROGRESS','FAILED'],'reopen'=>['COMPLETED|CANCELLED|FAILED','PENDING']];
        if(!isset($map[$action])) throw new ValidationException('La transición de ejecución no es válida.');
        [$allowed,$next]=$map[$action];
        if(!in_array($instance['status'],explode('|',$allowed),true)) throw new ValidationException('La ejecución no admite esa transición desde su estado actual.');
        $started=$next==='IN_PROGRESS'?($instance['started_at']??gmdate('Y-m-d H:i:s')):$instance['started_at'];
        $completed=$next==='COMPLETED'?gmdate('Y-m-d H:i:s'):null;
        $statement=$this->connection->prepare('UPDATE tbl_16_m2_process_instances SET status=:status,started_at=:started,completed_at=:completed,updated_at=CURRENT_TIMESTAMP WHERE id=:id');
        $statement->execute([':status'=>$next,':started'=>$started,':completed'=>$completed,':id'=>$id]);
    }

    private function insertTaskHistory(int $id,string $event,?string $previous,?string $next,?string $notes):void
    {
        $statement=$this->connection->prepare('INSERT INTO tbl_16_m2_process_task_history (task_id,event_type,previous_status,new_status,notes) VALUES (:id,:event,:previous,:next,:notes)');
        $statement->execute([':id'=>$id,':event'=>$event,':previous'=>$previous,':next'=>$next,':notes'=>$notes===''?null:$notes]);
    }

    private function assertBranchCompany(mixed $branchId,int $companyId):void
    {
        if($branchId===null||$branchId==='')return;
        $statement=$this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m1_branches WHERE id=:branch AND company_id=:company');
        $statement->execute([':branch'=>(int)$branchId,':company'=>$companyId]);
        if((int)$statement->fetchColumn()!==1)throw new ValidationException('La sucursal no pertenece a la empresa seleccionada.');
        if ($this->tenantContext !== null) {
            $access = $this->connection->prepare(
                'SELECT 1 FROM rel_16_m5_user_branch_access
                 WHERE user_id = :user AND branch_id = :branch AND company_id = :company
                   AND (valid_until IS NULL OR valid_until > CURRENT_TIMESTAMP) LIMIT 1',
            );
            $access->execute([':user' => $this->tenantContext->userId, ':branch' => (int) $branchId, ':company' => $companyId]);
            if ($access->fetchColumn() === false) throw new ValidationException('No tiene acceso vigente a la sucursal seleccionada.');
        }
    }

    private function activateDefinition(int $id): void
    {
        $definition = $this->find('process_definitions', $id);
        if ($definition === null) throw new ValidationException('La definición no existe en la empresa activa.');
        if (!in_array($definition['status'], ['DRAFT', 'INACTIVE'], true)) {
            throw new ValidationException('Solo se pueden activar borradores o definiciones inactivas.');
        }
        $steps = $this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m2_process_steps WHERE process_definition_id = :id AND status = 'ACTIVE'");
        $steps->execute([':id' => $id]);
        if ((int) $steps->fetchColumn() === 0) throw new ValidationException('Agregue al menos un paso activo antes de activar la definición.');
        $sql = "UPDATE tbl_16_m2_process_definitions SET status = 'ACTIVE', updated_at = CURRENT_TIMESTAMP WHERE id = :id AND status IN ('DRAFT','INACTIVE')";
        $parameters = [':id' => $id];
        if ($this->tenantContext !== null) {
            $sql .= ' AND company_id = :company';
            $parameters[':company'] = $this->tenantContext->companyId;
        }
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
        if ($statement->rowCount() !== 1) throw new ValidationException('La definición cambió y ya no puede activarse.');
    }

    private function definitionHasInstances(int $definitionId): bool
    {
        $statement = $this->connection->prepare('SELECT 1 FROM tbl_16_m2_process_instances WHERE process_definition_id = :id LIMIT 1');
        $statement->execute([':id' => $definitionId]);
        return $statement->fetchColumn() !== false;
    }

    private function nextCode(string $table, string $column, string $prefix, string $scopeColumn, int $scopeId): string
    {
        $next = (int) $this->connection->query('SELECT COALESCE(MAX(id), 0) + 1 FROM ' . $table)->fetchColumn();
        $exists = $this->connection->prepare('SELECT 1 FROM ' . $table . ' WHERE ' . $scopeColumn . ' = :scope AND ' . $column . ' = :code LIMIT 1');
        do {
            $code = $prefix . '-' . str_pad((string) $next++, 6, '0', STR_PAD_LEFT);
            $exists->execute([':scope' => $scopeId, ':code' => $code]);
        } while ($exists->fetchColumn() !== false);
        return $code;
    }
}
