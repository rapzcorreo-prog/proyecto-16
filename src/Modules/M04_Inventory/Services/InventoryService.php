<?php
declare(strict_types=1);

namespace App\Modules\M04_Inventory\Services;

use App\Core\Support\EntityService;
use App\Core\Support\ValidationException;
use App\Core\Security\CompanyContext;
use App\Modules\M04_Inventory\Models\ModuleCatalog;
use App\Modules\M04_Inventory\Repositories\InventoryRepository;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M06_Audit\Models\AuditEvent;
use App\Modules\M06_Audit\Services\AuditPublisher;
use App\Modules\M19_QRTraceability\Services\QRTraceabilityService;
use PDO;
use Throwable;

final class InventoryService extends EntityService
{
    private ?string $newLotCode = null;

    public function __construct(PDO $connection,private readonly ?AuditPublisher $audit=null,private readonly ?AuthService $auth=null,private readonly ?QRTraceabilityService $qr=null)
    {parent::__construct($connection,ModuleCatalog::load(),new InventoryRepository($connection));}

    public function entity(string $key): array
    {
        $definition = parent::entity($key);
        if ($key === 'inventory_document_lines') {
            $definition['virtualFields'] = [
                'new_lot_code' => ['Código de lote nuevo (solo recepción)', 'text', false],
            ];
            $definition['fieldHelp']['new_lot_code'] = 'Use este campo únicamente al recibir un producto con control de lotes; se creará el lote dentro de esta recepción.';
        }
        return $definition;
    }

    public function save(string $entity, array $input, ?int $id = null): int
    {
        if($entity==='product_categories'&&$id!==null&&!array_key_exists('parent_category_id',$input)){
            $current=$this->find($entity,$id);
            if($current===null)throw new ValidationException('El registro solicitado ya no existe.');
            $input['parent_category_id']=$current['parent_category_id'];
        }
        $this->newLotCode = $entity === 'inventory_document_lines'
            ? trim((string) ($input['new_lot_code'] ?? ''))
            : null;
        try {
            return parent::save($entity, $input, $id);
        } finally {
            $this->newLotCode = null;
        }
    }

    public function options(string $entity,array $context=[]):array
    {
        if($this->tenantContext!==null){$context['company_id']=$this->tenantContext->companyId;$context['user_id']=$this->tenantContext->userId;}
        return $this->repository->options($entity,$context);
    }

    protected function validateDomainValues(string $entity,array $values,?int $id):void
    {
        if(in_array($entity,['inventory_document_lines','inventory_count_lines'],true)){
            foreach(['quantity','expected_quantity','counted_quantity'] as $key)if(isset($values[$key])&&$values[$key]!==null&&!preg_match('/^-?\d+(?:\.\d{1,6})?$/',(string)$values[$key]))throw new ValidationException('La cantidad admite hasta seis decimales.');
            if(isset($values['quantity'])&&bccomp((string)$values['quantity'],'0',6)<=0)throw new ValidationException('La cantidad del documento debe ser mayor que cero.');
            if(isset($values['counted_quantity'])&&$values['counted_quantity']!==null&&bccomp((string)$values['counted_quantity'],'0',6)<0)throw new ValidationException('El conteo no puede ser negativo.');
        }
        if($entity==='product_barcodes'&&bccomp((string)$values['quantity_in_base_unit'],'0',6)<=0)throw new ValidationException('La cantidad equivalente debe ser positiva.');
    }

