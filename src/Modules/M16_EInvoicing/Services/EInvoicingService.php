<?php
declare(strict_types=1);
namespace App\Modules\M16_EInvoicing\Services;

use App\Core\Support\TenantEntityService;
use App\Core\Support\ValidationException;
use App\Modules\M16_EInvoicing\Models\ModuleCatalog;
use App\Modules\M16_EInvoicing\Repositories\ModuleRepository;
use App\Modules\M06_Audit\Services\AuditPublisher;
use App\Modules\M05_UserAccess\Services\AuthService;
use PDO;
use Throwable;

final class EInvoicingService extends TenantEntityService
{
    public function __construct(PDO $db, ?AuditPublisher $audit=null, ?AuthService $auth=null)
    { $catalog=ModuleCatalog::load(); parent::__construct($db,$catalog,new ModuleRepository($db,$catalog),$audit,$auth); }

    public function insightsData(array $filters = []): array
    {
        $context = $this->tenantContext;
        if ($context === null) throw new ValidationException('Se requiere el contexto empresarial autenticado.');
        $branchId = (int)($filters['branch_id'] ?? 0);
        $scope = $branchId > 0 ? ' AND i.branch_id=:branch' : ' AND i.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        $params = [':company'=>$context->companyId];
        if ($branchId > 0) {
            $access = $this->connection->prepare('SELECT 1 FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND branch_id=:branch AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)');
            $access->execute([':user'=>$context->userId,':company'=>$context->companyId,':branch'=>$branchId]);
            if (!$access->fetchColumn()) throw new ValidationException('La sucursal no está disponible para su usuario.');
            $params[':branch'] = $branchId;
        } else {
            $params[':user']=$context->userId; $params[':branch_company']=$context->companyId;
        }
        $status = $this->connection->prepare("SELECT status,currency_code,COUNT(*) document_count,COALESCE(SUM(total_minor),0) total_minor FROM tbl_16_m16_electronic_invoices i WHERE i.company_id=:company $scope GROUP BY status,currency_code ORDER BY status,currency_code");
        $status->execute($params);
        $invoices = $this->connection->prepare("SELECT i.invoice_number,i.issued_at,i.currency_code,i.total_minor,i.status,COALESCE(c.display_name,c.legal_name,'Consumidor final') customer_name,b.branch_name FROM tbl_16_m16_electronic_invoices i JOIN tbl_16_m1_branches b ON b.id=i.branch_id AND b.company_id=i.company_id LEFT JOIN tbl_16_m12_customers c ON c.id=i.customer_id AND c.company_id=i.company_id WHERE i.company_id=:company $scope ORDER BY i.issued_at DESC,i.id DESC LIMIT 30");
        $invoices->execute($params);
        $submissions = $this->connection->prepare("SELECT s.status,COUNT(*) total FROM tbl_16_m16_electronic_invoice_submissions s JOIN tbl_16_m16_electronic_invoices i ON i.id=s.invoice_id AND i.company_id=s.company_id WHERE s.company_id=:company $scope GROUP BY s.status ORDER BY s.status");
        $submissions->execute($params);
        $responses = $this->connection->prepare("SELECT i.invoice_number,r.response_code,r.response_status,r.message,r.received_at FROM tbl_16_m16_electronic_invoice_responses r JOIN tbl_16_m16_electronic_invoice_submissions s ON s.id=r.submission_id AND s.company_id=r.company_id JOIN tbl_16_m16_electronic_invoices i ON i.id=s.invoice_id AND i.company_id=s.company_id WHERE r.company_id=:company $scope ORDER BY r.received_at DESC,r.id DESC LIMIT 20");
        $responses->execute($params);
        $invoiceRows = array_map(static fn(array $r):array=>[$r['invoice_number'],$r['issued_at'],$r['customer_name'],$r['branch_name'],$r['currency_code'].' '.number_format(((int)$r['total_minor'])/100,2,'.',','),$r['status']],$invoices->fetchAll(PDO::FETCH_ASSOC));
        $submissionRows = array_map(static fn(array $r):array=>[$r['status'],$r['total']],$submissions->fetchAll(PDO::FETCH_ASSOC));
        $responseRows = array_map(static fn(array $r):array=>[$r['invoice_number'],$r['response_code'],$r['response_status'],$r['message'],$r['received_at']],$responses->fetchAll(PDO::FETCH_ASSOC));
        return ['summary'=>['Comprobantes de la empresa'=>(int)$this->scalar("SELECT COUNT(*) FROM tbl_16_m16_electronic_invoices WHERE company_id=:company",[':company'=>$context->companyId]),'Envíos registrados'=>(int)$this->scalar("SELECT COUNT(*) FROM tbl_16_m16_electronic_invoice_submissions WHERE company_id=:company",[':company'=>$context->companyId]),'Respuestas recibidas'=>(int)$this->scalar("SELECT COUNT(*) FROM tbl_16_m16_electronic_invoice_responses WHERE company_id=:company",[':company'=>$context->companyId])], 'sections'=>[
            ['title'=>'Comprobantes por estado y moneda','headers'=>['Estado','Moneda','Cantidad','Importe'],'rows'=>array_map(static fn(array $r):array=>[$r['status'],$r['currency_code'],$r['document_count'],number_format(((int)$r['total_minor'])/100,2,'.',',')],$status->fetchAll(PDO::FETCH_ASSOC))],
            ['title'=>'Emisiones recientes','headers'=>['Comprobante','Fecha','Cliente','Sucursal','Total','Estado'],'rows'=>$invoiceRows],
            ['title'=>'Estados de envío','headers'=>['Estado','Cantidad'],'rows'=>$submissionRows],
            ['title'=>'Respuestas del proveedor','headers'=>['Comprobante','Código','Estado','Mensaje','Fecha'],'rows'=>$responseRows],
        ]];
    }

