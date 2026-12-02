<?php
declare(strict_types=1);
namespace App\Modules\M15_Workflows\Services;
use App\Core\Support\TenantEntityService;
use App\Modules\M15_Workflows\Models\ModuleCatalog;
use App\Modules\M15_Workflows\Repositories\ModuleRepository;
use App\Core\Support\ValidationException;
use PDO;
use Throwable;
use App\Modules\M06_Audit\Services\AuditPublisher;
use App\Modules\M05_UserAccess\Services\AuthService;

/** Deterministic workflow engine. Configuration is declarative; no user code is evaluated. */
final class WorkflowsService extends TenantEntityService
{
    public function __construct(PDO $db, ?AuditPublisher $audit=null, ?AuthService $auth=null)
    { $catalog=ModuleCatalog::load(); parent::__construct($db,$catalog,new ModuleRepository($db,$catalog),$audit,$auth); }

    public function analyticsData(array $filters=[]):array
    {
        $company=$this->company();$actor=$this->actor();
        $from=$this->reportDate($filters,'from');$to=$this->reportDate($filters,'to');
        if($from!==null&&$to!==null&&$from>$to)throw new ValidationException('La fecha inicial debe ser anterior a la fecha final.');
        $branchId=(int)($filters['branch_id']??0);
        $branchQuery=$this->connection->prepare('SELECT b.id,b.branch_code,b.branch_name FROM tbl_16_m1_branches b WHERE b.company_id=:company AND b.id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) ORDER BY b.branch_name');
        $branchQuery->execute([':company'=>$company,':user'=>$actor]);$branches=$branchQuery->fetchAll(PDO::FETCH_ASSOC);
        if($branchId>0&&!in_array($branchId,array_map(static fn(array $row):int=>(int)$row['id'],$branches),true))throw new ValidationException('La sucursal no está disponible para su usuario.');
        $status=(string)($filters['status']??'');
        if($status!==''&&!in_array($status,['RUNNING','COMPLETED','REJECTED','CANCELLED','FAILED'],true))throw new ValidationException('El estado del flujo no es válido.');
        $module=(string)($filters['module']??'');
        if($module!==''&&!preg_match('/^M(?:0[1-9]|1[0-5])$/',$module))throw new ValidationException('El módulo de origen no es válido.');
        $query=trim((string)($filters['q']??''));if(strlen($query)>100)throw new ValidationException('El texto de búsqueda es demasiado largo.');
        $mine=($filters['mine']??'')==='1'?1:0;
        $params=[':company'=>$company,':user'=>$actor,':branch'=>$branchId,':status'=>$status,':module'=>$module,':query'=>$query,':like_query'=>'%'.$query.'%',':from_date'=>$from,':to_date'=>$to!==null?date('Y-m-d',strtotime($to.' +1 day')):null];
        $sourceBranches="SELECT id entity_id,'M10' module_code,branch_id FROM tbl_16_m10_financial_documents WHERE company_id=:company
                         UNION ALL SELECT id entity_id,'M11' module_code,branch_id FROM tbl_16_m11_purchase_orders WHERE company_id=:company
                         UNION ALL SELECT id entity_id,'M12' module_code,branch_id FROM tbl_16_m12_sales WHERE company_id=:company
                         UNION ALL SELECT id entity_id,'M14' module_code,branch_id FROM tbl_16_m14_documents WHERE company_id=:company";
        $instanceFrom="FROM tbl_16_m15_workflow_instances i
                       LEFT JOIN ($sourceBranches) sb ON sb.module_code=i.module_code AND sb.entity_id=i.source_entity_id
                       JOIN tbl_16_m15_workflow_versions v ON v.id=i.workflow_version_id AND v.company_id=i.company_id
                       JOIN tbl_16_m15_workflow_definitions d ON d.id=v.workflow_definition_id AND d.company_id=v.company_id";
        $instanceWhere="i.company_id=:company
            AND (i.module_code IS NULL OR sb.entity_id IS NOT NULL)
            AND (sb.branch_id IS NULL OR sb.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))
            AND (:branch=0 OR sb.branch_id IS NULL OR sb.branch_id=:branch)
            AND (:status='' OR i.status=:status) AND (:module='' OR i.module_code=:module)
            AND (:query='' OR CAST(i.id AS TEXT) LIKE :like_query OR d.workflow_code LIKE :like_query OR d.workflow_name LIKE :like_query OR COALESCE(i.module_code,'') LIKE :like_query)
            AND (:from_date IS NULL OR i.started_at>=:from_date) AND (:to_date IS NULL OR i.started_at<:to_date)";
        $definitions=$this->connection->prepare(
            "SELECT d.id,d.workflow_code,d.workflow_name,d.description,d.status,d.created_at,u.display_name created_by,
                    COUNT(DISTINCT v.id) version_count,MAX(v.version_number) latest_version,
                    SUM(CASE WHEN v.status='PUBLISHED' THEN 1 ELSE 0 END) published_versions,
                    COUNT(DISTINCT s.id) step_count
             FROM tbl_16_m15_workflow_definitions d
             LEFT JOIN tbl_16_m5_users u ON u.id=d.created_by_user_id AND u.company_id=d.company_id
             LEFT JOIN tbl_16_m15_workflow_versions v ON v.workflow_definition_id=d.id AND v.company_id=d.company_id
             LEFT JOIN tbl_16_m15_workflow_steps s ON s.workflow_version_id=v.id AND s.company_id=v.company_id
             WHERE d.company_id=:company AND (:query='' OR d.workflow_code LIKE :like_query OR d.workflow_name LIKE :like_query OR COALESCE(d.description,'') LIKE :like_query)
             GROUP BY d.id ORDER BY d.workflow_name COLLATE NOCASE LIMIT 100"
        );
        $definitions->execute([':company'=>$company,':query'=>$query,':like_query'=>'%'.$query.'%']);
        $stages=$this->connection->prepare(
            "SELECT d.id definition_id,d.workflow_name,d.workflow_code,v.version_number,v.status version_status,
                    s.id step_id,s.step_code,s.step_name,s.step_order,s.step_type
             FROM tbl_16_m15_workflow_definitions d
             JOIN tbl_16_m15_workflow_versions v ON v.workflow_definition_id=d.id AND v.company_id=d.company_id
             JOIN tbl_16_m15_workflow_steps s ON s.workflow_version_id=v.id AND s.company_id=v.company_id
             WHERE d.company_id=:company AND (:query='' OR d.workflow_code LIKE :like_query OR d.workflow_name LIKE :like_query)
             ORDER BY d.workflow_name COLLATE NOCASE,v.version_number DESC,s.step_order LIMIT 300"
        );
        $stages->execute([':company'=>$company,':query'=>$query,':like_query'=>'%'.$query.'%']);
        $instances=$this->connection->prepare(
            "SELECT i.id instance_id,i.status,i.module_code,i.source_entity_id,i.started_at,i.completed_at,
                    d.workflow_code,d.workflow_name,v.version_number,starter.display_name started_by,
                    current.step_name current_step,current.step_type current_step_type,current.entered_at step_entered_at
             $instanceFrom
             LEFT JOIN tbl_16_m5_users starter ON starter.id=i.started_by_user_id AND starter.company_id=i.company_id
             LEFT JOIN (SELECT x.workflow_instance_id,x.company_id,s.step_name,s.step_type,x.entered_at
                        FROM tbl_16_m15_workflow_instance_steps x
                        JOIN tbl_16_m15_workflow_steps s ON s.id=x.workflow_step_id AND s.company_id=x.company_id
                        WHERE x.status='IN_PROGRESS') current ON current.workflow_instance_id=i.id AND current.company_id=i.company_id
             WHERE $instanceWhere ORDER BY CASE i.status WHEN 'RUNNING' THEN 0 ELSE 1 END,i.started_at DESC LIMIT 100"
        );
        $instances->execute($params);
        $tasks=$this->connection->prepare(
            "SELECT x.id step_instance_id,i.id instance_id,i.status instance_status,i.module_code,i.source_entity_id,
                    d.workflow_name,s.step_name,s.step_type,s.step_order,x.status step_status,x.entered_at,x.created_at,
                    a.id approval_id,a.approver_user_id,approver.display_name responsible_name,a.decision,a.comment,a.decided_at
             $instanceFrom
             JOIN tbl_16_m15_workflow_instance_steps x ON x.workflow_instance_id=i.id AND x.company_id=i.company_id
             JOIN tbl_16_m15_workflow_steps s ON s.id=x.workflow_step_id AND s.company_id=x.company_id
             LEFT JOIN tbl_16_m15_workflow_approvals a ON a.workflow_instance_step_id=x.id AND a.company_id=x.company_id
             LEFT JOIN tbl_16_m5_users approver ON approver.id=a.approver_user_id AND approver.company_id=a.company_id
             WHERE $instanceWhere AND i.status='RUNNING' AND x.status IN('PENDING','IN_PROGRESS') AND (:mine=0 OR (a.approver_user_id=:user AND a.decision='PENDING'))
             ORDER BY CASE x.status WHEN 'IN_PROGRESS' THEN 0 ELSE 1 END,COALESCE(x.entered_at,x.created_at),i.id LIMIT 150"
        );
        $taskParams=$params+[':mine'=>$mine];$tasks->execute($taskParams);
        $stalled=$this->connection->prepare(
            "SELECT i.id instance_id,d.workflow_name,i.module_code,i.source_entity_id,x.id step_instance_id,s.step_name,x.entered_at,
                    CAST((julianday('now')-julianday(x.entered_at))*24 AS INTEGER) stalled_hours
             $instanceFrom
             JOIN tbl_16_m15_workflow_instance_steps x ON x.workflow_instance_id=i.id AND x.company_id=i.company_id AND x.status='IN_PROGRESS'
             JOIN tbl_16_m15_workflow_steps s ON s.id=x.workflow_step_id AND s.company_id=x.company_id
             WHERE $instanceWhere AND x.entered_at<=datetime('now','-72 hours')
             ORDER BY x.entered_at LIMIT 100"
        );
        $stalled->execute($params);
        $events=$this->connection->prepare(
            "SELECT e.workflow_instance_id,e.workflow_instance_step_id,e.event_type,e.event_at,e.event_payload_json,
                    actor.display_name actor_name,d.workflow_name
             $instanceFrom
             JOIN tbl_16_m15_workflow_events e ON e.workflow_instance_id=i.id AND e.company_id=i.company_id
             LEFT JOIN tbl_16_m5_users actor ON actor.id=e.actor_user_id AND actor.company_id=e.company_id
             WHERE $instanceWhere ORDER BY e.event_at DESC,e.id DESC LIMIT 150"
        );
        $events->execute($params);
        $approvals=$this->connection->prepare(
            "SELECT a.id approval_id,a.decision,a.comment,a.created_at,a.decided_at,
                    i.id instance_id,i.status instance_status,i.module_code,i.source_entity_id,
                    d.workflow_name,s.step_name,u.display_name approver_name
             FROM tbl_16_m15_workflow_approvals a
             JOIN tbl_16_m15_workflow_instance_steps x ON x.id=a.workflow_instance_step_id AND x.company_id=a.company_id
             JOIN tbl_16_m15_workflow_instances i ON i.id=x.workflow_instance_id AND i.company_id=x.company_id
             LEFT JOIN ($sourceBranches) sb ON sb.module_code=i.module_code AND sb.entity_id=i.source_entity_id
             JOIN tbl_16_m15_workflow_versions v ON v.id=i.workflow_version_id AND v.company_id=i.company_id
             JOIN tbl_16_m15_workflow_definitions d ON d.id=v.workflow_definition_id AND d.company_id=v.company_id
             JOIN tbl_16_m15_workflow_steps s ON s.id=x.workflow_step_id AND s.company_id=x.company_id
             LEFT JOIN tbl_16_m5_users u ON u.id=a.approver_user_id AND u.company_id=a.company_id
             WHERE a.company_id=:company AND $instanceWhere
             ORDER BY COALESCE(a.decided_at,a.created_at) DESC,a.id DESC LIMIT 150"
        );
        $approvals->execute($params);
        $counts=$this->connection->prepare("SELECT i.status,COUNT(*) amount $instanceFrom WHERE $instanceWhere GROUP BY i.status");
        $counts->execute($params);
        $pendingApprovals=$this->connection->prepare(
            "SELECT COUNT(*) FROM tbl_16_m15_workflow_approvals a
             JOIN tbl_16_m15_workflow_instance_steps x ON x.id=a.workflow_instance_step_id AND x.company_id=a.company_id
             JOIN tbl_16_m15_workflow_instances i ON i.id=x.workflow_instance_id AND i.company_id=x.company_id
             LEFT JOIN ($sourceBranches) sb ON sb.module_code=i.module_code AND sb.entity_id=i.source_entity_id
             WHERE a.company_id=:company AND a.approver_user_id=:user AND a.decision='PENDING' AND x.status='IN_PROGRESS' AND i.status='RUNNING'
               AND (i.module_code IS NULL OR sb.entity_id IS NOT NULL)
               AND (sb.branch_id IS NULL OR sb.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))
               AND (:branch=0 OR sb.branch_id IS NULL OR sb.branch_id=:branch)"
        );
        $approvalParams=[':company'=>$company,':user'=>$actor,':branch'=>$branchId];$pendingApprovals->execute($approvalParams);
        return ['filters'=>['from'=>$from,'to'=>$to,'branch_id'=>$branchId,'status'=>$status,'module'=>$module,'q'=>$query,'mine'=>$mine],
            'branches'=>$branches,'definitions'=>$definitions->fetchAll(PDO::FETCH_ASSOC),'stages'=>$stages->fetchAll(PDO::FETCH_ASSOC),'instances'=>$instances->fetchAll(PDO::FETCH_ASSOC),
            'tasks'=>$tasks->fetchAll(PDO::FETCH_ASSOC),'stalled'=>$stalled->fetchAll(PDO::FETCH_ASSOC),
            'events'=>$events->fetchAll(PDO::FETCH_ASSOC),'approvals'=>$approvals->fetchAll(PDO::FETCH_ASSOC),'status_counts'=>$counts->fetchAll(PDO::FETCH_ASSOC),
            'my_pending_approvals'=>(int)$pendingApprovals->fetchColumn()];
    }

    public function list(string $entity,array $query):array
    {
        if(in_array($entity,['m15_workflow_versions','m15_workflow_steps'],true))return $this->configurationList($entity,$query);
        if(!in_array($entity,['m15_workflow_instances','m15_workflow_instance_steps','m15_workflow_approvals','m15_workflow_events'],true))return parent::list($entity,$query);
        $definition=$this->catalog->get($entity);$company=$this->company();$actor=$this->actor();
        $source="SELECT id entity_id,'M10' module_code,branch_id FROM tbl_16_m10_financial_documents WHERE company_id=:scope_company
                 UNION ALL SELECT id entity_id,'M11' module_code,branch_id FROM tbl_16_m11_purchase_orders WHERE company_id=:scope_company
                 UNION ALL SELECT id entity_id,'M12' module_code,branch_id FROM tbl_16_m12_sales WHERE company_id=:scope_company
                 UNION ALL SELECT id entity_id,'M14' module_code,branch_id FROM tbl_16_m14_documents WHERE company_id=:scope_company";
        $from=match($entity){
            'm15_workflow_instances'=>"FROM tbl_16_m15_workflow_instances t LEFT JOIN ($source) sb ON sb.module_code=t.module_code AND sb.entity_id=t.source_entity_id",
            'm15_workflow_instance_steps'=>"FROM tbl_16_m15_workflow_instance_steps t JOIN tbl_16_m15_workflow_instances i ON i.id=t.workflow_instance_id AND i.company_id=t.company_id LEFT JOIN ($source) sb ON sb.module_code=i.module_code AND sb.entity_id=i.source_entity_id",
            'm15_workflow_approvals'=>"FROM tbl_16_m15_workflow_approvals t JOIN tbl_16_m15_workflow_instance_steps x ON x.id=t.workflow_instance_step_id AND x.company_id=t.company_id JOIN tbl_16_m15_workflow_instances i ON i.id=x.workflow_instance_id AND i.company_id=x.company_id LEFT JOIN ($source) sb ON sb.module_code=i.module_code AND sb.entity_id=i.source_entity_id",
            default=>"FROM tbl_16_m15_workflow_events t JOIN tbl_16_m15_workflow_instances i ON i.id=t.workflow_instance_id AND i.company_id=t.company_id LEFT JOIN ($source) sb ON sb.module_code=i.module_code AND sb.entity_id=i.source_entity_id",
        };
        $scopeAlias=$entity==='m15_workflow_instances'?'t':'i';
        $where=["t.company_id=:company","($scopeAlias.module_code IS NULL OR sb.entity_id IS NOT NULL)","(sb.branch_id IS NULL OR sb.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))"];
        $params=[':company'=>$company,':scope_company'=>$company,':user'=>$actor];
        $needle=trim((string)($query['q']??''));
        if($needle!==''&&($definition['search']??[])!==[]){$where[]='('.implode(' OR ',array_map(static fn(string $column):string=>'t.'.$column.' LIKE :search',$definition['search'])).')';$params[':search']='%'.$needle.'%';}
        foreach(($definition['filters']??[]) as $column=>$allowed){$value=(string)($query[$column]??'');if($value!==''&&in_array($value,$allowed,true)){$where[]='t.'.$column.'=:filter_'.$column;$params[':filter_'.$column]=$value;}}
        foreach(($definition['referenceFilters']??[]) as $column=>$_){$value=(string)($query[$column]??'');if($value!==''&&ctype_digit($value)){$where[]='t.'.$column.'=:ref_'.$column;$params[':ref_'.$column]=(int)$value;}}
        if(isset($definition['parentFilter'])){$column=(string)$definition['parentFilter'];$value=(string)($query[$column]??'');if($value!==''&&ctype_digit($value)){$where[]='t.'.$column.'=:parent_id';$params[':parent_id']=(int)$value;}}
        foreach(($definition['dateFilter']??[]) as $key=>[$column,$operator]){$value=trim((string)($query[$key]??''));if($value!==''){$where[]='t.'.$column.' '.$operator.' :'.$key;$params[':'.$key]=$value;}}
        $condition=' WHERE '.implode(' AND ',$where);
        $count=$this->connection->prepare('SELECT COUNT(*) '.$from.$condition);$count->execute($params);$total=(int)$count->fetchColumn();
        $page=max(1,min(100000,(int)($query['page']??1)));$order=(string)($definition['order']??'id DESC');
        if(preg_match('/^([a-z_]+)\s+(ASC|DESC)$/i',$order,$matches)!==1)$order='id DESC';
        else $order='t.'.$matches[1].' '.$matches[2];
        $statement=$this->connection->prepare('SELECT t.* '.$from.$condition.' ORDER BY '.$order.' LIMIT 25 OFFSET :offset');
        foreach($params as $key=>$value)$statement->bindValue($key,$value,is_int($value)?PDO::PARAM_INT:PDO::PARAM_STR);
        $statement->bindValue(':offset',($page-1)*25,PDO::PARAM_INT);$statement->execute();
        return ['rows'=>$statement->fetchAll(PDO::FETCH_ASSOC),'total'=>$total,'page'=>$page,'pages'=>max(1,(int)ceil($total/25))];
    }

    public function activeWorkflowDefinitions():array
    {
        $query=$this->connection->prepare("SELECT id,workflow_name FROM tbl_16_m15_workflow_definitions WHERE company_id=:company AND status='ACTIVE' ORDER BY workflow_name COLLATE NOCASE");
        $query->execute([':company'=>$this->company()]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function activeApprovalUsers():array
    {
        $query=$this->connection->prepare("SELECT id,display_name FROM tbl_16_m5_users WHERE company_id=:company AND status='ACTIVE' ORDER BY display_name COLLATE NOCASE");
        $query->execute([':company'=>$this->company()]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    protected function prepareDomainValues(string $entity,array &$values,?int $id):void
    {
        parent::prepareDomainValues($entity,$values,$id);
        if($entity!=='m15_workflow_definitions')return;

        if($id===null){
            if(trim((string)($values['workflow_code']??''))==='')$values['workflow_code']=$this->generateWorkflowCode((string)($values['workflow_name']??''));
            $values['created_by_user_id']=$this->actor();
            return;
        }

        $query=$this->connection->prepare('SELECT workflow_code,created_by_user_id FROM tbl_16_m15_workflow_definitions WHERE id=:id AND company_id=:company');
        $query->execute([':id'=>$id,':company'=>$this->company()]);
        $existing=$query->fetch(PDO::FETCH_ASSOC);
        if(!is_array($existing))throw new ValidationException('La definición solicitada ya no existe.');
        $values['workflow_code']=$existing['workflow_code'];
        $values['created_by_user_id']=(int)$existing['created_by_user_id'];
    }

    private function configurationList(string $entity,array $query):array
    {
        $listing=parent::list($entity,$query);
        if($listing['rows']===[])return $listing;
        $ids=array_values(array_unique(array_map(static fn(array $row):int=>(int)$row['id'],$listing['rows'])));
        $placeholders=[];$params=[':company'=>$this->company()];
        foreach($ids as $index=>$id){$key=':id'.$index;$placeholders[]=$key;$params[$key]=$id;}
        $join=$entity==='m15_workflow_versions'
            ?'SELECT v.id,d.workflow_name FROM tbl_16_m15_workflow_versions v JOIN tbl_16_m15_workflow_definitions d ON d.id=v.workflow_definition_id AND d.company_id=v.company_id WHERE v.company_id=:company AND v.id IN('.implode(',',$placeholders).')'
            :'SELECT s.id,d.workflow_name,v.version_number FROM tbl_16_m15_workflow_steps s JOIN tbl_16_m15_workflow_versions v ON v.id=s.workflow_version_id AND v.company_id=s.company_id JOIN tbl_16_m15_workflow_definitions d ON d.id=v.workflow_definition_id AND d.company_id=v.company_id WHERE s.company_id=:company AND s.id IN('.implode(',',$placeholders).')';
        $statement=$this->connection->prepare($join);$statement->execute($params);$labels=[];
        foreach($statement->fetchAll(PDO::FETCH_ASSOC) as $row)$labels[(int)$row['id']]=$row;
        foreach($listing['rows'] as &$row){
            $label=$labels[(int)$row['id']]??[];
            $row['workflow_name']=$label['workflow_name']??'';
            if($entity==='m15_workflow_versions'){
                unset($row['company_id'],$row['workflow_definition_id'],$row['definition_json'],$row['created_by_user_id']);
            }else{
                $row['version_number']=$label['version_number']??'';
                unset($row['company_id'],$row['workflow_version_id'],$row['step_code'],$row['configuration_json']);
            }
        }
        unset($row);
        return $listing;
    }

    private function generateWorkflowCode(string $name):string
    {
        $name=strtr($name,['Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U','Ü'=>'U','Ñ'=>'N','á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
        $transliterated=function_exists('iconv')?iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$name):$name;
        $base=strtoupper(trim((string)(preg_replace('/[^A-Za-z0-9]+/','-',(string)($transliterated===false?$name:$transliterated))??''),'-'));
        $base='WF-'.substr($base!==''?$base:'FLUJO',0,45);
        $company=$this->company();
        for($suffix=1;$suffix<=100;$suffix++){
            $code=$suffix===1?$base:$base.'-'.$suffix;
            $query=$this->connection->prepare('SELECT 1 FROM tbl_16_m15_workflow_definitions WHERE company_id=:company AND workflow_code=:code');
            $query->execute([':company'=>$company,':code'=>$code]);
            if($query->fetchColumn()===false)return $code;
        }
        throw new ValidationException('No se pudo generar un código único para el flujo.');
    }

    public function find(string $entity,int $id):?array
    {
        $row=parent::find($entity,$id);
        if($row===null||!in_array($entity,['m15_workflow_instances','m15_workflow_instance_steps','m15_workflow_approvals','m15_workflow_events'],true))return $row;
        $instanceId=$this->instanceIdForRow($entity,$row);
        return $instanceId!==null&&$this->instanceAccessible($instanceId)?$row:null;
    }

    private function instanceIdForRow(string $entity,array $row):?int
    {
        if($entity==='m15_workflow_instances')return (int)$row['id'];
        if($entity==='m15_workflow_instance_steps'||$entity==='m15_workflow_events')return (int)$row['workflow_instance_id'];
        $query=$this->connection->prepare('SELECT workflow_instance_id FROM tbl_16_m15_workflow_instance_steps WHERE id=:step AND company_id=:company');
        $query->execute([':step'=>(int)$row['workflow_instance_step_id'],':company'=>$this->company()]);
        $instance=$query->fetchColumn();return $instance===false?null:(int)$instance;
    }

    private function instanceAccessible(int $instanceId):bool
    {
        $query=$this->connection->prepare('SELECT module_code,source_entity_id FROM tbl_16_m15_workflow_instances WHERE id=:id AND company_id=:company');
        $query->execute([':id'=>$instanceId,':company'=>$this->company()]);$instance=$query->fetch(PDO::FETCH_ASSOC);
        if(!is_array($instance))return false;
        if($instance['module_code']===null)return true;
        return $this->sourceAccessible((string)$instance['module_code'],(int)$instance['source_entity_id']);
    }

    private function assertInstanceAccessible(int $instanceId):void
    {
        if(!$this->instanceAccessible($instanceId))throw new ValidationException('La instancia no existe o no pertenece a una sucursal autorizada.');
    }

    private function instanceForStep(int $stepId):int
    {
        $query=$this->connection->prepare('SELECT workflow_instance_id FROM tbl_16_m15_workflow_instance_steps WHERE id=:id AND company_id=:company');
        $query->execute([':id'=>$stepId,':company'=>$this->company()]);$instance=$query->fetchColumn();
        if($instance===false)throw new ValidationException('El paso activo no existe.');
        return (int)$instance;
    }

    private function sourceAccessible(string $module,int $sourceId):bool
    {
        $table=match($module){'M10'=>'tbl_16_m10_financial_documents','M11'=>'tbl_16_m11_purchase_orders','M12'=>'tbl_16_m12_sales','M14'=>'tbl_16_m14_documents',default=>null};
        if($table===null){
            $all=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m1_branches WHERE company_id=:company AND status='ACTIVE'");
            $all->execute([':company'=>$this->company()]);$available=(int)$all->fetchColumn();
            $granted=$this->connection->prepare('SELECT COUNT(DISTINCT branch_id) FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)');
            $granted->execute([':user'=>$this->actor(),':company'=>$this->company()]);
            return (int)$granted->fetchColumn()>=$available;
        }
        $query=$this->connection->prepare("SELECT branch_id FROM $table WHERE id=:id AND company_id=:company");
        $query->execute([':id'=>$sourceId,':company'=>$this->company()]);$branch=$query->fetchColumn();
        if($branch===false)return false;if($branch===null)return true;
        $access=$this->connection->prepare('SELECT 1 FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND branch_id=:branch AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)');
        $access->execute([':user'=>$this->actor(),':company'=>$this->company(),':branch'=>(int)$branch]);return $access->fetchColumn()!==false;
    }

    public function createVersion(int $definitionId, array $steps): int
    {
        if (!$steps) throw new ValidationException('La versión debe contener al menos un paso.');
        $company=$this->company(); $this->connection->beginTransaction();
        try {
            $q=$this->connection->prepare("SELECT id FROM tbl_16_m15_workflow_definitions WHERE id=:id AND company_id=:c AND status='ACTIVE'"); $q->execute([':id'=>$definitionId,':c'=>$company]);
            if (!$q->fetchColumn()) throw new ValidationException('El flujo no existe o no está activo.');
            $q=$this->connection->prepare('SELECT COALESCE(MAX(version_number),0)+1 FROM tbl_16_m15_workflow_versions WHERE workflow_definition_id=:id AND company_id=:c'); $q->execute([':id'=>$definitionId,':c'=>$company]); $number=(int)$q->fetchColumn();
            $actor=$this->actor(); $json=json_encode(['format'=>1],JSON_THROW_ON_ERROR);
            $q=$this->connection->prepare("INSERT INTO tbl_16_m15_workflow_versions(company_id,workflow_definition_id,version_number,definition_json,created_by_user_id) VALUES(:c,:d,:n,:j,:u)"); $q->execute([':c'=>$company,':d'=>$definitionId,':n'=>$number,':j'=>$json,':u'=>$actor]); $version=(int)$this->connection->lastInsertId();
            $allowed=['TASK','APPROVAL','END']; $seen=[];
            foreach(array_values($steps) as $i=>$step){$type=strtoupper((string)($step['type']??''));$code=trim((string)($step['code']??''));$name=trim((string)($step['name']??''));$config=$step['config']??[];
                if(!in_array($type,$allowed,true)||$code===''||$name===''||isset($seen[strtolower($code)])||!is_array($config)) throw new ValidationException('Definición de pasos inválida o duplicada.');
                $seen[strtolower($code)]=true; $insert=$this->connection->prepare('INSERT INTO tbl_16_m15_workflow_steps(company_id,workflow_version_id,step_code,step_name,step_order,step_type,configuration_json) VALUES(:c,:v,:code,:name,:ord,:type,:config)');
                $insert->execute([':c'=>$company,':v'=>$version,':code'=>$code,':name'=>$name,':ord'=>$i+1,':type'=>$type,':config'=>$config?json_encode($config,JSON_THROW_ON_ERROR):null]);
            }
            $this->connection->commit(); return $version;
        } catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}
    }

    public function availableActions(string $entity,array $row):array
    {
        if($entity==='m15_workflow_versions' && ($row['status']??'')==='DRAFT') return ['publish'=>'Publicar versión'];
        if($entity==='m15_workflow_versions' && ($row['status']??'')==='PUBLISHED') return ['start'=>'Iniciar flujo'];
        if($entity==='m15_workflow_instances' && ($row['status']??'')==='RUNNING') return ['advance'=>'Avanzar paso','cancel'=>'Cancelar flujo'];
        if($entity==='m15_workflow_instance_steps' && ($row['status']??'')==='IN_PROGRESS') return ['complete'=>'Completar tarea','approve'=>'Aprobar','reject'=>'Rechazar'];
        return [];
    }

    public function performAction(string $entity,int $id,string $action,array $input=[]):void
    {
        if($entity==='m15_workflow_versions'&&$action==='publish'){$this->publishVersion($id);return;}
        if($entity==='m15_workflow_versions'&&$action==='start'){$this->startWorkflow($id);return;}
        if($entity==='m15_workflow_instances'&&$action==='advance'){$this->assertInstanceAccessible($id);$this->advance($id);return;}
        if($entity==='m15_workflow_instances'&&$action==='cancel'){$this->assertInstanceAccessible($id);$this->finish($id,'CANCELLED');return;}
        if($entity==='m15_workflow_instance_steps'&&in_array($action,['complete','approve','reject'],true)){$instance=$this->instanceForStep($id);$this->assertInstanceAccessible($instance);$this->decideStep($id,$action,(string)($input['comment']??''));return;}
        throw new ValidationException('Acción de workflow no disponible.');
    }

    public function publishVersion(int $versionId):void
    {
        $c=$this->company();$this->connection->beginTransaction();try{$q=$this->connection->prepare("SELECT v.*,d.id definition_id FROM tbl_16_m15_workflow_versions v JOIN tbl_16_m15_workflow_definitions d ON d.id=v.workflow_definition_id AND d.company_id=v.company_id WHERE v.id=:id AND v.company_id=:c");$q->execute([':id'=>$versionId,':c'=>$c]);$v=$q->fetch(PDO::FETCH_ASSOC);if(!$v||$v['status']!=='DRAFT')throw new ValidationException('Solo se publican versiones en borrador.');$steps=$this->steps($versionId,$c);if(!$steps||end($steps)['step_type']!=='END')throw new ValidationException('El flujo requiere pasos y un paso END al final.');$this->connection->prepare("UPDATE tbl_16_m15_workflow_versions SET status='RETIRED' WHERE workflow_definition_id=:d AND company_id=:c AND status='PUBLISHED'")->execute([':d'=>$v['definition_id'],':c'=>$c]);$this->connection->prepare("UPDATE tbl_16_m15_workflow_versions SET status='PUBLISHED',published_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:c")->execute([':id'=>$versionId,':c'=>$c]);$this->connection->commit();}catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}
    }

    public function startWorkflow(int $versionId,?string $moduleCode=null,?int $sourceId=null,array $context=[]):int
    {
        if(($moduleCode===null)!==($sourceId===null))throw new ValidationException('La referencia de origen debe indicar módulo e identificador.');if($moduleCode!==null&&!preg_match('/^M(?:0[1-9]|1[0-5])$/',$moduleCode))throw new ValidationException('Módulo de origen no permitido.');$this->validateJson($context);$c=$this->company();$actor=$this->actor();if($moduleCode!==null&&$sourceId!==null&&!$this->sourceAccessible($moduleCode,$sourceId))throw new ValidationException('El origen no existe o no pertenece a una sucursal autorizada.');$this->connection->beginTransaction();try{$q=$this->connection->prepare("SELECT id FROM tbl_16_m15_workflow_versions WHERE id=:id AND company_id=:c AND status='PUBLISHED'");$q->execute([':id'=>$versionId,':c'=>$c]);if(!$q->fetchColumn())throw new ValidationException('La versión publicada no existe.');$steps=$this->steps($versionId,$c);if(!$steps||$steps[0]['step_type']==='END')throw new ValidationException('El flujo no tiene un primer paso ejecutable.');$q=$this->connection->prepare('INSERT INTO tbl_16_m15_workflow_instances(company_id,workflow_version_id,started_by_user_id,module_code,source_entity_id,context_json) VALUES(:c,:v,:u,:m,:s,:j)');$q->execute([':c'=>$c,':v'=>$versionId,':u'=>$actor,':m'=>$moduleCode,':s'=>$sourceId,':j'=>$context?json_encode($context,JSON_THROW_ON_ERROR):null]);$instance=(int)$this->connection->lastInsertId();foreach($steps as $step){$active=(int)$step['step_order']===(int)$steps[0]['step_order'];$status=$active?'IN_PROGRESS':'PENDING';$q=$this->connection->prepare('INSERT INTO tbl_16_m15_workflow_instance_steps(company_id,workflow_instance_id,workflow_version_id,workflow_step_id,status,entered_at) VALUES(:c,:i,:v,:s,:st,:at)');$q->execute([':c'=>$c,':i'=>$instance,':v'=>$versionId,':s'=>$step['id'],':st'=>$status,':at'=>$active?gmdate('Y-m-d H:i:s'):null]);$stepInstance=(int)$this->connection->lastInsertId();if($active&&$step['step_type']==='APPROVAL')$this->makeApprovals($stepInstance,$c,$step['configuration_json']);$this->event($instance,$active?$stepInstance:null,'STEP_'.($active?'ACTIVATED':'CREATED'),['step'=>$step['step_code']]);} $this->event($instance,null,'STARTED',['version_id'=>$versionId]);if($steps[0]['step_type']==='END')$this->finish($instance,'COMPLETED');$this->connection->commit();return $instance;}catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}
    }

    public function advance(int $instanceId):void
    {
        $c=$this->company();$this->connection->beginTransaction();try{$i=$this->instance($instanceId,$c);$pendingActive=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m15_workflow_instance_steps WHERE workflow_instance_id=:i AND company_id=:c AND status='IN_PROGRESS'");$pendingActive->execute([':i'=>$instanceId,':c'=>$c]);if((int)$pendingActive->fetchColumn())throw new ValidationException('Complete el paso activo antes de avanzar.');$q=$this->connection->prepare("SELECT x.*,s.step_type,s.step_code FROM tbl_16_m15_workflow_instance_steps x JOIN tbl_16_m15_workflow_steps s ON s.id=x.workflow_step_id WHERE x.workflow_instance_id=:i AND x.company_id=:c AND x.status IN('APPROVED','COMPLETED') ORDER BY s.step_order DESC LIMIT 1");$q->execute([':i'=>$instanceId,':c'=>$c]);$active=$q->fetch(PDO::FETCH_ASSOC);if(!$active)throw new ValidationException('No hay paso terminado para avanzar.');
            $q=$this->connection->prepare('SELECT x.id,s.* FROM tbl_16_m15_workflow_instance_steps x JOIN tbl_16_m15_workflow_steps s ON s.id=x.workflow_step_id WHERE x.workflow_instance_id=:i AND s.step_order>(SELECT step_order FROM tbl_16_m15_workflow_steps WHERE id=:step) ORDER BY s.step_order LIMIT 1');$q->execute([':i'=>$instanceId,':step'=>$active['workflow_step_id']]);$next=$q->fetch(PDO::FETCH_ASSOC);if(!$next||$next['step_type']==='END'){$this->finish($instanceId,'COMPLETED');}else{$this->connection->prepare("UPDATE tbl_16_m15_workflow_instance_steps SET status='IN_PROGRESS',entered_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:c AND status='PENDING'")->execute([':id'=>$next['id'],':c'=>$c]);if($next['step_type']==='APPROVAL')$this->makeApprovals((int)$next['id'],$c,$next['configuration_json']);$this->event($instanceId,(int)$next['id'],'STEP_ACTIVATED',['step'=>$next['step_code']]);}$this->connection->commit();}catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}
    }

    private function decideStep(int $stepId,string $action,string $comment):void
    {
        if(strlen($comment)>2000)throw new ValidationException('Comentario demasiado largo.');$c=$this->company();$actor=$this->actor();$this->connection->beginTransaction();try{$q=$this->connection->prepare("SELECT x.*,i.id instance_id,s.step_type FROM tbl_16_m15_workflow_instance_steps x JOIN tbl_16_m15_workflow_instances i ON i.id=x.workflow_instance_id AND i.company_id=x.company_id JOIN tbl_16_m15_workflow_steps s ON s.id=x.workflow_step_id WHERE x.id=:id AND x.company_id=:c AND x.status='IN_PROGRESS' AND i.status='RUNNING'");$q->execute([':id'=>$stepId,':c'=>$c]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)throw new ValidationException('El paso activo no existe.');if($action==='complete'){if($row['step_type']!=='TASK')throw new ValidationException('Solo se completan pasos TASK manualmente.');$this->completeInstanceStep($stepId,'COMPLETED',null);}else{if($row['step_type']!=='APPROVAL')throw new ValidationException('El paso no requiere aprobación.');$q=$this->connection->prepare("UPDATE tbl_16_m15_workflow_approvals SET decision=:d,comment=:comment,decided_at=CURRENT_TIMESTAMP WHERE workflow_instance_step_id=:s AND company_id=:c AND approver_user_id=:u AND decision='PENDING'");$decision=$action==='approve'?'APPROVED':'REJECTED';$q->execute([':d'=>$decision,':comment'=>$comment!==''?$comment:null,':s'=>$stepId,':c'=>$c,':u'=>$actor]);if($q->rowCount()!==1)throw new ValidationException('No tiene una aprobación pendiente asignada.');$pending=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m15_workflow_approvals WHERE workflow_instance_step_id=:s AND decision='PENDING'");$pending->execute([':s'=>$stepId]);$rejected=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m15_workflow_approvals WHERE workflow_instance_step_id=:s AND decision='REJECTED'");$rejected->execute([':s'=>$stepId]);if((int)$rejected->fetchColumn()){$this->completeInstanceStep($stepId,'REJECTED',null);$this->finish((int)$row['instance_id'],'REJECTED');}elseif(!(int)$pending->fetchColumn())$this->completeInstanceStep($stepId,'APPROVED',null);}$this->event((int)$row['instance_id'],$stepId,strtoupper($action),['comment'=>$comment]);$this->connection->commit();}catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}
    }
    private function finish(int $id,string $status):void{$c=$this->company();$this->connection->prepare("UPDATE tbl_16_m15_workflow_instances SET status=:s,completed_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:c AND status='RUNNING'")->execute([':s'=>$status,':id'=>$id,':c'=>$c]);$this->event($id,null,$status,[]);}
    private function completeInstanceStep(int $id,string $status,?array $result):void{$q=$this->connection->prepare('UPDATE tbl_16_m15_workflow_instance_steps SET status=:s,completed_at=CURRENT_TIMESTAMP,result_json=:r,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:c AND status=\'IN_PROGRESS\'');$q->execute([':s'=>$status,':r'=>$result?json_encode($result,JSON_THROW_ON_ERROR):null,':id'=>$id,':c'=>$this->company()]);if($q->rowCount()!==1)throw new ValidationException('El paso cambió durante la operación.');}
    private function makeApprovals(int $stepId,int $company,?string $json):void{$config=$json?json_decode($json,true):[];$users=$config['approver_user_ids']??[];if(!is_array($users)||!$users)throw new ValidationException('El paso APPROVAL requiere approver_user_ids.');foreach(array_unique(array_map('intval',$users)) as $user){$q=$this->connection->prepare('INSERT INTO tbl_16_m15_workflow_approvals(company_id,workflow_instance_step_id,approver_user_id) SELECT :c,:s,id FROM tbl_16_m5_users WHERE id=:u AND company_id=:c AND status=\'ACTIVE\'');$q->execute([':c'=>$company,':s'=>$stepId,':u'=>$user]);if($q->rowCount()!==1)throw new ValidationException('Aprobador inválido o de otra empresa.');}}
    private function event(int $instance,?int $step,string $type,array $payload):void{$q=$this->connection->prepare('INSERT INTO tbl_16_m15_workflow_events(company_id,workflow_instance_id,workflow_instance_step_id,actor_user_id,event_type,event_payload_json) VALUES(:c,:i,:s,:u,:t,:p)');$q->execute([':c'=>$this->company(),':i'=>$instance,':s'=>$step,':u'=>$this->actor(),':t'=>$type,':p'=>$payload?json_encode($payload,JSON_THROW_ON_ERROR):null]);}
    private function steps(int $version,int $c):array{$q=$this->connection->prepare('SELECT * FROM tbl_16_m15_workflow_steps WHERE workflow_version_id=:v AND company_id=:c ORDER BY step_order');$q->execute([':v'=>$version,':c'=>$c]);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function instance(int $id,int $c):array{$q=$this->connection->prepare('SELECT * FROM tbl_16_m15_workflow_instances WHERE id=:id AND company_id=:c AND status=\'RUNNING\'');$q->execute([':id'=>$id,':c'=>$c]);$r=$q->fetch(PDO::FETCH_ASSOC);if(!$r)throw new ValidationException('Instancia no disponible.');return $r;}
    private function validateCondition(array $config):void{$allowed=['field','operator','value'];if(array_diff(array_keys($config),$allowed)||!isset($config['field'],$config['operator'])||!in_array($config['operator'],['eq','neq','gt','gte','lt','lte','in'],true))throw new ValidationException('Condición fuera de la lista permitida.');}
    private function validateJson(array $value):void{if(strlen(json_encode($value,JSON_THROW_ON_ERROR))>65536)throw new ValidationException('Contexto excede 64 KiB.');}
    private function reportDate(array $filters,string $key):?string{$value=trim((string)($filters[$key]??''));if($value==='')return null;$date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);if(!$date||$date->format('Y-m-d')!==$value)throw new ValidationException('El período contiene una fecha no válida.');return $value;}
    private function company():int{if(!$this->tenantContext)throw new ValidationException('Se requiere contexto autenticado.');return $this->tenantContext->companyId;}
    private function actor():int{$actor=$this->tenantContext?->userId??$this->currentActorId();if(!$actor)throw new ValidationException('Se requiere usuario autenticado.');return $actor;}
}