    protected function prepareDomainValues(string $entity,array &$values,?int $id):void
    {
        $immutableFields = [
            'product_categories' => 'category_code',
            'units_of_measure' => 'unit_code',
            'warehouses' => 'warehouse_code',
            'warehouse_locations' => 'location_code',
            'price_lists' => 'price_list_code',
            'inventory_documents' => 'document_number',
            'inventory_count_sessions' => 'session_code',
        ];
        if ($id !== null && isset($immutableFields[$entity])) {
            $current = $this->find($entity, $id);
            if ($current === null) {
                throw new ValidationException('El registro solicitado ya no existe.');
            }
            $field = $immutableFields[$entity];
            $values[$field] = $current[$field];
        }

        if($entity==='product_categories'){$this->requireCompany((int)$values['company_id']);if($values['parent_category_id']!==null){$parent=$this->row('tbl_16_m4_product_categories',(int)$values['parent_category_id']);if((int)$parent['company_id']!==(int)$values['company_id'])throw new ValidationException('La categoría superior pertenece a otra empresa.');}}
        if($entity==='products'){$this->requireCompany((int)$values['company_id']);if($values['category_id']!==null){$r=$this->row('tbl_16_m4_product_categories',(int)$values['category_id']);if((int)$r['company_id']!==(int)$values['company_id'])throw new ValidationException('La categoría pertenece a otra empresa.');}}
        if($entity==='product_barcodes'){$p=$this->row('tbl_16_m4_products',(int)$values['product_id']);if((int)$p['company_id']!==(int)$values['company_id'])throw new ValidationException('El código de barras debe pertenecer a la empresa del producto.');}
        if($entity==='warehouses')$this->assertBranch((int)$values['company_id'],(int)$values['branch_id']);
        if($entity==='warehouse_locations'){$this->assertWarehouse((int)$values['warehouse_id'],$this->warehouseCompany((int)$values['warehouse_id']));if($values['parent_location_id']!==null){$parent=$this->row('tbl_16_m4_warehouse_locations',(int)$values['parent_location_id']);if((int)$parent['warehouse_id']!==(int)$values['warehouse_id'])throw new ValidationException('La ubicación superior debe pertenecer al mismo almacén.');}}
        if($entity==='price_lists')$this->requireCompany((int)$values['company_id']);
        if($entity==='product_prices'){$l=$this->row('tbl_16_m4_price_lists',(int)$values['price_list_id']);$p=$this->row('tbl_16_m4_products',(int)$values['product_id']);if((int)$l['company_id']!==(int)$values['company_id']||(int)$p['company_id']!==(int)$values['company_id'])throw new ValidationException('La lista, producto y precio deben pertenecer a la misma empresa.');}
        if($entity==='inventory_lots'){$p=$this->row('tbl_16_m4_products',(int)$values['product_id']);if((int)$p['company_id']!==(int)$values['company_id'])throw new ValidationException('El lote y producto deben pertenecer a la misma empresa.');if($values['warehouse_id']!==null)$this->assertWarehouse((int)$values['warehouse_id'],(int)$values['company_id']);}
        if($entity==='inventory_documents'){
            $companyId=(int)$values['company_id'];
            $branchId=(int)$values['branch_id'];
            $this->assertBranch($companyId,$branchId);
            foreach(['source_warehouse_id','destination_warehouse_id'] as $key){
                if($values[$key]!==null)$this->assertWarehouse((int)$values[$key],$companyId);
            }
            $type=(string)$values['document_type'];
            $requiresSource=in_array($type,['ISSUE','TRANSFER','ADJUSTMENT_OUT'],true);
            $requiresDestination=in_array($type,['RECEIPT','TRANSFER','ADJUSTMENT_IN'],true);
            if($requiresSource&&$values['source_warehouse_id']===null)throw new ValidationException('Seleccione el almacén de origen para esta operación.');
            if($requiresDestination&&$values['destination_warehouse_id']===null)throw new ValidationException('Seleccione el almacén de destino para esta operación.');
            if($type==='TRANSFER'&&(int)$values['source_warehouse_id']===(int)$values['destination_warehouse_id'])throw new ValidationException('El almacén de origen y destino deben ser distintos.');
            $primaryWarehouse=in_array($type,['RECEIPT','ADJUSTMENT_IN'],true)?$values['destination_warehouse_id']:$values['source_warehouse_id'];
            if($primaryWarehouse!==null)$this->assertWarehouseBranch((int)$primaryWarehouse,$companyId,$branchId);
            $actor=$this->actorId();if($actor!==null&&!isset($values['created_by_user_id']))$values['created_by_user_id']=$actor;
        }
        if($entity==='inventory_document_lines'){
            $doc=$this->row('tbl_16_m4_inventory_documents',(int)$values['document_id']);
            if($doc['status']!=='DRAFT')throw new ValidationException('Solo se editan líneas de documentos en borrador.');
            if((int)$doc['company_id']!==(int)$values['company_id'])throw new ValidationException('La línea debe pertenecer a la empresa del documento.');
            $p=$this->row('tbl_16_m4_products',(int)$values['product_id']);
            if((int)$p['company_id']!==(int)$values['company_id'])throw new ValidationException('El producto pertenece a otra empresa.');
            $values['unit_id']=(int)$p['base_unit_id'];
            $assignLineNumber=$id===null;
            if($id!==null){
                $current=$this->find($entity,$id);
                if($current===null)throw new ValidationException('El registro solicitado ya no existe.');
                $assignLineNumber=(int)$current['document_id']!==(int)$values['document_id'];
                if(!$assignLineNumber)$values['line_number']=(int)$current['line_number'];
            }
            if($assignLineNumber){$next=$this->connection->prepare('SELECT COALESCE(MAX(line_number),0)+1 FROM tbl_16_m4_inventory_document_lines WHERE document_id=:document');$next->execute([':document'=>(int)$values['document_id']]);$values['line_number']=(int)$next->fetchColumn();}
            if($this->newLotCode!==null&&$this->newLotCode!==''){
                if($id!==null||$doc['document_type']!=='RECEIPT'||$doc['destination_warehouse_id']===null){
                    throw new ValidationException('Solo puede generar un lote nuevo en una línea de recepción.');
                }
                if((int)$p['tracks_lot']!==1)throw new ValidationException('El producto no tiene activado el control de lotes.');
                if($values['lot_id']!==null)throw new ValidationException('Seleccione un lote existente o indique uno nuevo, no ambos.');
                if(strlen($this->newLotCode)>100)throw new ValidationException('El código del lote supera los 100 caracteres.');
                $this->assertWarehouse((int)$doc['destination_warehouse_id'],(int)$values['company_id']);
                $lot=$this->connection->prepare("INSERT INTO tbl_16_m4_inventory_lots(product_id,company_id,warehouse_id,lot_code,status) VALUES(:product,:company,:warehouse,:code,'ACTIVE')");
                $lot->execute([':product'=>(int)$values['product_id'],':company'=>(int)$values['company_id'],':warehouse'=>(int)$doc['destination_warehouse_id'],':code'=>$this->newLotCode]);
                $values['lot_id']=(int)$this->connection->lastInsertId();
            }
            if((int)$p['tracks_lot']===1&&$values['lot_id']===null)throw new ValidationException('Este producto exige seleccionar un lote existente o generar uno en la recepción.');
            if($values['lot_id']!==null){$lot=$this->row('tbl_16_m4_inventory_lots',(int)$values['lot_id']);if((int)$lot['product_id']!==(int)$values['product_id'])throw new ValidationException('El lote debe pertenecer al producto de la línea.');}
        }
        if($entity==='inventory_count_sessions'){$this->requireCompany((int)$values['company_id']);$this->assertWarehouse((int)$values['warehouse_id'],(int)$values['company_id']);$actor=$this->actorId();if($actor!==null)$values['created_by_user_id']=$actor;}
        if($entity==='inventory_count_lines'){
            $session=$this->row('tbl_16_m4_inventory_count_sessions',(int)$values['count_session_id']);
            if($session['status']!=='IN_PROGRESS')throw new ValidationException('La sesión debe estar en curso para editar conteos.');
            $p=$this->row('tbl_16_m4_products',(int)$values['product_id']);
            if((int)$session['company_id']!==(int)$values['company_id']||(int)$p['company_id']!==(int)$values['company_id'])throw new ValidationException('La sesión y el producto deben pertenecer a la misma empresa.');
            if((int)$p['tracks_lot']===1&&$values['lot_id']===null)throw new ValidationException('Este producto exige informar un lote.');
            if($values['lot_id']!==null){$lot=$this->row('tbl_16_m4_inventory_lots',(int)$values['lot_id']);if((int)$lot['product_id']!==(int)$values['product_id'])throw new ValidationException('El lote debe pertenecer al producto del conteo.');}
            if($values['warehouse_location_id']!==null){$loc=$this->row('tbl_16_m4_warehouse_locations',(int)$values['warehouse_location_id']);$warehouse=(int)$session['warehouse_id'];if((int)$loc['warehouse_id']!==$warehouse)throw new ValidationException('La ubicación debe pertenecer al almacén de la sesión.');}
            $recalculateExpected=$id===null;
            if($id!==null){
                $current=$this->find($entity,$id);
                if($current===null)throw new ValidationException('El registro solicitado ya no existe.');
                $recalculateExpected=(int)$current['count_session_id']!==(int)$values['count_session_id']
                    ||(int)$current['product_id']!==(int)$values['product_id']
                    ||!$this->sameNullableId($current['warehouse_location_id'],$values['warehouse_location_id'])
                    ||!$this->sameNullableId($current['lot_id'],$values['lot_id']);
                if(!$recalculateExpected)$values['expected_quantity']=(string)$current['expected_quantity'];
            }
            if($recalculateExpected){
                $balance=$this->connection->prepare('SELECT quantity_on_hand FROM tbl_16_m4_inventory_balances WHERE company_id=:company AND product_id=:product AND warehouse_id=:warehouse AND warehouse_location_id IS :location AND lot_id IS :lot');
                $balance->execute([':company'=>(int)$values['company_id'],':product'=>(int)$values['product_id'],':warehouse'=>(int)$session['warehouse_id'],':location'=>$values['warehouse_location_id'],':lot'=>$values['lot_id']]);
                $expected=$balance->fetchColumn();
                $values['expected_quantity']=$expected===false?'0':(string)$expected;
            }
            $values['counted_at']=$values['counted_quantity']!==null?gmdate('Y-m-d H:i:s'):null;
        }
    }

