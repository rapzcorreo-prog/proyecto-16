<?php
declare(strict_types=1);
namespace App\Modules\M20_Analytics\Services;

use App\Core\Support\TenantEntityService;
use App\Core\Support\ValidationException;
use App\Modules\M20_Analytics\Models\ModuleCatalog;
use App\Modules\M20_Analytics\Repositories\ModuleRepository;
use App\Modules\M06_Audit\Services\AuditPublisher;
use App\Modules\M05_UserAccess\Services\AuthService;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

final class AnalyticsService extends TenantEntityService
{
    private readonly string $exportRoot;
    private array $lastActionResult=[];
    public function __construct(PDO $db,?AuditPublisher $audit=null,?AuthService $auth=null,?string $exportRoot=null)
    { $catalog=ModuleCatalog::load();parent::__construct($db,$catalog,new ModuleRepository($db,$catalog),$audit,$auth);$this->exportRoot=$exportRoot??dirname(__DIR__,4).'/var/private/analytics'; }

    public function insightsData(array $filters = []): array
    {
        $company=$this->tenantContext?->companyId;
        if($company===null)throw new ValidationException('Se requiere el contexto empresarial autenticado.');
        $kpis=$this->connection->prepare("SELECT k.id,k.kpi_code,k.kpi_name,k.unit_code,k.periodicity_code,v.value_numeric,v.value_text,v.period_start,v.period_end,v.calculated_at FROM tbl_16_m20_kpi_definitions k LEFT JOIN tbl_16_m20_kpi_values v ON v.kpi_definition_id=k.id AND v.company_id=:value_company AND v.branch_id IS NULL AND v.period_start=(SELECT MAX(v2.period_start) FROM tbl_16_m20_kpi_values v2 WHERE v2.kpi_definition_id=k.id AND v2.company_id=:latest_company AND v2.branch_id IS NULL) WHERE (k.company_id=:company OR k.company_id IS NULL) AND k.status='ACTIVE' ORDER BY k.kpi_name LIMIT 50");
        $kpis->execute([':value_company'=>$company,':latest_company'=>$company,':company'=>$company]);
        $dashboards=$this->connection->prepare("SELECT id,dashboard_code,dashboard_name,visibility,updated_at FROM tbl_16_m20_dashboard_definitions WHERE (company_id=:company OR company_id IS NULL) AND status='ACTIVE' AND (visibility='COMPANY' OR owner_user_id=:user OR company_id IS NULL) ORDER BY dashboard_name LIMIT 30");
        $dashboards->execute([':company'=>$company,':user'=>$this->tenantContext->userId]);
        $exports=$this->connection->prepare('SELECT id,export_format,status,requested_at,completed_at FROM tbl_16_m20_analytics_export_jobs WHERE company_id=:company ORDER BY requested_at DESC,id DESC LIMIT 20');
        $exports->execute([':company'=>$company]);
        $kpiRows=array_map(static fn(array $r):array=>[$r['kpi_code'].' · '.$r['kpi_name'],$r['value_numeric']??$r['value_text']??'Sin cálculo',$r['unit_code'],$r['period_start']??'',$r['calculated_at']??''], $kpis->fetchAll(PDO::FETCH_ASSOC));
        $dashboardRows=array_map(static fn(array $r):array=>[$r['dashboard_code'],$r['dashboard_name'],$r['visibility'],$r['updated_at']],$dashboards->fetchAll(PDO::FETCH_ASSOC));
        $exportRows=array_map(static fn(array $r):array=>[(string)$r['id'],$r['export_format'],$r['status'],$r['requested_at'],$r['completed_at']??''], $exports->fetchAll(PDO::FETCH_ASSOC));
        return ['summary'=>['Indicadores disponibles'=>(int)$this->countScoped('tbl_16_m20_kpi_definitions',$company),'Paneles disponibles'=>(int)$this->countScoped('tbl_16_m20_dashboard_definitions',$company),'Exportaciones registradas'=>(int)$this->countScoped('tbl_16_m20_analytics_export_jobs',$company)],'sections'=>[
            ['title'=>'Indicadores y últimos valores calculados','headers'=>['Indicador','Valor','Unidad','Período','Último cálculo'],'rows'=>$kpiRows],
            ['title'=>'Paneles empresariales disponibles','headers'=>['Código','Panel','Visibilidad','Actualizado'],'rows'=>$dashboardRows],
            ['title'=>'Historial de exportaciones','headers'=>['Identificador','Formato','Estado','Solicitado','Completado'],'rows'=>$exportRows],
        ]];
    }
    private function countScoped(string $table,int $company):int
    {
        $sql=match($table){'tbl_16_m20_kpi_definitions','tbl_16_m20_dashboard_definitions'=>"SELECT COUNT(*) FROM $table WHERE (company_id=:company OR company_id IS NULL) AND status='ACTIVE'",'tbl_16_m20_analytics_export_jobs'=>"SELECT COUNT(*) FROM $table WHERE company_id=:company",default=>throw new \LogicException('Tabla no permitida.')};
        $q=$this->connection->prepare($sql);$q->execute([':company'=>$company]);return (int)$q->fetchColumn();
    }