    public function eligibleSalesForSimulation():array
    {
        $context=$this->tenantContext;
        if($context===null)throw new ValidationException('Se requiere el contexto empresarial autenticado.');
        $query=$this->connection->prepare(
            "SELECT s.id,s.sale_number,s.occurred_at,s.currency_code,s.total_minor,
                    COALESCE(NULLIF(c.display_name,''),NULLIF(c.legal_name,''),'Consumidor final') customer_name,
                    COALESCE(c.tax_identifier,'') customer_tax_identifier
             FROM tbl_16_m12_sales s
             LEFT JOIN tbl_16_m12_customers c ON c.id=s.customer_id AND c.company_id=s.company_id
             WHERE s.company_id=:company AND s.status='COMPLETED'
               AND s.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access
                                   WHERE user_id=:user AND company_id=:access_company
                                     AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
               AND NOT EXISTS (SELECT 1 FROM tbl_16_m16_electronic_invoices i
                               WHERE i.company_id=s.company_id AND i.sale_id=s.id)
             ORDER BY s.occurred_at DESC,s.id DESC LIMIT 100"
        );
        $query->execute([':company'=>$context->companyId,':user'=>$context->userId,':access_company'=>$context->companyId]);
        $sales=$query->fetchAll(PDO::FETCH_ASSOC);
        foreach($sales as &$sale)$sale['default_document_kind']=trim((string)$sale['customer_tax_identifier'])!==''?'FACTURA':'BOLETA';
        unset($sale);
        return $sales;
    }

