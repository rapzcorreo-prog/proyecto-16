<?php
declare(strict_types=1);
namespace App\Modules\M14_Documents\Services;
use App\Core\Support\TenantEntityService;
use App\Core\Support\EntityCatalog;
use App\Modules\M14_Documents\Models\ModuleCatalog;
use App\Modules\M14_Documents\Repositories\ModuleRepository;
use App\Core\Support\ValidationException;
use PDO;
use App\Modules\M06_Audit\Services\AuditPublisher;
use App\Modules\M05_UserAccess\Services\AuthService;
use Throwable;
final class DocumentsService extends TenantEntityService
{
    public function __construct(PDO $db,?AuditPublisher $audit=null,?AuthService $auth=null,private readonly string $storageRoot=__DIR__.'/../../../../var/private/documents'){ $catalog=ModuleCatalog::load(); parent::__construct($db,$catalog,new ModuleRepository($db,$catalog),$audit,$auth); }
    public function uploadDocument(array $input,array $file):int
    {
        $company=$this->tenantContext?->companyId??0;$actor=$this->currentActorId();if($company<1||$actor===null)throw new ValidationException('Se requiere una sesión autenticada y una empresa activa.');
        $code=trim((string)($input['document_code']??''));$title=trim((string)($input['title']??''));$description=trim((string)($input['description']??''));$branchRaw=trim((string)($input['branch_id']??''));$branch=$branchRaw===''?null:(int)$branchRaw;
        if(preg_match('/^[A-Za-z0-9._-]{3,100}$/',$code)!==1||$title===''||strlen($title)>500)throw new ValidationException('Código o título documental inválido.');
        if($description!==''&&strlen($description)>5000)throw new ValidationException('La descripción supera el límite permitido.');
        if($branch!==null){$access=$this->connection->prepare('SELECT 1 FROM rel_16_m5_user_branch_access WHERE user_id=:user AND branch_id=:branch AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)');$access->execute([':user'=>$this->tenantContext->userId,':branch'=>$branch,':company'=>$company]);if($access->fetchColumn()===false)throw new ValidationException('No tiene acceso a la sucursal seleccionada.');}
        $tmp=$file['tmp_name']??'';$size=(int)($file['size']??0);$original=(string)($file['name']??'');if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_string($tmp)||!is_uploaded_file($tmp)||$size<1||$size>10*1024*1024)throw new ValidationException('Archivo ausente o superior a 10 MB.');
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($tmp);$allowed=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','text/plain'=>'txt'];if(!is_string($mime)||!isset($allowed[$mime]))throw new ValidationException('Tipo de archivo no permitido. Use PDF, JPEG, PNG o texto plano.');
        $safeName=basename(str_replace('\\','/',$original));$safeName=preg_replace('/[^A-Za-z0-9._ -]/u','_',$safeName)??'documento.'.$allowed[$mime];$safeName=substr($safeName,0,180);$hash=hash_file('sha256',$tmp);if(!is_string($hash))throw new ValidationException('No se pudo verificar el archivo.');
        $directory=rtrim($this->storageRoot,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.(string)$company;if(!is_dir($directory)&&!mkdir($directory,0700,true)&&!is_dir($directory))throw new \RuntimeException('No se pudo preparar almacenamiento privado.');$rootReal=realpath($this->storageRoot);$dirReal=realpath($directory);if($rootReal===false||$dirReal===false||!str_starts_with($dirReal,$rootReal.DIRECTORY_SEPARATOR)||is_link($this->storageRoot)||is_link($directory))throw new \RuntimeException('Ruta de almacenamiento fuera del directorio privado.');
        $opaque=bin2hex(random_bytes(16)).'.'.$allowed[$mime];$uri=(string)$company.'/'.$opaque;$target=$dirReal.DIRECTORY_SEPARATOR.$opaque;if(!move_uploaded_file($tmp,$target))throw new \RuntimeException('No se pudo guardar el archivo en almacenamiento privado.');@chmod($target,0600);
        $this->connection->beginTransaction();try{$doc=$this->connection->prepare("INSERT INTO tbl_16_m14_documents(company_id,branch_id,owner_user_id,document_code,title,description,mime_type,file_name,file_size_bytes,storage_uri,checksum_sha256,status) VALUES(:company,:branch,:owner,:code,:title,:description,:mime,:name,:size,:uri,:hash,'ACTIVE')");$doc->execute([':company'=>$company,':branch'=>$branch,':owner'=>$actor,':code'=>$code,':title'=>$title,':description'=>$description!==''?$description:null,':mime'=>$mime,':name'=>$safeName,':size'=>$size,':uri'=>$uri,':hash'=>$hash]);$id=(int)$this->connection->lastInsertId();$version=$this->connection->prepare('INSERT INTO tbl_16_m14_document_versions(company_id,document_id,version_number,file_name,mime_type,file_size_bytes,storage_uri,checksum_sha256,created_by_user_id,change_note) VALUES(:company,:document,1,:name,:mime,:size,:uri,:hash,:actor,:note)');$version->execute([':company'=>$company,':document'=>$id,':name'=>$safeName,':mime'=>$mime,':size'=>$size,':uri'=>$uri,':hash'=>$hash,':actor'=>$actor,':note'=>'Versión inicial']);$this->publishAudit('DOCUMENT_UPLOADED','m14_documents',(string)$id,$company,['mime'=>$mime,'size_bytes'=>$size,'sha256'=>$hash]);$this->connection->commit();return $id;}catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();if(is_file($target))@unlink($target);throw $e;}
    }
    public function analyticsData(array $filters=[]):array
    {
        $context=$this->tenantContext;
        if($context===null)throw new ValidationException('Se requiere contexto empresarial autenticado.');
        $from=$this->reportDate($filters,'from');$to=$this->reportDate($filters,'to');
        if($from!==null&&$to!==null&&$from>$to)throw new ValidationException('La fecha inicial debe ser anterior a la fecha final.');
        $branchId=(int)($filters['branch_id']??0);
        $branches=$this->connection->prepare('SELECT b.id,b.branch_code,b.branch_name FROM tbl_16_m1_branches b WHERE b.company_id=:company AND b.id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) ORDER BY b.branch_name');
        $branches->execute([':company'=>$context->companyId,':user'=>$context->userId]);$branchRows=$branches->fetchAll(PDO::FETCH_ASSOC);
        if($branchId>0&&!in_array($branchId,array_map(static fn(array $row):int=>(int)$row['id'],$branchRows),true))throw new ValidationException('La sucursal no está disponible para su usuario.');
        $query=trim((string)($filters['q']??''));if(strlen($query)>100)throw new ValidationException('El texto de búsqueda es demasiado largo.');
        $status=(string)($filters['status']??'');if($status!==''&&!in_array($status,['ACTIVE','ARCHIVED','DELETED'],true))throw new ValidationException('El estado documental no es válido.');
        $params=[':company'=>$context->companyId,':user'=>$context->userId,':branch'=>$branchId,':query'=>$query,':like_query'=>'%'.$query.'%',':status'=>$status];
        $where="d.company_id=:company AND (d.branch_id IS NULL OR d.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))) AND (:branch=0 OR d.branch_id=:branch) AND (:query='' OR d.document_code LIKE :like_query OR d.title LIKE :like_query OR d.description LIKE :like_query OR d.file_name LIKE :like_query) AND (:status='' OR d.status=:status)";
        if($from!==null){$where.=' AND d.created_at>=:from_date';$params[':from_date']=$from;}
        if($to!==null){$where.=' AND d.created_at<:to_date';$params[':to_date']=date('Y-m-d',strtotime($to.' +1 day'));}
        $documents=$this->connection->prepare(
            "SELECT d.id,d.document_code,d.title,d.description,d.file_name,d.mime_type,d.file_size_bytes,d.checksum_sha256,d.status,d.branch_id,d.created_at,d.updated_at,
                    b.branch_name,owner.display_name owner_name,latest.version_number,latest.version_count
             FROM tbl_16_m14_documents d
             LEFT JOIN tbl_16_m1_branches b ON b.id=d.branch_id AND b.company_id=d.company_id
             LEFT JOIN tbl_16_m5_users owner ON owner.id=d.owner_user_id AND owner.company_id=d.company_id
             LEFT JOIN (SELECT document_id,company_id,MAX(version_number) version_number,COUNT(*) version_count FROM tbl_16_m14_document_versions WHERE company_id=:company GROUP BY document_id,company_id) latest ON latest.document_id=d.id AND latest.company_id=d.company_id
             WHERE $where ORDER BY d.created_at DESC,d.id DESC LIMIT 100"
        );
        $documents->execute($params);$documentRows=$documents->fetchAll(PDO::FETCH_ASSOC);
        $versions=$this->connection->prepare(
            "SELECT v.id version_id,v.document_id,v.version_number,v.file_name,v.mime_type,v.file_size_bytes,v.checksum_sha256,v.change_note,v.created_at,
                    u.display_name actor_name,d.document_code,d.title,d.status
             FROM tbl_16_m14_document_versions v
             JOIN tbl_16_m14_documents d ON d.id=v.document_id AND d.company_id=v.company_id
             LEFT JOIN tbl_16_m5_users u ON u.id=v.created_by_user_id AND u.company_id=v.company_id
             WHERE v.company_id=:company AND (d.branch_id IS NULL OR d.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))
               AND (:branch=0 OR d.branch_id=:branch) AND (:query='' OR d.document_code LIKE :like_query OR d.title LIKE :like_query OR v.file_name LIKE :like_query)
               AND (:from_date IS NULL OR v.created_at>=:from_date) AND (:to_date IS NULL OR v.created_at<:to_date)
             ORDER BY v.created_at DESC,v.id DESC LIMIT 150"
        );
        $versionParams=$params+[':from_date'=>$from,':to_date'=>$to!==null?date('Y-m-d',strtotime($to.' +1 day')):null];
        unset($versionParams[':status']);
        $versions->execute($versionParams);$versionRows=$versions->fetchAll(PDO::FETCH_ASSOC);
        $links=$this->connection->prepare(
            "SELECT l.document_id,l.module_code,l.entity_type,l.entity_id,l.relationship_code,l.created_at,d.document_code,d.title
             FROM rel_16_m14_document_entity_links l
             JOIN tbl_16_m14_documents d ON d.id=l.document_id AND d.company_id=l.company_id
             WHERE l.company_id=:company AND (d.branch_id IS NULL OR d.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))
               AND (:branch=0 OR d.branch_id=:branch) AND (:query='' OR d.document_code LIKE :like_query OR d.title LIKE :like_query OR l.entity_type LIKE :like_query OR l.module_code LIKE :like_query)
               AND (:from_date IS NULL OR l.created_at>=:from_date) AND (:to_date IS NULL OR l.created_at<:to_date)
             ORDER BY l.created_at DESC,l.id DESC LIMIT 150"
        );
        $linkParams=$params+[':from_date'=>$from,':to_date'=>$to!==null?date('Y-m-d',strtotime($to.' +1 day')):null];
        unset($linkParams[':status']);
        $links->execute($linkParams);
        $summary=$this->connection->prepare("SELECT status,COUNT(*) document_count,COALESCE(SUM(file_size_bytes),0) size_bytes FROM tbl_16_m14_documents d WHERE $where GROUP BY status ORDER BY status");
        $summary->execute($params);
        return ['filters'=>['from'=>$from,'to'=>$to,'branch_id'=>$branchId,'q'=>$query,'status'=>$status],
            'branches'=>$branchRows,'documents'=>$documentRows,'versions'=>$versionRows,
            'links'=>$links->fetchAll(PDO::FETCH_ASSOC),'summary'=>$summary->fetchAll(PDO::FETCH_ASSOC)];
    }

    public function download(int $id,?int $versionId=null):array
    {
        $company=$this->tenantContext?->companyId??0;
        if($company<1||$this->tenantContext===null)throw new ValidationException('Se requiere contexto empresarial autenticado.');
        if($versionId!==null){
            $q=$this->connection->prepare("SELECT v.storage_uri,v.file_name,v.mime_type,v.checksum_sha256,d.branch_id FROM tbl_16_m14_document_versions v JOIN tbl_16_m14_documents d ON d.id=v.document_id AND d.company_id=v.company_id WHERE d.id=:id AND v.id=:version AND v.company_id=:company AND d.status='ACTIVE'");
            $q->execute([':id'=>$id,':version'=>$versionId,':company'=>$company]);
        }else{
            $q=$this->connection->prepare("SELECT d.storage_uri,d.file_name,d.mime_type,d.checksum_sha256,d.branch_id FROM tbl_16_m14_documents d WHERE d.id=:id AND d.company_id=:company AND d.status='ACTIVE'");
            $q->execute([':id'=>$id,':company'=>$company]);
        }
        $row=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($row))throw new ValidationException('Documento no encontrado.');
        if($row['branch_id']!==null){$b=$this->connection->prepare('SELECT 1 FROM rel_16_m5_user_branch_access WHERE user_id=:user AND branch_id=:branch AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)');$b->execute([':user'=>$this->tenantContext->userId,':branch'=>$row['branch_id'],':company'=>$company]);if($b->fetchColumn()===false)throw new ValidationException('No tiene acceso al documento.');}
        $uri=(string)$row['storage_uri'];if(preg_match('/^'.preg_quote((string)$company,'/').'\/[a-f0-9]{32}\.(pdf|jpg|png|txt)$/',$uri)!==1)throw new \RuntimeException('Referencia de almacenamiento no válida.');
        $path=rtrim($this->storageRoot,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$uri);$real=realpath($path);$root=realpath($this->storageRoot);
        if($real===false||$root===false||!str_starts_with($real,$root.DIRECTORY_SEPARATOR)||!is_file($real)||is_link($real))throw new ValidationException('El archivo no está disponible.');
        $contents=file_get_contents($real);if($contents===false||!hash_equals((string)$row['checksum_sha256'],hash('sha256',$contents)))throw new \RuntimeException('La integridad del documento no coincide con su hash.');
        return ['bytes'=>$contents,'name'=>$row['file_name'],'mime'=>$row['mime_type']];
    }

    private function reportDate(array $filters,string $key):?string
    {
        $value=trim((string)($filters[$key]??''));if($value==='')return null;
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if(!$date||$date->format('Y-m-d')!==$value)throw new ValidationException('El período contiene una fecha no válida.');
        return $value;
    }
}
