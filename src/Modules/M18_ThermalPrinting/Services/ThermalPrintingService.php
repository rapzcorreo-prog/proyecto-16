<?php
declare(strict_types=1);
namespace App\Modules\M18_ThermalPrinting\Services;

use App\Core\Support\TenantEntityService;
use App\Core\Support\ValidationException;
use App\Modules\M18_ThermalPrinting\Models\ModuleCatalog;
use App\Modules\M18_ThermalPrinting\Repositories\ModuleRepository;
use App\Modules\M06_Audit\Services\AuditPublisher;
use App\Modules\M05_UserAccess\Services\AuthService;
use PDO;
use Throwable;

final class ThermalPrintingService extends TenantEntityService
{
    private readonly string $spoolRoot;
    private array $lastActionResult=[];
    public function __construct(PDO $db,?AuditPublisher $audit=null,?AuthService $auth=null,?string $spoolRoot=null)
    { $catalog=ModuleCatalog::load();parent::__construct($db,$catalog,new ModuleRepository($db,$catalog),$audit,$auth);$this->spoolRoot=$spoolRoot??dirname(__DIR__,4).'/var/private/print'; }

    public function insightsData(array $filters = []): array
    {
        $context=$this->tenantContext;
        if($context===null)throw new ValidationException('Se requiere el contexto empresarial autenticado.');
        $params=[':company'=>$context->companyId,':user'=>$context->userId,':branch_company'=>$context->companyId];
        $printerScope=' AND (p.branch_id IS NULL OR p.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))';
        $printers=$this->connection->prepare("SELECT p.printer_code,p.printer_name,p.connection_type,p.status,b.branch_name FROM tbl_16_m18_thermal_printers p LEFT JOIN tbl_16_m1_branches b ON b.id=p.branch_id AND b.company_id=p.company_id WHERE p.company_id=:company $printerScope ORDER BY p.printer_name LIMIT 30");
        $printers->execute($params);
        $jobs=$this->connection->prepare("SELECT j.id,j.source_module_code,j.source_entity_id,j.status,j.copies,j.requested_at,j.completed_at,p.printer_name,t.template_name FROM tbl_16_m18_print_jobs j LEFT JOIN tbl_16_m18_thermal_printers p ON p.id=j.printer_id AND p.company_id=j.company_id LEFT JOIN tbl_16_m18_print_templates t ON t.id=j.template_id AND t.company_id=j.company_id WHERE j.company_id=:company AND (p.branch_id IS NULL OR p.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))) ORDER BY j.requested_at DESC,j.id DESC LIMIT 30");
        $jobs->execute($params);
        $attempts=$this->connection->prepare("SELECT a.status,COUNT(*) total FROM tbl_16_m18_print_job_attempts a WHERE a.company_id=:company GROUP BY a.status ORDER BY a.status");$attempts->execute([':company'=>$context->companyId]);
        $printerRows=array_map(static fn(array $r):array=>[$r['printer_code'].' · '.$r['printer_name'],$r['branch_name']??'Sin sucursal',$r['connection_type'],$r['status']],$printers->fetchAll(PDO::FETCH_ASSOC));
        $jobRows=array_map(static fn(array $r):array=>[(string)$r['id'],$r['source_module_code'].' / '.$r['source_entity_id'],$r['printer_name']??'Sin impresora',$r['template_name']??'Sin plantilla',$r['copies'],$r['status'],$r['requested_at'],$r['completed_at']??''], $jobs->fetchAll(PDO::FETCH_ASSOC));
        $attemptRows=array_map(static fn(array $r):array=>[$r['status'],$r['total']],$attempts->fetchAll(PDO::FETCH_ASSOC));
        return ['summary'=>['Impresoras registradas'=>(int)$this->countFor('tbl_16_m18_thermal_printers',$context->companyId),'Trabajos de impresión'=>(int)$this->countFor('tbl_16_m18_print_jobs',$context->companyId),'Intentos fallidos'=>(int)$this->countAttempts('FAILED',$context->companyId)],'sections'=>[
            ['title'=>'Impresoras configuradas','headers'=>['Código y nombre','Sucursal','Conexión','Estado'],'rows'=>$printerRows],
            ['title'=>'Cola e historial de impresión','headers'=>['Trabajo','Origen','Impresora','Plantilla','Copias','Estado','Solicitado','Completado'],'rows'=>$jobRows],
            ['title'=>'Intentos de impresión por estado','headers'=>['Estado','Cantidad'],'rows'=>$attemptRows],
        ]];
    }
    private function countFor(string $table,int $company):int{$q=$this->connection->prepare('SELECT COUNT(*) FROM '.$table.' WHERE company_id=:company');$q->execute([':company'=>$company]);return (int)$q->fetchColumn();}
    private function countAttempts(string $status,int $company):int{$q=$this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m18_print_job_attempts WHERE company_id=:company AND status=:status');$q->execute([':company'=>$company,':status'=>$status]);return (int)$q->fetchColumn();}

    public function dashboardSummary():array
    {
        $c=$this->tenantContext?->companyId??0;$q=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m18_thermal_printers WHERE company_id=:company AND status='ACTIVE'");$q->execute([':company'=>$c]);$printers=(int)$q->fetchColumn();
        $q=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m18_print_jobs WHERE company_id=:company AND status='SIMULATED'");$q->execute([':company'=>$c]);return ['Impresoras simuladas activas'=>$printers,'Trabajos procesados'=>$q->fetchColumn()];
    }

    protected function validateDomainValues(string $entity,array $values,?int $id):void
    {
        if($entity==='m18_thermal_printers'){
            if(($values['connection_type']??'SIMULATED_FILE')!=='SIMULATED_FILE')throw new ValidationException('Este módulo solo permite salida segura a archivo simulado.');
            $uri=(string)($values['connection_uri']??'');if(preg_match('#^(file|local)://[A-Za-z0-9._/-]{1,180}$#',$uri)!==1)throw new ValidationException('Use un destino local file:// o local://; no se permiten conexiones de red.');
        }
        if($entity==='m18_print_templates'&&strlen((string)($values['template_body']??''))>30000)throw new ValidationException('La plantilla supera el límite de 30 KB.');
        if($entity==='m18_print_jobs'&&((int)($values['copies']??1)<1||(int)($values['copies']??1)>100))throw new ValidationException('La cantidad de copias debe estar entre 1 y 100.');
    }

    protected function prepareInsertValues(string $entity,array &$values):void
    {
        if($entity==='m18_print_jobs'&&$this->currentActorId()!==null)$values['requested_by_user_id']=$this->currentActorId();
        parent::prepareInsertValues($entity,$values);
    }

    public function availableActions(string $entity,array $row):array
    {
        if($entity!=='m18_print_jobs')return [];
        return in_array((string)$row['status'],['QUEUED','FAILED'],true)?['process_simulated'=>'Procesar en cola local simulada','cancel'=>'Cancelar trabajo']:[];
    }

    public function performAction(string $entity,int $id,string $action,array $input=[]):void
    {
        if($entity!=='m18_print_jobs')throw new ValidationException('La acción no corresponde a un trabajo de impresión.');
        $company=$this->tenantContext?->companyId??0;$q=$this->connection->prepare('SELECT j.*,p.printer_name,p.connection_type,p.status printer_status,t.template_name,t.content_format,t.template_body,t.status template_status FROM tbl_16_m18_print_jobs j JOIN tbl_16_m18_thermal_printers p ON p.id=j.printer_id AND p.company_id=j.company_id JOIN tbl_16_m18_print_templates t ON t.id=j.template_id WHERE j.id=:id AND j.company_id=:company');$q->execute([':id'=>$id,':company'=>$company]);$job=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($job))throw new ValidationException('El trabajo no existe en la empresa activa.');
        if($action==='cancel'){
            if(!in_array($job['status'],['QUEUED','FAILED'],true))throw new ValidationException('El trabajo no se puede cancelar en su estado actual.');
            $u=$this->connection->prepare("UPDATE tbl_16_m18_print_jobs SET status='CANCELLED',completed_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company AND status IN('QUEUED','FAILED')");$u->execute([':id'=>$id,':company'=>$company]);if($u->rowCount()!==1)throw new ValidationException('El trabajo cambió mientras se procesaba.');return;
        }
        if($action!=='process_simulated')throw new ValidationException('Acción de impresión no disponible.');
        if(!in_array($job['status'],['QUEUED','FAILED'],true)||$job['printer_status']!=='ACTIVE'||$job['template_status']!=='ACTIVE')throw new ValidationException('El trabajo, impresora o plantilla no está activo para procesar.');
        $payload=[];$raw=trim((string)($input['payload_json']??''));if($raw!==''){$payload=json_decode($raw,true);if(!is_array($payload)||array_is_list($payload))throw new ValidationException('El contexto de impresión debe ser un objeto JSON.');}
        foreach($payload as $key=>$value)if(!is_string($key)||!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,39}$/',$key)||(!is_scalar($value)&&$value!==null))throw new ValidationException('El contexto contiene un campo no permitido.');
        $context=array_merge($payload,['printer'=>$job['printer_name'],'copies'=>$job['copies'],'job_id'=>$id,'printed_at'=>gmdate('Y-m-d H:i:s').' UTC']);
        $body=(string)$job['template_body'];$rendered=preg_replace_callback('/\{\{([A-Za-z][A-Za-z0-9_]*)\}\}/',static fn($m)=>(string)($context[$m[1]]??''),$body)??$body;
        if(strlen($rendered)>50000)throw new ValidationException('El contenido final de impresión es demasiado grande.');
        $output=str_repeat($rendered."\n\n",(int)$job['copies']);if($job['content_format']==='ESC_POS')$output="\x1B@".$output."\x1DVA\x00";$hash=hash('sha256',$output);$this->connection->beginTransaction();$attemptNo=1;
        try{
            $n=$this->connection->prepare('SELECT COALESCE(MAX(attempt_number),0)+1 FROM tbl_16_m18_print_job_attempts WHERE print_job_id=:job AND company_id=:company');$n->execute([':job'=>$id,':company'=>$company]);$attemptNo=(int)$n->fetchColumn();
            $this->connection->prepare("UPDATE tbl_16_m18_print_jobs SET status='RUNNING',completed_at=NULL,payload_hash_sha256=:hash WHERE id=:id AND company_id=:company")->execute([':hash'=>$hash,':id'=>$id,':company'=>$company]);
            $a=$this->connection->prepare("INSERT INTO tbl_16_m18_print_job_attempts(company_id,print_job_id,attempt_number,status) VALUES(:company,:job,:attempt,'RUNNING')");$a->execute([':company'=>$company,':job'=>$id,':attempt'=>$attemptNo]);$attemptId=(int)$this->connection->lastInsertId();$this->connection->commit();
        }catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}
        try{
            $directory=$this->spoolRoot.'/'.$company;if(!is_dir($directory)&&!mkdir($directory,0700,true)&&!is_dir($directory))throw new \RuntimeException('No se pudo crear la cola de impresión.');$root=realpath($this->spoolRoot);$dir=realpath($directory);if($root===false||$dir===false||!str_starts_with($dir,$root.DIRECTORY_SEPARATOR)||is_link($directory))throw new \RuntimeException('Destino de cola local no válido.');
            $extension=$job['content_format']==='ESC_POS'?'prn':'txt';$file='print-'.$id.'-'.$attemptNo.'-'.bin2hex(random_bytes(4)).'.'.$extension;$path=$dir.DIRECTORY_SEPARATOR.$file;if(file_put_contents($path,$output,LOCK_EX)!==strlen($output))throw new \RuntimeException('No se pudo escribir el archivo de impresión.');@chmod($path,0600);
            $this->connection->beginTransaction();$this->connection->prepare("UPDATE tbl_16_m18_print_job_attempts SET status='SUCCEEDED',finished_at=CURRENT_TIMESTAMP,printer_response_code=:response WHERE id=:id AND company_id=:company")->execute([':response'=>'SIMULATED_FILE_WRITTEN:'.$file,':id'=>$attemptId,':company'=>$company]);$this->connection->prepare("UPDATE tbl_16_m18_print_jobs SET status='SIMULATED',completed_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company AND status='RUNNING'")->execute([':id'=>$id,':company'=>$company]);$this->publishAudit('PRINT_JOB_SIMULATED','m18_print_jobs',(string)$id,$company,['file'=>$file,'copies'=>(int)$job['copies'],'sha256'=>$hash]);$this->connection->commit();
            $this->lastActionResult=['label'=>'Trabajo completado en cola simulada','href'=>'/modules/m18/download?id='.$id,'value'=>'Descargar '.$file];
        }catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();if(isset($path)&&is_file($path))@unlink($path);$this->connection->prepare("UPDATE tbl_16_m18_print_job_attempts SET status='FAILED',finished_at=CURRENT_TIMESTAMP,error_summary='SIMULATED_SPOOL_FAILURE' WHERE id=:id AND company_id=:company")->execute([':id'=>$attemptId,':company'=>$company]);$this->connection->prepare("UPDATE tbl_16_m18_print_jobs SET status='FAILED',completed_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company")->execute([':id'=>$id,':company'=>$company]);throw $e;}
    }

    public function download(int $jobId):array
    {
        $company=$this->tenantContext?->companyId??0;
        $query=$this->connection->prepare("SELECT j.payload_hash_sha256,a.printer_response_code FROM tbl_16_m18_print_jobs j JOIN tbl_16_m18_print_job_attempts a ON a.print_job_id=j.id AND a.company_id=j.company_id WHERE j.id=:id AND j.company_id=:company AND j.status='SIMULATED' AND a.status='SUCCEEDED' ORDER BY a.attempt_number DESC LIMIT 1");
        $query->execute([':id'=>$jobId,':company'=>$company]);$row=$query->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)||preg_match('/^SIMULATED_FILE_WRITTEN:(print-'.preg_quote((string)$jobId,'/').'-[0-9]+-[a-f0-9]{8}\.(?:txt|prn))$/',(string)$row['printer_response_code'],$match)!==1)throw new ValidationException('El archivo de impresión no está disponible.');
        $directory=$this->spoolRoot.DIRECTORY_SEPARATOR.$company;$root=realpath($this->spoolRoot);$dir=realpath($directory);$path=$directory.DIRECTORY_SEPARATOR.$match[1];$real=realpath($path);
        if($root===false||$dir===false||$real===false||is_link($directory)||is_link($path)||!str_starts_with($dir,$root.DIRECTORY_SEPARATOR)||!str_starts_with($real,$dir.DIRECTORY_SEPARATOR))throw new ValidationException('La ruta del archivo de impresión no es válida.');
        $bytes=file_get_contents($real);if($bytes===false||!hash_equals((string)$row['payload_hash_sha256'],hash('sha256',$bytes)))throw new ValidationException('La integridad del archivo de impresión no coincide.');
        return ['bytes'=>$bytes,'name'=>$match[1],'mime'=>str_ends_with($match[1],'.prn')?'application/octet-stream':'text/plain; charset=UTF-8'];
    }

    public function domainActionFields(string $entity,array $row,string $action):array
    {return $action==='process_simulated'?[['name'=>'payload_json','label'=>'Datos para la plantilla (JSON opcional; use {} si no aplica)','type'=>'text','required'=>false]]:[];}
    public function consumeActionResult():?array{$result=$this->lastActionResult?:null;$this->lastActionResult=[];return $result;}
}