    private function sameNullableId(mixed $left,mixed $right):bool
    {
        if($left===null||$left==='')return $right===null||$right==='';
        return $right!==null&&$right!==''&&(int)$left===(int)$right;
    }

    protected function prepareInsertValues(string $entity,array &$values):void
    {
        $generated = [
            'product_categories' => ['tbl_16_m4_product_categories','category_code','CAT','company_id'],
            'units_of_measure' => ['tbl_16_m4_units_of_measure','unit_code','UNIT',null],
            'warehouses' => ['tbl_16_m4_warehouses','warehouse_code','WH','company_id'],
            'warehouse_locations' => ['tbl_16_m4_warehouse_locations','location_code','LOC','warehouse_id'],
            'price_lists' => ['tbl_16_m4_price_lists','price_list_code','PRICE','company_id'],
            'inventory_documents' => ['tbl_16_m4_inventory_documents','document_number','DOC','company_id'],
            'inventory_count_sessions' => ['tbl_16_m4_inventory_count_sessions','session_code','COUNT','company_id'],
        ];
        if (!isset($generated[$entity])) {
            return;
        }

        [$table,$column,$prefix,$scopeColumn]=$generated[$entity];
        if ($this->tenantContext === null && trim((string)($values[$column] ?? '')) !== '') {
            return;
        }
        $scopeId=$scopeColumn===null?null:(int)($values[$scopeColumn]??0);
        $values[$column]=$this->nextCode($table,$column,$prefix,$scopeColumn,$scopeId);
    }

    private function nextCode(string $table,string $column,string $prefix,?string $scopeColumn,?int $scopeId):string
    {
        $next=(int)$this->connection->query('SELECT COALESCE(MAX(id),0)+1 FROM '.$table)->fetchColumn();
        $query='SELECT 1 FROM '.$table.' WHERE '.$column.'=:code';
        if($scopeColumn!==null)$query.=' AND '.$scopeColumn.'=:scope';
        $statement=$this->connection->prepare($query.' LIMIT 1');
        do{
            $code=$prefix.'-'.str_pad((string)$next,6,'0',STR_PAD_LEFT);
            $parameters=[':code'=>$code];
            if($scopeColumn!==null)$parameters[':scope']=$scopeId;
            $statement->execute($parameters);
            $next++;
        }while($statement->fetchColumn()!==false);
        return $code;
    }

    protected function afterInsert(string $entity,int $id,array $values):void
    {
        if($entity==='products'&&$this->qr!==null){
            $this->qr->setTenantContext($this->tenantContext);
            $this->qr->createProductIdentifier((int)$values['company_id'],$id);
        }
    }

    public function postDocument(int $documentId,?int $locationId=null):void
    {
        if($this->tenantContext!==null){
            $own=$this->connection->prepare('SELECT company_id FROM tbl_16_m4_inventory_documents WHERE id=:id');
            $own->execute([':id'=>$documentId]);$company=$own->fetchColumn();
            if($company===false||(int)$company!==$this->tenantContext->companyId)throw new ValidationException('El documento no pertenece a la empresa activa.');
        }
        $ownsTransaction=!$this->connection->inTransaction();if($ownsTransaction)$this->connection->beginTransaction();try{$doc=$this->row('tbl_16_m4_inventory_documents',$documentId);if($doc['status']!=='DRAFT')throw new ValidationException('Solo se contabilizan documentos en borrador.');$s=$this->connection->prepare('SELECT * FROM tbl_16_m4_inventory_document_lines WHERE document_id=:id ORDER BY line_number');$s->execute([':id'=>$documentId]);$lines=$s->fetchAll();if($lines===[])throw new ValidationException('Agregue al menos una línea antes de contabilizar.');
            foreach($lines as $line){$qty=(string)$line['quantity'];$lotId=$line['lot_id']===null?null:(int)$line['lot_id'];$dest=(int)($doc['destination_warehouse_id']??$doc['source_warehouse_id']??0);$source=(int)($doc['source_warehouse_id']??0);$kind=(string)$doc['document_type'];
                if(in_array($kind,['RECEIPT','ADJUSTMENT_IN','COUNT_GAIN'],true))$this->postMovement($doc,$line,'IN',$qty,$dest,$lotId,$locationId);
                elseif(in_array($kind,['ISSUE','ADJUSTMENT_OUT','COUNT_LOSS'],true))$this->postMovement($doc,$line,'OUT','-'.ltrim($qty,'+'),$source?:$dest,$lotId,$locationId);
                elseif($kind==='TRANSFER'){$this->postMovement($doc,$line,'TRANSFER_OUT','-'.$qty,$source,$lotId,null);$this->postMovement($doc,$line,'TRANSFER_IN',$qty,(int)$doc['destination_warehouse_id'],$lotId,null);}
                else throw new ValidationException('Tipo de documento no admitido.');
            }
            $this->connection->prepare("UPDATE tbl_16_m4_inventory_documents SET status='POSTED',posted_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=:id")->execute([':id'=>$documentId]);
            $actor=$this->actorId();$this->audit?->publish(new AuditEvent('M04','INVENTORY_DOCUMENT_POSTED','inventory_document',(string)$documentId,$actor!==null?(string)$actor:null,[],(int)$doc['company_id'],(int)$doc['branch_id'],'SUCCESS','WEB','Documento de inventario contabilizado'));
            if($ownsTransaction)$this->connection->commit();
        }catch(Throwable $e){if($ownsTransaction&&$this->connection->inTransaction())$this->connection->rollBack();throw $e;}
    }