    public function createFromSale(int $saleId,string $documentKind):int
    {
        if(!in_array($documentKind,['FACTURA','BOLETA'],true))throw new ValidationException('Seleccione factura o boleta para la emisión simulada.');
        $context=$this->tenantContext;
        if($context===null)throw new ValidationException('Se requiere el contexto empresarial autenticado.');
        $company=$context->companyId;
        $ownsTransaction=!$this->connection->inTransaction();
        $savepoint='m16_create_from_sale';
        if($ownsTransaction)$this->connection->beginTransaction();
        else $this->connection->exec('SAVEPOINT '.$savepoint);
        try{
            $saleQuery=$this->connection->prepare(
                "SELECT s.*,COALESCE(c.tax_identifier,'') customer_tax_identifier
                 FROM tbl_16_m12_sales s
                 LEFT JOIN tbl_16_m12_customers c ON c.id=s.customer_id AND c.company_id=s.company_id
                 WHERE s.id=:sale AND s.company_id=:company AND s.status='COMPLETED'
                   AND s.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access
                                       WHERE user_id=:user AND company_id=:access_company
                                         AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
                   AND NOT EXISTS (SELECT 1 FROM tbl_16_m16_electronic_invoices i
                                   WHERE i.company_id=s.company_id AND i.sale_id=s.id)"
            );
            $saleQuery->execute([':sale'=>$saleId,':company'=>$company,':user'=>$context->userId,':access_company'=>$company]);
            $sale=$saleQuery->fetch(PDO::FETCH_ASSOC);
            if(!is_array($sale))throw new ValidationException('La venta no está completada, ya tiene comprobante o no pertenece a una sucursal autorizada.');
            $linesQuery=$this->connection->prepare(
                "SELECT l.*,COALESCE(NULLIF(l.description,''),p.product_name) description
                 FROM tbl_16_m12_sale_lines l
                 JOIN tbl_16_m4_products p ON p.id=l.product_id AND p.company_id=l.company_id
                 WHERE l.sale_id=:sale AND l.company_id=:company ORDER BY l.line_number"
            );
            $linesQuery->execute([':sale'=>$saleId,':company'=>$company]);
            $lines=$linesQuery->fetchAll(PDO::FETCH_ASSOC);
            if($lines===[])throw new ValidationException('No se puede emitir un comprobante para una venta sin productos.');

            $countryQuery=$this->connection->prepare("SELECT COALESCE(NULLIF(country_code,''),'PE') FROM tbl_16_m1_companies WHERE id=:company");
            $countryQuery->execute([':company'=>$company]);$countryCode=(string)$countryQuery->fetchColumn();
            $documentCode=$documentKind==='FACTURA'?'SIM-01':'SIM-03';
            $documentName=$documentKind==='FACTURA'?'Factura simulada':'Boleta de venta simulada';
            $documentTypeId=$this->simulatedDocumentType($countryCode,$documentCode,$documentName);
            [$sequenceId,$invoiceNumber]=$this->nextSimulationNumber((int)$sale['branch_id'],$documentKind);
            $invoiceId=$this->save('m16_electronic_invoices',[
                'company_id'=>$company,
                'branch_id'=>(int)$sale['branch_id'],
                'sale_id'=>$saleId,
                'customer_id'=>$sale['customer_id']!==null?(int)$sale['customer_id']:null,
                'document_type_id'=>$documentTypeId,
                'document_sequence_id'=>$sequenceId,
                'invoice_number'=>$invoiceNumber,
                'currency_code'=>(string)$sale['currency_code'],
            ]);
            foreach($lines as $line){
                $this->save('m16_electronic_invoice_lines',[
                    'company_id'=>$company,
                    'invoice_id'=>$invoiceId,
                    'sale_id'=>$saleId,
                    'line_number'=>(int)$line['line_number'],
                    'sale_line_id'=>(int)$line['id'],
                    'product_id'=>(int)$line['product_id'],
                    'description'=>(string)$line['description'],
                    'quantity'=>(string)$line['quantity'],
                    'unit_amount_minor'=>(int)$line['unit_price_minor'],
                ]);
            }
            $this->submitSimulated($invoiceId);
            if($ownsTransaction)$this->connection->commit();
            else $this->connection->exec('RELEASE SAVEPOINT '.$savepoint);
            return $invoiceId;
        }catch(Throwable $exception){
            if($ownsTransaction&&$this->connection->inTransaction())$this->connection->rollBack();
            elseif(!$ownsTransaction){$this->connection->exec('ROLLBACK TO SAVEPOINT '.$savepoint);$this->connection->exec('RELEASE SAVEPOINT '.$savepoint);}
            throw $exception;
        }
    }

