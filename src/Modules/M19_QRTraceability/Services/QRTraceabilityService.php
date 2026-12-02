<?php
declare(strict_types=1);
namespace App\Modules\M19_QRTraceability\Services;

use App\Core\Support\TenantEntityService;
use App\Core\Support\ValidationException;
use App\Core\Support\PublicBaseUrl;
use App\Core\Support\QrCodeRenderer;
use App\Modules\M19_QRTraceability\Models\ModuleCatalog;
use App\Modules\M19_QRTraceability\Repositories\ModuleRepository;
use App\Modules\M06_Audit\Services\AuditPublisher;
use App\Modules\M05_UserAccess\Services\AuthService;
use PDO;
use Throwable;

final class QRTraceabilityService extends TenantEntityService
{
    private array $lastActionResult=[];
    private string $pendingToken='';
    private readonly string $keyPath;
    private const TARGETS=[
        'M04'=>['products'=>'tbl_16_m4_products','warehouse_locations'=>'tbl_16_m4_warehouse_locations'],
        'M08'=>['assets'=>'tbl_16_m8_assets','work_orders'=>'tbl_16_m8_work_orders'],
        'M11'=>['purchase_orders'=>'tbl_16_m11_purchase_orders'],
        'M12'=>['customers'=>'tbl_16_m12_customers','sales'=>'tbl_16_m12_sales'],
        'M14'=>['documents'=>'tbl_16_m14_documents'],
        'M16'=>['electronic_invoices'=>'tbl_16_m16_electronic_invoices'],
    ];

    public function __construct(PDO $db,?AuditPublisher $audit=null,?AuthService $auth=null,?string $keyPath=null)
    { $catalog=ModuleCatalog::load();parent::__construct($db,$catalog,new ModuleRepository($db,$catalog),$audit,$auth);$this->keyPath=$keyPath??dirname(__DIR__,4).'/var/private/keys/qr-hmac.key'; }

    public function createProductIdentifier(int $companyId,int $productId):int
    {
        if($companyId<1||$productId<1||($this->tenantContext!==null&&$this->tenantContext->companyId!==$companyId))throw new ValidationException('El producto QR no pertenece a la empresa activa.');
        $product=$this->connection->prepare('SELECT 1 FROM tbl_16_m4_products WHERE id=:id AND company_id=:company');
        $product->execute([':id'=>$productId,':company'=>$companyId]);
        if($product->fetchColumn()===false)throw new ValidationException('El producto QR no existe o pertenece a otra empresa.');

        $existing=$this->connection->prepare("SELECT id,qr_token_hash FROM tbl_16_m19_qr_identifiers WHERE company_id=:company AND module_code='M04' AND entity_type='products' AND entity_id=:product AND status='ACTIVE' ORDER BY id LIMIT 1");
        $existing->execute([':company'=>$companyId,':product'=>$productId]);
        $existingRow=$existing->fetch(PDO::FETCH_ASSOC);
        if(is_array($existingRow)){
            $id=(int)$existingRow['id'];
            $token=$this->productToken($id,$companyId,$productId);
            $hash=hash('sha256',$token);
            if(!hash_equals((string)$existingRow['qr_token_hash'],$hash)){
                $this->connection->prepare('UPDATE tbl_16_m19_qr_identifiers SET qr_token_hash=:hash WHERE id=:id AND company_id=:company AND status=\'ACTIVE\'')
                    ->execute([':hash'=>$hash,':id'=>$id,':company'=>$companyId]);
            }
            return $id;
        }

        $keyReference=$this->activeKeyReference($companyId);
        $insert=$this->connection->prepare("INSERT INTO tbl_16_m19_qr_identifiers(company_id,module_code,entity_type,entity_id,key_reference_id,qr_token_hash,created_by_user_id) VALUES(:company,'M04','products',:product,:key,:hash,:actor)");
        $insert->execute([
            ':company'=>$companyId,
            ':product'=>$productId,
            ':key'=>$keyReference,
            ':hash'=>hash('sha256','pending|'.bin2hex(random_bytes(16))),
            ':actor'=>$this->currentActorId(),
        ]);
        $id=(int)$this->connection->lastInsertId();
        $token=$this->productToken($id,$companyId,$productId);
        $this->connection->prepare('UPDATE tbl_16_m19_qr_identifiers SET qr_token_hash=:hash WHERE id=:id AND company_id=:company')
            ->execute([':hash'=>hash('sha256',$token),':id'=>$id,':company'=>$companyId]);
        $this->publishAudit('QR_ISSUED','m19_qr_identifiers',(string)$id,$companyId,['target_module'=>'M04','target_type'=>'products','target_id'=>$productId]);
        return $id;
    }

