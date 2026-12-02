<?php
declare(strict_types=1);
namespace App\Modules\M11_Purchasing\Services;
use App\Core\Support\TenantEntityService;
use App\Modules\M11_Purchasing\Models\ModuleCatalog;
use App\Modules\M11_Purchasing\Repositories\ModuleRepository;
use App\Core\Support\ValidationException;
use App\Modules\M04_Inventory\Services\InventoryService;
use PDO;
use Throwable;
use App\Modules\M06_Audit\Services\AuditPublisher;
use App\Modules\M05_UserAccess\Services\AuthService;

final class PurchasingService extends TenantEntityService
{
    public function __construct(PDO $db,?AuditPublisher $audit=null,?AuthService $auth=null,private readonly ?InventoryService $inventory=null){$catalog=ModuleCatalog::load();parent::__construct($db,$catalog,new ModuleRepository($db,$catalog),$audit,$auth);}
    protected function prepareDomainValues(string $entity,array &$v,?int $id):void
    {
        parent::prepareDomainValues($entity,$v,$id);$company=$this->tenantContext?->companyId??(int)($v['company_id']??0);$actor=$this->tenantContext?->userId??$this->currentActorId();
        if($entity==='m11_purchase_requests'&&$id===null&&$actor)$v['requested_by_user_id']=$actor;
        if($entity==='m11_purchase_orders'&&$id===null&&$actor)$v['created_by_user_id']=$actor;
        if($entity==='m11_goods_receipts'&&$id===null&&$actor)$v['received_by_user_id']=$actor;
        $parent=match($entity){'m11_purchase_request_lines'=>['tbl_16_m11_purchase_requests','purchase_request_id'],'m11_purchase_order_lines'=>['tbl_16_m11_purchase_orders','purchase_order_id'],'m11_goods_receipt_lines'=>['tbl_16_m11_goods_receipts','goods_receipt_id'],default=>null};
        if($parent){[$table,$field]=$parent;$q=$this->connection->prepare("SELECT status FROM $table WHERE id=:id AND company_id=:c");$q->execute([':id'=>(int)$v[$field],':c'=>$company]);$status=$q->fetchColumn();if($status===false||$status!=='DRAFT')throw new ValidationException('Solo se editan líneas mientras el documento está en borrador.');}
        if($entity==='m11_purchase_orders'&&$v['purchase_request_id']!==null){$q=$this->connection->prepare("SELECT status,branch_id FROM tbl_16_m11_purchase_requests WHERE id=:id AND company_id=:c");$q->execute([':id'=>(int)$v['purchase_request_id'],':c'=>$company]);$r=$q->fetch(PDO::FETCH_ASSOC);if(!$r||$r['status']!=='APPROVED'||(int)$r['branch_id']!==(int)$v['branch_id'])throw new ValidationException('La solicitud debe estar aprobada y ser de la misma sucursal.');}
        if($entity==='m11_purchase_order_lines'){$q=$this->connection->prepare('SELECT status,supplier_id FROM tbl_16_m11_purchase_orders WHERE id=:id AND company_id=:c');$q->execute([':id'=>(int)$v['purchase_order_id'],':c'=>$company]);$po=$q->fetch(PDO::FETCH_ASSOC);$p=$this->connection->prepare('SELECT base_unit_id FROM tbl_16_m4_products WHERE id=:p AND company_id=:c AND status=\'ACTIVE\'');$p->execute([':p'=>(int)$v['product_id'],':c'=>$company]);if(!$po||$po['status']!=='DRAFT'||(int)$p->fetchColumn()!==(int)$v['unit_id'])throw new ValidationException('Orden no editable, producto inactivo o unidad distinta de la unidad base.');}
        if($entity==='m11_purchase_request_lines'){$q=$this->connection->prepare('SELECT base_unit_id FROM tbl_16_m4_products WHERE id=:p AND company_id=:c AND status=\'ACTIVE\'');$q->execute([':p'=>(int)$v['product_id'],':c'=>$company]);if((int)$q->fetchColumn()!==(int)$v['unit_id'])throw new ValidationException('La solicitud debe usar la unidad base del producto.');}
        if($entity==='m11_goods_receipts'){$q=$this->connection->prepare('SELECT branch_id,status FROM tbl_16_m11_purchase_orders WHERE id=:id AND company_id=:c');$q->execute([':id'=>(int)$v['purchase_order_id'],':c'=>$company]);$po=$q->fetch(PDO::FETCH_ASSOC);if(!$po||!in_array($po['status'],['ISSUED','PARTIALLY_RECEIVED'],true)||(int)$po['branch_id']!==(int)$v['branch_id'])throw new ValidationException('La orden no admite recepción o no pertenece a la sucursal indicada.');$q=$this->connection->prepare('SELECT branch_id FROM tbl_16_m4_warehouses WHERE id=:id AND company_id=:c AND status=\'ACTIVE\'');$q->execute([':id'=>(int)$v['warehouse_id'],':c'=>$company]);if((int)$q->fetchColumn()!==(int)$v['branch_id'])throw new ValidationException('El almacén de recepción debe ser activo y pertenecer a la sucursal.');}
        if($entity==='m11_goods_receipt_lines'){$q=$this->connection->prepare('SELECT g.purchase_order_id,g.status,ol.product_id,ol.unit_id,ol.quantity,ol.unit_price_minor FROM tbl_16_m11_goods_receipts g JOIN tbl_16_m11_purchase_order_lines ol ON ol.id=:line AND ol.purchase_order_id=g.purchase_order_id WHERE g.id=:receipt AND g.company_id=:c');$q->execute([':line'=>(int)$v['purchase_order_line_id'],':receipt'=>(int)$v['goods_receipt_id'],':c'=>$company]);$po=$q->fetch(PDO::FETCH_ASSOC);if(!$po||$po['status']!=='DRAFT'||(int)$po['product_id']!==(int)$v['product_id'])throw new ValidationException('La línea de recepción debe referir una línea de la misma orden y producto.');$sum=bcadd((string)$v['accepted_quantity'],(string)$v['rejected_quantity'],6);if(bccomp($sum,(string)$v['received_quantity'],6)!==0||bccomp((string)$v['received_quantity'],'0',6)<=0)throw new ValidationException('La cantidad recibida debe ser positiva e igual a aceptada más rechazada.');if($v['unit_cost_minor']===null)$v['unit_cost_minor']=(int)$po['unit_price_minor'];}
    }
    protected function validateDomainValues(string $entity,array $v,?int $id):void{if(in_array($entity,['m11_purchase_request_lines','m11_purchase_order_lines','m11_goods_receipt_lines'],true)){foreach(['quantity','received_quantity','accepted_quantity','rejected_quantity'] as $f)if(isset($v[$f])&&$v[$f]!==null&&!preg_match('/^\d+(?:\.\d{1,6})?$/',(string)$v[$f]))throw new ValidationException('Cantidad inválida (máximo seis decimales).');}}
    public function analyticsData(array $filters=[]):array
    {
        $context=$this->tenantContext;
        if($context===null)throw new ValidationException('Se requiere el contexto empresarial autenticado.');
        $from=$this->validatedDate($filters,'from');$to=$this->validatedDate($filters,'to');
        if($from!==null&&$to!==null&&$from>$to)throw new ValidationException('La fecha inicial debe ser anterior a la fecha final.');
        $branchId=(int)($filters['branch_id']??0);
        if($branchId>0){$access=$this->connection->prepare('SELECT 1 FROM rel_16_m5_user_branch_access WHERE user_id=:u AND company_id=:c AND branch_id=:b AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)');$access->execute([':u'=>$context->userId,':c'=>$context->companyId,':b'=>$branchId]);if($access->fetchColumn()===false)throw new ValidationException('La sucursal no está disponible para su usuario.');}
        $branchSql='branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        $branchSql.=$branchId>0?' AND branch_id=:branch':'';
        $params=[':company'=>$context->companyId,':user'=>$context->userId];
        if($branchId>0)$params[':branch']=$branchId;
        $query=trim((string)($filters['q']??''));
        $dateSql=($from!==null?' AND po.order_date>=:from':'').($to!==null?' AND po.order_date<:to_exclusive':'');
        if($from!==null)$params[':from']=$from;
        if($to!==null)$params[':to_exclusive']=date('Y-m-d',strtotime($to.' +1 day'));
        $status=trim((string)($filters['status']??''));
        $allowedStatuses=['DRAFT','ISSUED','PARTIALLY_RECEIVED','CLOSED','CANCELLED'];
        if($status!==''&&!in_array($status,$allowedStatuses,true))throw new ValidationException('El estado de compra no es válido.');
        $statusSql=$status!==''?' AND po.status=:status':'';
        if($status!=='')$params[':status']=$status;

        $orders=$this->connection->prepare(
            "SELECT po.id,po.order_number,po.order_date,po.status,po.currency_code,
                    s.id supplier_id,s.supplier_name,b.branch_name,
                    COALESCE(SUM(CAST(ol.quantity AS REAL)*ol.unit_price_minor),0) total_minor,
                    COUNT(DISTINCT ol.id) line_count
             FROM tbl_16_m11_purchase_orders po
             JOIN tbl_16_m11_suppliers s ON s.id=po.supplier_id AND s.company_id=po.company_id
             JOIN tbl_16_m1_branches b ON b.id=po.branch_id AND b.company_id=po.company_id
             LEFT JOIN tbl_16_m11_purchase_order_lines ol ON ol.purchase_order_id=po.id AND ol.company_id=po.company_id
             WHERE po.company_id=:company AND po.$branchSql$dateSql$statusSql
               AND (:query='' OR po.order_number LIKE :like_query OR s.supplier_name LIKE :like_query)
             GROUP BY po.id ORDER BY po.order_date DESC,po.id DESC LIMIT 50",
        );
        $orderParams=$params+[':query'=>$query,':like_query'=>'%'.$query.'%'];
        $orders->execute($orderParams);

        $supplierQuery=$this->connection->prepare(
            "SELECT s.id,s.supplier_code,s.supplier_name,s.tax_id,s.email,s.phone,s.status,
                    COUNT(DISTINCT po.id) order_count,MAX(po.order_date) last_order
             FROM tbl_16_m11_suppliers s
             LEFT JOIN tbl_16_m11_purchase_orders po ON po.supplier_id=s.id AND po.company_id=s.company_id
               AND po.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
               AND (:branch=0 OR po.branch_id=:branch)
               AND (:from IS NULL OR po.order_date>=:from)
               AND (:to IS NULL OR po.order_date<:to_exclusive)
             WHERE s.company_id=:company AND (:query='' OR s.supplier_code LIKE :like_query OR s.supplier_name LIKE :like_query OR s.email LIKE :like_query)
             GROUP BY s.id ORDER BY order_count DESC,s.supplier_name COLLATE NOCASE LIMIT 30",
        );
        $supplierQuery->execute([
            ':company'=>$context->companyId,':user'=>$context->userId,':branch'=>$branchId,
            ':from'=>$from,':to_exclusive'=>$to!==null?date('Y-m-d',strtotime($to.' +1 day')):null,
            ':query'=>$query,':like_query'=>'%'.$query.'%',
        ]);

        $receiptParams=$params+[':query'=>$query,':like_query'=>'%'.$query.'%'];
        unset($receiptParams[':status']);
        $receiptStatus=trim((string)($filters['receipt_status']??''));
        if($receiptStatus!==''&&!in_array($receiptStatus,['DRAFT','POSTED','CANCELLED'],true))throw new ValidationException('El estado de recepción no es válido.');
        $receiptStatusSql=$receiptStatus!==''?' AND r.status=:receipt_status':'';
        if($receiptStatus!=='')$receiptParams[':receipt_status']=$receiptStatus;
        $receipts=$this->connection->prepare(
            "SELECT r.id,r.receipt_number,r.receipt_date,r.status,r.inventory_document_id,
                    po.id order_id,po.order_number,s.id supplier_id,s.supplier_name,w.warehouse_name,b.branch_name,
                    COALESCE(SUM(CAST(rl.accepted_quantity AS REAL)),0) accepted_quantity,
                    COALESCE(SUM(CAST(rl.rejected_quantity AS REAL)),0) rejected_quantity
             FROM tbl_16_m11_goods_receipts r
             JOIN tbl_16_m11_purchase_orders po ON po.id=r.purchase_order_id AND po.company_id=r.company_id
             JOIN tbl_16_m11_suppliers s ON s.id=po.supplier_id AND s.company_id=po.company_id
             JOIN tbl_16_m4_warehouses w ON w.id=r.warehouse_id AND w.company_id=r.company_id
             JOIN tbl_16_m1_branches b ON b.id=r.branch_id AND b.company_id=r.company_id
             LEFT JOIN tbl_16_m11_goods_receipt_lines rl ON rl.goods_receipt_id=r.id AND rl.company_id=r.company_id
             WHERE r.company_id=:company AND r.branch_id IN
               (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
               AND (:branch=0 OR r.branch_id=:branch)
               AND (:from IS NULL OR r.receipt_date>=:from)
               AND (:to IS NULL OR r.receipt_date<:to_exclusive)
               AND (:query='' OR r.receipt_number LIKE :like_query OR po.order_number LIKE :like_query OR s.supplier_name LIKE :like_query)
               $receiptStatusSql
             GROUP BY r.id ORDER BY r.receipt_date DESC,r.id DESC LIMIT 50",
        );
        $receipts->execute($receiptParams);

        $periodParams=[':company'=>$context->companyId,':user'=>$context->userId];
        $periodSql='';
        if($from!==null){$periodSql.=' AND po.order_date>=:from';$periodParams[':from']=$from;}
        if($to!==null){$periodSql.=' AND po.order_date<:to_exclusive';$periodParams[':to_exclusive']=date('Y-m-d',strtotime($to.' +1 day'));}
        if($branchId>0){$periodSql.=' AND po.branch_id=:branch';$periodParams[':branch']=$branchId;}
        $period=$this->connection->prepare(
            "SELECT substr(po.order_date,1,7) period,po.currency_code,
                    COUNT(DISTINCT po.id) order_count,
                    COALESCE(SUM(CAST(ol.quantity AS REAL)*ol.unit_price_minor),0) total_minor
             FROM tbl_16_m11_purchase_orders po
             LEFT JOIN tbl_16_m11_purchase_order_lines ol ON ol.purchase_order_id=po.id AND ol.company_id=po.company_id
             WHERE po.company_id=:company AND po.branch_id IN
               (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
               AND po.status<>'CANCELLED' $periodSql
             GROUP BY period,po.currency_code ORDER BY period DESC,po.currency_code LIMIT 24",
        );
        $period->execute($periodParams);

        $topParams=[':company'=>$context->companyId,':user'=>$context->userId];
        $topSql='';
        if($from!==null){$topSql.=' AND po.order_date>=:from';$topParams[':from']=$from;}
        if($to!==null){$topSql.=' AND po.order_date<:to_exclusive';$topParams[':to_exclusive']=date('Y-m-d',strtotime($to.' +1 day'));}
        if($branchId>0){$topSql.=' AND po.branch_id=:branch';$topParams[':branch']=$branchId;}
        $top=$this->connection->prepare(
            "SELECT s.id,s.supplier_name,po.currency_code,COUNT(DISTINCT po.id) order_count,
                    COALESCE(SUM(CAST(ol.quantity AS REAL)*ol.unit_price_minor),0) total_minor
             FROM tbl_16_m11_purchase_orders po
             JOIN tbl_16_m11_suppliers s ON s.id=po.supplier_id AND s.company_id=po.company_id
             LEFT JOIN tbl_16_m11_purchase_order_lines ol ON ol.purchase_order_id=po.id AND ol.company_id=po.company_id
             WHERE po.company_id=:company AND po.status<>'CANCELLED' AND po.branch_id IN
               (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
               $topSql
             GROUP BY s.id,po.currency_code ORDER BY total_minor DESC,order_count DESC LIMIT 10",
        );
        $top->execute($topParams);
        $productParams=$params+[':query'=>$query,':like_query'=>'%'.$query.'%'];
        $products=$this->connection->prepare(
            "SELECT p.id,p.sku,p.product_name,po.currency_code,
                    SUM(CAST(l.quantity AS REAL)) quantity_purchased,
                    COUNT(DISTINCT po.id) order_count,MAX(po.order_date) last_purchase
             FROM tbl_16_m11_purchase_order_lines l
             JOIN tbl_16_m11_purchase_orders po ON po.id=l.purchase_order_id AND po.company_id=l.company_id
             JOIN tbl_16_m4_products p ON p.id=l.product_id AND p.company_id=l.company_id
             WHERE po.company_id=:company AND po.$branchSql$dateSql$statusSql
               AND po.status<>'CANCELLED'
               AND (:query='' OR p.sku LIKE :like_query OR p.product_name LIKE :like_query)
             GROUP BY p.id,po.currency_code ORDER BY quantity_purchased DESC,p.product_name COLLATE NOCASE LIMIT 30",
        );
        $products->execute($productParams);
        $branchList=$this->reportingBranches($context);
        $metrics=$this->reportingMetrics($context,$branchId,$from,$to);
        $detail=null;
        $supplierId=(int)($filters['supplier_id']??0);
        if($supplierId>0)$detail=$this->supplierProfile($supplierId,$context);
        $productId=(int)($filters['product_id']??0);
        if($productId>0)$detail=$this->productPurchases($productId,$context);
        return [
            'filters'=>['q'=>$query,'from'=>$from,'to'=>$to,'branch_id'=>$branchId,'status'=>$status,'receipt_status'=>$receiptStatus],
            'branches'=>$branchList,'summary'=>$metrics,'orders'=>$orders->fetchAll(PDO::FETCH_ASSOC),
            'suppliers'=>$supplierQuery->fetchAll(PDO::FETCH_ASSOC),'receipts'=>$receipts->fetchAll(PDO::FETCH_ASSOC),
            'periods'=>$period->fetchAll(PDO::FETCH_ASSOC),'top_suppliers'=>$top->fetchAll(PDO::FETCH_ASSOC),
            'products'=>$products->fetchAll(PDO::FETCH_ASSOC),
            'detail'=>$detail,
        ];
    }

    private function reportingMetrics(object $context,int $branchId,?string $from,?string $to):array
    {
        $scope="company_id=:company AND branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))";
        $extra=$branchId>0?' AND branch_id=:branch':'';
        $params=[':company'=>$context->companyId,':user'=>$context->userId];
        if($branchId>0)$params[':branch']=$branchId;
        $date=$from!==null?' AND created_at>=:from':'';
        if($from!==null)$params[':from']=$from;
        if($to!==null){$date.=' AND created_at<:to';$params[':to']=date('Y-m-d',strtotime($to.' +1 day'));}
        $result=[];
        foreach([
            'Solicitudes'=>["SELECT COUNT(*) FROM tbl_16_m11_purchase_requests WHERE $scope$extra$date",$params],
            'Órdenes'=>["SELECT COUNT(*) FROM tbl_16_m11_purchase_orders WHERE $scope$extra".str_replace('created_at','order_date',$date),$params],
            'Recepciones pendientes'=>["SELECT COUNT(*) FROM tbl_16_m11_goods_receipts WHERE $scope$extra AND status='DRAFT'".str_replace('created_at','receipt_date',$date),$params],
            'Proveedores activos'=>["SELECT COUNT(*) FROM tbl_16_m11_suppliers WHERE company_id=:company AND status='ACTIVE'",[':company'=>$context->companyId]],
        ] as $label=>[$sql,$bindings]){
            $query=$this->connection->prepare($sql);$query->execute($bindings);$result[$label]=(int)$query->fetchColumn();
        }
        return $result;
    }

    private function reportingBranches(object $context):array
    {
        $statement=$this->connection->prepare("SELECT b.id,b.branch_code,b.branch_name FROM tbl_16_m1_branches b
            WHERE b.company_id=:company AND b.status='ACTIVE' AND b.id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
            ORDER BY b.branch_name");
        $statement->execute([':company'=>$context->companyId,':user'=>$context->userId]);return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function supplierProfile(int $supplierId,object $context):array
    {
        $supplier=$this->connection->prepare('SELECT * FROM tbl_16_m11_suppliers WHERE id=:id AND company_id=:company');
        $supplier->execute([':id'=>$supplierId,':company'=>$context->companyId]);$row=$supplier->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))throw new ValidationException('El proveedor no existe en la empresa activa.');
        $orders=$this->connection->prepare("SELECT po.id,po.order_number,po.order_date,po.status,po.currency_code,b.branch_name,
            COALESCE(SUM(CAST(l.quantity AS REAL)*l.unit_price_minor),0) total_minor
            FROM tbl_16_m11_purchase_orders po
            JOIN tbl_16_m1_branches b ON b.id=po.branch_id AND b.company_id=po.company_id
            LEFT JOIN tbl_16_m11_purchase_order_lines l ON l.purchase_order_id=po.id AND l.company_id=po.company_id
            WHERE po.company_id=:company AND po.supplier_id=:supplier AND po.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
            GROUP BY po.id ORDER BY po.order_date DESC,po.id DESC LIMIT 50");
        $orders->execute([':company'=>$context->companyId,':supplier'=>$supplierId,':user'=>$context->userId]);
        $products=$this->connection->prepare("SELECT p.id,p.sku,p.product_name,sp.supplier_sku,sp.lead_time_days,sp.min_order_quantity
            FROM rel_16_m11_supplier_products sp
            JOIN tbl_16_m4_products p ON p.id=sp.product_id AND p.company_id=sp.company_id
            WHERE sp.company_id=:company AND sp.supplier_id=:supplier ORDER BY p.product_name");
        $products->execute([':company'=>$context->companyId,':supplier'=>$supplierId]);
        return ['type'=>'supplier','supplier'=>$row,'orders'=>$orders->fetchAll(PDO::FETCH_ASSOC),'products'=>$products->fetchAll(PDO::FETCH_ASSOC)];
    }

    private function productPurchases(int $productId,object $context):array
    {
        $product=$this->connection->prepare('SELECT id,sku,product_name FROM tbl_16_m4_products WHERE id=:id AND company_id=:company');
        $product->execute([':id'=>$productId,':company'=>$context->companyId]);$row=$product->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))throw new ValidationException('El producto no existe en la empresa activa.');
        $prices=$this->connection->prepare("SELECT po.id,po.order_number,po.order_date,po.status,po.currency_code,s.id supplier_id,s.supplier_name,
            l.quantity,l.unit_price_minor,b.branch_name
            FROM tbl_16_m11_purchase_order_lines l
            JOIN tbl_16_m11_purchase_orders po ON po.id=l.purchase_order_id AND po.company_id=l.company_id
            JOIN tbl_16_m11_suppliers s ON s.id=po.supplier_id AND s.company_id=po.company_id
            JOIN tbl_16_m1_branches b ON b.id=po.branch_id AND b.company_id=po.company_id
            WHERE l.company_id=:company AND l.product_id=:product AND po.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
            ORDER BY po.order_date DESC,po.id DESC LIMIT 50");
        $prices->execute([':company'=>$context->companyId,':product'=>$productId,':user'=>$context->userId]);
        return ['type'=>'product','product'=>$row,'prices'=>$prices->fetchAll(PDO::FETCH_ASSOC)];
    }

    private function validatedDate(array $filters,string $key):?string
    {
        $value=trim((string)($filters[$key]??''));
        if($value==='' )return null;
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$value)||!checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4)))throw new ValidationException('El rango de fechas no es válido.');
        return $value;
    }
    public function availableActions(string $entity,array $row):array{return match($entity){'m11_purchase_requests'=>match($row['status']){'DRAFT'=>['submit'=>'Enviar a aprobación'],'SUBMITTED'=>['approve'=>'Aprobar','reject'=>'Rechazar'],'APPROVED'=>['create_order'=>'Generar orden de compra'],default=>[]},'m11_purchase_orders'=>match($row['status']){'DRAFT'=>['issue'=>'Emitir orden','cancel'=>'Cancelar orden'],'ISSUED','PARTIALLY_RECEIVED'=>['cancel'=>'Cancelar orden'],default=>[]},'m11_goods_receipts'=>($row['status']==='DRAFT'?['post_receipt'=>'Registrar recepción en inventario']:[]),default=>[]};}
    public function domainActionFields(string $entity,array $row,string $action):array{return $action==='create_order'?[['name'=>'supplier_id','label'=>'Proveedor','type'=>'select','options'=>$this->supplierOptions()],['name'=>'order_number','label'=>'Número de orden','type'=>'text'],['name'=>'currency_code','label'=>'Moneda ISO','type'=>'text']]:[];}
    public function performAction(string $entity, int $id, string $action, array $input = []): void
    {
        if ($entity === 'm11_purchase_requests' && $action === 'create_order') {
            $orderNumber = trim((string)($input['order_number'] ?? ''));
            if ($orderNumber === '') {
                throw new ValidationException('El número de orden es obligatorio.');
            }
            $this->createOrderFromRequest($id, (int)($input['supplier_id'] ?? 0), $orderNumber, (string)($input['currency_code'] ?? 'PEN'));
            return;
        }
        if ($entity === 'm11_goods_receipts' && $action === 'post_receipt') {
            $this->postReceipt($id);
            return;
        }

        $map = [
            'm11_purchase_requests' => [
                'submit' => ['DRAFT', 'SUBMITTED'],
                'approve' => ['SUBMITTED', 'APPROVED'],
                'reject' => ['SUBMITTED', 'REJECTED'],
            ],
            'm11_purchase_orders' => [
                'issue' => ['DRAFT', 'ISSUED'],
                'cancel' => [['DRAFT', 'ISSUED', 'PARTIALLY_RECEIVED'], 'CANCELLED'],
            ],
        ];
        if (!isset($map[$entity][$action])) {
            throw new ValidationException('La acción de compras no está disponible.');
        }
        [$from, $to] = $map[$entity][$action];
        $table = $entity === 'm11_purchase_requests' ? 'tbl_16_m11_purchase_requests' : 'tbl_16_m11_purchase_orders';
        $company = $this->company();
        $user = $this->tenantContext?->userId ?? 0;
        $fromValues = (array)$from;
        $fromSql = implode(',', array_map(static fn(string $value): string => "'" . $value . "'", $fromValues));

        $this->connection->beginTransaction();
        try {
            $current = $this->connection->prepare(
                "SELECT status,branch_id FROM $table
                 WHERE id=:id AND company_id=:company
                   AND branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access
                     WHERE user_id=:user AND company_id=:access_company
                       AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))",
            );
            $current->execute([':id'=>$id, ':company'=>$company, ':user'=>$user, ':access_company'=>$company]);
            $row = $current->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || !in_array((string)$row['status'], $fromValues, true)) {
                throw new ValidationException('El documento no existe, no pertenece a una sucursal autorizada o no admite esta transición.');
            }

            if ($entity === 'm11_purchase_requests' && $action === 'submit') {
                $lines = $this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m11_purchase_request_lines WHERE purchase_request_id=:id AND company_id=:company');
                $lines->execute([':id'=>$id, ':company'=>$company]);
                if ((int)$lines->fetchColumn() < 1) throw new ValidationException('Agregue líneas antes de enviar la solicitud.');
            }
            if ($entity === 'm11_purchase_orders' && $action === 'issue') {
                $lines = $this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m11_purchase_order_lines WHERE purchase_order_id=:id AND company_id=:company');
                $lines->execute([':id'=>$id, ':company'=>$company]);
                if ((int)$lines->fetchColumn() < 1) throw new ValidationException('Agregue líneas antes de emitir la orden.');
            }

            $update = $this->connection->prepare(
                "UPDATE $table SET status=:next_status,updated_at=CURRENT_TIMESTAMP
                 WHERE id=:id AND company_id=:company AND branch_id=:branch_id AND status IN ($fromSql)
                   AND branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access
                     WHERE user_id=:user AND company_id=:access_company
                       AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))",
            );
            $update->execute([
                ':next_status'=>$to, ':id'=>$id, ':company'=>$company, ':branch_id'=>(int)$row['branch_id'],
                ':user'=>$user, ':access_company'=>$company,
            ]);
            if ($update->rowCount() !== 1) throw new ValidationException('El documento cambió durante la operación.');
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }
    }

    public function createOrderFromRequest(int $requestId, int $supplierId, string $orderNumber, string $currency = 'PEN'): int
    {
        $company = $this->company();
        $user = $this->tenantContext?->userId ?? 0;
        $orderNumber = trim($orderNumber);
        $currency = strtoupper(trim($currency));
        if ($orderNumber === '' || strlen($orderNumber) > 80) throw new ValidationException('El número de orden no es válido.');
        if (!preg_match('/^[A-Z]{3}$/', $currency)) throw new ValidationException('La moneda debe ser un código ISO de tres letras.');

        $this->connection->beginTransaction();
        try {
            $requestQuery = $this->connection->prepare(
                "SELECT * FROM tbl_16_m11_purchase_requests
                 WHERE id=:id AND company_id=:company AND status='APPROVED'
                   AND branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access
                     WHERE user_id=:user AND company_id=:access_company
                       AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))",
            );
            $requestQuery->execute([':id'=>$requestId, ':company'=>$company, ':user'=>$user, ':access_company'=>$company]);
            $request = $requestQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($request)) throw new ValidationException('La solicitud no está aprobada o no pertenece a una sucursal autorizada.');

            $supplierQuery = $this->connection->prepare("SELECT 1 FROM tbl_16_m11_suppliers WHERE id=:supplier AND company_id=:company AND status='ACTIVE'");
            $supplierQuery->execute([':supplier'=>$supplierId, ':company'=>$company]);
            if (!$supplierQuery->fetchColumn()) throw new ValidationException('El proveedor no está disponible en la empresa.');

            $linesQuery = $this->connection->prepare(
                "SELECT l.*,p.supplier_id FROM tbl_16_m11_purchase_request_lines l
                 JOIN rel_16_m11_supplier_products p ON p.product_id=l.product_id AND p.company_id=l.company_id
                   AND p.supplier_id=:supplier AND p.status='ACTIVE'
                 WHERE l.purchase_request_id=:request AND l.company_id=:company ORDER BY l.line_number",
            );
            $linesQuery->execute([':supplier'=>$supplierId, ':request'=>$requestId, ':company'=>$company]);
            $items = $linesQuery->fetchAll(PDO::FETCH_ASSOC);
            $count = $this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m11_purchase_request_lines WHERE purchase_request_id=:request AND company_id=:company');
            $count->execute([':request'=>$requestId, ':company'=>$company]);
            if ($items === [] || (int)$count->fetchColumn() !== count($items)) {
                throw new ValidationException('El proveedor no abastece todos los productos de la solicitud.');
            }
            foreach ($items as $line) {
                if ($line['requested_unit_price_minor'] === null) throw new ValidationException('Complete los precios unitarios antes de generar la orden.');
            }

            $insert = $this->connection->prepare(
                'INSERT INTO tbl_16_m11_purchase_orders(company_id,branch_id,supplier_id,purchase_request_id,order_number,order_date,currency_code,created_by_user_id) VALUES(:company,:branch,:supplier,:request,:number,:date,:currency,:actor)',
            );
            $insert->execute([
                ':company'=>$company, ':branch'=>(int)$request['branch_id'], ':supplier'=>$supplierId,
                ':request'=>$requestId, ':number'=>$orderNumber, ':date'=>gmdate('Y-m-d'), ':currency'=>$currency,
                ':actor'=>$this->actorId(),
            ]);
            $orderId = (int)$this->connection->lastInsertId();
            $addLine = $this->connection->prepare(
                'INSERT INTO tbl_16_m11_purchase_order_lines(purchase_order_id,company_id,line_number,product_id,unit_id,quantity,unit_price_minor,notes) VALUES(:order_id,:company,:line_number,:product,:unit,:quantity,:price,:notes)',
            );
            foreach ($items as $line) {
                $addLine->execute([
                    ':order_id'=>$orderId, ':company'=>$company, ':line_number'=>$line['line_number'],
                    ':product'=>$line['product_id'], ':unit'=>$line['unit_id'], ':quantity'=>$line['quantity'],
                    ':price'=>$line['requested_unit_price_minor'], ':notes'=>$line['notes'],
                ]);
            }
            $close = $this->connection->prepare("UPDATE tbl_16_m11_purchase_requests SET status='CLOSED',updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company AND status='APPROVED'");
            $close->execute([':id'=>$requestId, ':company'=>$company]);
            if ($close->rowCount() !== 1) throw new ValidationException('La solicitud cambió durante la creación de la orden.');
            $this->connection->commit();
            return $orderId;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }
    }

    private function postReceipt(int $receiptId): void
    {
        if ($this->inventory === null) {
            throw new ValidationException('M04 Inventario no está disponible.');
        }
        $company = $this->company();
        $user = $this->tenantContext?->userId ?? 0;
        $this->connection->beginTransaction();
        try {
            $receiptQuery = $this->connection->prepare(
                "SELECT r.*,po.status AS order_status
                 FROM tbl_16_m11_goods_receipts r
                 JOIN tbl_16_m11_purchase_orders po ON po.id=r.purchase_order_id AND po.company_id=r.company_id
                 WHERE r.id=:id AND r.company_id=:company AND r.status='DRAFT'
                   AND r.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access
                     WHERE user_id=:user AND company_id=:branch_company
                       AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))",
            );
            $receiptQuery->execute([':id'=>$receiptId,':company'=>$company,':user'=>$user,':branch_company'=>$company]);
            $receipt = $receiptQuery->fetch(PDO::FETCH_ASSOC);
            if (!$receipt || !in_array($receipt['order_status'], ['ISSUED','PARTIALLY_RECEIVED'], true)) {
                throw new ValidationException('La recepción u orden no está disponible para esta sucursal.');
            }

            $linesQuery = $this->connection->prepare(
                'SELECT l.*,ol.quantity AS ordered_quantity,ol.unit_id,ol.unit_price_minor
                 FROM tbl_16_m11_goods_receipt_lines l
                 JOIN tbl_16_m11_purchase_order_lines ol ON ol.id=l.purchase_order_line_id AND ol.purchase_order_id=l.purchase_order_id AND ol.company_id=l.company_id
                 WHERE l.goods_receipt_id=:receipt AND l.company_id=:company ORDER BY l.line_number',
            );
            $linesQuery->execute([':receipt'=>$receiptId,':company'=>$company]);
            $lines = $linesQuery->fetchAll(PDO::FETCH_ASSOC);
            if ($lines === []) {
                throw new ValidationException('Agregue líneas de recepción antes de registrar.');
            }

            foreach ($lines as $line) {
                $received = $this->connection->prepare(
                    "SELECT COALESCE(SUM(CAST(rl.received_quantity AS REAL)),0)
                     FROM tbl_16_m11_goods_receipt_lines rl
                     JOIN tbl_16_m11_goods_receipts rr ON rr.id=rl.goods_receipt_id AND rr.company_id=rl.company_id
                     WHERE rl.purchase_order_line_id=:line AND rl.company_id=:company
                       AND rr.id<>:current_receipt AND rr.status='POSTED'",
                );
                $received->execute([':line'=>$line['purchase_order_line_id'],':company'=>$company,':current_receipt'=>$receiptId]);
                if ((float)$received->fetchColumn() + (float)$line['received_quantity'] > (float)$line['ordered_quantity'] + 0.000001) {
                    throw new ValidationException('La recepción excede la cantidad pendiente de la orden.');
                }
            }

            $inventoryId = $receipt['inventory_document_id'] === null ? null : (int)$receipt['inventory_document_id'];
            if ($inventoryId === null) {
                $accepted = array_values(array_filter($lines, static fn(array $line): bool => (float)$line['accepted_quantity'] > 0));
                if ($accepted !== []) {
                    $this->inventory->setTenantContext($this->tenantContext);
                    $inventoryId = $this->inventory->save('inventory_documents', [
                        'company_id'=>$company,
                        'branch_id'=>(int)$receipt['branch_id'],
                        'document_type'=>'RECEIPT',
                        'document_number'=>'M11-'.$receipt['receipt_number'],
                        'document_date'=>substr((string)$receipt['receipt_date'],0,10),
                        'destination_warehouse_id'=>(int)$receipt['warehouse_id'],
                        'notes'=>'Recepción de compra '.$receipt['receipt_number'],
                    ]);
                    foreach ($accepted as $line) {
                        $product = $this->connection->prepare('SELECT base_unit_id FROM tbl_16_m4_products WHERE id=:product AND company_id=:company AND status=\'ACTIVE\'');
                        $product->execute([':product'=>$line['product_id'],':company'=>$company]);
                        $unitId = $product->fetchColumn();
                        if ($unitId === false) {
                            throw new ValidationException('Uno de los productos recibidos ya no está activo en la empresa.');
                        }
                        $inventoryLineId = $this->inventory->save('inventory_document_lines', [
                            'document_id'=>$inventoryId,
                            'company_id'=>$company,
                            'product_id'=>(int)$line['product_id'],
                            'unit_id'=>(int)$unitId,
                            'quantity'=>$line['accepted_quantity'],
                            'unit_cost_minor'=>$line['unit_cost_minor'],
                            'lot_id'=>$line['lot_id'],
                        ]);
                        $link = $this->connection->prepare('UPDATE tbl_16_m11_goods_receipt_lines SET inventory_document_id=:document,inventory_document_line_id=:line WHERE id=:id AND company_id=:company');
                        $link->execute([':document'=>$inventoryId,':line'=>$inventoryLineId,':id'=>$line['id'],':company'=>$company]);
                        if ($link->rowCount() !== 1) {
                            throw new ValidationException('No se pudo vincular una línea de recepción con inventario.');
                        }
                    }
                    $saveDocument = $this->connection->prepare('UPDATE tbl_16_m11_goods_receipts SET inventory_document_id=:document WHERE id=:id AND company_id=:company AND status=\'DRAFT\'');
                    $saveDocument->execute([':document'=>$inventoryId,':id'=>$receiptId,':company'=>$company]);
                    if ($saveDocument->rowCount() !== 1) {
                        throw new ValidationException('La recepción cambió mientras se preparaba su contabilización.');
                    }
                }
            } else {
                $inventoryDocument = $this->connection->prepare('SELECT id,status,branch_id FROM tbl_16_m4_inventory_documents WHERE id=:id AND company_id=:company');
                $inventoryDocument->execute([':id'=>$inventoryId,':company'=>$company]);
                $inventoryRow = $inventoryDocument->fetch(PDO::FETCH_ASSOC);
                if (!$inventoryRow || $inventoryRow['status'] !== 'DRAFT' || (int)$inventoryRow['branch_id'] !== (int)$receipt['branch_id']) {
                    throw new ValidationException('El documento de inventario vinculado no está disponible o no corresponde a la sucursal.');
                }
            }

            if ($inventoryId !== null) {
                $this->inventory->postDocument($inventoryId);
            }
            $markPosted = $this->connection->prepare("UPDATE tbl_16_m11_goods_receipts SET status='POSTED',posted_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company AND status='DRAFT'");
            $markPosted->execute([':id'=>$receiptId,':company'=>$company]);
            if ($markPosted->rowCount() !== 1) {
                throw new ValidationException('La recepción cambió durante la contabilización.');
            }

            $remaining = $this->connection->prepare(
                "SELECT COUNT(*) FROM tbl_16_m11_purchase_order_lines ol
                 WHERE ol.purchase_order_id=:order AND ol.company_id=:company
                   AND CAST(ol.quantity AS REAL)>(
                     SELECT COALESCE(SUM(CAST(rl.received_quantity AS REAL)),0)
                     FROM tbl_16_m11_goods_receipt_lines rl
                     JOIN tbl_16_m11_goods_receipts rr ON rr.id=rl.goods_receipt_id AND rr.company_id=rl.company_id
                     WHERE rl.purchase_order_line_id=ol.id AND rl.company_id=:line_company AND rr.status='POSTED'
                   )",
            );
            $remaining->execute([':order'=>$receipt['purchase_order_id'],':company'=>$company,':line_company'=>$company]);
            $orderStatus = (int)$remaining->fetchColumn() === 0 ? 'CLOSED' : 'PARTIALLY_RECEIVED';
            $updateOrder = $this->connection->prepare("UPDATE tbl_16_m11_purchase_orders SET status=:status,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company AND status IN('ISSUED','PARTIALLY_RECEIVED')");
            $updateOrder->execute([':status'=>$orderStatus,':id'=>$receipt['purchase_order_id'],':company'=>$company]);
            if ($updateOrder->rowCount() !== 1) {
                throw new ValidationException('La orden cambió durante la recepción.');
            }
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    private function supplierOptions():array{$q=$this->connection->prepare("SELECT id,supplier_code || ' - ' || supplier_name FROM tbl_16_m11_suppliers WHERE company_id=:c AND status='ACTIVE' ORDER BY supplier_name");$q->execute([':c'=>$this->company()]);return $q->fetchAll(PDO::FETCH_KEY_PAIR);}
    private function company():int{if(!$this->tenantContext)throw new ValidationException('Se requiere contexto autenticado.');return $this->tenantContext->companyId;}
    private function actorId():?int{return $this->tenantContext?->userId??$this->currentActorId();}
}
