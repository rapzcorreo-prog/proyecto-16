<?php
declare(strict_types=1);
namespace App\Modules\M09_HSEQ\Services;
use App\Core\Support\TenantEntityService;
use App\Core\Support\EntityCatalog;
use App\Modules\M09_HSEQ\Models\ModuleCatalog;
use App\Modules\M09_HSEQ\Repositories\ModuleRepository;
use App\Core\Support\ValidationException;
use App\Core\Security\CompanyContext;
use PDO;
use App\Modules\M06_Audit\Services\AuditPublisher;
use App\Modules\M05_UserAccess\Services\AuthService;
use Throwable;
final class HSEQService extends TenantEntityService
{
    public function __construct(PDO $db,?AuditPublisher $audit=null,?AuthService $auth=null){$catalog=ModuleCatalog::load(); parent::__construct($db,$catalog,new ModuleRepository($db,$catalog),$audit,$auth);}
    protected function prepareDomainValues(string $entity,array &$values,?int $id):void
    {parent::prepareDomainValues($entity,$values,$id);if($entity==='m9_hseq_inspection_results'){$q=$this->connection->prepare("SELECT status FROM tbl_16_m9_hseq_inspections WHERE id=:id AND template_id=:template AND company_id=:company");$q->execute([':id'=>(int)$values['inspection_id'],':template'=>(int)$values['template_id'],':company'=>$this->tenantContext?->companyId??0]);if($q->fetchColumn()!=='IN_PROGRESS')throw new ValidationException('Los resultados solo se registran mientras la inspección está en curso.');if($id!==null){$old=$this->connection->prepare('SELECT inspection_id FROM tbl_16_m9_hseq_inspection_results WHERE id=:id');$old->execute([':id'=>$id]);if((int)$old->fetchColumn()!==(int)$values['inspection_id'])throw new ValidationException('Un resultado no se puede reasignar a otra inspección.');}}
        if($entity==='m9_hseq_corrective_actions'){$q=$this->connection->prepare("SELECT status FROM tbl_16_m9_hseq_incidents WHERE id=:id AND company_id=:company");$q->execute([':id'=>(int)$values['incident_id'],':company'=>$this->tenantContext?->companyId??0]);if(in_array($q->fetchColumn(),['CLOSED','CANCELLED'],true))throw new ValidationException('No se agregan acciones a un incidente cerrado.');}}
    public function dashboardSummary():array
    {
        if(!$this->tenantContext instanceof CompanyContext)return ['Inspecciones abiertas'=>0,'Incidentes abiertos'=>0,'Acciones pendientes'=>0];
        $params=[':company'=>$this->tenantContext->companyId,':user'=>$this->tenantContext->userId];
        $access='branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        $statement=$this->connection->prepare("SELECT
            (SELECT COUNT(*) FROM tbl_16_m9_hseq_inspections WHERE company_id=:company AND $access AND status IN('PLANNED','IN_PROGRESS')) inspections,
            (SELECT COUNT(*) FROM tbl_16_m9_hseq_incidents WHERE company_id=:company AND $access AND status NOT IN('CLOSED','CANCELLED')) incidents,
            (SELECT COUNT(*) FROM tbl_16_m9_hseq_corrective_actions a JOIN tbl_16_m9_hseq_incidents i ON i.id=a.incident_id WHERE i.company_id=:company AND i.$access AND a.status NOT IN('CLOSED','CANCELLED')) actions");
        $statement->execute($params);$row=$statement->fetch(PDO::FETCH_ASSOC);
        return ['Inspecciones abiertas'=>(int)$row['inspections'],'Incidentes abiertos'=>(int)$row['incidents'],'Acciones pendientes'=>(int)$row['actions']];
    }
    public function analyticsData(array $filters=[]):array
    {
        $context=$this->reportingContext();
        $range=$this->reportingRange($filters);
        $branchId=$this->reportingBranch($filters,$context);
        $baseParams=[':company'=>$context->companyId,':user'=>$context->userId];
        $branchScope='branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        $inspectionWhere='i.company_id=:company AND i.'.$branchScope;
        if($branchId!==null){$inspectionWhere.=' AND i.branch_id=:branch';$baseParams[':branch']=$branchId;}
        if($range['from']!==null){$inspectionWhere.=' AND date(i.inspection_date)>=:from';$baseParams[':from']=$range['from'];}
        if($range['to']!==null){$inspectionWhere.=' AND date(i.inspection_date)<=:to';$baseParams[':to']=$range['to'];}
        $inspections=$this->connection->prepare(
            "SELECT i.id,i.inspection_code,i.inspection_date,i.status,i.findings,t.template_code,t.template_name,
                    b.branch_name,COALESCE(u.display_name,'Sin responsable') responsible,
                    (SELECT COUNT(*) FROM tbl_16_m9_hseq_checklist_items ci WHERE ci.template_id=i.template_id AND ci.company_id=i.company_id AND ci.status='ACTIVE' AND ci.required=1) required_count,
                    (SELECT COUNT(*) FROM tbl_16_m9_hseq_inspection_results r WHERE r.inspection_id=i.id) recorded_count,
                    (SELECT COUNT(*) FROM tbl_16_m9_hseq_inspection_results r WHERE r.inspection_id=i.id AND r.passed=1) passed_count,
                    (SELECT COUNT(*) FROM tbl_16_m9_hseq_inspection_results r WHERE r.inspection_id=i.id AND r.passed=0) failed_count
             FROM tbl_16_m9_hseq_inspections i
             JOIN tbl_16_m9_hseq_checklist_templates t ON t.id=i.template_id AND t.company_id=i.company_id
             JOIN tbl_16_m1_branches b ON b.id=i.branch_id AND b.company_id=i.company_id
             LEFT JOIN tbl_16_m5_users u ON u.id=i.inspector_user_id AND u.company_id=i.company_id
             WHERE $inspectionWhere ORDER BY i.inspection_date DESC,i.id DESC LIMIT 300"
        );
        $inspections->execute($baseParams);
        $incidentParams=[':company'=>$context->companyId,':user'=>$context->userId];
        if($branchId!==null)$incidentParams[':branch']=$branchId;
        if($range['from']!==null)$incidentParams[':from']=$range['from'];
        if($range['to']!==null)$incidentParams[':to']=$range['to'];
        $incidentWhere='i.company_id=:company AND i.'.$branchScope;
        if($branchId!==null)$incidentWhere.=' AND i.branch_id=:branch';
        if($range['from']!==null)$incidentWhere.=' AND date(i.occurred_at)>=:from';
        if($range['to']!==null)$incidentWhere.=' AND date(i.occurred_at)<=:to';
        $incidents=$this->connection->prepare(
            "SELECT i.id,i.incident_code,i.incident_type,i.severity,i.status,i.occurred_at,i.description,
                    b.branch_name,a.asset_code,COALESCE(u.display_name,'Sin responsable') reported_by,
                    (SELECT COUNT(*) FROM tbl_16_m9_hseq_corrective_actions ca WHERE ca.incident_id=i.id) action_count,
                    (SELECT COUNT(*) FROM tbl_16_m9_hseq_corrective_actions ca WHERE ca.incident_id=i.id AND ca.status NOT IN('CLOSED','CANCELLED')) open_action_count
             FROM tbl_16_m9_hseq_incidents i
             JOIN tbl_16_m1_branches b ON b.id=i.branch_id AND b.company_id=i.company_id
             LEFT JOIN tbl_16_m8_assets a ON a.id=i.asset_id AND a.company_id=i.company_id
             LEFT JOIN tbl_16_m5_users u ON u.id=i.reported_by_user_id AND u.company_id=i.company_id
             WHERE $incidentWhere ORDER BY i.occurred_at DESC,i.id DESC LIMIT 300"
        );
        $incidents->execute($incidentParams);
        $actionParams=[':company'=>$context->companyId,':user'=>$context->userId];
        if($branchId!==null)$actionParams[':branch']=$branchId;
        if($range['from']!==null)$actionParams[':from']=$range['from'];
        if($range['to']!==null)$actionParams[':to']=$range['to'];
        $actionWhere='i.company_id=:company AND i.'.$branchScope;
        if($branchId!==null)$actionWhere.=' AND i.branch_id=:branch';
        if($range['from']!==null)$actionWhere.=' AND date(i.occurred_at)>=:from';
        if($range['to']!==null)$actionWhere.=' AND date(i.occurred_at)<=:to';
        $actions=$this->connection->prepare(
            "SELECT ca.id,ca.action_code,ca.description,ca.due_date,ca.status,ca.completion_notes,ca.completed_at,
                    i.incident_code,i.severity,i.status incident_status,b.branch_name,
                    COALESCE(u.display_name,'Sin asignar') assigned_user
             FROM tbl_16_m9_hseq_corrective_actions ca
             JOIN tbl_16_m9_hseq_incidents i ON i.id=ca.incident_id
             JOIN tbl_16_m1_branches b ON b.id=i.branch_id AND b.company_id=i.company_id
             LEFT JOIN tbl_16_m5_users u ON u.id=ca.assigned_user_id AND u.company_id=i.company_id
             WHERE $actionWhere ORDER BY ca.due_date IS NULL,ca.due_date,ca.id DESC LIMIT 300"
        );
        $actions->execute($actionParams);
        $inspectionMetrics=$this->connection->prepare(
            "SELECT COUNT(*) total,
                    SUM(CASE WHEN i.status IN('PLANNED','IN_PROGRESS') THEN 1 ELSE 0 END) open,
                    COALESCE(SUM((SELECT COUNT(*) FROM tbl_16_m9_hseq_inspection_results r WHERE r.inspection_id=i.id AND r.passed=1)),0) passed
             FROM tbl_16_m9_hseq_inspections i WHERE $inspectionWhere"
        );
        $inspectionMetrics->execute($baseParams);$inspectionTotals=$inspectionMetrics->fetch(PDO::FETCH_ASSOC);
        $incidentMetrics=$this->connection->prepare(
            "SELECT COUNT(*) total,
                    SUM(CASE WHEN i.status NOT IN('CLOSED','CANCELLED') THEN 1 ELSE 0 END) open,
                    SUM(CASE WHEN i.severity IN('HIGH','CRITICAL') THEN 1 ELSE 0 END) high
             FROM tbl_16_m9_hseq_incidents i WHERE $incidentWhere"
        );
        $incidentMetrics->execute($incidentParams);$incidentTotals=$incidentMetrics->fetch(PDO::FETCH_ASSOC);
        $actionMetrics=$this->connection->prepare(
            "SELECT COUNT(*) overdue FROM tbl_16_m9_hseq_corrective_actions ca
             JOIN tbl_16_m9_hseq_incidents i ON i.id=ca.incident_id
             WHERE $actionWhere AND ca.due_date IS NOT NULL AND date(ca.due_date)<date('now')
               AND ca.status NOT IN('CLOSED','CANCELLED')"
        );
        $actionMetrics->execute($actionParams);$overdueActions=(int)$actionMetrics->fetchColumn();
        $branches=$this->connection->prepare("SELECT b.id,b.branch_code,b.branch_name FROM tbl_16_m1_branches b WHERE b.company_id=:company AND b.status='ACTIVE' AND b.id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) ORDER BY b.branch_name");
        $branches->execute([':company'=>$context->companyId,':user'=>$context->userId]);
        $inspectionRows=$inspections->fetchAll(PDO::FETCH_ASSOC);
        $incidentRows=$incidents->fetchAll(PDO::FETCH_ASSOC);
        $actionRows=$actions->fetchAll(PDO::FETCH_ASSOC);
        return [
            'filters'=>['branch_id'=>$branchId,'from'=>$range['from'],'to'=>$range['to']],
            'branches'=>$branches->fetchAll(PDO::FETCH_ASSOC),
            'inspections'=>$inspectionRows,'incidents'=>$incidentRows,'actions'=>$actionRows,
            'summary'=>[
                'Inspecciones'=>(int)$inspectionTotals['total'],
                'Inspecciones abiertas'=>(int)$inspectionTotals['open'],
                'Resultados aprobados'=>(int)$inspectionTotals['passed'],
                'Incidentes abiertos'=>(int)$incidentTotals['open'],
                'Incidentes críticos/altos'=>(int)$incidentTotals['high'],
                'Acciones vencidas'=>$overdueActions,
            ],
        ];
    }
    private function reportingContext():CompanyContext
    {if(!$this->tenantContext instanceof CompanyContext)throw new ValidationException('Se requiere el contexto empresarial autenticado.');return $this->tenantContext;}
    private function reportingRange(array $filters):array
    {$range=[];foreach(['from','to'] as $key){$value=trim((string)($filters[$key]??''));if($value!==''&&(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$value)||!checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4))))throw new ValidationException('El rango de fechas no es válido.');$range[$key]=$value!==''?$value:null;}if($range['from']!==null&&$range['to']!==null&&$range['from']>$range['to'])throw new ValidationException('La fecha inicial debe ser anterior a la fecha final.');return $range;}
    private function reportingBranch(array $filters,CompanyContext $context):?int
    {$branch=(int)($filters['branch_id']??0);if($branch<1)return null;$statement=$this->connection->prepare('SELECT 1 FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND branch_id=:branch AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)');$statement->execute([':user'=>$context->userId,':company'=>$context->companyId,':branch'=>$branch]);if($statement->fetchColumn()===false)throw new ValidationException('La sucursal no está disponible para su usuario.');return $branch;}
    public function availableActions(string $entity,array $row):array{return match($entity){'m9_hseq_inspections'=>match($row['status']){'PLANNED'=>['start'=>'Iniciar inspección'],'IN_PROGRESS'=>['complete'=>'Completar inspección','cancel'=>'Cancelar'],default=>[]},'m9_hseq_incidents'=>match($row['status']){'REPORTED'=>['investigate'=>'Iniciar investigación','cancel'=>'Cancelar'],'UNDER_INVESTIGATION'=>['action_pending'=>'Pasar a acciones'],'ACTION_PENDING'=>['close'=>'Cerrar incidente'],default=>[]},'m9_hseq_corrective_actions'=>match($row['status']){'OPEN'=>['start'=>'Iniciar acción'],'IN_PROGRESS'=>['verify'=>'Enviar a verificación'],'VERIFICATION'=>['close'=>'Cerrar acción'],default=>[]},default=>[]};}
    public function performAction(string $entity,int $id,string $action,array $input=[]):void
    {$tables=['m9_hseq_inspections'=>['tbl_16_m9_hseq_inspections',['start'=>['PLANNED','IN_PROGRESS'],'complete'=>['IN_PROGRESS','COMPLETED'],'cancel'=>['IN_PROGRESS','CANCELLED']]],'m9_hseq_incidents'=>['tbl_16_m9_hseq_incidents',['investigate'=>['REPORTED','UNDER_INVESTIGATION'],'action_pending'=>['UNDER_INVESTIGATION','ACTION_PENDING'],'close'=>['ACTION_PENDING','CLOSED'],'cancel'=>['REPORTED','CANCELLED']]],'m9_hseq_corrective_actions'=>['tbl_16_m9_hseq_corrective_actions',['start'=>['OPEN','IN_PROGRESS'],'verify'=>['IN_PROGRESS','VERIFICATION'],'close'=>['VERIFICATION','CLOSED']]]];if(!isset($tables[$entity],$tables[$entity][1][$action]))throw new ValidationException('Transición HSEQ no disponible.');[$table,$transitions]=$tables[$entity];[$from,$to]=$transitions[$action];$company=$this->tenantContext?->companyId??0;$scoped=in_array($entity,['m9_hseq_inspections','m9_hseq_incidents'],true);$this->connection->beginTransaction();try{$scope=$scoped?' AND company_id=:company':($entity==='m9_hseq_corrective_actions'?' AND incident_id IN(SELECT id FROM tbl_16_m9_hseq_incidents WHERE company_id=:company)':'');$q=$this->connection->prepare('SELECT * FROM '.$table.' WHERE id=:id'.$scope);$params=[':id'=>$id];if($scoped||$entity==='m9_hseq_corrective_actions')$params[':company']=$company;$q->execute($params);$row=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($row)||$row['status']!==$from)throw new ValidationException('El registro no admite esa transición.');if($action==='complete'){$missing=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m9_hseq_checklist_items i WHERE i.template_id=:template AND i.company_id=:company AND i.status='ACTIVE' AND i.required=1 AND NOT EXISTS(SELECT 1 FROM tbl_16_m9_hseq_inspection_results r WHERE r.inspection_id=:inspection AND r.checklist_item_id=i.id)");$missing->execute([':template'=>$row['template_id'],':company'=>$company,':inspection'=>$id]);if((int)$missing->fetchColumn()>0)throw new ValidationException('Faltan resultados de elementos obligatorios de la inspección.');}
        if($action==='close'&&$entity==='m9_hseq_incidents'){$open=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m9_hseq_corrective_actions WHERE incident_id=:id AND status NOT IN('CLOSED','CANCELLED')");$open->execute([':id'=>$id]);if((int)$open->fetchColumn()>0)throw new ValidationException('Cierre las acciones correctivas antes de cerrar el incidente.');}
        $set='status=:to';if($entity==='m9_hseq_inspections'&&$action==='start')$set.=',started_at=CURRENT_TIMESTAMP';if($entity==='m9_hseq_inspections'&&$action==='complete')$set.=',completed_at=CURRENT_TIMESTAMP';if($entity==='m9_hseq_corrective_actions'&&$action==='close')$set.=',completed_at=CURRENT_TIMESTAMP';if(in_array($entity,['m9_hseq_inspections','m9_hseq_incidents','m9_hseq_corrective_actions'],true)&&in_array('updated_at',array_column($this->connection->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC),'name'),true))$set.=',updated_at=CURRENT_TIMESTAMP';$sql='UPDATE '.$table.' SET '.$set.' WHERE id=:id AND status=:from';if($scoped)$sql.=' AND company_id=:company';elseif($entity==='m9_hseq_corrective_actions')$sql.=' AND incident_id IN(SELECT id FROM tbl_16_m9_hseq_incidents WHERE company_id=:company)';$u=$this->connection->prepare($sql);$p=[':to'=>$to,':id'=>$id,':from'=>$from];if($scoped||$entity==='m9_hseq_corrective_actions')$p[':company']=$company;$u->execute($p);if($u->rowCount()!==1)throw new ValidationException('El registro cambió durante la operación.');$this->connection->commit();}catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}}
}