    public function productIdentifiers(array $filters=[]):array
    {
        $company=$this->tenantContext?->companyId;
        if($company===null)throw new ValidationException('Se requiere una empresa autenticada para consultar los códigos QR.');
        $search=trim((string)($filters['q']??''));
        $sql="SELECT q.id qr_id,q.entity_id product_id,q.qr_token_hash,q.created_at,p.sku,p.product_name,p.status product_status
              FROM tbl_16_m19_qr_identifiers q
              JOIN tbl_16_m4_products p ON p.id=q.entity_id AND p.company_id=q.company_id
              WHERE q.company_id=:company AND q.module_code='M04' AND q.entity_type='products' AND q.status='ACTIVE'
                AND (q.expires_at IS NULL OR q.expires_at>CURRENT_TIMESTAMP)";
        $parameters=[':company'=>$company];
        if($search!==''){$sql.=' AND (p.sku LIKE :search OR p.product_name LIKE :search)';$parameters[':search']='%'.substr($search,0,120).'%';}
        $sql.=' ORDER BY q.created_at DESC,q.id DESC LIMIT 200';
        $statement=$this->connection->prepare($sql);
        $statement->execute($parameters);
        $rows=$statement->fetchAll(PDO::FETCH_ASSOC);
        return array_values(array_filter($rows,function(array $row)use($company):bool{
            return hash_equals((string)$row['qr_token_hash'],hash('sha256',$this->productToken((int)$row['qr_id'],$company,(int)$row['product_id'])));
        }));
    }

    public function productQrSvg(int $identifierId):string
    {
        return QrCodeRenderer::svg($this->productQrUrl($identifierId));
    }

    public function productQrUrl(int $identifierId):string
    {
        $company=$this->tenantContext?->companyId;
        if($company===null)throw new ValidationException('Se requiere una empresa autenticada para generar el código QR.');
        $row=$this->productQrDetails($identifierId);
        $token=$this->productToken($identifierId,$company,(int)$row['product_id']);
        return PublicBaseUrl::get().'/qr/product?t='.rawurlencode($token);
    }