    public function dashboardSummary():array
    {
        $company=$this->tenantContext?->companyId??0;$count=function(string $sql)use($company):int{$q=$this->connection->prepare($sql);$q->execute([':company'=>$company]);return (int)$q->fetchColumn();};
        return ['Indicadores activos'=>$count("SELECT COUNT(*) FROM tbl_16_m20_kpi_definitions WHERE (company_id=:company OR company_id IS NULL) AND status='ACTIVE'"),'Paneles activos'=>$count("SELECT COUNT(*) FROM tbl_16_m20_dashboard_definitions WHERE (company_id=:company OR company_id IS NULL) AND status='ACTIVE'"),'Exportaciones listas'=>$count("SELECT COUNT(*) FROM tbl_16_m20_analytics_export_jobs WHERE company_id=:company AND status='COMPLETED'")];
    }

    protected function validateDomainValues(string $entity,array $values,?int $id):void
    {
        if($entity==='m20_kpi_definitions'){
            $spec=json_decode((string)($values['formula_spec']??''),true);if(!is_array($spec)||array_is_list($spec))throw new ValidationException('La fórmula KPI debe ser un objeto JSON válido.');$this->validateFormula($spec);
            if(!in_array((string)($values['periodicity_code']??''),['REALTIME','HOURLY','DAILY','WEEKLY','MONTHLY','QUARTERLY','YEARLY'],true))throw new ValidationException('Periodicidad KPI no válida.');
        }
        if($entity==='m20_dashboard_definitions'&&!empty($values['configuration_json'])){$spec=json_decode((string)$values['configuration_json'],true);if(!is_array($spec)||array_is_list($spec))throw new ValidationException('La configuración del panel debe ser un objeto JSON válido.');}
        if($entity==='m20_dashboard_widgets'&&(!in_array((string)($values['widget_type']??''),['KPI','TABLE','CHART','TEXT'],true)))throw new ValidationException('Tipo de widget no permitido.');
    }

    protected function prepareInsertValues(string $entity,array &$values):void
    {
        $actor=$this->currentActorId();if($actor!==null){if($entity==='m20_kpi_definitions')$values['created_by_user_id']=$actor;if($entity==='m20_dashboard_definitions'&&empty($values['owner_user_id']))$values['owner_user_id']=$actor;if($entity==='m20_analytics_export_jobs')$values['requested_by_user_id']=$actor;}
        parent::prepareInsertValues($entity,$values);
    }

    public function availableActions(string $entity,array $row):array
    {
        if($entity==='m20_kpi_definitions'&&($row['status']??'')==='ACTIVE')return ['calculate'=>'Calcular ahora'];
        if($entity==='m20_dashboard_definitions'&&($row['status']??'')==='ACTIVE')return ['export_csv'=>'Exportar panel a CSV'];
        return [];
    }

    public function performAction(string $entity,int $id,string $action,array $input=[]):void
    {
        if($entity==='m20_kpi_definitions'&&$action==='calculate'){$this->calculateKpi($id);return;}
        if($entity==='m20_dashboard_definitions'&&$action==='export_csv'){$this->exportDashboard($id);return;}
        throw new ValidationException('Acción analítica no disponible.');
    }