    private function simulatedDocumentType(string $countryCode,string $code,string $name):int
    {
        $query=$this->connection->prepare('SELECT id,status FROM tbl_16_m16_tax_document_types WHERE country_code=:country AND document_type_code=:code');
        $query->execute([':country'=>$countryCode,':code'=>$code]);
        $existing=$query->fetch(PDO::FETCH_ASSOC);
        if(is_array($existing)){
            if($existing['status']!=='ACTIVE')throw new ValidationException('El tipo de comprobante simulado está inactivo.');
            return (int)$existing['id'];
        }
        $insert=$this->connection->prepare('INSERT INTO tbl_16_m16_tax_document_types(country_code,document_type_code,document_type_name,status) VALUES(:country,:code,:name,\'ACTIVE\')');
        $insert->execute([':country'=>$countryCode,':code'=>$code,':name'=>$name]);
        return (int)$this->connection->lastInsertId();
    }

    private function nextSimulationNumber(int $branchId,string $documentKind):array
    {
        $company=$this->tenantContext?->companyId??throw new ValidationException('Se requiere el contexto empresarial autenticado.');
        $series=$documentKind==='FACTURA'?'SIMF':'SIMB';
        $documentType='M16_SIMULATED_'.$documentKind;
        $query=$this->connection->prepare('SELECT id,next_number,number_width,is_active FROM tbl_16_m1_document_sequences WHERE company_id=:company AND branch_id=:branch AND document_type=:type AND series=:series');
        $query->execute([':company'=>$company,':branch'=>$branchId,':type'=>$documentType,':series'=>$series]);
        $sequence=$query->fetch(PDO::FETCH_ASSOC);
        if(!is_array($sequence)){
            $insert=$this->connection->prepare("INSERT INTO tbl_16_m1_document_sequences(company_id,branch_id,document_type,series,next_number,number_width,reset_period,is_active) VALUES(:company,:branch,:type,:series,1,8,'NEVER',1)");
            $insert->execute([':company'=>$company,':branch'=>$branchId,':type'=>$documentType,':series'=>$series]);
            $sequence=['id'=>(int)$this->connection->lastInsertId(),'next_number'=>1,'number_width'=>8,'is_active'=>1];
        }
        if((int)$sequence['is_active']!==1)throw new ValidationException('La secuencia de comprobantes simulados está inactiva.');
        $number=(int)$sequence['next_number'];
        if($number<1)throw new ValidationException('La secuencia de comprobantes simulados no es válida.');
        $update=$this->connection->prepare('UPDATE tbl_16_m1_document_sequences SET next_number=:next,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company AND next_number=:current AND is_active=1');
        $update->execute([':next'=>$number+1,':id'=>(int)$sequence['id'],':company'=>$company,':current'=>$number]);
        if($update->rowCount()!==1)throw new ValidationException('La secuencia cambió durante la emisión. Intente de nuevo.');
        $width=max(1,min(12,(int)$sequence['number_width']));
        return [(int)$sequence['id'],$series.'-'.str_pad((string)$number,$width,'0',STR_PAD_LEFT)];
    }

    private function scalar(string $sql,array $params):int|float { $q=$this->connection->prepare($sql);$q->execute($params);return $q->fetchColumn()?:0; }