    public function productQrDetails(int $identifierId):array
    {
        $company=$this->tenantContext?->companyId;
        if($company===null)throw new ValidationException('Se requiere una empresa autenticada para consultar el código QR.');
        $query=$this->connection->prepare("SELECT q.entity_id product_id,q.qr_token_hash,q.created_at,p.sku,p.product_name
            FROM tbl_16_m19_qr_identifiers q JOIN tbl_16_m4_products p ON p.id=q.entity_id AND p.company_id=q.company_id
            WHERE q.id=:id AND q.company_id=:company AND q.module_code='M04' AND q.entity_type='products' AND q.status='ACTIVE' AND (q.expires_at IS NULL OR q.expires_at>CURRENT_TIMESTAMP)");
        $query->execute([':id'=>$identifierId,':company'=>$company]);
        $row=$query->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))throw new ValidationException('El código QR no existe, venció o pertenece a otra empresa.');
        $token=$this->productToken($identifierId,$company,(int)$row['product_id']);
        if(!hash_equals((string)$row['qr_token_hash'],hash('sha256',$token)))throw new ValidationException('El código QR requiere una reemisión autorizada.');
        return $row;
    }

    public function resolveProductToken(string $token):array
    {
        $parts=$this->verifiedToken($token);
        if(count($parts)!==5||$parts[0]!=='S16P'||$parts[1]!=='1'||!ctype_digit($parts[2])||!ctype_digit($parts[3])||!ctype_digit($parts[4]))throw new ValidationException('El código QR de producto no es válido.');
        [$identifierId,$companyId,$productId]=array_map('intval',array_slice($parts,2));
        if(min($identifierId,$companyId,$productId)<1||$token!==$this->productToken($identifierId,$companyId,$productId))throw new ValidationException('El código QR de producto no es válido.');
        $query=$this->connection->prepare("SELECT q.qr_token_hash,p.sku,p.product_name,p.description,p.status,p.company_id,c.category_name,u.unit_name,u.symbol
            FROM tbl_16_m19_qr_identifiers q
            JOIN tbl_16_m4_products p ON p.id=q.entity_id AND p.company_id=q.company_id
            LEFT JOIN tbl_16_m4_product_categories c ON c.id=p.category_id AND c.company_id=p.company_id
            LEFT JOIN tbl_16_m4_units_of_measure u ON u.id=p.base_unit_id
            WHERE q.id=:id AND q.company_id=:company AND q.module_code='M04' AND q.entity_type='products' AND q.entity_id=:product
              AND q.status='ACTIVE' AND (q.expires_at IS NULL OR q.expires_at>CURRENT_TIMESTAMP)");
        $query->execute([':id'=>$identifierId,':company'=>$companyId,':product'=>$productId]);
        $row=$query->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)||!hash_equals((string)$row['qr_token_hash'],hash('sha256',$token)))throw new ValidationException('El producto no existe o el código QR fue revocado.');
        return [
            'company_id'=>$companyId,
            'sku'=>(string)$row['sku'],
            'product_name'=>(string)$row['product_name'],
            'description'=>(string)($row['description']??''),
            'category'=>(string)($row['category_name']??'Sin categoría'),
            'unit'=>(string)($row['unit_name']??$row['symbol']??''),
            'status'=>(string)$row['status'],
            'product_id'=>$productId,
        ];
    }

    public function companyPortalUrl(int $companyId):string
    {
        if($companyId<1||($this->tenantContext!==null&&$this->tenantContext->companyId!==$companyId))throw new ValidationException('La empresa del QR no coincide con la sesión activa.');
        $token=$this->base64Url('S16C|1|'.$companyId).'.'.$this->base64Url(hash_hmac('sha256','S16C|1|'.$companyId,$this->signingKey(),true));
        return PublicBaseUrl::get().'/qr/company?t='.rawurlencode($token);
    }

    public function resolveCompanyToken(string $token):int
    {
        $parts=$this->verifiedToken($token);
        if(count($parts)!==3||$parts[0]!=='S16C'||$parts[1]!=='1'||!ctype_digit($parts[2])||(int)$parts[2]<1)throw new ValidationException('El código QR empresarial no es válido.');
        $company=(int)$parts[2];
        if($token!==$this->base64Url('S16C|1|'.$company).'.'.$this->base64Url(hash_hmac('sha256','S16C|1|'.$company,$this->signingKey(),true)))throw new ValidationException('El código QR empresarial no es válido.');
        $query=$this->connection->prepare("SELECT 1 FROM tbl_16_m1_companies WHERE id=:company AND status='ACTIVE'");
        $query->execute([':company'=>$company]);
        if($query->fetchColumn()===false)throw new ValidationException('La empresa del código QR no está disponible.');
        return $company;
    }

    public function companyPortalData(int $companyId):array
    {
        $companyQuery=$this->connection->prepare("SELECT trade_name,legal_name,country_code,default_currency_code,default_timezone FROM tbl_16_m1_companies WHERE id=:company AND status='ACTIVE'");
        $companyQuery->execute([':company'=>$companyId]);
        $company=$companyQuery->fetch(PDO::FETCH_ASSOC);
        if(!is_array($company))throw new ValidationException('La empresa del código QR no está disponible.');
        $branches=$this->connection->prepare('SELECT branch_name,branch_type,status FROM tbl_16_m1_branches WHERE company_id=:company ORDER BY branch_name');
        $branches->execute([':company'=>$companyId]);
        return ['company'=>$company,'branches'=>$branches->fetchAll(PDO::FETCH_ASSOC)];
    }

    public function productPrivateData(int $companyId,int $productId,int $userId):array
    {
        $this->assertPrivateViewer($companyId,$userId);
        $stock=$this->connection->prepare("SELECT COALESCE(SUM(CAST(b.quantity_on_hand AS REAL)),0) FROM tbl_16_m4_inventory_balances b
            JOIN tbl_16_m4_products p ON p.id=b.product_id AND p.company_id=b.company_id
            JOIN tbl_16_m4_warehouses w ON w.id=b.warehouse_id AND w.company_id=b.company_id
            WHERE b.company_id=:company AND b.product_id=:product AND w.branch_id IN(
                SELECT branch_id FROM rel_16_m5_user_branch_access
                WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))");
        $stock->execute([':company'=>$companyId,':product'=>$productId,':user'=>$userId]);
        return ['stock_units'=>(string)$stock->fetchColumn()];
    }

    private function assertPrivateViewer(int $companyId,?int $userId):void
    {
        $context=$this->tenantContext;
        if($userId===null||$userId<1||$context===null||$context->companyId!==$companyId||$context->userId!==$userId||!$context->allows('M04:inventory:read')){
            throw new ValidationException('La información privada requiere una sesión autorizada de la empresa propietaria.');
        }
    }

    public function insightsData(array $filters = []): array
    {
        $company=$this->tenantContext?->companyId;
        if($company===null)throw new ValidationException('Se requiere el contexto empresarial autenticado.');
        $status=$this->connection->prepare('SELECT status,COUNT(*) total FROM tbl_16_m19_qr_identifiers WHERE company_id=:company GROUP BY status ORDER BY status');$status->execute([':company'=>$company]);
        $events=$this->connection->prepare("SELECT validation_result,reason_code,COUNT(*) total FROM tbl_16_m19_qr_validation_events WHERE company_id=:company AND validated_at>=datetime('now','-30 days') GROUP BY validation_result,reason_code ORDER BY total DESC");$events->execute([':company'=>$company]);
        $recent=$this->connection->prepare('SELECT q.module_code,q.entity_type,q.entity_id,q.status,q.created_at,q.expires_at,q.revoked_at,COALESCE(k.key_reference_code,\'Clave no disponible\') key_code FROM tbl_16_m19_qr_identifiers q LEFT JOIN tbl_16_m19_cryptographic_key_references k ON k.id=q.key_reference_id AND k.company_id=q.company_id WHERE q.company_id=:company ORDER BY q.created_at DESC,q.id DESC LIMIT 30');$recent->execute([':company'=>$company]);
        $statusRows=array_map(static fn(array $r):array=>[$r['status'],$r['total']],$status->fetchAll(PDO::FETCH_ASSOC));
        $eventRows=array_map(static fn(array $r):array=>[$r['validation_result'],$r['reason_code']??'',$r['total']],$events->fetchAll(PDO::FETCH_ASSOC));
        $recentRows=array_map(static fn(array $r):array=>[$r['module_code'].' / '.$r['entity_type'].' #'.$r['entity_id'],$r['key_code'],$r['status'],$r['created_at'],$r['expires_at']??'Sin vencimiento',$r['revoked_at']??''], $recent->fetchAll(PDO::FETCH_ASSOC));
        $active=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m19_qr_identifiers WHERE company_id=:company AND status='ACTIVE'");$active->execute([':company'=>$company]);
        $validations=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m19_qr_validation_events WHERE company_id=:company AND validated_at>=datetime('now','-30 days')");$validations->execute([':company'=>$company]);
        $rejected=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m19_qr_validation_events WHERE company_id=:company AND validated_at>=datetime('now','-30 days') AND validation_result NOT IN('VALID','SUCCESS')");$rejected->execute([':company'=>$company]);
        return ['summary'=>['Códigos activos'=>(int)$active->fetchColumn(),'Validaciones últimos 30 días'=>(int)$validations->fetchColumn(),'Validaciones no satisfactorias'=>(int)$rejected->fetchColumn()],'sections'=>[
            ['title'=>'Códigos por estado','headers'=>['Estado','Cantidad'],'rows'=>$statusRows],
            ['title'=>'Resultados de validación · últimos 30 días','headers'=>['Resultado','Motivo','Cantidad'],'rows'=>$eventRows],
            ['title'=>'Códigos QR recientes','headers'=>['Entidad relacionada','Referencia criptográfica','Estado','Creado','Vence','Revocado'],'rows'=>$recentRows],
        ]];
    }

    public function dashboardSummary():array
    {
        $company=$this->tenantContext?->companyId??0;$q=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m19_qr_identifiers WHERE company_id=:company AND status='ACTIVE'");$q->execute([':company'=>$company]);$active=(int)$q->fetchColumn();
        $q=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m19_qr_validation_events WHERE company_id=:company AND validated_at>=datetime('now','-30 days')");$q->execute([':company'=>$company]);return ['Identificadores activos'=>$active,'Validaciones últimos 30 días'=>(int)$q->fetchColumn()];
    }

    protected function validateDomainValues(string $entity,array $values,?int $id):void
    {
        if($entity==='m19_qr_identifiers'){
            $module=(string)($values['module_code']??'');$type=(string)($values['entity_type']??'');$this->assertTarget($module,$type,(int)($values['entity_id']??0));
            if(!empty($values['expires_at'])&&strtotime((string)$values['expires_at'])===false)throw new ValidationException('La fecha de vencimiento del QR no es válida.');
        }
    }

    protected function prepareInsertValues(string $entity,array &$values):void
    {
        if($entity==='m19_qr_identifiers'){
            $actor=$this->currentActorId();if($actor!==null)$values['created_by_user_id']=$actor;
            $values['key_reference_id']=$this->activeKeyReference();
            $company=(int)($values['company_id']??$this->tenantContext?->companyId??0);$expires=$values['expires_at']??null;$expiry=$expires?strtotime((string)$expires):0;
            if($expiry!==0&&$expiry<=time())throw new ValidationException('La fecha de vencimiento debe ser futura.');
            $payload=implode('|',['S16','1',$company,(string)$values['module_code'],(string)$values['entity_type'],(int)$values['entity_id'],$expiry,bin2hex(random_bytes(12))]);
            $mac=hash_hmac('sha256',$payload,$this->signingKey(),true);$this->pendingToken=$this->base64Url($payload).'.'.$this->base64Url($mac);
            $values['qr_token_hash']=hash('sha256',$this->pendingToken);
        }
        parent::prepareInsertValues($entity,$values);
    }

    protected function afterInsert(string $entity,int $id,array $values):void
    {
        if($entity==='m19_qr_identifiers'&&$this->pendingToken!==''){
            $this->lastActionResult=['label'=>'Token QR creado (muéstrelo o guárdelo ahora; no se almacena en texto plano)','value'=>$this->pendingToken,'sensitive'=>true];
            $this->pendingToken='';
        }
        parent::afterInsert($entity,$id,$values);
    }

    public function availableActions(string $entity,array $row):array
    {
        if($entity!=='m19_qr_identifiers'||($row['status']??'')!=='ACTIVE')return [];
        return ['validate'=>'Validar token QR','revoke'=>'Revocar identificador'];
    }

    public function domainActionFields(string $entity,array $row,string $action):array
    {return $action==='validate'?[['name'=>'token','label'=>'Token QR completo','type'=>'text']]:[];}

    public function performAction(string $entity,int $id,string $action,array $input=[]):void
    {
        if($entity!=='m19_qr_identifiers')throw new ValidationException('La acción no corresponde a un identificador QR.');
        $company=$this->tenantContext?->companyId??0;$q=$this->connection->prepare('SELECT * FROM tbl_16_m19_qr_identifiers WHERE id=:id AND company_id=:company');$q->execute([':id'=>$id,':company'=>$company]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($row))throw new ValidationException('El identificador QR no existe.');
        if($action==='revoke'){
            if($row['status']!=='ACTIVE')throw new ValidationException('El identificador ya no está activo.');$u=$this->connection->prepare("UPDATE tbl_16_m19_qr_identifiers SET status='REVOKED',revoked_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company AND status='ACTIVE'");$u->execute([':id'=>$id,':company'=>$company]);if($u->rowCount()!==1)throw new ValidationException('El identificador cambió durante la operación.');$this->publishAudit('QR_REVOKED','m19_qr_identifiers',(string)$id,$company,[]);return;
        }
        if($action!=='validate')throw new ValidationException('Acción QR no disponible.');
        $token=trim((string)($input['token']??''));$result='INVALID';$reason='TOKEN_MISMATCH';
        if($token!==''&&hash_equals((string)$row['qr_token_hash'],hash('sha256',$token))&&$this->verifyToken($token,$row)){
            if($row['status']==='REVOKED'){$result='REVOKED';$reason='IDENTIFIER_REVOKED';}
            elseif($row['status']==='EXPIRED'){$result='EXPIRED';$reason='IDENTIFIER_EXPIRED';}
            elseif(!empty($row['expires_at'])&&strtotime((string)$row['expires_at'])<=time()){$result='EXPIRED';$reason='TOKEN_EXPIRED';$this->connection->prepare("UPDATE tbl_16_m19_qr_identifiers SET status='EXPIRED' WHERE id=:id AND company_id=:company AND status='ACTIVE'")->execute([':id'=>$id,':company'=>$company]);}
            else{$result='VALID';$reason='OK';}
        }
        $ip=(string)($_SERVER['REMOTE_ADDR']??'unknown');$ipHash=hash('sha256',$ip.'|'.$this->signingKey());$event=$this->connection->prepare('INSERT INTO tbl_16_m19_qr_validation_events(company_id,qr_identifier_id,validated_by_user_id,validation_result,reason_code,source_ip_hash) VALUES(:company,:qr,:actor,:result,:reason,:ip)');$event->execute([':company'=>$company,':qr'=>$id,':actor'=>$this->currentActorId(),':result'=>$result,':reason'=>$reason,':ip'=>$ipHash]);
        $this->publishAudit('QR_VALIDATED','m19_qr_identifiers',(string)$id,$company,['result'=>$result,'reason'=>$reason]);$this->lastActionResult=['label'=>'Resultado de validación QR','value'=>$result.' · '.$reason];
    }

    public function consumeActionResult():?array{$result=$this->lastActionResult?:null;$this->lastActionResult=[];return $result;}

    private function assertTarget(string $module,string $type,int $id):void
    {
        $table=self::TARGETS[$module][$type]??null;if($table===null||$id<1)throw new ValidationException('El módulo, tipo o identificador objetivo no está habilitado para trazabilidad QR.');
        $meta=$this->connection->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC);$names=array_column($meta,'name');if(!in_array('company_id',$names,true))throw new ValidationException('La entidad objetivo no tiene aislamiento por empresa.');
        $q=$this->connection->prepare('SELECT 1 FROM '.$table.' WHERE id=:id AND company_id=:company');$q->execute([':id'=>$id,':company'=>$this->tenantContext?->companyId??0]);if($q->fetchColumn()===false)throw new ValidationException('El registro objetivo no existe o pertenece a otra empresa.');
    }

    private function activeKeyReference(?int $companyOverride=null):int
    {
        $company=$companyOverride??$this->tenantContext?->companyId??0;$q=$this->connection->prepare("SELECT id FROM tbl_16_m19_cryptographic_key_references WHERE company_id=:company AND key_reference_code='LOCAL-QR-HMAC' AND status='ACTIVE' LIMIT 1");$q->execute([':company'=>$company]);$id=$q->fetchColumn();if($id!==false)return (int)$id;
        $s=$this->connection->prepare("INSERT INTO tbl_16_m19_cryptographic_key_references(company_id,key_reference_code,provider_code,external_key_uri,algorithm_code,key_purpose,status,created_by_user_id) VALUES(:company,'LOCAL-QR-HMAC','LOCAL_DEMO','local://qr-signing-key','HMAC-SHA256','QR_TOKEN','ACTIVE',:actor)");$s->execute([':company'=>$company,':actor'=>$this->currentActorId()]);return (int)$this->connection->lastInsertId();
    }

    private function productToken(int $identifierId,int $companyId,int $productId):string
    {
        $payload=implode('|',['S16P','1',$identifierId,$companyId,$productId]);
        return $this->base64Url($payload).'.'.$this->base64Url(hash_hmac('sha256',$payload,$this->signingKey(),true));
    }

    /** @return list<string> */
    private function verifiedToken(string $token):array
    {
        if(strlen($token)>256||preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D',$token)!==1)throw new ValidationException('El código QR no es válido.');
        [$encodedPayload,$encodedMac]=explode('.',$token,2);
        $payload=$this->base64UrlDecode($encodedPayload);
        $mac=$this->base64UrlDecode($encodedMac);
        if($payload===null||$mac===null||!hash_equals(hash_hmac('sha256',$payload,$this->signingKey(),true),$mac))throw new ValidationException('El código QR no es válido.');
        return explode('|',$payload);
    }

    private function signingKey():string
    {
        $configured=getenv('APP_QR_HMAC_KEY');if(is_string($configured)&&strlen($configured)>=32)return hash('sha256',$configured,true);
        $directory=dirname($this->keyPath);if(!is_dir($directory)&&!mkdir($directory,0700,true)&&!is_dir($directory))throw new \RuntimeException('No se pudo preparar la clave local de QR.');if(is_link($directory)||is_link($this->keyPath))throw new \RuntimeException('La ruta de clave QR no puede ser un enlace simbólico.');
        if(!is_file($this->keyPath)){$handle=@fopen($this->keyPath,'x');if($handle!==false){$key=random_bytes(32);fwrite($handle,$key);fflush($handle);if(function_exists('fsync'))@fsync($handle);fclose($handle);@chmod($this->keyPath,0600);} }
        $key=@file_get_contents($this->keyPath);if(!is_string($key)||strlen($key)!==32)throw new \RuntimeException('La clave local de QR no está disponible o tiene un formato incorrecto.');return $key;
    }

    private function verifyToken(string $token,array $row):bool
    {
        $parts=explode('.',$token);if(count($parts)!==2)return false;$payload=$this->base64UrlDecode($parts[0]);$mac=$this->base64UrlDecode($parts[1]);if($payload===null||$mac===null)return false;
        $expected=hash_hmac('sha256',$payload,$this->signingKey(),true);if(!hash_equals($expected,$mac))return false;
        $values=explode('|',$payload);if(count($values)!==8)return false;
        return count($values)===8&&$values[0]==='S16'&&$values[1]==='1'&&(int)$values[2]===(int)$row['company_id']&&$values[3]===(string)$row['module_code']&&$values[4]===(string)$row['entity_type']&&(int)$values[5]===(int)$row['entity_id']&&(int)$values[6]===(empty($row['expires_at'])?0:(int)strtotime((string)$row['expires_at']));
    }
    private function base64Url(string $value):string{return rtrim(strtr(base64_encode($value),'+/','-_'),'=');}
    private function base64UrlDecode(string $value):?string{$decoded=base64_decode(strtr($value,'-_','+/').str_repeat('=',(4-strlen($value)%4)%4),true);return $decoded===false?null:$decoded;}
}