    public function startCountSession(int $id):void
    {
        $sql="UPDATE tbl_16_m4_inventory_count_sessions SET status='IN_PROGRESS',started_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND status='PLANNED'";
        $params=[':id'=>$id];
        if($this->tenantContext!==null){$sql.=' AND company_id=:company';$params[':company']=$this->tenantContext->companyId;}
        $s=$this->connection->prepare($sql);$s->execute($params);if($s->rowCount()!==1)throw new ValidationException('La sesión de conteo no está pendiente o no pertenece a la empresa activa.');
    }
    public function reconcileCountSession(int $id):void
    {
        $this->connection->beginTransaction();try{$session=$this->row('tbl_16_m4_inventory_count_sessions',$id);if($this->tenantContext!==null&&(int)$session['company_id']!==$this->tenantContext->companyId)throw new ValidationException('La sesión no pertenece a la empresa activa.');if($session['status']!=='IN_PROGRESS')throw new ValidationException('Solo se reconcilian sesiones en curso.');$s=$this->connection->prepare('SELECT * FROM tbl_16_m4_inventory_count_lines WHERE count_session_id=:id ORDER BY id');$s->execute([':id'=>$id]);$lines=$s->fetchAll();if($lines===[])throw new ValidationException('Agregue líneas de conteo antes de reconciliar.');$warehouse=$this->row('tbl_16_m4_warehouses',(int)$session['warehouse_id']);$adjustments=0;
            foreach($lines as $line){if($line['counted_quantity']===null)throw new ValidationException('Todas las líneas requieren cantidad contada.');$difference=bcsub((string)$line['counted_quantity'],(string)$line['expected_quantity'],6);if(bccomp($difference,'0',6)===0)continue;$gain=bccomp($difference,'0',6)>0;$quantity=str_starts_with($difference,'-')?substr($difference,1):$difference;$type=$gain?'COUNT_GAIN':'COUNT_LOSS';$number='COUNT-'.$session['session_code'].'-'.$line['id'];$doc=$this->connection->prepare('INSERT INTO tbl_16_m4_inventory_documents(company_id,branch_id,document_type,document_number,document_date,source_warehouse_id,destination_warehouse_id,created_by_user_id,notes) VALUES(:company,:branch,:type,:number,:date,:source,:dest,:actor,:notes)');$doc->execute([':company'=>(int)$session['company_id'],':branch'=>(int)$warehouse['branch_id'],':type'=>$type,':number'=>$number,':date'=>gmdate('Y-m-d'),':source'=>$gain?null:(int)$warehouse['id'],':dest'=>$gain?(int)$warehouse['id']:null,':actor'=>$this->actorId(),':notes'=>'Ajuste de conteo '.$session['session_code']]);$documentId=(int)$this->connection->lastInsertId();$product=$this->row('tbl_16_m4_products',(int)$line['product_id']);$insertLine=$this->connection->prepare('INSERT INTO tbl_16_m4_inventory_document_lines(document_id,company_id,line_number,product_id,unit_id,quantity,unit_cost_minor,lot_id,notes) VALUES(:document,:company,1,:product,:unit,:quantity,NULL,:lot,:notes)');$insertLine->execute([':document'=>$documentId,':company'=>(int)$session['company_id'],':product'=>(int)$line['product_id'],':unit'=>(int)$product['base_unit_id'],':quantity'=>$quantity,':lot'=>$line['lot_id'],':notes'=>'Conteo '.$session['session_code']]);$this->postDocument($documentId,$line['warehouse_location_id']===null?null:(int)$line['warehouse_location_id']);$adjustments++;}
            $this->connection->prepare("UPDATE tbl_16_m4_inventory_count_sessions SET status='RECONCILED',completed_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE id=:id")->execute([':id'=>$id]);$identity=$this->auth?->currentIdentity();$actor=is_array($identity)?(int)$identity['id']:null;$this->audit?->publish(new AuditEvent('M04','COUNT_RECONCILED','inventory_count_session',(string)$id,$actor!==null?(string)$actor:null,['adjustments'=>$adjustments],(int)$session['company_id'],null,'SUCCESS','WEB','Sesión de conteo reconciliada'));$this->connection->commit();
        }catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}
    }

    public function stockSummary():array
    {
        $company=$this->tenantContext?->companyId;
        if($company===null)return ['Productos activos'=>0,'Almacenes activos'=>0,'Unidades en stock'=>0,'Documentos pendientes'=>0];
        $branches='branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        $run=function(string $sql)use($company):int{$s=$this->connection->prepare($sql);$bindings=[':company'=>$company];if(str_contains($sql,':user'))$bindings[':user']=$this->tenantContext->userId;$s->execute($bindings);return (int)$s->fetchColumn();};
        return [
            'Productos activos'=>$run("SELECT COUNT(*) FROM tbl_16_m4_products WHERE company_id=:company AND status='ACTIVE'"),
            'Almacenes activos'=>$run("SELECT COUNT(*) FROM tbl_16_m4_warehouses WHERE company_id=:company AND status='ACTIVE' AND $branches"),
            'Unidades en stock'=>$run("SELECT COUNT(*) FROM tbl_16_m4_inventory_balances b JOIN tbl_16_m4_warehouses w ON w.id=b.warehouse_id AND w.company_id=b.company_id WHERE b.company_id=:company AND CAST(b.quantity_on_hand AS REAL)>0 AND w.$branches"),
            'Documentos pendientes'=>$run("SELECT COUNT(*) FROM tbl_16_m4_inventory_documents WHERE company_id=:company AND status='DRAFT' AND $branches"),
        ];
    }

    public function analyticsData(array $filters=[]):array
    {
        $context=$this->requireReportingContext();
        $branchId=$this->reportingBranch($filters,$context);
        $params=[':company'=>$context->companyId,':user'=>$context->userId];
        $warehouseScope='w.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        $warehouseScope.=$branchId!==null?' AND w.branch_id=:branch':'';
        if($branchId!==null)$params[':branch']=$branchId;
        $productFilters='';
        $query=trim((string)($filters['q']??''));
        if($query!==''){$productFilters.=' AND (p.sku LIKE :query OR p.product_name LIKE :query)';$params[':query']='%'.$query.'%';}
        $categoryId=(int)($filters['category_id']??0);
        if($categoryId>0){$productFilters.=' AND p.category_id=:category';$params[':category']=$categoryId;}
        $status=(string)($filters['status']??'');
        if($status!==''){if(!in_array($status,['ACTIVE','INACTIVE'],true))throw new ValidationException('El estado de producto no es válido.');$productFilters.=' AND p.status=:status';$params[':status']=$status;}

        $productSql=<<<'SQL'
WITH stock AS (
    SELECT b.product_id,SUM(CAST(b.quantity_on_hand AS REAL)) quantity_on_hand
    FROM tbl_16_m4_inventory_balances b
    JOIN tbl_16_m4_warehouses w ON w.id=b.warehouse_id AND w.company_id=b.company_id
    WHERE b.company_id=:company AND {warehouse_scope}
    GROUP BY b.product_id
), outbound AS (
    SELECT m.product_id,SUM(ABS(CAST(m.quantity_delta AS REAL))) quantity_out
    FROM tbl_16_m4_inventory_movements m
    JOIN tbl_16_m4_warehouses w ON w.id=m.warehouse_id AND w.company_id=m.company_id
    JOIN tbl_16_m4_inventory_documents d ON d.id=m.document_id AND d.company_id=m.company_id AND d.status='POSTED'
    WHERE m.company_id=:company AND {warehouse_scope} AND m.movement_type='OUT'
      AND m.occurred_at>=datetime('now','-30 days')
    GROUP BY m.product_id
), costs AS (
    SELECT m.product_id,m.unit_cost_minor
    FROM tbl_16_m4_inventory_movements m
    JOIN tbl_16_m4_warehouses w ON w.id=m.warehouse_id AND w.company_id=m.company_id
    JOIN tbl_16_m4_inventory_documents d ON d.id=m.document_id AND d.company_id=m.company_id AND d.status='POSTED'
    WHERE m.company_id=:company AND {warehouse_scope} AND m.unit_cost_minor IS NOT NULL
      AND m.movement_type IN ('IN','TRANSFER_IN')
      AND m.id=(SELECT m2.id FROM tbl_16_m4_inventory_movements m2
        JOIN tbl_16_m4_warehouses w2 ON w2.id=m2.warehouse_id AND w2.company_id=m2.company_id
        JOIN tbl_16_m4_inventory_documents d2 ON d2.id=m2.document_id AND d2.company_id=m2.company_id AND d2.status='POSTED'
        WHERE m2.company_id=:company AND m2.product_id=m.product_id AND {warehouse_scope_2}
          AND m2.unit_cost_minor IS NOT NULL AND m2.movement_type IN ('IN','TRANSFER_IN')
        ORDER BY m2.occurred_at DESC,m2.id DESC LIMIT 1)
)
SELECT p.id,p.sku,p.product_name,p.category_id,COALESCE(c.category_name,'Sin categoría') category_name,
       u.symbol,COALESCE(s.quantity_on_hand,0) quantity_on_hand,COALESCE(o.quantity_out,0) quantity_out_30d,
       costs.unit_cost_minor,CASE WHEN COALESCE(o.quantity_out,0)>0
         THEN COALESCE(s.quantity_on_hand,0)/(COALESCE(o.quantity_out,0)/30.0) END days_cover
FROM tbl_16_m4_products p
LEFT JOIN tbl_16_m4_product_categories c ON c.id=p.category_id AND c.company_id=p.company_id
JOIN tbl_16_m4_units_of_measure u ON u.id=p.base_unit_id
LEFT JOIN stock s ON s.product_id=p.id
LEFT JOIN outbound o ON o.product_id=p.id
LEFT JOIN costs ON costs.product_id=p.id
WHERE p.company_id=:company {product_filters}
ORDER BY p.product_name COLLATE NOCASE,p.id
SQL;
        $productSql=str_replace(
            ['{warehouse_scope}','{warehouse_scope_2}','{product_filters}'],
            [$warehouseScope,str_replace(['w.','w.branch_id'],['w2.','w2.branch_id'],$warehouseScope),$productFilters],
            $productSql,
        );
        $statement=$this->connection->prepare($productSql);
        $statement->execute($params);
        $products=$statement->fetchAll(PDO::FETCH_ASSOC);
        $totalValue=0;
        foreach($products as &$product){
            $product['days_cover']=$product['days_cover']===null?null:(float)$product['days_cover'];
            $product['availability']=(float)$product['quantity_on_hand']<=0?'AGOTADO':
                ($product['days_cover']!==null&&$product['days_cover']<=7?'PRÓXIMO A AGOTARSE':'DISPONIBLE');
            if($product['unit_cost_minor']!==null)$totalValue+=(float)$product['quantity_on_hand']*(int)$product['unit_cost_minor'];
        }
        unset($product);
        $movementParams=[':company'=>$context->companyId,':user'=>$context->userId];
        if($branchId!==null)$movementParams[':branch']=$branchId;
        $movementQuery=$this->connection->prepare(
            "SELECT m.id,m.product_id,p.sku,p.product_name,m.movement_type,m.quantity_delta,m.unit_cost_minor,
                    m.occurred_at,d.document_number,w.warehouse_name,b.branch_name
             FROM tbl_16_m4_inventory_movements m
             JOIN tbl_16_m4_products p ON p.id=m.product_id AND p.company_id=m.company_id
             JOIN tbl_16_m4_warehouses w ON w.id=m.warehouse_id AND w.company_id=m.company_id
             JOIN tbl_16_m1_branches b ON b.id=w.branch_id AND b.company_id=w.company_id
             JOIN tbl_16_m4_inventory_documents d ON d.id=m.document_id AND d.company_id=m.company_id
             WHERE m.company_id=:company AND $warehouseScope
             ORDER BY m.occurred_at DESC,m.id DESC LIMIT 50",
        );
        $movementQuery->execute($movementParams);
        $branchQuery=$this->connection->prepare(
            "SELECT b.id,b.branch_code,b.branch_name FROM tbl_16_m1_branches b
             WHERE b.company_id=:company AND b.status='ACTIVE'
               AND b.id IN (SELECT branch_id FROM rel_16_m5_user_branch_access
                 WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
             ORDER BY b.branch_name",
        );
        $branchQuery->execute([':company'=>$context->companyId,':user'=>$context->userId]);
        $categoryQuery=$this->connection->prepare("SELECT id,category_name FROM tbl_16_m4_product_categories WHERE company_id=:company AND status='ACTIVE' ORDER BY category_name");
        $categoryQuery->execute([':company'=>$context->companyId]);
        $countQuery=$this->connection->prepare(
            "SELECT COUNT(*) FROM tbl_16_m4_inventory_count_sessions s
             JOIN tbl_16_m4_warehouses w ON w.id=s.warehouse_id AND w.company_id=s.company_id
             WHERE s.company_id=:company AND $warehouseScope",
        );
        $countQuery->execute([':company'=>$context->companyId,':user'=>$context->userId]+($branchId!==null?[':branch'=>$branchId]:[]));

        $productsByRotation=$products;
        usort($productsByRotation,static fn(array $a,array $b):int=>((float)$b['quantity_out_30d']<=>(float)$a['quantity_out_30d']));
        $leastRotated=array_values(array_filter($products,static fn(array $p):bool=>(float)$p['quantity_on_hand']>0));
        usort($leastRotated,static fn(array $a,array $b):int=>((float)$a['quantity_out_30d']<=>(float)$b['quantity_out_30d']));
        $stockCount=count(array_filter($products,static fn(array $p):bool=>(float)$p['quantity_on_hand']>0));
        $outCount=count(array_filter($products,static fn(array $p):bool=>$p['availability']==='AGOTADO'));
        $lowCount=count(array_filter($products,static fn(array $p):bool=>$p['availability']==='PRÓXIMO A AGOTARSE'));
        $data=[
            'filters'=>['q'=>$query,'branch_id'=>$branchId,'category_id'=>$categoryId,'status'=>$status],
            'branches'=>$branchQuery->fetchAll(PDO::FETCH_ASSOC),
            'categories'=>$categoryQuery->fetchAll(PDO::FETCH_ASSOC),
            'products'=>$products,
            'stock_by_warehouse'=>$this->stockByWarehouse($context,$branchId,$query),
            'movements'=>$movementQuery->fetchAll(PDO::FETCH_ASSOC),
            'counts'=>(int)$countQuery->fetchColumn(),
            'summary'=>[
                'Productos con saldo'=>$stockCount,
                'Productos agotados'=>$outCount,
                'Próximos a agotarse (7 días)'=>$lowCount,
                'Valor con costo disponible'=>round($totalValue),
                'Conteos registrados'=>(int)$countQuery->fetchColumn(),
            ],
            'rotation'=>array_slice($productsByRotation,0,8),
            'least_rotation'=>array_slice($leastRotated,0,8),
        ];
        $productId=(int)($filters['product_id']??0);
        if($productId>0)$data['profile']=$this->productProfile($productId);
        return $data;
    }

    public function productProfile(int $productId):array
    {
        $context=$this->requireReportingContext();
        $product=$this->connection->prepare(
            "SELECT p.*,COALESCE(c.category_name,'Sin categoría') category_name,u.symbol
             FROM tbl_16_m4_products p
             LEFT JOIN tbl_16_m4_product_categories c ON c.id=p.category_id AND c.company_id=p.company_id
             JOIN tbl_16_m4_units_of_measure u ON u.id=p.base_unit_id
             WHERE p.id=:id AND p.company_id=:company",
        );
        $product->execute([':id'=>$productId,':company'=>$context->companyId]);
        $row=$product->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))throw new ValidationException('El producto no existe en la empresa activa.');
        $branchScope='w.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        $params=[':product'=>$productId,':company'=>$context->companyId,':user'=>$context->userId];
        $stock=$this->connection->prepare("SELECT w.id warehouse_id,w.warehouse_name,b.branch_name,
            l.location_code,lot.lot_code,CAST(bal.quantity_on_hand AS REAL) quantity_on_hand
            FROM tbl_16_m4_inventory_balances bal
            JOIN tbl_16_m4_warehouses w ON w.id=bal.warehouse_id AND w.company_id=bal.company_id
            JOIN tbl_16_m1_branches b ON b.id=w.branch_id AND b.company_id=w.company_id
            LEFT JOIN tbl_16_m4_warehouse_locations l ON l.id=bal.warehouse_location_id AND l.warehouse_id=w.id
            LEFT JOIN tbl_16_m4_inventory_lots lot ON lot.id=bal.lot_id AND lot.product_id=bal.product_id
            WHERE bal.company_id=:company AND bal.product_id=:product AND $branchScope ORDER BY b.branch_name,w.warehouse_name,l.location_code,lot.lot_code");
        $stock->execute($params);
        $movements=$this->connection->prepare("SELECT m.movement_type,m.quantity_delta,m.unit_cost_minor,m.occurred_at,d.document_number,
            p.sku,p.product_name,w.warehouse_name
            FROM tbl_16_m4_inventory_movements m
            JOIN tbl_16_m4_products p ON p.id=m.product_id AND p.company_id=m.company_id
            JOIN tbl_16_m4_warehouses w ON w.id=m.warehouse_id AND w.company_id=m.company_id
            JOIN tbl_16_m4_inventory_documents d ON d.id=m.document_id AND d.company_id=m.company_id
            WHERE m.company_id=:company AND m.product_id=:product AND $branchScope
            ORDER BY m.occurred_at DESC,m.id DESC LIMIT 30");
        $movements->execute($params);
        $purchases=$this->connection->prepare("SELECT po.id,po.order_number,po.order_date,po.status,s.supplier_name,l.quantity,l.unit_price_minor,po.currency_code,b.branch_name
            FROM tbl_16_m11_purchase_order_lines l
            JOIN tbl_16_m11_purchase_orders po ON po.id=l.purchase_order_id AND po.company_id=l.company_id
            JOIN tbl_16_m11_suppliers s ON s.id=po.supplier_id AND s.company_id=po.company_id
            JOIN tbl_16_m1_branches b ON b.id=po.branch_id AND b.company_id=po.company_id
            WHERE l.company_id=:company AND l.product_id=:product AND po.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
            ORDER BY po.order_date DESC,po.id DESC LIMIT 20");
        $purchases->execute($params);
        $sales=$this->connection->prepare("SELECT s.id,s.sale_number,s.occurred_at,s.status,s.total_minor,s.currency_code,
            l.quantity,l.unit_price_minor,l.discount_minor,l.line_total_minor,c.display_name customer_name,b.branch_name
            FROM tbl_16_m12_sale_lines l
            JOIN tbl_16_m12_sales s ON s.id=l.sale_id AND s.company_id=l.company_id
            LEFT JOIN tbl_16_m12_customers c ON c.id=s.customer_id AND c.company_id=s.company_id
            JOIN tbl_16_m1_branches b ON b.id=s.branch_id AND b.company_id=s.company_id
            WHERE l.company_id=:company AND l.product_id=:product AND s.branch_id IN
              (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
            ORDER BY s.occurred_at DESC,s.id DESC LIMIT 20");
        $sales->execute($params);
        return ['product'=>$row,'stock'=>$stock->fetchAll(PDO::FETCH_ASSOC),'movements'=>$movements->fetchAll(PDO::FETCH_ASSOC),'purchases'=>$purchases->fetchAll(PDO::FETCH_ASSOC),'sales'=>$sales->fetchAll(PDO::FETCH_ASSOC)];
    }

    private function stockByWarehouse(CompanyContext $context,?int $branchId,string $query):array
    {
        $sql="SELECT p.id product_id,p.sku,p.product_name,w.id warehouse_id,w.warehouse_name,b.branch_name,
              SUM(CAST(bal.quantity_on_hand AS REAL)) quantity_on_hand
              FROM tbl_16_m4_inventory_balances bal
              JOIN tbl_16_m4_products p ON p.id=bal.product_id AND p.company_id=bal.company_id
              JOIN tbl_16_m4_warehouses w ON w.id=bal.warehouse_id AND w.company_id=bal.company_id
              JOIN tbl_16_m1_branches b ON b.id=w.branch_id AND b.company_id=w.company_id
              WHERE bal.company_id=:company AND w.branch_id IN
                (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))";
        $params=[':company'=>$context->companyId,':user'=>$context->userId];
        if($branchId!==null){$sql.=' AND w.branch_id=:branch';$params[':branch']=$branchId;}
        if($query!==''){$sql.=' AND (p.sku LIKE :query OR p.product_name LIKE :query)';$params[':query']='%'.$query.'%';}
        $sql.=' GROUP BY p.id,w.id ORDER BY b.branch_name,w.warehouse_name,p.product_name LIMIT 100';
        $statement=$this->connection->prepare($sql);$statement->execute($params);return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function requireReportingContext():CompanyContext
    {
        if(!$this->tenantContext instanceof CompanyContext)throw new ValidationException('Se requiere el contexto empresarial autenticado.');
        return $this->tenantContext;
    }

    private function reportingBranch(array $filters,CompanyContext $context):?int
    {
        $branch=(int)($filters['branch_id']??0);
        if($branch<1)return null;
        $statement=$this->connection->prepare("SELECT 1 FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND branch_id=:branch AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)");
        $statement->execute([':user'=>$context->userId,':company'=>$context->companyId,':branch'=>$branch]);
        if($statement->fetchColumn()===false)throw new ValidationException('La sucursal no está disponible para su usuario.');
        return $branch;
    }
    public function movementHistory(int $productId):array
    {$sql='SELECT m.*,d.document_number FROM tbl_16_m4_inventory_movements m JOIN tbl_16_m4_inventory_documents d ON d.id=m.document_id WHERE m.product_id=:product';if($this->tenantContext!==null)$sql.=' AND m.company_id=:company';$sql.=' ORDER BY m.occurred_at DESC,m.id DESC LIMIT 200';$s=$this->connection->prepare($sql);$s->bindValue(':product',$productId,PDO::PARAM_INT);if($this->tenantContext!==null)$s->bindValue(':company',$this->tenantContext->companyId,PDO::PARAM_INT);$s->execute();return $s->fetchAll();}

    protected function afterSave(string $entity,int $id,array $values,bool $created):void
    {
        $identity=$this->auth?->currentIdentity();$actor=is_array($identity)?(int)$identity['id']:null;$company=isset($values['company_id'])?(int)$values['company_id']:null;$branch=isset($values['branch_id'])?(int)$values['branch_id']:null;
        $this->audit?->publish(new AuditEvent('M04',$created?'ENTITY_CREATED':'ENTITY_UPDATED',$entity,(string)$id,$actor!==null?(string)$actor:null,['fields'=>array_keys($values)],$company,$branch,'SUCCESS','WEB',($created?'Registro creado: ':'Registro actualizado: ').$entity));
    }

    private function postMovement(array $doc,array $line,string $type,string $delta,int $warehouse,?int $lot,?int $locationId):void
    {
        if($warehouse<1)throw new ValidationException('La operación requiere un almacén.');$this->assertWarehouse($warehouse,(int)$doc['company_id']);$q=$this->connection->prepare('SELECT id,quantity_on_hand FROM tbl_16_m4_inventory_balances WHERE company_id=:company AND product_id=:product AND warehouse_id=:warehouse AND warehouse_location_id IS :location AND lot_id IS :lot');$q->execute([':company'=>(int)$doc['company_id'],':product'=>(int)$line['product_id'],':warehouse'=>$warehouse,':location'=>$locationId,':lot'=>$lot]);$balance=$q->fetch();$current=is_array($balance)?(string)$balance['quantity_on_hand']:'0';$next=bcadd($current,$delta,6);if(bccomp($next,'0',6)<0)throw new ValidationException('La operación dejaría una existencia negativa.');
        $insert=$this->connection->prepare('INSERT INTO tbl_16_m4_inventory_movements(company_id,document_id,document_line_id,product_id,warehouse_id,warehouse_location_id,lot_id,movement_type,quantity_delta,unit_cost_minor,performed_by_user_id) VALUES(:company,:document,:line,:product,:warehouse,:location,:lot,:type,:delta,:cost,:actor)');$insert->execute([':company'=>(int)$doc['company_id'],':document'=>(int)$doc['id'],':line'=>(int)$line['id'],':product'=>(int)$line['product_id'],':warehouse'=>$warehouse,':location'=>$locationId,':lot'=>$lot,':type'=>$type,':delta'=>$delta,':cost'=>$line['unit_cost_minor'],':actor'=>$this->actorId()]);
        if(is_array($balance))$this->connection->prepare('UPDATE tbl_16_m4_inventory_balances SET quantity_on_hand=:quantity,updated_at=CURRENT_TIMESTAMP WHERE id=:id')->execute([':quantity'=>$next,':id'=>(int)$balance['id']]);else $this->connection->prepare('INSERT INTO tbl_16_m4_inventory_balances(company_id,product_id,warehouse_id,warehouse_location_id,lot_id,quantity_on_hand) VALUES(:company,:product,:warehouse,:location,:lot,:quantity)')->execute([':company'=>(int)$doc['company_id'],':product'=>(int)$line['product_id'],':warehouse'=>$warehouse,':location'=>$locationId,':lot'=>$lot,':quantity'=>$next]);
    }
    private function row(string $table,int $id):array{$tenantTables=['tbl_16_m4_product_categories','tbl_16_m4_products','tbl_16_m4_warehouses','tbl_16_m4_price_lists','tbl_16_m4_inventory_lots','tbl_16_m4_inventory_documents','tbl_16_m4_inventory_document_lines','tbl_16_m4_inventory_count_sessions','tbl_16_m4_inventory_count_lines'];$sql='SELECT * FROM '.$table.' WHERE id=:id';if($this->tenantContext!==null&&in_array($table,$tenantTables,true))$sql.=' AND company_id=:company';$s=$this->connection->prepare($sql);$s->bindValue(':id',$id,PDO::PARAM_INT);if($this->tenantContext!==null&&in_array($table,$tenantTables,true))$s->bindValue(':company',$this->tenantContext->companyId,PDO::PARAM_INT);$s->execute();$row=$s->fetch();if(!is_array($row))throw new ValidationException('La referencia indicada no existe.');return $row;}
    private function requireCompany(int $id):void{$this->row('tbl_16_m1_companies',$id);}
    private function assertBranch(int $company,int $branch):void
    {
        $s=$this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m1_branches WHERE id=:branch AND company_id=:company');$s->execute([':branch'=>$branch,':company'=>$company]);
        if((int)$s->fetchColumn()!==1)throw new ValidationException('La sucursal no pertenece a la empresa seleccionada.');
        if($this->tenantContext!==null){$access=$this->connection->prepare('SELECT 1 FROM rel_16_m5_user_branch_access WHERE user_id=:user AND branch_id=:branch AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP) LIMIT 1');$access->execute([':user'=>$this->tenantContext->userId,':branch'=>$branch,':company'=>$company]);if($access->fetchColumn()===false)throw new ValidationException('No tiene acceso vigente a la sucursal seleccionada.');}
    }
    private function assertWarehouse(int $warehouse,int $company):void
    {
        $s=$this->connection->prepare('SELECT branch_id FROM tbl_16_m4_warehouses WHERE id=:warehouse AND company_id=:company');$s->execute([':warehouse'=>$warehouse,':company'=>$company]);$branch=$s->fetchColumn();
        if($branch===false)throw new ValidationException('El almacén no pertenece a la empresa seleccionada.');
        if($this->tenantContext!==null)$this->assertBranch($company,(int)$branch);
    }
    private function assertWarehouseBranch(int $warehouse,int $company,int $branchId):void
    {
        $statement=$this->connection->prepare('SELECT branch_id FROM tbl_16_m4_warehouses WHERE id=:warehouse AND company_id=:company');
        $statement->execute([':warehouse'=>$warehouse,':company'=>$company]);
        $warehouseBranch=$statement->fetchColumn();
        if($warehouseBranch===false)throw new ValidationException('El almacén no pertenece a la empresa seleccionada.');
        if((int)$warehouseBranch!==$branchId)throw new ValidationException('Los almacenes deben pertenecer a la sucursal del documento.');
        $this->assertBranch($company,$branchId);
    }
    private function warehouseCompany(int $warehouse):int{return (int)$this->row('tbl_16_m4_warehouses',$warehouse)['company_id'];}
    private function actorId():?int{$identity=$this->auth?->currentIdentity();return is_array($identity)?(int)$identity['id']:null;}
}
