<?php
declare(strict_types=1);
namespace App\Modules\M12_CRM_Sales\Services;
use App\Core\Support\TenantEntityService;
use App\Modules\M12_CRM_Sales\Models\ModuleCatalog;
use App\Modules\M12_CRM_Sales\Repositories\ModuleRepository;
use App\Core\Support\ValidationException;
use App\Modules\M04_Inventory\Services\InventoryService;
use PDO;
use Throwable;
use App\Modules\M06_Audit\Services\AuditPublisher;
use App\Modules\M05_UserAccess\Services\AuthService;

final class CRMSalesService extends TenantEntityService
{
    public function __construct(PDO $db,?AuditPublisher $audit=null,?AuthService $auth=null,private readonly ?InventoryService $inventory=null){$catalog=ModuleCatalog::load();parent::__construct($db,$catalog,new ModuleRepository($db,$catalog),$audit,$auth);}
    protected function prepareDomainValues(string $entity,array &$v,?int $id):void
    {parent::prepareDomainValues($entity,$v,$id);$c=$this->tenantContext?->companyId??(int)($v['company_id']??0);$actor=$this->tenantContext?->userId??$this->currentActorId();if($entity==='m12_cash_register_sessions'&&$id===null&&$actor)$v['opened_by_user_id']=$actor;if($entity==='m12_cash_register_movements'&&$actor)$v['recorded_by_user_id']=$actor;if($entity==='m12_sales'&&$id===null&&$actor)$v['cashier_user_id']=$actor;if($entity==='m12_sales_returns'&&$id===null&&$actor)$v['processed_by_user_id']=$actor;
        $guard=match($entity){'m12_sale_lines','m12_sale_payments'=>['tbl_16_m12_sales','sale_id'],'m12_sales_return_lines'=>['tbl_16_m12_sales_returns','sales_return_id'],default=>null};if($guard){[$t,$f]=$guard;$q=$this->connection->prepare("SELECT status FROM $t WHERE id=:id AND company_id=:c");$q->execute([':id'=>(int)$v[$f],':c'=>$c]);$s=$q->fetchColumn();$allowed=$entity==='m12_sales_return_lines'?['REQUESTED','APPROVED']:['DRAFT'];if(!$s||!in_array($s,$allowed,true))throw new ValidationException('La entidad padre no admite cambios en este estado.');}
        if($entity==='m12_sales'&&$id!==null){$q=$this->connection->prepare('SELECT status FROM tbl_16_m12_sales WHERE id=:id AND company_id=:c');$q->execute([':id'=>$id,':c'=>$c]);if($q->fetchColumn()!=='DRAFT')throw new ValidationException('Solo se edita una venta en borrador.');}
        if($entity==='m12_sale_lines'){$q=$this->connection->prepare('SELECT base_unit_id,status FROM tbl_16_m4_products WHERE id=:p AND company_id=:c');$q->execute([':p'=>(int)$v['product_id'],':c'=>$c]);$p=$q->fetch(PDO::FETCH_ASSOC);if(!$p||$p['status']!=='ACTIVE'||(int)$p['base_unit_id']!==(int)$v['unit_id'])throw new ValidationException('Producto activo y unidad base requeridos.');$qty=(string)$v['quantity'];if(!preg_match('/^\d+(?:\.\d{1,6})?$/',$qty))throw new ValidationException('Cantidad inválida.');$gross=$this->multiplyMinor((int)$v['unit_price_minor'],$qty);$discount=(int)$v['discount_minor'];$tax=(int)$v['tax_minor'];if($discount>$gross||$gross-$discount+$tax<0)throw new ValidationException('Descuento o impuesto incompatible con el importe de línea.');$v['line_total_minor']=$gross-$discount+$tax;}
        if($entity==='m12_sale_payments'){$q=$this->connection->prepare('SELECT total_minor,currency_code,cash_register_session_id FROM tbl_16_m12_sales WHERE id=:id AND company_id=:c AND status=\'DRAFT\'');$q->execute([':id'=>(int)$v['sale_id'],':c'=>$c]);$sale=$q->fetch(PDO::FETCH_ASSOC);if($id!==null||!$sale||(int)$sale['total_minor']<1||(int)$v['amount_minor']<1||$v['currency_code']!==$sale['currency_code'])throw new ValidationException('Pago nuevo o moneda no válida para la venta.');$p=$this->connection->prepare("SELECT COALESCE(SUM(amount_minor),0) FROM tbl_16_m12_sale_payments WHERE sale_id=:id AND status='PAID'");$p->execute([':id'=>(int)$v['sale_id']]);if((int)$p->fetchColumn()+(int)$v['amount_minor']>(int)$sale['total_minor'])throw new ValidationException('El pago excede el saldo de la venta.');if($v['payment_method']==='CASH'){$sessionId=$sale['cash_register_session_id']??null;if($sessionId===null)throw new ValidationException('Para registrar efectivo debe asociar la venta a una caja abierta.');$cash=$this->connection->prepare("SELECT cs.id FROM tbl_16_m12_cash_register_sessions cs JOIN tbl_16_m12_pos_terminals t ON t.id=cs.pos_terminal_id AND t.company_id=cs.company_id JOIN tbl_16_m12_sales s ON s.id=:sale AND s.company_id=cs.company_id WHERE cs.id=:session AND cs.company_id=:company AND cs.status='OPEN' AND t.branch_id=s.branch_id AND t.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:access_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))");$cash->execute([':sale'=>(int)$v['sale_id'],':session'=>(int)$sessionId,':company'=>$c,':user'=>$this->tenantContext?->userId??0,':access_company'=>$c]);if(!$cash->fetchColumn())throw new ValidationException('La caja debe estar abierta y pertenecer a una sucursal autorizada de la venta.');}$v['status']='PAID';$v['paid_at']=gmdate('Y-m-d H:i:s');}
        if($entity==='m12_sales_return_lines'){$q=$this->connection->prepare("SELECT r.sale_id,sl.quantity sold_qty,sl.line_total_minor FROM tbl_16_m12_sales_returns r JOIN tbl_16_m12_sale_lines sl ON sl.id=:line AND sl.sale_id=r.sale_id AND sl.product_id=:product WHERE r.id=:return AND r.company_id=:c");$q->execute([':line'=>(int)$v['sale_line_id'],':product'=>(int)$v['product_id'],':return'=>(int)$v['sales_return_id'],':c'=>$c]);$saleLine=$q->fetch(PDO::FETCH_ASSOC);if(!$saleLine)throw new ValidationException('La línea de devolución no pertenece a la venta relacionada.');$used=$this->connection->prepare("SELECT COALESCE(SUM(CAST(quantity AS REAL)),0) FROM tbl_16_m12_sales_return_lines WHERE sale_line_id=:line AND company_id=:c");$used->execute([':line'=>(int)$v['sale_line_id'],':c'=>$c]);if((float)$used->fetchColumn()+(float)$v['quantity']>(float)$saleLine['sold_qty']+0.000001)throw new ValidationException('La cantidad devuelta supera la cantidad vendida menos devoluciones anteriores.');$max=(int)round((float)$saleLine['line_total_minor']*(float)$v['quantity']/(float)$saleLine['sold_qty']);if((int)$v['refund_amount_minor']>$max)throw new ValidationException('El importe de devolución supera el valor proporcional de la línea.');}
        if($entity==='m12_cash_register_movements'){$q=$this->connection->prepare("SELECT status FROM tbl_16_m12_cash_register_sessions WHERE id=:id AND company_id=:c");$q->execute([':id'=>(int)$v['cash_register_session_id'],':c'=>$c]);if($q->fetchColumn()!=='OPEN'||!in_array($v['movement_type'],['CASH_IN','CASH_OUT'],true)||(int)$v['amount_minor']<1)throw new ValidationException('Solo se permiten movimientos de entrada/salida en cajas abiertas.');}
        if($entity==='m12_cash_register_sessions'&&$id===null){$q=$this->connection->prepare("SELECT status FROM tbl_16_m12_pos_terminals WHERE id=:id AND company_id=:c AND branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:u AND company_id=:c AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))");$q->execute([':id'=>(int)$v['pos_terminal_id'],':c'=>$c,':u'=>$this->tenantContext?->userId??0]);if($q->fetchColumn()!=='ACTIVE')throw new ValidationException('Terminal inactivo o sin acceso de sucursal.');}
    }
    protected function validateDomainValues(string $entity,array $v,?int $id):void{if(in_array($entity,['m12_sale_lines','m12_sales_return_lines'],true)&&(!preg_match('/^\d+(?:\.\d{1,6})?$/',(string)$v['quantity'])||bccomp((string)$v['quantity'],'0',6)<=0))throw new ValidationException('La cantidad debe ser positiva y tener hasta seis decimales.');}
    protected function afterSave(string $entity,int $id,array $values,bool $created):void{parent::afterSave($entity,$id,$values,$created);if($entity==='m12_sale_lines')$this->recalculateSale((int)$values['sale_id']);if($entity==='m12_sales_return_lines'){$this->connection->prepare('UPDATE tbl_16_m12_sales_returns SET total_minor=(SELECT COALESCE(SUM(refund_amount_minor),0) FROM tbl_16_m12_sales_return_lines WHERE sales_return_id=:id),updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute([':id'=>(int)$values['sales_return_id']]);}if($entity==='m12_sale_payments'&&$values['payment_method']==='CASH'){$q=$this->connection->prepare('SELECT cash_register_session_id FROM tbl_16_m12_sales WHERE id=:id AND company_id=:c');$q->execute([':id'=>(int)$values['sale_id'],':c'=>(int)$values['company_id']]);$session=$q->fetchColumn();if($session!==false&&$session!==null)$this->connection->prepare("INSERT INTO tbl_16_m12_cash_register_movements(company_id,cash_register_session_id,recorded_by_user_id,movement_type,amount_minor,reference,description) VALUES(:c,:s,:u,'CASH_IN',:amount,:ref,'Pago en efectivo de venta')")->execute([':c'=>(int)$values['company_id'],':s'=>(int)$session,':u'=>$this->actor(),':amount'=>(int)$values['amount_minor'],':ref'=>'SALEPAY-'.$id]);}}
    public function analyticsData(array $filters=[]):array
    {
        $context=$this->tenantContext;
        if($context===null)throw new ValidationException('Se requiere el contexto empresarial autenticado.');
        $from=$this->validatedDate($filters,'from');$to=$this->validatedDate($filters,'to');
        if($from!==null&&$to!==null&&$from>$to)throw new ValidationException('La fecha inicial debe ser anterior a la final.');
        $branchId=(int)($filters['branch_id']??0);
        if($branchId>0){$access=$this->connection->prepare('SELECT 1 FROM rel_16_m5_user_branch_access WHERE user_id=:u AND company_id=:c AND branch_id=:b AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)');$access->execute([':u'=>$context->userId,':c'=>$context->companyId,':b'=>$branchId]);if($access->fetchColumn()===false)throw new ValidationException('La sucursal no está disponible para su usuario.');}
        $query=trim((string)($filters['q']??''));$status=trim((string)($filters['status']??''));
        if($status!==''&&!in_array($status,['DRAFT','COMPLETED','VOIDED','PARTIALLY_REFUNDED','REFUNDED'],true))throw new ValidationException('El estado de venta no es válido.');
        $dateWhere=($from!==null?' AND s.occurred_at>=:from':'').($to!==null?' AND s.occurred_at<:to_exclusive':'');
        $branchWhere=$branchId>0?' AND s.branch_id=:branch':'';
        $statusWhere=$status!==''?' AND s.status=:status':'';
        $params=[':company'=>$context->companyId,':user'=>$context->userId,':query'=>$query,':like_query'=>'%'.$query.'%'];
        if($from!==null)$params[':from']=$from.' 00:00:00';
        if($to!==null)$params[':to_exclusive']=date('Y-m-d',strtotime($to.' +1 day')).' 00:00:00';
        if($branchId>0)$params[':branch']=$branchId;
        if($status!=='')$params[':status']=$status;
        $sales=$this->connection->prepare(
            "SELECT s.id,s.sale_number,s.occurred_at,s.status,s.total_minor,s.currency_code,s.discount_minor,
                    c.id customer_id,COALESCE(c.display_name,'Consumidor final') customer_name,
                    b.branch_name,ch.channel_name,
                    (SELECT COUNT(*) FROM tbl_16_m12_sale_lines l WHERE l.sale_id=s.id AND l.company_id=s.company_id) line_count,
                    (SELECT COALESCE(SUM(amount_minor),0) FROM tbl_16_m12_sale_payments p WHERE p.sale_id=s.id AND p.company_id=s.company_id AND p.status='PAID') paid_minor
             FROM tbl_16_m12_sales s
             LEFT JOIN tbl_16_m12_customers c ON c.id=s.customer_id AND c.company_id=s.company_id
             JOIN tbl_16_m1_branches b ON b.id=s.branch_id AND b.company_id=s.company_id
             JOIN tbl_16_m12_sales_channels ch ON ch.id=s.sales_channel_id AND ch.company_id=s.company_id
             WHERE s.company_id=:company AND s.branch_id IN
               (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
               $branchWhere$dateWhere$statusWhere
               AND (:query='' OR s.sale_number LIKE :like_query OR c.display_name LIKE :like_query)
             ORDER BY s.occurred_at DESC,s.id DESC LIMIT 50",
        );
        $sales->execute($params);

        $filterParams=[':company'=>$context->companyId,':user'=>$context->userId];
        if($branchId>0)$filterParams[':branch']=$branchId;
        if($from!==null)$filterParams[':from']=$from.' 00:00:00';
        if($to!==null)$filterParams[':to_exclusive']=date('Y-m-d',strtotime($to.' +1 day')).' 00:00:00';
        $baseWhere="s.company_id=:company AND s.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))";
        $baseWhere.=$branchWhere.$dateWhere;

        $period=$this->connection->prepare("SELECT substr(s.occurred_at,1,7) period,s.currency_code,COUNT(*) sale_count,
            SUM(s.total_minor) total_minor FROM tbl_16_m12_sales s WHERE $baseWhere
            AND s.status IN('COMPLETED','PARTIALLY_REFUNDED','REFUNDED')
            GROUP BY period,s.currency_code ORDER BY period DESC,s.currency_code LIMIT 24");
        $period->execute($filterParams);
        $branchSales=$this->connection->prepare("SELECT b.id,b.branch_name,s.currency_code,COUNT(*) sale_count,
            SUM(s.total_minor) total_minor FROM tbl_16_m12_sales s JOIN tbl_16_m1_branches b ON b.id=s.branch_id AND b.company_id=s.company_id
            WHERE s.company_id=:company AND s.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
              $branchWhere$dateWhere AND s.status IN('COMPLETED','PARTIALLY_REFUNDED','REFUNDED')
            GROUP BY b.id,s.currency_code ORDER BY total_minor DESC LIMIT 20");
        $branchSales->execute([':company'=>$context->companyId,':user'=>$context->userId]+($branchId>0?[':branch'=>$branchId]:[])+$this->dateBindings($from,$to));
        $payments=$this->connection->prepare("SELECT p.payment_method,s.currency_code,COUNT(*) payment_count,SUM(p.amount_minor) total_minor
            FROM tbl_16_m12_sale_payments p JOIN tbl_16_m12_sales s ON s.id=p.sale_id AND s.company_id=p.company_id
            WHERE s.company_id=:company AND s.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
              $branchWhere$dateWhere AND p.status='PAID' AND s.status IN('COMPLETED','PARTIALLY_REFUNDED','REFUNDED')
            GROUP BY p.payment_method,s.currency_code ORDER BY total_minor DESC");
        $payments->execute([':company'=>$context->companyId,':user'=>$context->userId]+($branchId>0?[':branch'=>$branchId]:[])+$this->dateBindings($from,$to));
        $customers=$this->connection->prepare("SELECT c.id,c.customer_code,c.display_name,COUNT(DISTINCT s.id) sale_count,
            s.currency_code,SUM(s.total_minor) total_minor,MAX(s.occurred_at) last_sale
            FROM tbl_16_m12_customers c JOIN tbl_16_m12_sales s ON s.customer_id=c.id AND s.company_id=c.company_id
            WHERE c.company_id=:company AND s.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
              $branchWhere$dateWhere AND s.status IN('COMPLETED','PARTIALLY_REFUNDED','REFUNDED')
            GROUP BY c.id,s.currency_code ORDER BY sale_count DESC,total_minor DESC LIMIT 20");
        $customers->execute([':company'=>$context->companyId,':user'=>$context->userId]+($branchId>0?[':branch'=>$branchId]:[])+$this->dateBindings($from,$to));
        $customerDirectory=$this->connection->prepare("SELECT id,customer_code,display_name,email,phone,status
            FROM tbl_16_m12_customers WHERE company_id=:company
              AND (:query='' OR customer_code LIKE :like_query OR display_name LIKE :like_query OR email LIKE :like_query)
            ORDER BY display_name COLLATE NOCASE,id LIMIT 50");
        $customerDirectory->execute([':company'=>$context->companyId,':query'=>$query,':like_query'=>'%'.$query.'%']);
        $products=$this->connection->prepare("SELECT p.id,p.sku,p.product_name,s.currency_code,
            SUM(CAST(l.quantity AS REAL)) quantity_sold,SUM(l.line_total_minor) total_minor
            FROM tbl_16_m12_sale_lines l JOIN tbl_16_m12_sales s ON s.id=l.sale_id AND s.company_id=l.company_id
            JOIN tbl_16_m4_products p ON p.id=l.product_id AND p.company_id=l.company_id
            WHERE s.company_id=:company AND s.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
              $branchWhere$dateWhere AND s.status IN('COMPLETED','PARTIALLY_REFUNDED','REFUNDED')
            GROUP BY p.id,s.currency_code ORDER BY quantity_sold DESC,total_minor DESC LIMIT 20");
        $products->execute([':company'=>$context->companyId,':user'=>$context->userId]+($branchId>0?[':branch'=>$branchId]:[])+$this->dateBindings($from,$to));
        $returns=$this->connection->prepare("SELECT r.id,r.return_number,r.status,r.occurred_at,r.total_minor,s.id sale_id,s.sale_number,
            c.display_name customer_name,b.branch_name,s.currency_code
            FROM tbl_16_m12_sales_returns r JOIN tbl_16_m12_sales s ON s.id=r.sale_id AND s.company_id=r.company_id
            LEFT JOIN tbl_16_m12_customers c ON c.id=s.customer_id AND c.company_id=s.company_id
            JOIN tbl_16_m1_branches b ON b.id=s.branch_id AND b.company_id=s.company_id
            WHERE r.company_id=:company AND s.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
              $branchWhere".str_replace('s.occurred_at','r.occurred_at',$dateWhere)."
            ORDER BY r.occurred_at DESC,r.id DESC LIMIT 30");
        $returns->execute([':company'=>$context->companyId,':user'=>$context->userId]+($branchId>0?[':branch'=>$branchId]:[])+$this->dateBindings($from,$to));
        $cash=$this->connection->prepare("SELECT cs.id,cs.opened_at,cs.closed_at,cs.status,cs.opening_amount_minor,cs.counted_amount_minor,
            t.id terminal_id,t.terminal_code,t.terminal_name,b.id branch_id,b.branch_name,
            COALESCE(SUM(CASE WHEN cm.movement_type='CASH_IN' THEN cm.amount_minor WHEN cm.movement_type='CASH_OUT' THEN -cm.amount_minor ELSE 0 END),0) net_movement_minor
            FROM tbl_16_m12_cash_register_sessions cs
            JOIN tbl_16_m12_pos_terminals t ON t.id=cs.pos_terminal_id AND t.company_id=cs.company_id
            JOIN tbl_16_m1_branches b ON b.id=t.branch_id AND b.company_id=t.company_id
            LEFT JOIN tbl_16_m12_cash_register_movements cm ON cm.cash_register_session_id=cs.id AND cm.company_id=cs.company_id
            WHERE cs.company_id=:company AND t.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
              AND (:branch=0 OR t.branch_id=:branch)
              AND (:from IS NULL OR cs.opened_at>=:from) AND (:to IS NULL OR cs.opened_at<:to_exclusive)
            GROUP BY cs.id ORDER BY cs.opened_at DESC LIMIT 30");
        $cash->execute([':company'=>$context->companyId,':user'=>$context->userId,':branch'=>$branchId,
            ':from'=>$from!==null?$from.' 00:00:00':null,
            ':to_exclusive'=>$to!==null?date('Y-m-d',strtotime($to.' +1 day')).' 00:00:00':null]);
        $cashMovements=$this->connection->prepare("SELECT cm.id,cm.movement_type,cm.amount_minor,cm.occurred_at,cm.reference,cm.description,
            cs.id session_id,t.terminal_code,b.branch_name
            FROM tbl_16_m12_cash_register_movements cm
            JOIN tbl_16_m12_cash_register_sessions cs ON cs.id=cm.cash_register_session_id AND cs.company_id=cm.company_id
            JOIN tbl_16_m12_pos_terminals t ON t.id=cs.pos_terminal_id AND t.company_id=cs.company_id
            JOIN tbl_16_m1_branches b ON b.id=t.branch_id AND b.company_id=t.company_id
            WHERE cm.company_id=:company AND t.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
              AND (:branch=0 OR t.branch_id=:branch)
              AND (:from IS NULL OR cm.occurred_at>=:from) AND (:to IS NULL OR cm.occurred_at<:to_exclusive)
            ORDER BY cm.occurred_at DESC,cm.id DESC LIMIT 30");
        $cashMovements->execute([':company'=>$context->companyId,':user'=>$context->userId,':branch'=>$branchId,
            ':from'=>$from!==null?$from.' 00:00:00':null,
            ':to_exclusive'=>$to!==null?date('Y-m-d',strtotime($to.' +1 day')).' 00:00:00':null]);

        $metrics=$this->salesMetrics($context,$branchId,$from,$to);
        $branches=$this->salesBranches($context);
        $detail=null;
        $saleId=(int)($filters['sale_id']??0);$customerId=(int)($filters['customer_id']??0);
        if($saleId>0)$detail=$this->saleProfile($saleId,$context);
        if($customerId>0)$detail=$this->customerProfile($customerId,$context);
        return [
            'filters'=>['q'=>$query,'from'=>$from,'to'=>$to,'branch_id'=>$branchId,'status'=>$status],
            'branches'=>$branches,'summary'=>$metrics,'sales'=>$sales->fetchAll(PDO::FETCH_ASSOC),
            'periods'=>$period->fetchAll(PDO::FETCH_ASSOC),'branch_sales'=>$branchSales->fetchAll(PDO::FETCH_ASSOC),
            'payments'=>$payments->fetchAll(PDO::FETCH_ASSOC),'customers'=>$customers->fetchAll(PDO::FETCH_ASSOC),
            'customer_directory'=>$customerDirectory->fetchAll(PDO::FETCH_ASSOC),
            'products'=>$products->fetchAll(PDO::FETCH_ASSOC),'returns'=>$returns->fetchAll(PDO::FETCH_ASSOC),
            'cash_sessions'=>$cash->fetchAll(PDO::FETCH_ASSOC),'cash_movements'=>$cashMovements->fetchAll(PDO::FETCH_ASSOC),
            'detail'=>$detail,
        ];
    }

    private function salesMetrics(object $context,int $branchId,?string $from,?string $to):array
    {
        $where="company_id=:company AND branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))";
        if($branchId>0)$where.=' AND branch_id=:branch';
        if($from!==null)$where.=' AND occurred_at>=:from';
        if($to!==null)$where.=' AND occurred_at<:to_exclusive';
        $params=[':company'=>$context->companyId,':user'=>$context->userId];
        if($branchId>0)$params[':branch']=$branchId;
        $params+=$this->dateBindings($from,$to);
        $query=$this->connection->prepare("SELECT COUNT(*) sale_count,
            COUNT(DISTINCT customer_id) customer_count FROM tbl_16_m12_sales WHERE $where
            AND status IN('COMPLETED','PARTIALLY_REFUNDED','REFUNDED')");
        $query->execute($params);$summary=$query->fetch(PDO::FETCH_ASSOC)?:[];
        $averages=$this->connection->prepare("SELECT currency_code,AVG(total_minor) average_minor
            FROM tbl_16_m12_sales WHERE $where AND status IN('COMPLETED','PARTIALLY_REFUNDED','REFUNDED')
            GROUP BY currency_code ORDER BY currency_code");
        $averages->execute($params);
        $refund=$this->connection->prepare("SELECT currency_code,COALESCE(SUM(r.total_minor),0) refund_minor
            FROM tbl_16_m12_sales_returns r JOIN tbl_16_m12_sales s ON s.id=r.sale_id AND s.company_id=r.company_id
            WHERE s.company_id=:company AND s.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
              AND (:branch=0 OR s.branch_id=:branch)
              AND (:from IS NULL OR r.occurred_at>=:from) AND (:to IS NULL OR r.occurred_at<:to_exclusive)
              AND r.status='REFUNDED' GROUP BY currency_code");
        $refund->execute([':company'=>$context->companyId,':user'=>$context->userId,':branch'=>$branchId,
            ':from'=>$from!==null?$from.' 00:00:00':null,
            ':to_exclusive'=>$to!==null?date('Y-m-d',strtotime($to.' +1 day')).' 00:00:00':null]);
        $totals=$this->connection->prepare("SELECT currency_code,SUM(total_minor) total_minor,COUNT(*) sale_count
            FROM tbl_16_m12_sales WHERE $where AND status IN('COMPLETED','PARTIALLY_REFUNDED','REFUNDED')
            GROUP BY currency_code ORDER BY currency_code");
        $totals->execute($params);
        $open=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m12_cash_register_sessions cs
            JOIN tbl_16_m12_pos_terminals t ON t.id=cs.pos_terminal_id AND t.company_id=cs.company_id
            WHERE cs.company_id=:company AND cs.status='OPEN' AND t.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
              AND (:branch=0 OR t.branch_id=:branch)");
        $open->execute([':company'=>$context->companyId,':user'=>$context->userId,':branch'=>$branchId]);
        return [
            'Ventas completadas'=>(int)($summary['sale_count']??0),
            'Clientes con ventas'=>(int)($summary['customer_count']??0),
            'Cajas abiertas'=>(int)$open->fetchColumn(),
            'average_by_currency'=>$averages->fetchAll(PDO::FETCH_ASSOC),
            'totals_by_currency'=>$totals->fetchAll(PDO::FETCH_ASSOC),
            'refunds_by_currency'=>$refund->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    private function salesBranches(object $context):array
    {
        $query=$this->connection->prepare("SELECT b.id,b.branch_code,b.branch_name FROM tbl_16_m1_branches b
            WHERE b.company_id=:company AND b.status='ACTIVE' AND b.id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
            ORDER BY b.branch_name");
        $query->execute([':company'=>$context->companyId,':user'=>$context->userId]);return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private function saleProfile(int $saleId,object $context):array
    {
        $sale=$this->connection->prepare("SELECT s.*,COALESCE(c.display_name,'Consumidor final') customer_name,b.branch_name,ch.channel_name,
            t.terminal_code,cs.id cash_session_id
            FROM tbl_16_m12_sales s
            LEFT JOIN tbl_16_m12_customers c ON c.id=s.customer_id AND c.company_id=s.company_id
            JOIN tbl_16_m1_branches b ON b.id=s.branch_id AND b.company_id=s.company_id
            JOIN tbl_16_m12_sales_channels ch ON ch.id=s.sales_channel_id AND ch.company_id=s.company_id
            LEFT JOIN tbl_16_m12_pos_terminals t ON t.id=s.pos_terminal_id AND t.company_id=s.company_id
            LEFT JOIN tbl_16_m12_cash_register_sessions cs ON cs.id=s.cash_register_session_id AND cs.company_id=s.company_id
            WHERE s.id=:id AND s.company_id=:company AND s.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))");
        $sale->execute([':id'=>$saleId,':company'=>$context->companyId,':user'=>$context->userId]);$row=$sale->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))throw new ValidationException('La venta no existe en una sucursal autorizada.');
        $params=[':sale'=>$saleId,':company'=>$context->companyId];
        $lines=$this->connection->prepare("SELECT l.*,p.sku,p.product_name,u.symbol FROM tbl_16_m12_sale_lines l
            JOIN tbl_16_m4_products p ON p.id=l.product_id AND p.company_id=l.company_id
            JOIN tbl_16_m4_units_of_measure u ON u.id=l.unit_id WHERE l.sale_id=:sale AND l.company_id=:company ORDER BY l.line_number");
        $lines->execute($params);
        $payments=$this->connection->prepare("SELECT payment_method,amount_minor,currency_code,payment_reference,status,paid_at
            FROM tbl_16_m12_sale_payments WHERE sale_id=:sale AND company_id=:company ORDER BY id");
        $payments->execute($params);
        $returns=$this->connection->prepare("SELECT r.id,r.return_number,r.status,r.reason,r.total_minor,r.occurred_at,
            s.id sale_id,s.sale_number,s.currency_code,c.display_name customer_name,b.branch_name
            FROM tbl_16_m12_sales_returns r
            JOIN tbl_16_m12_sales s ON s.id=r.sale_id AND s.company_id=r.company_id
            LEFT JOIN tbl_16_m12_customers c ON c.id=s.customer_id AND c.company_id=s.company_id
            JOIN tbl_16_m1_branches b ON b.id=s.branch_id AND b.company_id=s.company_id
            WHERE r.sale_id=:sale AND r.company_id=:company ORDER BY r.occurred_at DESC,r.id DESC");
        $returns->execute($params);
        $cashMovements=[];
        if($row['cash_session_id']!==null){$movement=$this->connection->prepare("SELECT cm.movement_type,cm.amount_minor,cm.occurred_at,cm.reference,cm.description,
            cs.id session_id,t.terminal_code,b.branch_name
            FROM tbl_16_m12_cash_register_movements cm
            JOIN tbl_16_m12_cash_register_sessions cs ON cs.id=cm.cash_register_session_id AND cs.company_id=cm.company_id
            JOIN tbl_16_m12_pos_terminals t ON t.id=cs.pos_terminal_id AND t.company_id=cs.company_id
            JOIN tbl_16_m1_branches b ON b.id=t.branch_id AND b.company_id=t.company_id
            WHERE cm.cash_register_session_id=:session AND cm.company_id=:company ORDER BY cm.occurred_at,cm.id");$movement->execute([':session'=>(int)$row['cash_session_id'],':company'=>$context->companyId]);$cashMovements=$movement->fetchAll(PDO::FETCH_ASSOC);}
        return ['type'=>'sale','sale'=>$row,'lines'=>$lines->fetchAll(PDO::FETCH_ASSOC),'payments'=>$payments->fetchAll(PDO::FETCH_ASSOC),'returns'=>$returns->fetchAll(PDO::FETCH_ASSOC),'cash_movements'=>$cashMovements];
    }

    private function customerProfile(int $customerId,object $context):array
    {
        $customer=$this->connection->prepare('SELECT * FROM tbl_16_m12_customers WHERE id=:id AND company_id=:company');
        $customer->execute([':id'=>$customerId,':company'=>$context->companyId]);$row=$customer->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))throw new ValidationException('El cliente no existe en la empresa activa.');
        $sales=$this->connection->prepare("SELECT s.id,s.sale_number,s.occurred_at,s.status,s.total_minor,s.currency_code,
            s.customer_id,c.display_name customer_name,b.branch_name,
            (SELECT COUNT(*) FROM tbl_16_m12_sale_lines l WHERE l.sale_id=s.id AND l.company_id=s.company_id) line_count,
            (SELECT COALESCE(SUM(amount_minor),0) FROM tbl_16_m12_sale_payments p WHERE p.sale_id=s.id AND p.company_id=s.company_id AND p.status='PAID') paid_minor
            FROM tbl_16_m12_sales s JOIN tbl_16_m1_branches b ON b.id=s.branch_id AND b.company_id=s.company_id
            LEFT JOIN tbl_16_m12_customers c ON c.id=s.customer_id AND c.company_id=s.company_id
            WHERE s.company_id=:company AND s.customer_id=:customer AND s.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
            ORDER BY s.occurred_at DESC,s.id DESC LIMIT 50");
        $sales->execute([':company'=>$context->companyId,':customer'=>$customerId,':user'=>$context->userId]);
        return ['type'=>'customer','customer'=>$row,'sales'=>$sales->fetchAll(PDO::FETCH_ASSOC)];
    }

    private function dateBindings(?string $from,?string $to):array
    {
        return ($from!==null?[':from'=>$from.' 00:00:00']:[])+
            ($to!==null?[':to_exclusive'=>date('Y-m-d',strtotime($to.' +1 day')).' 00:00:00']:[]);
    }

    private function validatedDate(array $filters,string $key):?string
    {
        $value=trim((string)($filters[$key]??''));
        if($value==='' )return null;
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$value)||!checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4)))throw new ValidationException('El rango de fechas no es válido.');
        return $value;
    }
    public function availableActions(string $entity,array $row):array{return match($entity){'m12_cash_register_sessions'=>($row['status']==='OPEN'?['close_session'=>'Cerrar caja']:[]),'m12_sales'=>match($row['status']){'DRAFT'=>['complete_sale'=>'Cobrar y completar venta','void'=>'Anular borrador'],default=>[]},'m12_sales_returns'=>match($row['status']){'REQUESTED'=>['approve_return'=>'Aprobar devolución','reject_return'=>'Rechazar devolución'],'APPROVED'=>['receive_return'=>'Recibir productos','refund_return'=>'Procesar reembolso'],default=>[]},'m12_customer_claims'=>match($row['status']){'OPEN'=>['start_claim'=>'Iniciar atención'],'IN_PROGRESS'=>['resolve_claim'=>'Resolver reclamo'],default=>[]},default=>[]};}
    public function domainActionFields(string $entity,array $row,string $action):array{return match($action){'complete_sale'=>[['name'=>'warehouse_id','label'=>'Almacén de salida','type'=>'select','options'=>$this->warehouseOptions((int)$row['branch_id'])]],'close_session'=>[['name'=>'counted_amount_minor','label'=>'Efectivo contado (unidades menores)','type'=>'number']], 'receive_return'=>[['name'=>'warehouse_id','label'=>'Almacén de devolución','type'=>'select','options'=>$this->warehouseOptions(null)]],default=>[]};}
    public function performAction(string $entity,int $id,string $action,array $input=[]):void{if($entity==='m12_cash_register_sessions'&&$action==='close_session'){$this->closeSession($id,(int)($input['counted_amount_minor']??-1));return;}if($entity==='m12_sales'&&$action==='complete_sale'){$this->completeSale($id,(int)($input['warehouse_id']??0));return;}if($entity==='m12_sales'&&$action==='void'){$this->voidSale($id);return;}if($entity==='m12_sales_returns'&&$action==='approve_return'){$this->transitionReturn($id,'REQUESTED','APPROVED');return;}if($entity==='m12_sales_returns'&&$action==='reject_return'){$this->transitionReturn($id,'REQUESTED','REJECTED');return;}if($entity==='m12_sales_returns'&&$action==='receive_return'){$this->receiveReturn($id,(int)($input['warehouse_id']??0));return;}if($entity==='m12_sales_returns'&&$action==='refund_return'){$this->refundReturn($id);return;}if($entity==='m12_customer_claims'&&$action==='start_claim'){$this->setClaim($id,'OPEN','IN_PROGRESS');return;}if($entity==='m12_customer_claims'&&$action==='resolve_claim'){$this->setClaim($id,'IN_PROGRESS','RESOLVED');return;}throw new ValidationException('Acción CRM/ventas no disponible.');}
    private function completeSale(int $id, int $warehouse): void
    {
        if ($this->inventory === null) {
            throw new ValidationException('M04 Inventario no está disponible.');
        }
        $company = $this->company();
        $this->connection->beginTransaction();
        try {
            $saleQuery = $this->connection->prepare(
                "SELECT * FROM tbl_16_m12_sales WHERE id=:id AND company_id=:company AND status='DRAFT'
                 AND branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:access_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))",
            );
            $saleQuery->execute([':id'=>$id,':company'=>$company,':user'=>$this->tenantContext?->userId??0,':access_company'=>$company]);
            $sale = $saleQuery->fetch(PDO::FETCH_ASSOC);
            if (!$sale || $warehouse < 1) {
                throw new ValidationException('La venta o el almacén no están disponibles para su sucursal.');
            }

            $warehouseQuery = $this->connection->prepare("SELECT id FROM tbl_16_m4_warehouses WHERE id=:id AND company_id=:company AND branch_id=:branch AND status='ACTIVE'");
            $warehouseQuery->execute([':id'=>$warehouse,':company'=>$company,':branch'=>$sale['branch_id']]);
            if (!$warehouseQuery->fetchColumn()) {
                throw new ValidationException('El almacén debe estar activo y pertenecer a la sucursal de la venta.');
            }

            $linesQuery = $this->connection->prepare(
                'SELECT l.*,p.tracks_lot FROM tbl_16_m12_sale_lines l JOIN tbl_16_m4_products p ON p.id=l.product_id AND p.company_id=l.company_id WHERE l.sale_id=:sale AND l.company_id=:company ORDER BY l.line_number',
            );
            $linesQuery->execute([':sale'=>$id,':company'=>$company]);
            $lines = $linesQuery->fetchAll(PDO::FETCH_ASSOC);
            if ($lines === []) {
                throw new ValidationException('La venta no tiene líneas.');
            }

            $paid = $this->connection->prepare("SELECT COALESCE(SUM(amount_minor),0) FROM tbl_16_m12_sale_payments WHERE sale_id=:sale AND company_id=:company AND status='PAID'");
            $paid->execute([':sale'=>$id,':company'=>$company]);
            if ((int)$paid->fetchColumn() !== (int)$sale['total_minor']) {
                throw new ValidationException('Los pagos confirmados deben coincidir exactamente con el total.');
            }

            $documentNumber = 'M12-' . $sale['sale_number'];
            $documentQuery = $this->connection->prepare('SELECT id,status,branch_id FROM tbl_16_m4_inventory_documents WHERE company_id=:company AND document_number=:number');
            $documentQuery->execute([':company'=>$company,':number'=>$documentNumber]);
            $existing = $documentQuery->fetch(PDO::FETCH_ASSOC);
            $documentId = $existing ? (int)$existing['id'] : null;
            if ($existing && ($existing['status'] !== 'DRAFT' || (int)$existing['branch_id'] !== (int)$sale['branch_id'])) {
                throw new ValidationException('Ya existe un documento de inventario incompatible con esta venta.');
            }

            if ($documentId === null) {
                $this->inventory->setTenantContext($this->tenantContext);
                $documentId = $this->inventory->save('inventory_documents', [
                    'company_id'=>$company,
                    'branch_id'=>(int)$sale['branch_id'],
                    'document_type'=>'ISSUE',
                    'document_number'=>$documentNumber,
                    'document_date'=>substr((string)$sale['occurred_at'],0,10),
                    'source_warehouse_id'=>$warehouse,
                    'notes'=>'Salida por venta '.$sale['sale_number'],
                ]);
                foreach ($lines as $line) {
                    $lotId = null;
                    if ((int)$line['tracks_lot'] === 1) {
                        $lotQuery = $this->connection->prepare(
                            "SELECT lot_id FROM tbl_16_m4_inventory_balances WHERE company_id=:company AND product_id=:product AND warehouse_id=:warehouse AND CAST(quantity_on_hand AS REAL)>=CAST(:quantity AS REAL) AND lot_id IS NOT NULL ORDER BY id LIMIT 1",
                        );
                        $lotQuery->execute([':company'=>$company,':product'=>$line['product_id'],':warehouse'=>$warehouse,':quantity'=>$line['quantity']]);
                        $lotId = $lotQuery->fetchColumn();
                        if ($lotId === false) {
                            throw new ValidationException('No hay un lote con saldo suficiente para un producto controlado.');
                        }
                    }
                    $productQuery = $this->connection->prepare('SELECT base_unit_id FROM tbl_16_m4_products WHERE id=:product AND company_id=:company AND status=\'ACTIVE\'');
                    $productQuery->execute([':product'=>$line['product_id'],':company'=>$company]);
                    $unitId = $productQuery->fetchColumn();
                    if ($unitId === false) {
                        throw new ValidationException('Uno de los productos de la venta ya no está activo.');
                    }
                    $this->inventory->save('inventory_document_lines', [
                        'document_id'=>$documentId,
                        'company_id'=>$company,
                        'product_id'=>(int)$line['product_id'],
                        'unit_id'=>(int)$unitId,
                        'quantity'=>$line['quantity'],
                        'lot_id'=>$lotId,
                    ]);
                }
            }

            $this->inventory->postDocument($documentId);
            $completed = $this->connection->prepare("UPDATE tbl_16_m12_sales SET status='COMPLETED',updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company AND status='DRAFT'");
            $completed->execute([':id'=>$id,':company'=>$company]);
            if ($completed->rowCount() !== 1) {
                throw new ValidationException('La venta cambió mientras se procesaba.');
            }
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    private function recalculateSale(int $id):void{$q=$this->connection->prepare("SELECT status FROM tbl_16_m12_sales WHERE id=:id");$q->execute([':id'=>$id]);if($q->fetchColumn()!=='DRAFT')return;$q=$this->connection->prepare('SELECT COALESCE(SUM(line_total_minor+discount_minor-tax_minor),0),COALESCE(SUM(discount_minor),0),COALESCE(SUM(tax_minor),0),COALESCE(SUM(line_total_minor),0) FROM tbl_16_m12_sale_lines WHERE sale_id=:id');$q->execute([':id'=>$id]);[$subtotal,$discount,$tax,$total]=$q->fetch(PDO::FETCH_NUM);$this->connection->prepare('UPDATE tbl_16_m12_sales SET subtotal_minor=:s,discount_minor=:d,tax_minor=:t,total_minor=:total,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND status=\'DRAFT\'')->execute([':s'=>(int)round((float)$subtotal),':d'=>(int)$discount,':t'=>(int)$tax,':total'=>(int)$total,':id'=>$id]);}
    private function multiplyMinor(int $minor,string $qty):int{$rounded=bcadd(bcmul((string)$minor,$qty,6),'0.5',0);if(bccomp($rounded,(string)PHP_INT_MAX,0)>0)throw new ValidationException('El importe de línea excede el límite permitido.');return (int)$rounded;}
    private function closeSession(int $id, int $count): void
    {
        $company = $this->company();
        if ($count < 0) throw new ValidationException('Indique el efectivo contado.');
        $this->connection->beginTransaction();
        try {
            $query = $this->connection->prepare(
                "SELECT s.*,t.branch_id FROM tbl_16_m12_cash_register_sessions s
                 JOIN tbl_16_m12_pos_terminals t ON t.id=s.pos_terminal_id AND t.company_id=s.company_id
                 WHERE s.id=:id AND s.company_id=:company AND s.status='OPEN'
                   AND t.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access
                     WHERE user_id=:user AND company_id=:access_company
                       AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))",
            );
            $query->execute([':id'=>$id, ':company'=>$company, ':user'=>$this->tenantContext?->userId??0, ':access_company'=>$company]);
            $session = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($session)) throw new ValidationException('La caja no está abierta o pertenece a una sucursal no autorizada.');

            $movement = $this->connection->prepare(
                "SELECT COALESCE(SUM(CASE WHEN movement_type='CASH_IN' THEN amount_minor ELSE -amount_minor END),0)
                 FROM tbl_16_m12_cash_register_movements WHERE cash_register_session_id=:session AND company_id=:company
                   AND movement_type IN('CASH_IN','CASH_OUT')",
            );
            $movement->execute([':session'=>$id, ':company'=>$company]);
            $expected = (int)$session['opening_amount_minor'] + (int)$movement->fetchColumn();
            $variance = $count - $expected;
            if ($variance !== 0) {
                $this->connection->prepare(
                    "INSERT INTO tbl_16_m12_cash_register_movements(company_id,cash_register_session_id,recorded_by_user_id,movement_type,amount_minor,reference,description)
                     VALUES(:company,:session,:actor,'CLOSING_ADJUSTMENT',:amount,:reference,'Diferencia de cierre de caja')",
                )->execute([':company'=>$company, ':session'=>$id, ':actor'=>$this->actor(), ':amount'=>abs($variance), ':reference'=>'CLOSE-'.gmdate('YmdHis')]);
            }
            $update = $this->connection->prepare(
                "UPDATE tbl_16_m12_cash_register_sessions SET status='CLOSED',closed_at=CURRENT_TIMESTAMP,
                    closed_by_user_id=:actor,counted_amount_minor=:count
                 WHERE id=:id AND company_id=:company AND pos_terminal_id=:terminal AND status='OPEN'",
            );
            $update->execute([':actor'=>$this->actor(), ':count'=>$count, ':id'=>$id, ':company'=>$company, ':terminal'=>(int)$session['pos_terminal_id']]);
            if ($update->rowCount() !== 1) throw new ValidationException('La caja cambió mientras se procesaba el cierre.');
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }
    }

    private function voidSale(int $id): void
    {
        $company = $this->company();
        $statement = $this->connection->prepare(
            "UPDATE tbl_16_m12_sales SET status='VOIDED',updated_at=CURRENT_TIMESTAMP
             WHERE id=:id AND company_id=:company AND status='DRAFT'
               AND branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access
                 WHERE user_id=:user AND company_id=:access_company
                   AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))",
        );
        $statement->execute([':id'=>$id, ':company'=>$company, ':user'=>$this->tenantContext?->userId??0, ':access_company'=>$company]);
        if ($statement->rowCount() !== 1) throw new ValidationException('La venta no existe, no pertenece a una sucursal autorizada o no está en borrador.');
    }

    private function transitionReturn(int $id, string $from, string $to): void
    {
        $company = $this->company();
        $statement = $this->connection->prepare(
            "UPDATE tbl_16_m12_sales_returns SET status=:next_status,updated_at=CURRENT_TIMESTAMP
             WHERE id=:id AND company_id=:company AND status=:current_status
               AND EXISTS(SELECT 1 FROM tbl_16_m12_sales s
                 WHERE s.id=tbl_16_m12_sales_returns.sale_id AND s.company_id=tbl_16_m12_sales_returns.company_id
                   AND s.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access
                     WHERE user_id=:user AND company_id=:access_company
                       AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))",
        );
        $statement->execute([
            ':next_status'=>$to, ':id'=>$id, ':company'=>$company, ':current_status'=>$from,
            ':user'=>$this->tenantContext?->userId??0, ':access_company'=>$company,
        ]);
        if ($statement->rowCount() !== 1) throw new ValidationException('La devolución no existe, no pertenece a una sucursal autorizada o no admite esta transición.');
    }

    private function receiveReturn(int $id, int $warehouse): void
    {
        if ($this->inventory === null) {
            throw new ValidationException('M04 Inventario no está disponible.');
        }
        $company = $this->company();
        $this->connection->beginTransaction();
        try {
            $returnQuery = $this->connection->prepare(
                "SELECT r.*,s.branch_id,s.sale_number FROM tbl_16_m12_sales_returns r
                 JOIN tbl_16_m12_sales s ON s.id=r.sale_id AND s.company_id=r.company_id
                 WHERE r.id=:id AND r.company_id=:company AND r.status='APPROVED'
                   AND s.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:access_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))",
            );
            $returnQuery->execute([':id'=>$id,':company'=>$company,':user'=>$this->tenantContext?->userId??0,':access_company'=>$company]);
            $return = $returnQuery->fetch(PDO::FETCH_ASSOC);
            if (!$return || $warehouse < 1) {
                throw new ValidationException('La devolución aprobada y un almacén autorizado son requeridos.');
            }

            $warehouseQuery = $this->connection->prepare("SELECT 1 FROM tbl_16_m4_warehouses WHERE id=:id AND company_id=:company AND branch_id=:branch AND status='ACTIVE'");
            $warehouseQuery->execute([':id'=>$warehouse,':company'=>$company,':branch'=>$return['branch_id']]);
            if (!$warehouseQuery->fetchColumn()) {
                throw new ValidationException('El almacén debe estar activo y pertenecer a la sucursal de la devolución.');
            }

            $linesQuery = $this->connection->prepare('SELECT l.*,p.tracks_lot FROM tbl_16_m12_sales_return_lines l JOIN tbl_16_m4_products p ON p.id=l.product_id AND p.company_id=l.company_id WHERE l.sales_return_id=:return AND l.company_id=:company');
            $linesQuery->execute([':return'=>$id,':company'=>$company]);
            $lines = $linesQuery->fetchAll(PDO::FETCH_ASSOC);
            if ($lines === []) {
                throw new ValidationException('La devolución no tiene líneas.');
            }
            foreach ($lines as $line) {
                if ((int)$line['tracks_lot'] === 1) {
                    throw new ValidationException('El esquema de devolución no conserva el lote original; no se puede reincorporar este producto con trazabilidad de lote.');
                }
            }

            $documentNumber = 'M12-RET-' . $return['return_number'];
            $documentQuery = $this->connection->prepare('SELECT id,status,branch_id FROM tbl_16_m4_inventory_documents WHERE company_id=:company AND document_number=:number');
            $documentQuery->execute([':company'=>$company,':number'=>$documentNumber]);
            $existing = $documentQuery->fetch(PDO::FETCH_ASSOC);
            $documentId = $existing ? (int)$existing['id'] : null;
            if ($existing && ($existing['status'] !== 'DRAFT' || (int)$existing['branch_id'] !== (int)$return['branch_id'])) {
                throw new ValidationException('Ya existe un documento de inventario incompatible con esta devolución.');
            }
            if ($documentId === null) {
                $this->inventory->setTenantContext($this->tenantContext);
                $documentId = $this->inventory->save('inventory_documents', [
                    'company_id'=>$company,
                    'branch_id'=>(int)$return['branch_id'],
                    'document_type'=>'RECEIPT',
                    'document_number'=>$documentNumber,
                    'document_date'=>substr((string)$return['occurred_at'],0,10),
                    'destination_warehouse_id'=>$warehouse,
                    'notes'=>'Devolución de venta '.$return['sale_number'],
                ]);
                foreach ($lines as $line) {
                    $productQuery = $this->connection->prepare('SELECT base_unit_id FROM tbl_16_m4_products WHERE id=:product AND company_id=:company');
                    $productQuery->execute([':product'=>$line['product_id'],':company'=>$company]);
                    $unitId = $productQuery->fetchColumn();
                    if ($unitId === false) {
                        throw new ValidationException('Uno de los productos de la devolución ya no existe.');
                    }
                    $this->inventory->save('inventory_document_lines', [
                        'document_id'=>$documentId,
                        'company_id'=>$company,
                        'product_id'=>(int)$line['product_id'],
                        'unit_id'=>(int)$unitId,
                        'quantity'=>$line['quantity'],
                        'unit_cost_minor'=>null,
                    ]);
                }
            }

            $this->inventory->postDocument($documentId);
            $this->transitionReturn($id, 'APPROVED', 'RECEIVED');
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    private function refundReturn(int $id): void
    {
        $company = $this->company();
        $user = $this->tenantContext?->userId ?? 0;
        $this->connection->beginTransaction();
        try {
            $query = $this->connection->prepare(
                "SELECT r.*,s.total_minor AS sale_total,s.id AS sale_id,s.branch_id
                 FROM tbl_16_m12_sales_returns r
                 JOIN tbl_16_m12_sales s ON s.id=r.sale_id AND s.company_id=r.company_id
                 WHERE r.id=:id AND r.company_id=:company AND r.status='RECEIVED'
                   AND s.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access
                     WHERE user_id=:user AND company_id=:access_company
                       AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))",
            );
            $query->execute([':id'=>$id, ':company'=>$company, ':user'=>$user, ':access_company'=>$company]);
            $return = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($return) || (int)$return['total_minor'] < 1) throw new ValidationException('La devolución debe tener importe y estar recibida en una sucursal autorizada.');

            $alreadyQuery = $this->connection->prepare("SELECT COALESCE(SUM(total_minor),0) FROM tbl_16_m12_sales_returns WHERE sale_id=:sale AND company_id=:company AND status='REFUNDED'");
            $alreadyQuery->execute([':sale'=>$return['sale_id'], ':company'=>$company]);
            $already = (int)$alreadyQuery->fetchColumn();
            $refundTotal = $already + (int)$return['total_minor'];
            if ($refundTotal > (int)$return['sale_total']) throw new ValidationException('El total reembolsado excedería el total cobrado de la venta.');

            $updateReturn = $this->connection->prepare("UPDATE tbl_16_m12_sales_returns SET status='REFUNDED',updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company AND status='RECEIVED'");
            $updateReturn->execute([':id'=>$id, ':company'=>$company]);
            if ($updateReturn->rowCount() !== 1) throw new ValidationException('La devolución cambió durante el reembolso.');
            $saleStatus = $refundTotal === (int)$return['sale_total'] ? 'REFUNDED' : 'PARTIALLY_REFUNDED';
            $updateSale = $this->connection->prepare('UPDATE tbl_16_m12_sales SET status=:status,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company');
            $updateSale->execute([':status'=>$saleStatus, ':id'=>$return['sale_id'], ':company'=>$company]);
            if ($updateSale->rowCount() !== 1) throw new ValidationException('No se pudo actualizar el estado de la venta.');
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $exception;
        }
    }

    private function setClaim(int $id, string $from, string $to): void
    {
        $company = $this->company();
        $statement = $this->connection->prepare(
            'UPDATE tbl_16_m12_customer_claims SET status=:next_status,updated_at=CURRENT_TIMESTAMP
             WHERE id=:id AND company_id=:company AND status=:current_status
               AND branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access
                 WHERE user_id=:user AND company_id=:access_company
                   AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))',
        );
        $statement->execute([
            ':next_status'=>$to, ':id'=>$id, ':company'=>$company, ':current_status'=>$from,
            ':user'=>$this->tenantContext?->userId??0, ':access_company'=>$company,
        ]);
        if ($statement->rowCount() !== 1) throw new ValidationException('El reclamo no existe, no pertenece a una sucursal autorizada o no admite esta transición.');
    }

    private function warehouseOptions(?int $branch):array{$c=$this->company();$sql="SELECT id,warehouse_code||' - '||warehouse_name label FROM tbl_16_m4_warehouses WHERE company_id=:c AND status='ACTIVE'";$p=[':c'=>$c];if($branch!==null){$sql.=' AND branch_id=:b';$p[':b']=$branch;}if($this->tenantContext){$sql.=' AND branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:u AND company_id=:c AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';$p[':u']=$this->tenantContext->userId;}$q=$this->connection->prepare($sql.' ORDER BY warehouse_code');$q->execute($p);return $q->fetchAll(PDO::FETCH_KEY_PAIR);}
    private function company():int{if(!$this->tenantContext)throw new ValidationException('Se requiere contexto autenticado.');return $this->tenantContext->companyId;}
    private function actor():int{$id=$this->tenantContext?->userId??$this->currentActorId();if(!$id)throw new ValidationException('Se requiere usuario autenticado.');return $id;}
}
