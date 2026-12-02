<?php
declare(strict_types=1);
namespace App\Modules\M08_Maintenance\Services;
use App\Core\Support\TenantEntityService;
use App\Core\Support\EntityCatalog;
use App\Modules\M08_Maintenance\Models\ModuleCatalog;
use App\Modules\M08_Maintenance\Repositories\ModuleRepository;
use App\Modules\M04_Inventory\Services\InventoryService;
use App\Core\Support\ValidationException;
use App\Core\Security\CompanyContext;
use PDO;
use App\Modules\M06_Audit\Services\AuditPublisher;
use App\Modules\M05_UserAccess\Services\AuthService;
use Throwable;
final class MaintenanceService extends TenantEntityService
{
    public function __construct(PDO $db,?AuditPublisher $audit=null,?AuthService $auth=null,private readonly ?InventoryService $inventory=null){$catalog=ModuleCatalog::load(); parent::__construct($db,$catalog,new ModuleRepository($db,$catalog),$audit,$auth);}
    protected function prepareDomainValues(string $entity,array &$values,?int $id):void
    {parent::prepareDomainValues($entity,$values,$id);if($entity==='m8_assets'&&$values['warehouse_location_id']!==null){$q=$this->connection->prepare('SELECT w.branch_id FROM tbl_16_m4_warehouse_locations l JOIN tbl_16_m4_warehouses w ON w.id=l.warehouse_id WHERE l.id=:location AND w.company_id=:company');$q->execute([':location'=>(int)$values['warehouse_location_id'],':company'=>$this->tenantContext?->companyId??0]);if((int)$q->fetchColumn()!==(int)$values['branch_id'])throw new ValidationException('La ubicación del activo debe pertenecer a un almacén de su sucursal.');}
        if($entity==='m8_work_orders'){$q=$this->connection->prepare('SELECT branch_id FROM tbl_16_m8_assets WHERE id=:asset AND company_id=:company');$q->execute([':asset'=>(int)$values['asset_id'],':company'=>$this->tenantContext?->companyId??0]);if((int)$q->fetchColumn()!==(int)$values['branch_id'])throw new ValidationException('El activo y la orden deben pertenecer a la misma sucursal.');if($id!==null){$state=$this->connection->prepare('SELECT status FROM tbl_16_m8_work_orders WHERE id=:id AND company_id=:company');$state->execute([':id'=>$id,':company'=>$this->tenantContext?->companyId??0]);if(!in_array($state->fetchColumn(),['DRAFT','PLANNED'],true))throw new ValidationException('Una orden iniciada no admite cambios de datos.');}}
        if($entity==='m8_work_order_tasks'){$state=$this->connection->prepare('SELECT status FROM tbl_16_m8_work_orders WHERE id=:id AND company_id=:company');$state->execute([':id'=>(int)$values['work_order_id'],':company'=>$this->tenantContext?->companyId??0]);if(!in_array($state->fetchColumn(),['DRAFT','PLANNED'],true))throw new ValidationException('Solo se editan tareas antes de iniciar la orden.');}}
    public function dashboardSummary():array
    {
        if(!$this->tenantContext instanceof CompanyContext)return ['Activos'=>0,'Planes vencidos'=>0,'Órdenes abiertas'=>0];
        $params=[':company'=>$this->tenantContext->companyId,':user'=>$this->tenantContext->userId];
        $access='branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        $read=function(string $sql)use($params):int{$statement=$this->connection->prepare($sql);$statement->execute($params);return (int)$statement->fetchColumn();};
        return [
            'Activos'=>$read("SELECT COUNT(*) FROM tbl_16_m8_assets WHERE company_id=:company AND $access AND status='ACTIVE'"),
            'Planes vencidos'=>$read("SELECT COUNT(*) FROM tbl_16_m8_maintenance_plans p JOIN tbl_16_m8_assets a ON a.id=p.asset_id AND a.company_id=p.company_id WHERE p.company_id=:company AND a.$access AND p.status='ACTIVE' AND p.next_due_at IS NOT NULL AND p.next_due_at<=CURRENT_TIMESTAMP"),
            'Órdenes abiertas'=>$read("SELECT COUNT(*) FROM tbl_16_m8_work_orders WHERE company_id=:company AND $access AND status IN('DRAFT','PLANNED','IN_PROGRESS','ON_HOLD')"),
        ];
    }