    public function dashboardSummary(): array
    {
        $company=$this->tenantContext?->companyId??0;
        $query=$this->connection->prepare("SELECT status,COUNT(*) total FROM tbl_16_m16_electronic_invoices WHERE company_id=:company GROUP BY status");
        $query->execute([':company'=>$company]);$status=[];foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row)$status[(string)$row['status']]=(int)$row['total'];
        $pending=$status['DRAFT']??0;$accepted=$status['ACCEPTED_SIMULATED']??0;$rejected=$status['REJECTED_SIMULATED']??0;
        return ['Borradores'=>$pending,'Aceptadas (simulado)'=>$accepted,'Rechazadas (simulado)'=>$rejected];
    }

    protected function prepareInsertValues(string $entity,array &$values):void
    {
        $actor=$this->tenantContext?->userId??$this->currentActorId();
        if($entity==='m16_electronic_invoices'&&$actor!==null)$values['issued_by_user_id']=$actor;
        if($entity==='m16_electronic_invoice_lines'){
            $base=(int)round((float)($values['quantity']??0)*(int)($values['unit_amount_minor']??0));
            $values['tax_amount_minor']=0;$values['line_total_minor']=$base;
        }
        parent::prepareInsertValues($entity,$values);
    }

    protected function validateDomainValues(string $entity,array $values,?int $id):void
    {
        if($entity==='m16_tax_rates'){
            if((int)($values['rate_basis_points']??-1)<0||(int)($values['rate_basis_points']??100000)>10000)throw new ValidationException('La tasa debe estar entre 0 y 10000 puntos base.');
            if(!empty($values['valid_to'])&&strtotime((string)$values['valid_to'])<strtotime((string)$values['valid_from']))throw new ValidationException('La vigencia final no puede preceder a la inicial.');
        }
        if($entity==='m16_electronic_invoice_lines'){
            $quantity=(string)($values['quantity']??'');
            if(!is_numeric($quantity)||(float)$quantity<=0||(float)$quantity>100000000)throw new ValidationException('La cantidad de la línea debe ser mayor que cero.');
            if((int)($values['unit_amount_minor']??-1)<0)throw new ValidationException('El precio unitario no puede ser negativo.');
        }
        if($entity==='m16_electronic_invoices'&&isset($values['currency_code'])&&preg_match('/^[A-Z]{3}$/',(string)$values['currency_code'])!==1)throw new ValidationException('La moneda debe ser un código ISO de tres letras en mayúsculas.');
        if($entity==='m16_credit_debit_notes'&&isset($values['note_kind'])&&!in_array($values['note_kind'],['CREDIT','DEBIT'],true))throw new ValidationException('El tipo de nota debe ser CREDIT o DEBIT.');
    }

    protected function afterSave(string $entity,int $id,array $values,bool $created):void
    {
        parent::afterSave($entity,$id,$values,$created);
        if($entity==='m16_electronic_invoice_lines')$this->recalculateInvoice((int)$values['invoice_id']);
    }

    public function availableActions(string $entity,array $row):array
    {
        if($entity!=='m16_electronic_invoices')return [];
        return match((string)$row['status']){
            'DRAFT'=>['recalculate'=>'Recalcular importes','submit_simulated'=>'Enviar a proveedor simulado','cancel'=>'Anular borrador'],
            'PENDING'=>['submit_simulated'=>'Reintentar envío simulado','cancel'=>'Anular borrador'],
            default=>[],
        };
    }

    public function performAction(string $entity,int $id,string $action,array $input=[]):void
    {
        if($entity!=='m16_electronic_invoices')throw new ValidationException('La acción no corresponde a una factura electrónica.');
        if($action==='submit_simulated'){$this->submitSimulated($id);return;}
        $invoice=$this->invoice($id);
        if($action==='recalculate'){$this->recalculateInvoice($id);return;}
        if($action==='cancel'){
            if(!in_array($invoice['status'],['DRAFT','PENDING'],true))throw new ValidationException('Solo se puede anular una factura pendiente.');
            $u=$this->connection->prepare("UPDATE tbl_16_m16_electronic_invoices SET status='CANCELLED',updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company AND status=:status");
            $u->execute([':id'=>$id,':company'=>$invoice['company_id'],':status'=>$invoice['status']]);
            if($u->rowCount()!==1)throw new ValidationException('La factura cambió mientras se procesaba.');return;
        }
        throw new ValidationException('Transición de factura no disponible.');
    }

    private function submitSimulated(int $id):void
    {
        $ownsTransaction=!$this->connection->inTransaction();
        $savepoint='m16_simulated_submit';
        if($ownsTransaction)$this->connection->beginTransaction();
        else $this->connection->exec('SAVEPOINT '.$savepoint);
        try{
            $invoice=$this->invoice($id);
            if(!in_array($invoice['status'],['DRAFT','PENDING'],true))throw new ValidationException('La factura no está pendiente de envío.');
            $totals=$this->recalculateInvoice($id);
            if($totals['lines']<1)throw new ValidationException('Agregue al menos una línea antes de enviar la factura.');
            $next=$this->connection->prepare('SELECT COALESCE(MAX(submission_number),0)+1 FROM tbl_16_m16_electronic_invoice_submissions WHERE invoice_id=:id AND company_id=:company');
            $next->execute([':id'=>$id,':company'=>$invoice['company_id']]);$number=(int)$next->fetchColumn();
            $lines=$this->connection->prepare('SELECT line_number,description,quantity,unit_amount_minor,tax_amount_minor,line_total_minor FROM tbl_16_m16_electronic_invoice_lines WHERE invoice_id=:id AND company_id=:company ORDER BY line_number');
            $lines->execute([':id'=>$id,':company'=>$invoice['company_id']]);
            $payload=['invoice'=>$invoice,'totals'=>$totals,'lines'=>$lines->fetchAll(PDO::FETCH_ASSOC),'provider'=>'SIMULATED'];
            $hash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            $insert=$this->connection->prepare("INSERT INTO tbl_16_m16_electronic_invoice_submissions(company_id,invoice_id,provider_code,submission_number,status,submitted_at,external_reference,request_hash_sha256) VALUES(:company,:invoice,'SIMULATED',:number,'ACCEPTED_SIMULATED',CURRENT_TIMESTAMP,:reference,:hash)");
            $insert->execute([':company'=>$invoice['company_id'],':invoice'=>$id,':number'=>$number,':reference'=>'DEMO-'.$id.'-'.$number,':hash'=>$hash]);$submissionId=(int)$this->connection->lastInsertId();
            $message='Validación interna simulada completada. No se transmitió a SUNAT ni a otro proveedor tributario.';
            $responsePayload=['submission_id'=>$submissionId,'status'=>'ACCEPTED_SIMULATED','message'=>$message,'request_hash'=>$hash];
            $responseHash=hash('sha256',json_encode($responsePayload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
            $response=$this->connection->prepare("INSERT INTO tbl_16_m16_electronic_invoice_responses(company_id,submission_id,response_code,response_status,message,response_hash_sha256) VALUES(:company,:submission,'DEMO-200','ACCEPTED_SIMULATED',:message,:hash)");
            $response->execute([':company'=>$invoice['company_id'],':submission'=>$submissionId,':message'=>$message,':hash'=>$responseHash]);
            $update=$this->connection->prepare("UPDATE tbl_16_m16_electronic_invoices SET status='ACCEPTED_SIMULATED',updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company AND status IN('DRAFT','PENDING')");
            $update->execute([':id'=>$id,':company'=>$invoice['company_id']]);
            if($update->rowCount()!==1)throw new ValidationException('La factura cambió durante el envío.');
            $this->publishAudit('INVOICE_SUBMITTED_SIMULATED','m16_electronic_invoices',(string)$id,(int)$invoice['company_id'],['submission_id'=>$submissionId,'hash'=>$hash]);
            if($ownsTransaction)$this->connection->commit();
            else $this->connection->exec('RELEASE SAVEPOINT '.$savepoint);
        }catch(Throwable $exception){
            if($ownsTransaction&&$this->connection->inTransaction())$this->connection->rollBack();
            elseif(!$ownsTransaction){$this->connection->exec('ROLLBACK TO SAVEPOINT '.$savepoint);$this->connection->exec('RELEASE SAVEPOINT '.$savepoint);}
            throw $exception;
        }
    }

    private function invoice(int $id):array
    {
        $q=$this->connection->prepare('SELECT * FROM tbl_16_m16_electronic_invoices WHERE id=:id AND company_id=:company');
        $q->execute([':id'=>$id,':company'=>$this->tenantContext?->companyId??0]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))throw new ValidationException('La factura no existe en la empresa activa.');return $row;
    }

    /** @return array{lines:int,subtotal:int,tax:int,total:int} */
    private function recalculateInvoice(int $id):array
    {
        $invoice=$this->invoice($id);$company=(int)$invoice['company_id'];
        $query=$this->connection->prepare('SELECT * FROM tbl_16_m16_electronic_invoice_lines WHERE invoice_id=:id AND company_id=:company ORDER BY line_number');
        $query->execute([':id'=>$id,':company'=>$company]);$lines=$query->fetchAll(PDO::FETCH_ASSOC);$subtotal=0;$tax=0;
        foreach($lines as $line){
            $base=(int)round((float)$line['quantity']*(int)$line['unit_amount_minor']);$rate=0;
            if($line['sale_line_id']!==null){
                if($invoice['sale_id']===null)throw new ValidationException('La línea de venta no pertenece al comprobante.');
                $source=$this->connection->prepare('SELECT tax_minor,line_total_minor FROM tbl_16_m12_sale_lines WHERE id=:line AND sale_id=:sale AND company_id=:company');
                $source->execute([':line'=>(int)$line['sale_line_id'],':sale'=>(int)$invoice['sale_id'],':company'=>$company]);
                $sourceLine=$source->fetch(PDO::FETCH_ASSOC);
                if(!is_array($sourceLine))throw new ValidationException('La línea origen de M12 no pertenece a la venta facturada.');
                $lineTax=(int)$sourceLine['tax_minor'];$lineTotal=(int)$sourceLine['line_total_minor'];$base=$lineTotal-$lineTax;
                if($base<0||$lineTotal<0)throw new ValidationException('Los importes de la línea origen no son válidos.');
            }else{
                if($line['tax_rate_id']!==null){
                    $t=$this->connection->prepare("SELECT rate_basis_points FROM tbl_16_m16_tax_rates WHERE id=:id AND (company_id=:company OR company_id IS NULL) AND status='ACTIVE' AND valid_from<=date('now') AND (valid_to IS NULL OR valid_to>=date('now'))");
                    $t->execute([':id'=>(int)$line['tax_rate_id'],':company'=>$company]);$value=$t->fetchColumn();
                    if($value===false)throw new ValidationException('La tasa tributaria de una línea no está vigente.');$rate=(int)$value;
                }
                $lineTax=(int)round($base*$rate/10000);$lineTotal=$base+$lineTax;
            }
            $subtotal+=$base;$tax+=$lineTax;
            $u=$this->connection->prepare('UPDATE tbl_16_m16_electronic_invoice_lines SET tax_amount_minor=:tax,line_total_minor=:total WHERE id=:id AND company_id=:company');$u->execute([':tax'=>$lineTax,':total'=>$lineTotal,':id'=>$line['id'],':company'=>$company]);
        }
        $u=$this->connection->prepare('UPDATE tbl_16_m16_electronic_invoices SET subtotal_minor=:subtotal,tax_minor=:tax,total_minor=:total,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company');
        $u->execute([':subtotal'=>$subtotal,':tax'=>$tax,':total'=>$subtotal+$tax,':id'=>$id,':company'=>$company]);
        return ['lines'=>count($lines),'subtotal'=>$subtotal,'tax'=>$tax,'total'=>$subtotal+$tax];
    }
}