    private function validateFormula(array $spec):void
    {
        $source=(string)($spec['source']??'');$operation=(string)($spec['operation']??'');$datasets=$this->datasets();if(!isset($datasets[$source])||!in_array($operation,['count','sum'],true))throw new ValidationException('La fórmula solo admite count o sum sobre orígenes habilitados.');
        if($operation==='sum'&&!in_array((string)($spec['column']??''),$datasets[$source]['numeric'],true))throw new ValidationException('La columna de suma no está permitida para ese origen.');
        $filters=$spec['filters']??[];if(!is_array($filters)||array_is_list($filters)&&$filters!==[])throw new ValidationException('Los filtros KPI deben ser un objeto JSON.');foreach($filters as $column=>$value)if(!in_array($column,$datasets[$source]['columns'],true)||$column==='id'||(!is_scalar($value)&&$value!==null))throw new ValidationException('Uno de los filtros KPI no está permitido.');
    }

    private function datasets():array
    {
        return [
            'sales'=>['table'=>'tbl_16_m12_sales','columns'=>['id','sale_number','occurred_at','currency_code','subtotal_minor','discount_minor','tax_minor','total_minor','status','branch_id','customer_id'],'numeric'=>['subtotal_minor','discount_minor','tax_minor','total_minor'],'date'=>'occurred_at'],
            'electronic_invoices'=>['table'=>'tbl_16_m16_electronic_invoices','columns'=>['id','invoice_number','issued_at','currency_code','subtotal_minor','tax_minor','total_minor','status','branch_id','customer_id'],'numeric'=>['subtotal_minor','tax_minor','total_minor'],'date'=>'issued_at'],
            'purchase_orders'=>['table'=>'tbl_16_m11_purchase_orders','columns'=>['id','order_number','order_date','status','branch_id'],'numeric'=>[],'date'=>'order_date','dateOnly'=>true],
            'inventory_movements'=>['table'=>'tbl_16_m4_inventory_movements','columns'=>['id','movement_type','quantity_delta','unit_cost_minor','occurred_at','warehouse_id'],'numeric'=>['quantity_delta','unit_cost_minor'],'date'=>'occurred_at'],
            'hseq_incidents'=>['table'=>'tbl_16_m9_hseq_incidents','columns'=>['id','incident_code','incident_type','severity','status','occurred_at','branch_id'],'numeric'=>[],'date'=>'occurred_at'],
        ];
    }

