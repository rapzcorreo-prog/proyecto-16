<?php
declare(strict_types=1);
namespace App\Modules\M10_Finance\Services;
use App\Core\Support\TenantEntityService;
use App\Core\Support\EntityCatalog;
use App\Modules\M10_Finance\Models\ModuleCatalog;
use App\Modules\M10_Finance\Repositories\ModuleRepository;
use App\Core\Support\ValidationException;
use PDO;
use App\Modules\M06_Audit\Services\AuditPublisher;
use App\Modules\M05_UserAccess\Services\AuthService;
use Throwable;
final class FinanceService extends TenantEntityService
{
    public function __construct(PDO $db,?AuditPublisher $audit=null,?AuthService $auth=null){$catalog=ModuleCatalog::load(); parent::__construct($db,$catalog,new ModuleRepository($db,$catalog),$audit,$auth);}
    public function dashboardSummary():array
    {
        $context=$this->tenantContext;
        if($context===null)throw new ValidationException('Se requiere contexto empresarial autenticado.');
        $query=$this->connection->prepare("SELECT status,COUNT(*) AS n FROM tbl_16_m10_financial_documents WHERE company_id=:company AND branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) GROUP BY status");
        $query->execute([':company'=>$context->companyId,':user'=>$context->userId]);
        $out=['Documentos borrador'=>0,'Documentos contabilizados'=>0,'Documentos anulados'=>0];
        foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row){
            $label=match($row['status']){'DRAFT'=>'Documentos borrador','POSTED'=>'Documentos contabilizados','CANCELLED'=>'Documentos anulados',default=>null};
            if($label!==null)$out[$label]=(int)$row['n'];
        }
        return $out;
    }

    public function analyticsData(array $filters=[]):array
    {
        $context=$this->tenantContext;
        if($context===null)throw new ValidationException('Se requiere contexto empresarial autenticado.');
        $from=$this->reportDate($filters,'from');$to=$this->reportDate($filters,'to');
        if($from!==null&&$to!==null&&$from>$to)throw new ValidationException('La fecha inicial debe ser anterior a la fecha final.');
        $branchId=(int)($filters['branch_id']??0);
        $branches=$this->connection->prepare('SELECT b.id,b.branch_code,b.branch_name FROM tbl_16_m1_branches b WHERE b.company_id=:company AND b.id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) ORDER BY b.branch_name');
        $branches->execute([':company'=>$context->companyId,':user'=>$context->userId]);
        $branchRows=$branches->fetchAll(PDO::FETCH_ASSOC);
        if($branchId>0&&!in_array($branchId,array_map(static fn(array $row):int=>(int)$row['id'],$branchRows),true))throw new ValidationException('La sucursal no está disponible para su usuario.');
        $query=trim((string)($filters['q']??''));
        if(strlen($query)>100)throw new ValidationException('El texto de búsqueda es demasiado largo.');
        $type=(string)($filters['type']??'');
        $types=['EXPENSE','INCOME','PAYABLE','RECEIVABLE','ADJUSTMENT'];
        if($type!==''&&!in_array($type,$types,true))throw new ValidationException('El tipo de documento no es válido.');
        $status=(string)($filters['status']??'');
        if($status!==''&&!in_array($status,['DRAFT','POSTED','CANCELLED'],true))throw new ValidationException('El estado no es válido.');
        $currency=trim((string)($filters['currency']??''));
        if($currency!==''&&!preg_match('/^[A-Za-z0-9._-]{3,8}$/',$currency))throw new ValidationException('La moneda no es válida.');
        $params=[':company'=>$context->companyId,':access_company'=>$context->companyId,':user'=>$context->userId];
        $where='d.company_id=:company AND d.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:access_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        if($branchId>0){$where.=' AND d.branch_id=:branch';$params[':branch']=$branchId;}
        if($query!==''){$where.=' AND (d.document_number LIKE :document_query OR d.description LIKE :description_query)';$params[':document_query']='%'.$query.'%';$params[':description_query']='%'.$query.'%';}
        if($type!==''){$where.=' AND d.document_type=:type';$params[':type']=$type;}
        if($status!==''){$where.=' AND d.status=:status';$params[':status']=$status;}
        if($currency!==''){$where.=' AND d.currency_code=:currency';$params[':currency']=$currency;}
        if($from!==null){$where.=' AND d.document_date>=:from_date';$params[':from_date']=$from;}
        if($to!==null){$where.=' AND d.document_date<:to_date';$params[':to_date']=date('Y-m-d',strtotime($to.' +1 day'));}
        $documentParams=$params+[':paid_company'=>$context->companyId];
        $documents=$this->connection->prepare(
            "SELECT d.id,d.document_type,d.document_number,d.document_date,d.currency_code,d.total_minor,d.status,d.description,d.posted_at,
                    b.branch_name,ec.category_name,cc.cost_center_name,u.display_name actor_name,
                    COALESCE(paid.paid_minor,0) paid_minor,
                    CASE WHEN d.status='POSTED' THEN MAX(d.total_minor-COALESCE(paid.paid_minor,0),0) ELSE NULL END balance_minor
             FROM tbl_16_m10_financial_documents d
             JOIN tbl_16_m1_branches b ON b.id=d.branch_id AND b.company_id=d.company_id
             LEFT JOIN tbl_16_m10_expense_categories ec ON ec.id=d.expense_category_id AND (ec.company_id=d.company_id OR ec.company_id IS NULL)
             LEFT JOIN tbl_16_m10_cost_centers cc ON cc.id=d.cost_center_id AND cc.company_id=d.company_id
             LEFT JOIN tbl_16_m5_users u ON u.id=d.created_by_user_id AND u.company_id=d.company_id
             LEFT JOIN (SELECT financial_document_id,company_id,SUM(amount_minor) paid_minor FROM tbl_16_m10_financial_payment_records WHERE company_id=:paid_company AND status='RECORDED' GROUP BY financial_document_id,company_id) paid ON paid.financial_document_id=d.id AND paid.company_id=d.company_id
             WHERE $where ORDER BY d.document_date DESC,d.id DESC LIMIT 100"
        );
        $documents->execute($documentParams);
        $summary=$this->connection->prepare(
            "SELECT d.document_type,d.status,d.currency_code,COUNT(*) document_count,SUM(d.total_minor) total_minor,
                    SUM(CASE WHEN d.status='POSTED' THEN MAX(d.total_minor-COALESCE(paid.paid_minor,0),0) ELSE 0 END) balance_minor
             FROM tbl_16_m10_financial_documents d
             LEFT JOIN (SELECT financial_document_id,company_id,SUM(amount_minor) paid_minor FROM tbl_16_m10_financial_payment_records WHERE company_id=:paid_company AND status='RECORDED' GROUP BY financial_document_id,company_id) paid ON paid.financial_document_id=d.id AND paid.company_id=d.company_id
             WHERE $where GROUP BY d.document_type,d.status,d.currency_code ORDER BY d.document_type,d.currency_code,d.status"
        );
        $summary->execute($documentParams);
        $periods=$this->connection->prepare(
            "SELECT substr(d.document_date,1,7) period,d.document_type,d.currency_code,COUNT(*) document_count,SUM(d.total_minor) total_minor
             FROM tbl_16_m10_financial_documents d WHERE $where AND d.status='POSTED'
             GROUP BY period,d.document_type,d.currency_code ORDER BY period DESC,d.document_type,d.currency_code LIMIT 60"
        );
        $periods->execute($params);
        $paymentParams=[':payment_company'=>$context->companyId,':payment_access_company'=>$context->companyId,':payment_user'=>$context->userId];
        $paymentWhere="p.company_id=:payment_company AND d.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:payment_user AND company_id=:payment_access_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))";
        if($branchId>0){$paymentWhere.=' AND d.branch_id=:payment_branch';$paymentParams[':payment_branch']=$branchId;}
        if($query!==''){$paymentWhere.=' AND (d.document_number LIKE :payment_document_query OR d.description LIKE :payment_description_query)';$paymentParams[':payment_document_query']='%'.$query.'%';$paymentParams[':payment_description_query']='%'.$query.'%';}
        if($type!==''){$paymentWhere.=' AND d.document_type=:payment_type';$paymentParams[':payment_type']=$type;}
        if($status!==''){$paymentWhere.=' AND d.status=:payment_status';$paymentParams[':payment_status']=$status;}
        if($currency!==''){$paymentWhere.=' AND d.currency_code=:payment_currency';$paymentParams[':payment_currency']=$currency;}
        if($from!==null){$paymentWhere.=' AND p.payment_date>=:payment_from';$paymentParams[':payment_from']=$from;}
        if($to!==null){$paymentWhere.=' AND p.payment_date<:payment_to';$paymentParams[':payment_to']=date('Y-m-d',strtotime($to.' +1 day'));}
        $payments=$this->connection->prepare(
            "SELECT p.payment_method,p.status,d.currency_code,COUNT(*) payment_count,SUM(p.amount_minor) total_minor
             FROM tbl_16_m10_financial_payment_records p
             JOIN tbl_16_m10_financial_documents d ON d.id=p.financial_document_id AND d.company_id=p.company_id
             WHERE $paymentWhere
             GROUP BY p.payment_method,p.status,d.currency_code ORDER BY d.currency_code,p.payment_method,p.status"
        );
        $payments->execute($paymentParams);
        return [
            'filters'=>['from'=>$from,'to'=>$to,'branch_id'=>$branchId,'q'=>$query,'type'=>$type,'status'=>$status,'currency'=>$currency],
            'branches'=>$branchRows,'documents'=>$documents->fetchAll(PDO::FETCH_ASSOC),
            'summary'=>$summary->fetchAll(PDO::FETCH_ASSOC),'periods'=>$periods->fetchAll(PDO::FETCH_ASSOC),
            'payments'=>$payments->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    private function reportDate(array $filters,string $key):?string
    {
        $value=trim((string)($filters[$key]??''));
        if($value==='' )return null;
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if(!$date||$date->format('Y-m-d')!==$value)throw new ValidationException('El período contiene una fecha no válida.');
        return $value;
    }
    public function availableActions(string $entity,array $row):array{return $entity==='m10_financial_documents'&&$row['status']==='DRAFT'?['post'=>'Contabilizar','cancel'=>'Anular borrador']:[];}
    public function performAction(string $entity,int $id,string $action,array $input=[]):void
    {if($entity!=='m10_financial_documents'||!in_array($action,['post','cancel'],true))throw new ValidationException('Acción financiera no disponible.');$company=$this->tenantContext?->companyId??0;$this->connection->beginTransaction();try{$s=$this->connection->prepare('SELECT * FROM tbl_16_m10_financial_documents WHERE id=:id AND company_id=:company');$s->execute([':id'=>$id,':company'=>$company]);$doc=$s->fetch(PDO::FETCH_ASSOC);if(!is_array($doc)||$doc['status']!=='DRAFT')throw new ValidationException('Solo se procesan documentos en borrador de la empresa activa.');if($action==='post'){$lines=$this->connection->prepare('SELECT COALESCE(SUM(amount_minor),0) FROM tbl_16_m10_financial_document_lines WHERE financial_document_id=:id AND company_id=:company');$lines->execute([':id'=>$id,':company'=>$company]);if((int)$lines->fetchColumn()!==(int)$doc['total_minor'])throw new ValidationException('El total del documento debe coincidir con la suma de sus líneas.');$payments=$this->connection->prepare("SELECT COALESCE(SUM(amount_minor),0) FROM tbl_16_m10_financial_payment_records WHERE financial_document_id=:id AND company_id=:company AND status='RECORDED'");$payments->execute([':id'=>$id,':company'=>$company]);if((int)$payments->fetchColumn()>(int)$doc['total_minor'])throw new ValidationException('Los pagos registrados superan el total del documento.');$u=$this->connection->prepare("UPDATE tbl_16_m10_financial_documents SET status='POSTED',posted_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company AND status='DRAFT'");}else{$u=$this->connection->prepare("UPDATE tbl_16_m10_financial_documents SET status='CANCELLED',updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company AND status='DRAFT'");}$u->execute([':id'=>$id,':company'=>$company]);if($u->rowCount()!==1)throw new ValidationException('El documento cambió mientras se procesaba.');$this->connection->commit();}catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}}
    protected function prepareDomainValues(string $entity,array &$values,?int $id):void
    {parent::prepareDomainValues($entity,$values,$id);if($entity==='m10_cost_centers'&&$values['parent_cost_center_id']!==null){$parent=(int)$values['parent_cost_center_id'];if($id!==null&&$parent===$id)throw new ValidationException('Un centro de costo no puede ser su propio padre.');$seen=[];$cursor=$parent;while($cursor>0){if(isset($seen[$cursor])||($id!==null&&$cursor===$id))throw new ValidationException('La jerarquía de centros de costo no puede tener ciclos.');$seen[$cursor]=true;$q=$this->connection->prepare('SELECT parent_cost_center_id FROM tbl_16_m10_cost_centers WHERE id=:id AND company_id=:company');$q->execute([':id'=>$cursor,':company'=>$this->tenantContext?->companyId??0]);$next=$q->fetchColumn();if($next===false)throw new ValidationException('El centro superior no pertenece a la empresa activa.');$cursor=$next===null?0:(int)$next;}}
        if($entity==='m10_financial_documents'&&$id!==null){$q=$this->connection->prepare('SELECT status FROM tbl_16_m10_financial_documents WHERE id=:id AND company_id=:company');$q->execute([':id'=>$id,':company'=>$this->tenantContext?->companyId??0]);if($q->fetchColumn()!=='DRAFT')throw new ValidationException('Un documento contabilizado o anulado no se puede editar.');}
        if($entity==='m10_financial_document_lines'){$q=$this->connection->prepare('SELECT status FROM tbl_16_m10_financial_documents WHERE id=:id AND company_id=:company');$q->execute([':id'=>(int)$values['financial_document_id'],':company'=>$this->tenantContext?->companyId??0]);if($q->fetchColumn()!=='DRAFT')throw new ValidationException('Solo se editan líneas de documentos en borrador.');}}
}