    public function analyticsData(array $filters=[]):array
    {
        $context=$this->reportingContext();$range=$this->reportingRange($filters);$branchId=$this->reportingBranch($filters,$context);
        $params=[':company'=>$context->companyId,':user'=>$context->userId];
        $assetScope='a.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        if($branchId!==null){$assetScope.=' AND a.branch_id=:branch';$params[':branch']=$branchId;}
        $dateScope='';
        if($range['from']!==null){$dateScope.=' AND date(p.next_due_at)>=:from';$params[':from']=$range['from'];}
        if($range['to']!==null){$dateScope.=' AND date(p.next_due_at)<=:to';$params[':to']=$range['to'];}
        $plans=$this->connection->prepare(
            "SELECT p.id,p.plan_code,p.plan_name,p.trigger_type,p.frequency_value,p.frequency_unit,p.next_due_at,p.status,
                    a.asset_code,a.asset_name,a.asset_type,a.branch_id,b.branch_name
             FROM tbl_16_m8_maintenance_plans p
             JOIN tbl_16_m8_assets a ON a.id=p.asset_id AND a.company_id=p.company_id
             JOIN tbl_16_m1_branches b ON b.id=a.branch_id AND b.company_id=a.company_id
             WHERE p.company_id=:company AND $assetScope$dateScope
             ORDER BY p.next_due_at IS NULL,p.next_due_at,p.id DESC LIMIT 200"
        );
        $plans->execute($params);
        $orderParams=[':company'=>$context->companyId,':user'=>$context->userId];
        if($branchId!==null)$orderParams[':branch']=$branchId;
        if($range['from']!==null)$orderParams[':from']=$range['from'];
        if($range['to']!==null)$orderParams[':to']=$range['to'];
        $orderDate='';
        if($range['from']!==null)$orderDate.=' AND (w.scheduled_at IS NULL OR date(w.scheduled_at)>=:from)';
        if($range['to']!==null)$orderDate.=' AND (w.scheduled_at IS NULL OR date(w.scheduled_at)<=:to)';
        $orders=$this->connection->prepare(
            "SELECT w.id,w.work_order_number,w.work_type,w.priority,w.status,w.scheduled_at,w.started_at,w.completed_at,w.description,
                    b.branch_name,a.asset_code,a.asset_name,p.plan_code,p.plan_name,
                    COALESCE(u.display_name,'Sin asignar') assigned_user,
                    (SELECT COUNT(*) FROM tbl_16_m8_work_order_tasks t WHERE t.work_order_id=w.id AND t.company_id=w.company_id) task_count,
                    (SELECT COUNT(*) FROM tbl_16_m8_work_order_tasks t WHERE t.work_order_id=w.id AND t.company_id=w.company_id AND t.status='DONE') task_done,
                    (SELECT COUNT(*) FROM tbl_16_m8_work_order_tasks t WHERE t.work_order_id=w.id AND t.company_id=w.company_id AND t.status='SKIPPED') task_skipped
             FROM tbl_16_m8_work_orders w
             JOIN tbl_16_m1_branches b ON b.id=w.branch_id AND b.company_id=w.company_id
             JOIN tbl_16_m8_assets a ON a.id=w.asset_id AND a.company_id=w.company_id
             LEFT JOIN tbl_16_m8_maintenance_plans p ON p.id=w.maintenance_plan_id AND p.company_id=w.company_id AND p.asset_id=w.asset_id
             LEFT JOIN tbl_16_m5_users u ON u.id=w.assigned_user_id AND u.company_id=w.company_id
             WHERE w.company_id=:company AND w.branch_id IN
               (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))"
             .($branchId!==null?' AND w.branch_id=:branch':'').$orderDate
             ." ORDER BY COALESCE(w.scheduled_at,w.created_at) DESC,w.id DESC LIMIT 300"
        );
        $orders->execute($orderParams);
        $partParams=[':company'=>$context->companyId,':user'=>$context->userId];
        if($branchId!==null)$partParams[':branch']=$branchId;
        if($range['from']!==null)$partParams[':from']=$range['from'];
        if($range['to']!==null)$partParams[':to']=$range['to'];
        $parts=$this->connection->prepare(
            "SELECT p.work_order_id,w.work_order_number,b.branch_name,a.asset_code,pr.sku,pr.product_name,p.quantity,p.unit_cost_minor,
                    p.inventory_movement_id,m.movement_type,m.occurred_at,d.document_number
             FROM rel_16_m8_work_order_parts p
             JOIN tbl_16_m8_work_orders w ON w.id=p.work_order_id AND w.company_id=p.company_id
             JOIN tbl_16_m1_branches b ON b.id=w.branch_id AND b.company_id=w.company_id
             JOIN tbl_16_m8_assets a ON a.id=w.asset_id AND a.company_id=w.company_id
             JOIN tbl_16_m4_products pr ON pr.id=p.product_id AND pr.company_id=p.company_id
             LEFT JOIN tbl_16_m4_inventory_movements m ON m.id=p.inventory_movement_id AND m.company_id=p.company_id
             LEFT JOIN tbl_16_m4_inventory_documents d ON d.id=m.document_id AND d.company_id=m.company_id
             WHERE p.company_id=:company AND w.branch_id IN
               (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))"
             .($branchId!==null?' AND w.branch_id=:branch':'')
             .($range['from']!==null?' AND (m.occurred_at IS NULL OR date(m.occurred_at)>=:from)':'')
             .($range['to']!==null?' AND (m.occurred_at IS NULL OR date(m.occurred_at)<=:to)':'')
             ." ORDER BY m.occurred_at DESC,p.id DESC LIMIT 200"
        );
        $parts->execute($partParams);
        $branches=$this->connection->prepare("SELECT b.id,b.branch_code,b.branch_name FROM tbl_16_m1_branches b WHERE b.company_id=:company AND b.status='ACTIVE' AND b.id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) ORDER BY b.branch_name");
        $branches->execute([':company'=>$context->companyId,':user'=>$context->userId]);
        $assetParams=[':company'=>$context->companyId,':user'=>$context->userId];
        if($branchId!==null)$assetParams[':branch']=$branchId;
        $assets=$this->connection->prepare("SELECT a.id,a.asset_code,a.asset_name,a.asset_type,a.status,b.branch_name FROM tbl_16_m8_assets a JOIN tbl_16_m1_branches b ON b.id=a.branch_id AND b.company_id=a.company_id WHERE a.company_id=:company AND $assetScope ORDER BY b.branch_name,a.asset_name LIMIT 200");
        $assets->execute($assetParams);
        $assetMetrics=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m8_assets a WHERE a.company_id=:company AND $assetScope");
        $assetMetrics->execute($assetParams);$assetTotal=(int)$assetMetrics->fetchColumn();
        $planMetrics=$this->connection->prepare("SELECT COUNT(*) total,SUM(CASE WHEN p.status='ACTIVE' AND p.next_due_at IS NOT NULL AND p.next_due_at<=CURRENT_TIMESTAMP THEN 1 ELSE 0 END) overdue FROM tbl_16_m8_maintenance_plans p JOIN tbl_16_m8_assets a ON a.id=p.asset_id AND a.company_id=p.company_id WHERE p.company_id=:company AND $assetScope$dateScope");
        $planMetrics->execute($params);$planTotals=$planMetrics->fetch(PDO::FETCH_ASSOC);
        $orderWhere="w.company_id=:company AND w.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))".($branchId!==null?' AND w.branch_id=:branch':'').$orderDate;
        $orderMetrics=$this->connection->prepare("SELECT COUNT(*) total,SUM(CASE WHEN w.status IN('DRAFT','PLANNED','IN_PROGRESS','ON_HOLD') THEN 1 ELSE 0 END) open,SUM(CASE WHEN w.work_type='CORRECTIVE' THEN 1 ELSE 0 END) corrective,SUM(CASE WHEN w.scheduled_at IS NOT NULL AND w.scheduled_at<CURRENT_TIMESTAMP AND w.status IN('DRAFT','PLANNED','IN_PROGRESS','ON_HOLD') THEN 1 ELSE 0 END) overdue FROM tbl_16_m8_work_orders w WHERE $orderWhere");
        $orderMetrics->execute($orderParams);$orderTotals=$orderMetrics->fetch(PDO::FETCH_ASSOC);
        $assetRows=$assets->fetchAll(PDO::FETCH_ASSOC);$planRows=$plans->fetchAll(PDO::FETCH_ASSOC);$orderRows=$orders->fetchAll(PDO::FETCH_ASSOC);$partRows=$parts->fetchAll(PDO::FETCH_ASSOC);
        return [
            'filters'=>['branch_id'=>$branchId,'from'=>$range['from'],'to'=>$range['to']],
            'branches'=>$branches->fetchAll(PDO::FETCH_ASSOC),'assets'=>$assetRows,'plans'=>$planRows,'orders'=>$orderRows,'parts'=>$partRows,
            'summary'=>[
                'Activos visibles'=>$assetTotal,'Planes de mantenimiento'=>(int)$planTotals['total'],
                'Planes vencidos'=>(int)$planTotals['overdue'],
                'Órdenes abiertas'=>(int)$orderTotals['open'],
                'Órdenes correctivas'=>(int)$orderTotals['corrective'],
                'Órdenes programadas vencidas'=>(int)$orderTotals['overdue'],
            ],
        ];
    }
    private function reportingContext():CompanyContext
    {if(!$this->tenantContext instanceof CompanyContext)throw new ValidationException('Se requiere el contexto empresarial autenticado.');return $this->tenantContext;}
    private function reportingRange(array $filters):array
    {$range=[];foreach(['from','to'] as $key){$value=trim((string)($filters[$key]??''));if($value!==''&&(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$value)||!checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4))))throw new ValidationException('El rango de fechas no es válido.');$range[$key]=$value!==''?$value:null;}if($range['from']!==null&&$range['to']!==null&&$range['from']>$range['to'])throw new ValidationException('La fecha inicial debe ser anterior a la fecha final.');return $range;}
    private function reportingBranch(array $filters,CompanyContext $context):?int
    {$branch=(int)($filters['branch_id']??0);if($branch<1)return null;$statement=$this->connection->prepare('SELECT 1 FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND branch_id=:branch AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)');$statement->execute([':user'=>$context->userId,':company'=>$context->companyId,':branch'=>$branch]);if($statement->fetchColumn()===false)throw new ValidationException('La sucursal no está disponible para su usuario.');return $branch;}
    public function availableActions(string $entity,array $row):array
    {if($entity==='m8_work_order_tasks')return match((string)$row['status']){'PENDING'=>['start'=>'Iniciar tarea','skip'=>'Omitir tarea'],'IN_PROGRESS'=>['done'=>'Completar tarea','skip'=>'Omitir tarea'],default=>[]};if($entity!=='m8_work_orders')return [];return match((string)$row['status']){'DRAFT'=>['plan'=>'Programar','cancel'=>'Cancelar'],'PLANNED'=>['start'=>'Iniciar','cancel'=>'Cancelar'],'IN_PROGRESS'=>['hold'=>'Pausar','complete'=>'Finalizar'],'ON_HOLD'=>['resume'=>'Reanudar','cancel'=>'Cancelar'],default=>[]};}
    public function performAction(string $entity,int $id,string $action,array $input=[]):void
    {if($entity==='m8_work_order_tasks'){$this->transitionTask($id,$action);return;}if($entity!=='m8_work_orders')throw new ValidationException('La acción no corresponde a esta entidad.');$allowed=['plan'=>['DRAFT','PLANNED'],'start'=>['PLANNED','IN_PROGRESS'],'hold'=>['IN_PROGRESS','ON_HOLD'],'resume'=>['ON_HOLD','IN_PROGRESS'],'complete'=>['IN_PROGRESS','COMPLETED'],'cancel'=>[['DRAFT','PLANNED','ON_HOLD'],'CANCELLED']];if(!isset($allowed[$action]))throw new ValidationException('Transición de orden no disponible.');$this->connection->beginTransaction();try{$sql='SELECT * FROM tbl_16_m8_work_orders WHERE id=:id';$params=[':id'=>$id];if($this->tenantContext!==null){$sql.=' AND company_id=:company';$params[':company']=$this->tenantContext->companyId;}$s=$this->connection->prepare($sql);$s->execute($params);$order=$s->fetch(PDO::FETCH_ASSOC);if(!is_array($order))throw new ValidationException('La orden no existe en la empresa activa.');[$from,$to]=$allowed[$action];if(!in_array($order['status'],(array)$from,true))throw new ValidationException('La orden no admite esa transición desde su estado actual.');if($action==='complete'){$tasks=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m8_work_order_tasks WHERE work_order_id=:id AND company_id=:company AND status NOT IN('DONE','SKIPPED')");$tasks->execute([':id'=>$id,':company'=>$order['company_id']]);if((int)$tasks->fetchColumn()>0)throw new ValidationException('Complete o descarte todas las tareas antes de cerrar la orden.');}
        $set='status=:status,updated_at=CURRENT_TIMESTAMP';if($action==='start'||$action==='resume')$set.=',started_at=COALESCE(started_at,CURRENT_TIMESTAMP)';if($action==='complete')$set.=',completed_at=CURRENT_TIMESTAMP';$u=$this->connection->prepare('UPDATE tbl_16_m8_work_orders SET '.$set.' WHERE id=:id AND company_id=:company AND status=:current');$u->execute([':status'=>$to,':id'=>$id,':company'=>$order['company_id'],':current'=>$order['status']]);if($u->rowCount()!==1)throw new ValidationException('La orden cambió mientras se procesaba.');$this->connection->commit();}catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}}
    private function transitionTask(int $id,string $action):void{$map=['start'=>['PENDING','IN_PROGRESS'],'done'=>['IN_PROGRESS','DONE'],'skip'=>[['PENDING','IN_PROGRESS'],'SKIPPED']];if(!isset($map[$action]))throw new ValidationException('Transición de tarea no disponible.');[$from,$to]=$map[$action];$sql='SELECT status FROM tbl_16_m8_work_order_tasks WHERE id=:id';$params=[':id'=>$id];if($this->tenantContext!==null){$sql.=' AND company_id=:company';$params[':company']=$this->tenantContext->companyId;}$s=$this->connection->prepare($sql);$s->execute($params);$status=$s->fetchColumn();if($status===false||!in_array($status,(array)$from,true))throw new ValidationException('La tarea no admite esa transición.');$set="status=:to";if($action==='start')$set.=',started_at=CURRENT_TIMESTAMP';if($action==='done')$set.=',completed_at=CURRENT_TIMESTAMP';$u=$this->connection->prepare('UPDATE tbl_16_m8_work_order_tasks SET '.$set.' WHERE id=:id AND status=:from');$u->execute([':to'=>$to,':id'=>$id,':from'=>$status]);if($u->rowCount()!==1)throw new ValidationException('La tarea cambió mientras se procesaba.');}
    public function consumePart(int $workOrderId,int $productId,string $quantity,?int $actorId=null):int
    {if($this->inventory===null)throw new ValidationException('La salida de repuestos requiere el servicio de inventario M04.');if(!preg_match('/^\d+(?:\.\d{1,6})?$/',$quantity)||bccomp($quantity,'0',6)<=0)throw new ValidationException('La cantidad debe ser positiva y tener hasta seis decimales.');$this->connection->beginTransaction();try{$q=$this->connection->prepare("SELECT w.*,a.warehouse_location_id FROM tbl_16_m8_work_orders w JOIN tbl_16_m8_assets a ON a.id=w.asset_id AND a.company_id=w.company_id WHERE w.id=:id AND w.company_id=:company AND w.status='IN_PROGRESS'");$q->execute([':id'=>$workOrderId,':company'=>$this->tenantContext?->companyId??0]);$order=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($order))throw new ValidationException('La orden debe estar en curso y pertenecer a la empresa activa.');$existing=$this->connection->prepare('SELECT 1 FROM rel_16_m8_work_order_parts WHERE work_order_id=:order AND company_id=:company AND product_id=:product LIMIT 1');$existing->execute([':order'=>$workOrderId,':company'=>$order['company_id'],':product'=>$productId]);if($existing->fetchColumn()!==false)throw new ValidationException('Este repuesto ya fue descontado para la orden; registre la cantidad total en una sola operación.');if($order['warehouse_location_id']===null)throw new ValidationException('El activo no tiene ubicación de almacén; no se puede determinar el almacén de salida.');$warehouse=$this->connection->prepare('SELECT warehouse_id FROM tbl_16_m4_warehouse_locations WHERE id=:location');$warehouse->execute([':location'=>$order['warehouse_location_id']]);$warehouseId=$warehouse->fetchColumn();if($warehouseId===false)throw new ValidationException('La ubicación de almacén del activo no existe.');$product=$this->connection->prepare('SELECT base_unit_id FROM tbl_16_m4_products WHERE id=:product AND company_id=:company AND status=\'ACTIVE\'');$product->execute([':product'=>$productId,':company'=>$order['company_id']]);$unitId=$product->fetchColumn();if($unitId===false)throw new ValidationException('El repuesto no pertenece a la empresa o no está activo.');$number='WO-'.$workOrderId.'-'.bin2hex(random_bytes(5));$doc=$this->connection->prepare("INSERT INTO tbl_16_m4_inventory_documents(company_id,branch_id,document_type,document_number,document_date,source_warehouse_id,created_by_user_id,notes) VALUES(:company,:branch,'ISSUE',:number,date('now'),:warehouse,:actor,:notes)");$doc->execute([':company'=>$order['company_id'],':branch'=>$order['branch_id'],':number'=>$number,':warehouse'=>(int)$warehouseId,':actor'=>$this->currentActorId(),':notes'=>'Repuesto orden '.$order['work_order_number']]);$docId=(int)$this->connection->lastInsertId();$line=$this->connection->prepare('INSERT INTO tbl_16_m4_inventory_document_lines(document_id,company_id,line_number,product_id,unit_id,quantity,notes) VALUES(:doc,:company,1,:product,:unit,:quantity,:notes)');$line->execute([':doc'=>$docId,':company'=>$order['company_id'],':product'=>$productId,':unit'=>(int)$unitId,':quantity'=>$quantity,':notes'=>'Consumo mantenimiento '.$order['work_order_number']]);$lineId=(int)$this->connection->lastInsertId();$this->inventory->setTenantContext($this->tenantContext);$this->inventory->postDocument($docId,(int)$order['warehouse_location_id']);$movement=$this->connection->prepare('SELECT id,unit_cost_minor FROM tbl_16_m4_inventory_movements WHERE document_line_id=:line AND company_id=:company');$movement->execute([':line'=>$lineId,':company'=>$order['company_id']]);$move=$movement->fetch(PDO::FETCH_ASSOC);if(!is_array($move))throw new ValidationException('M04 no generó el movimiento de inventario esperado.');$part=$this->connection->prepare('INSERT INTO rel_16_m8_work_order_parts(work_order_id,company_id,product_id,inventory_movement_id,quantity,unit_cost_minor) VALUES(:order,:company,:product,:movement,:quantity,:cost)');$part->execute([':order'=>$workOrderId,':company'=>$order['company_id'],':product'=>$productId,':movement'=>$move['id'],':quantity'=>$quantity,':cost'=>$move['unit_cost_minor']]);$this->connection->commit();return (int)$move['id'];}catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}}
}