    private function calculateKpi(int $id):void
    {
        $company=$this->tenantContext?->companyId??0;$q=$this->connection->prepare("SELECT * FROM tbl_16_m20_kpi_definitions WHERE id=:id AND (company_id=:company OR company_id IS NULL) AND status='ACTIVE'");$q->execute([':id'=>$id,':company'=>$company]);$definition=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($definition))throw new ValidationException('El KPI no existe o está inactivo.');
        $spec=json_decode((string)$definition['formula_spec'],true,512,JSON_THROW_ON_ERROR);$this->validateFormula($spec);$data=$this->datasets()[$spec['source']];$operation=$spec['operation'];$expression=$operation==='count'?'COUNT(*)':'COALESCE(SUM("'.$spec['column'].'"),0)';[$start,$end]=$this->period((string)$definition['periodicity_code']);$sql='SELECT '.$expression.' FROM '.$data['table'].' WHERE company_id=:company';$params=[':company'=>$company];$dateColumn=$data['date']??null;if($dateColumn!==null){if(($data['dateOnly']??false)===true){if(in_array((string)$definition['periodicity_code'],['REALTIME','HOURLY'],true))throw new ValidationException('Las órdenes de compra solo admiten periodicidad diaria o superior.');$sql.=' AND "'.$dateColumn.'">=substr(:period_start,1,10) AND "'.$dateColumn.'"<substr(:period_end,1,10)';}else{$sql.=' AND "'.$dateColumn.'">=:period_start AND "'.$dateColumn.'"<:period_end';}$params[':period_start']=$start;$params[':period_end']=$end;}
        foreach(($spec['filters']??[]) as $column=>$value){$sql.=' AND "'.$column.'"=:f'.count($params);$params[':f'.count($params)]=$value;}
        $statement=$this->connection->prepare($sql);$statement->execute($params);$value=$statement->fetchColumn();if(!is_numeric($value))throw new ValidationException('La fórmula no produjo un valor numérico.');
        $branch=null;$dim='{}';$version=(int)$definition['formula_version'];
        $existing=$this->connection->prepare('SELECT id FROM tbl_16_m20_kpi_values WHERE company_id=:company AND kpi_definition_id=:kpi AND definition_version=:version AND branch_id IS NULL AND period_start=:start AND period_end=:end AND dimension_key=:dim');$existing->execute([':company'=>$company,':kpi'=>$id,':version'=>$version,':start'=>$start,':end'=>$end,':dim'=>$dim]);$existingId=$existing->fetchColumn();
        if($existingId!==false){$this->connection->prepare('UPDATE tbl_16_m20_kpi_values SET value_numeric=:value,value_text=NULL,calculated_at=CURRENT_TIMESTAMP,source_watermark=:watermark WHERE id=:id AND company_id=:company')->execute([':value'=>(string)$value,':watermark'=>hash('sha256',$sql.json_encode($params)),':id'=>(int)$existingId,':company'=>$company]);}
        else{$insert=$this->connection->prepare('INSERT INTO tbl_16_m20_kpi_values(company_id,kpi_definition_id,definition_version,branch_id,period_start,period_end,dimension_key,value_numeric,value_text,source_watermark) VALUES(:company,:kpi,:version,NULL,:start,:end,:dim,:value,NULL,:watermark)');$insert->execute([':company'=>$company,':kpi'=>$id,':version'=>$version,':start'=>$start,':end'=>$end,':dim'=>$dim,':value'=>(string)$value,':watermark'=>hash('sha256',$sql.json_encode($params))]);}
        $this->publishAudit('KPI_CALCULATED','m20_kpi_definitions',(string)$id,$company,['value'=>(string)$value,'period_start'=>$start,'period_end'=>$end]);$this->lastActionResult=['label'=>'Indicador calculado','value'=>(string)$definition['kpi_name'].': '.(string)$value.' '.$definition['unit_code']];
    }

    private function period(string $frequency):array
    {
        $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
        switch($frequency){case 'REALTIME':$start=$now->setTime((int)$now->format('H'),(int)$now->format('i'),0);$end=$start->modify('+1 minute');break;case 'HOURLY':$start=$now->setTime((int)$now->format('H'),0,0);$end=$start->modify('+1 hour');break;case 'DAILY':$start=$now->setTime(0,0,0);$end=$start->modify('+1 day');break;case 'WEEKLY':$start=$now->modify('monday this week')->setTime(0,0,0);$end=$start->modify('+1 week');break;case 'MONTHLY':$start=$now->modify('first day of this month')->setTime(0,0,0);$end=$start->modify('+1 month');break;case 'QUARTERLY':$month=(int)$now->format('n');$qMonth=(int)(floor(($month-1)/3)*3+1);$start=$now->setDate((int)$now->format('Y'),$qMonth,1)->setTime(0,0,0);$end=$start->modify('+3 months');break;case 'YEARLY':$start=$now->setDate((int)$now->format('Y'),1,1)->setTime(0,0,0);$end=$start->modify('+1 year');break;default:throw new ValidationException('Periodicidad desconocida.');}
        return [$start->format('Y-m-d H:i:s'),$end->format('Y-m-d H:i:s')];
    }

    private function exportDashboard(int $id):void
    {
        $company=$this->tenantContext?->companyId??0;$q=$this->connection->prepare("SELECT * FROM tbl_16_m20_dashboard_definitions WHERE id=:id AND (company_id=:company OR company_id IS NULL) AND status='ACTIVE'");$q->execute([':id'=>$id,':company'=>$company]);$dashboard=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($dashboard))throw new ValidationException('El panel no existe o está inactivo.');
        $insert=$this->connection->prepare("INSERT INTO tbl_16_m20_analytics_export_jobs(company_id,requested_by_user_id,dashboard_id,export_format,status) VALUES(:company,:actor,:dashboard,'CSV','RUNNING')");$insert->execute([':company'=>$company,':actor'=>$this->currentActorId(),':dashboard'=>$id]);$job=(int)$this->connection->lastInsertId();
        try{
            $widgets=$this->connection->prepare('SELECT w.widget_code,w.widget_type,k.kpi_code,k.kpi_name,k.unit_code,v.value_numeric,v.value_text,v.period_start,v.period_end FROM tbl_16_m20_dashboard_widgets w LEFT JOIN tbl_16_m20_kpi_definitions k ON k.id=w.kpi_definition_id LEFT JOIN tbl_16_m20_kpi_values v ON v.kpi_definition_id=k.id AND v.company_id=:company AND v.period_start=(SELECT MAX(v2.period_start) FROM tbl_16_m20_kpi_values v2 WHERE v2.kpi_definition_id=k.id AND v2.company_id=:company) WHERE w.dashboard_id=:dashboard AND (w.company_id=:company OR w.company_id IS NULL) ORDER BY w.position_y,w.position_x');$widgets->execute([':company'=>$company,':dashboard'=>$id]);$rows=$widgets->fetchAll(PDO::FETCH_ASSOC);
            $directory=$this->exportRoot.'/'.$company;if(!is_dir($directory)&&!mkdir($directory,0700,true)&&!is_dir($directory))throw new \RuntimeException('No se pudo crear el directorio de exportaciones.');$root=realpath($this->exportRoot);$dir=realpath($directory);if($root===false||$dir===false||!str_starts_with($dir,$root.DIRECTORY_SEPARATOR)||is_link($directory))throw new \RuntimeException('Ruta de exportación no válida.');
            $file='dashboard-'.$id.'-'.$job.'-'.bin2hex(random_bytes(4)).'.csv';$path=$dir.DIRECTORY_SEPARATOR.$file;$handle=fopen($path,'xb');if($handle===false)throw new \RuntimeException('No se pudo abrir el archivo CSV.');
            try{fputcsv($handle,['Código','Widget','KPI','Unidad','Valor','Periodo desde','Periodo hasta']);foreach($rows as $row)fputcsv($handle,[$row['widget_code'],$row['widget_type'],$row['kpi_name']??'',$row['unit_code']??'',$row['value_numeric']??$row['value_text']??'', $row['period_start']??'',$row['period_end']??'']);}finally{fclose($handle);}
            @chmod($path,0600);$uri=$company.'/'.$file;$this->connection->prepare("UPDATE tbl_16_m20_analytics_export_jobs SET status='COMPLETED',completed_at=CURRENT_TIMESTAMP,artifact_uri=:uri WHERE id=:id AND company_id=:company")->execute([':uri'=>$uri,':id'=>$job,':company'=>$company]);$this->publishAudit('DASHBOARD_EXPORTED','m20_analytics_export_jobs',(string)$job,$company,['dashboard_id'=>$id,'file'=>$file]);$this->lastActionResult=['label'=>'Exportación CSV lista','href'=>'/modules/m20/download?id='.$job,'value'=>'Descargar '.$file];
        }catch(Throwable $e){$this->connection->prepare("UPDATE tbl_16_m20_analytics_export_jobs SET status='FAILED',completed_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company")->execute([':id'=>$job,':company'=>$company]);throw $e;}
    }

    public function download(int $jobId):array
    {
        $company=$this->tenantContext?->companyId??0;$q=$this->connection->prepare("SELECT artifact_uri FROM tbl_16_m20_analytics_export_jobs WHERE id=:id AND company_id=:company AND status='COMPLETED'");$q->execute([':id'=>$jobId,':company'=>$company]);$uri=$q->fetchColumn();if(!is_string($uri)||preg_match('/^'.preg_quote((string)$company,'/').'\/dashboard-[0-9]+-[0-9]+-[a-f0-9]+\.csv$/',$uri)!==1)throw new ValidationException('La exportación no está disponible.');$path=$this->exportRoot.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$uri);$real=realpath($path);$root=realpath($this->exportRoot);if($real===false||$root===false||!str_starts_with($real,$root.DIRECTORY_SEPARATOR))throw new ValidationException('El archivo no está disponible.');$bytes=file_get_contents($real);if($bytes===false)throw new ValidationException('No se pudo leer la exportación.');return ['bytes'=>$bytes,'name'=>basename($real),'mime'=>'text/csv; charset=UTF-8'];
    }

    public function consumeActionResult():?array{$result=$this->lastActionResult?:null;$this->lastActionResult=[];return $result;}
}
