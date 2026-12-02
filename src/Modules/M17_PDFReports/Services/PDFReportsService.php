<?php
declare(strict_types=1);
namespace App\Modules\M17_PDFReports\Services;

use App\Core\Support\TenantEntityService;
use App\Core\Support\ValidationException;
use App\Core\Support\SimplePdfWriter;
use App\Core\Support\QrCodeRenderer;
use App\Modules\M17_PDFReports\Models\ReportSelectionCatalog;
use App\Modules\M17_PDFReports\Repositories\CompanyReportRepository;
use App\Modules\M17_PDFReports\Models\ModuleCatalog;
use App\Modules\M17_PDFReports\Repositories\ModuleRepository;
use App\Modules\M06_Audit\Services\AuditPublisher;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M19_QRTraceability\Services\QRTraceabilityService;
use PDO;
use Throwable;

final class PDFReportsService extends TenantEntityService
{
    private readonly string $storageRoot;
    public function __construct(PDO $db,?AuditPublisher $audit=null,?AuthService $auth=null,?string $storageRoot=null,private readonly ?QRTraceabilityService $qr=null)
    { $catalog=ModuleCatalog::load();parent::__construct($db,$catalog,new ModuleRepository($db,$catalog),$audit,$auth);$this->storageRoot=$storageRoot??dirname(__DIR__,4).'/var/private/reports'; }

    public function dashboardSummary():array
    {
        $company=$this->tenantContext?->companyId??0;$s=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m17_pdf_log WHERE company_id=:company AND status='COMPLETED'");$s->execute([':company'=>$company]);$done=(int)$s->fetchColumn();
        $s=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m17_report_definitions WHERE (company_id=:company OR company_id IS NULL) AND status='ACTIVE'");$s->execute([':company'=>$company]);return ['Reportes activos'=>(int)$s->fetchColumn(),'PDF generados'=>$done];
    }

    protected function validateDomainValues(string $entity,array $values,?int $id):void
    {
        if($entity==='m17_report_definitions'){
            $spec=json_decode((string)($values['definition_json']??''),true);
            if(!is_array($spec)||!isset($spec['source'])||!is_string($spec['source']))throw new ValidationException('La definición del reporte debe ser JSON válido e incluir source.');
            if(!in_array($spec['source'],array_keys($this->datasets()),true))throw new ValidationException('El origen de datos indicado no está habilitado para reportes.');
        }
    }

    public function availableActions(string $entity,array $row):array
    {return $entity==='m17_report_definitions'&&($row['status']??'')==='ACTIVE'?['generate_pdf'=>'Generar PDF']:[];}

    public function performAction(string $entity,int $id,string $action,array $input=[]):void
    {
        if($entity!=='m17_report_definitions'||$action!=='generate_pdf')throw new ValidationException('Acción de reporte no disponible.');
        $company=$this->tenantContext?->companyId??0;$actor=$this->currentActorId();if($company<1||$actor===null)throw new ValidationException('Se requiere una sesión autenticada y una empresa activa.');
        $q=$this->connection->prepare("SELECT * FROM tbl_16_m17_report_definitions WHERE id=:id AND (company_id=:company OR company_id IS NULL) AND status='ACTIVE'");$q->execute([':id'=>$id,':company'=>$company]);$definition=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($definition))throw new ValidationException('La definición de reporte no existe o está inactiva.');
        $log=$this->connection->prepare("INSERT INTO tbl_16_m17_pdf_log(company_id,report_definition_id,requested_by_user_id,status,started_at,parameters_json) VALUES(:company,:definition,:actor,'RUNNING',CURRENT_TIMESTAMP,:params)");$log->execute([':company'=>$company,':definition'=>$id,':actor'=>$actor,':params'=>'{}']);$logId=(int)$this->connection->lastInsertId();
        try{
            $spec=json_decode((string)$definition['definition_json'],true,512,JSON_THROW_ON_ERROR);$records=$this->collectRows($spec,$company);
            $lines=['REGISTROS DEL INFORME','Registros encontrados: '.count($records),''];$columns=$spec['columns']??array_keys($records[0]??[]);
            if($records===[])$lines[]='No hay registros para mostrar.';
            foreach($records as $index=>$row){$lines[]='Registro '.($index+1);foreach($columns as $column){if($this->isPrivateReportField((string)$column))continue;$label=ucwords(str_replace('_',' ',(string)$column));$lines[]='- '.$label.': '.substr((string)($row[$column]??''),0,160);}$lines[]='';}
            $title=(string)($spec['title']??$definition['report_name']);$pdf=SimplePdfWriter::render($title,$lines,$this->companyQrMatrix($company));
            $directory=$this->storageRoot.'/'.$company;if(!is_dir($directory)&&!mkdir($directory,0700,true)&&!is_dir($directory))throw new \RuntimeException('No se pudo crear el directorio privado de reportes.');
            $root=realpath($this->storageRoot);$dir=realpath($directory);if($root===false||$dir===false||!str_starts_with($dir,$root.DIRECTORY_SEPARATOR)||is_link($directory))throw new \RuntimeException('Ruta de almacenamiento no válida.');
            $file='reporte-'.$id.'-'.$logId.'-'.bin2hex(random_bytes(5)).'.pdf';$path=$dir.DIRECTORY_SEPARATOR.$file;if(file_put_contents($path,$pdf,LOCK_EX)!==strlen($pdf))throw new \RuntimeException('No se pudo escribir el PDF.');@chmod($path,0600);
            $uri=$company.'/'.$file;$hash=hash('sha256',$pdf);
            $this->connection->beginTransaction();
            $artifact=$this->connection->prepare("INSERT INTO tbl_16_m17_pdf_artifacts(company_id,pdf_log_id,storage_uri,file_name,mime_type,file_size_bytes,checksum_sha256) VALUES(:company,:log,:uri,:name,'application/pdf',:size,:hash)");$artifact->execute([':company'=>$company,':log'=>$logId,':uri'=>$uri,':name'=>$file,':size'=>strlen($pdf),':hash'=>$hash]);$artifactId=(int)$this->connection->lastInsertId();
            $this->connection->prepare("UPDATE tbl_16_m17_pdf_log SET status='COMPLETED',completed_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company")->execute([':id'=>$logId,':company'=>$company]);
            $this->publishAudit('PDF_REPORT_GENERATED','m17_pdf_log',(string)$logId,$company,['definition_id'=>$id,'artifact'=>$file,'row_count'=>count($records)]);
            $this->connection->commit();
            $this->lastActionResult=['label'=>'PDF generado','href'=>'/modules/m17/download?id='.$artifactId,'value'=>'Descargar '.$file];
        }catch(Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();if(isset($path)&&is_file($path))@unlink($path);$this->connection->prepare("UPDATE tbl_16_m17_pdf_log SET status='FAILED',completed_at=CURRENT_TIMESTAMP,error_code='REPORT_GENERATION_FAILED' WHERE id=:id AND company_id=:company")->execute([':id'=>$logId,':company'=>$company]);throw $e;}
    }

    /**
     * Genera un único informe PDF con las secciones elegidas por el usuario.
     * El identificador de empresa nunca se recibe del formulario: procede exclusivamente de la sesión autenticada.
     *
     * @param list<string> $sections
     * @return array{artifact_id:int,file_name:string,row_count:int,section_count:int}
     */
    public function generateCompanyReport(array $sections, ?string $from = null, ?string $to = null): array
    {
        $company = $this->tenantContext?->companyId ?? 0;
        $actor = $this->currentActorId();
        if ($company < 1 || $actor === null) {
            throw new ValidationException('Se requiere una sesión válida de una empresa para generar el informe.');
        }

        $catalog = ReportSelectionCatalog::sections();
        $sections = array_values(array_unique(array_filter($sections, 'is_string')));
        if ($sections === [] || count($sections) > count($catalog)) {
            throw new ValidationException('Seleccione al menos una sección para el informe.');
        }
        foreach ($sections as $section) {
            if (!isset($catalog[$section])) {
                throw new ValidationException('Una de las secciones seleccionadas no es válida.');
            }
        }
        $from = $this->validReportDate($from, 'La fecha inicial');
        $to = $this->validReportDate($to, 'La fecha final');
        if ($from !== null && $to !== null && $from > $to) {
            throw new ValidationException('La fecha inicial no puede ser posterior a la fecha final.');
        }

        $companyQuery = $this->connection->prepare("SELECT legal_name, trade_name, default_currency_code FROM tbl_16_m1_companies WHERE id = :company AND status = 'ACTIVE'");
        $companyQuery->execute([':company' => $company]);
        $companyRow = $companyQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($companyRow)) {
            throw new ValidationException('La empresa de la sesión no existe o está inactiva.');
        }

        $definitionId = $this->companyReportDefinitionId();
        $parametersJson = json_encode([
            'sections' => $sections,
            'from' => $from,
            'to' => $to,
            'company_id' => $company,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $log = $this->connection->prepare(
            "INSERT INTO tbl_16_m17_pdf_log(company_id, report_definition_id, branch_id, requested_by_user_id, status, started_at, parameters_json)
             VALUES(:company, :definition, NULL, :actor, 'RUNNING', CURRENT_TIMESTAMP, :parameters)"
        );
        $log->execute([
            ':company' => $company,
            ':definition' => $definitionId,
            ':actor' => $actor,
            ':parameters' => $parametersJson,
        ]);
        $logId = (int) $this->connection->lastInsertId();
        $path = null;

        try {
            $repository = new CompanyReportRepository($this->connection);
            $lines = [
                'Empresa: ' . (string) ($companyRow['trade_name'] ?: $companyRow['legal_name']),
                'Moneda predeterminada: ' . (string) $companyRow['default_currency_code'],
                'Período solicitado: ' . ($from ?? 'Sin fecha inicial') . ' a ' . ($to ?? 'Sin fecha final'),
                'Se excluyen identificadores fiscales, contactos y datos de acceso.',
                '',
            ];
            $totalRows = 0;
            $sectionCounts = [];
            foreach ($sections as $section) {
                $definition = $catalog[$section];
                $rows = $repository->rows($section, $company, $from, $to);
                $count = count($rows);
                $totalRows += $count;
                $sectionCounts[$section] = $count;
                $lines[] = strtoupper($definition['title']);
                $lines[] = $definition['description'];
                $lines[] = 'Registros encontrados: ' . $count;
                if ($rows === []) {
                    $lines[] = 'No hay registros para esta sección en el período elegido.';
                } else {
                    foreach ($rows as $index => $row) {
                        $lines[] = 'Registro ' . ($index + 1);
                        foreach ($row as $label => $value) {
                            if ($this->isPrivateReportField((string)$label)) continue;
                            $lines[] = '- ' . $label . ': ' . $this->reportValue($value);
                        }
                        $lines[] = '';
                    }
                }
                $lines[] = '';
            }
            $lines[] = 'RESUMEN DEL INFORME';
            $lines[] = 'Secciones incluidas: ' . count($sections);
            $lines[] = 'Total de registros: ' . $totalRows;
            foreach ($sectionCounts as $section => $count) {
                $lines[] = $catalog[$section]['title'] . ': ' . $count;
            }

            $title = 'Informe integral de empresa';
            $pdf = SimplePdfWriter::render($title, $lines, $this->companyQrMatrix($company));
            $directory = $this->storageRoot . DIRECTORY_SEPARATOR . $company;
            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new \RuntimeException('No se pudo crear el directorio privado de informes.');
            }
            $root = realpath($this->storageRoot);
            $dir = realpath($directory);
            if ($root === false || $dir === false || !str_starts_with($dir, $root . DIRECTORY_SEPARATOR) || is_link($directory)) {
                throw new \RuntimeException('La ubicación privada del informe no es válida.');
            }
            $file = 'informe-empresa-v2-' . $logId . '-' . bin2hex(random_bytes(16)) . '.pdf';
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            if (file_put_contents($path, $pdf, LOCK_EX) !== strlen($pdf)) {
                throw new \RuntimeException('No se pudo guardar el archivo PDF.');
            }
            @chmod($path, 0600);
            $uri = $company . '/' . $file;
            $hash = hash('sha256', $pdf);

            $this->connection->beginTransaction();
            $artifact = $this->connection->prepare(
                "INSERT INTO tbl_16_m17_pdf_artifacts(company_id, pdf_log_id, storage_uri, file_name, mime_type, file_size_bytes, checksum_sha256)
                 VALUES(:company, :log, :uri, :name, 'application/pdf', :size, :hash)"
            );
            $artifact->execute([
                ':company' => $company,
                ':log' => $logId,
                ':uri' => $uri,
                ':name' => $file,
                ':size' => strlen($pdf),
                ':hash' => $hash,
            ]);
            $artifactId = (int) $this->connection->lastInsertId();
            $this->connection->prepare("UPDATE tbl_16_m17_pdf_log SET status='COMPLETED', completed_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company")
                ->execute([':id' => $logId, ':company' => $company]);
            $this->publishAudit('PDF_COMPANY_REPORT_GENERATED', 'm17_pdf_log', (string) $logId, $company, [
                'sections' => $sections,
                'section_counts' => $sectionCounts,
                'row_count' => $totalRows,
                'artifact' => $file,
            ]);
            $this->connection->commit();

            return [
                'artifact_id' => $artifactId,
                'file_name' => $file,
                'row_count' => $totalRows,
                'section_count' => count($sections),
            ];
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            if (is_string($path) && is_file($path)) {
                @unlink($path);
            }
            $failure = $this->connection->prepare("UPDATE tbl_16_m17_pdf_log SET status='FAILED', completed_at=CURRENT_TIMESTAMP, error_code='COMPANY_REPORT_FAILED' WHERE id=:id AND company_id=:company");
            $failure->execute([':id' => $logId, ':company' => $company]);
            throw $exception;
        }
    }

    private function companyReportDefinitionId(): int
    {
        $query = $this->connection->prepare("SELECT id FROM tbl_16_m17_report_definitions WHERE company_id IS NULL AND report_code='COMPANY_COMPREHENSIVE' AND status='ACTIVE' LIMIT 1");
        $query->execute();
        $id = (int) $query->fetchColumn();
        if ($id > 0) {
            return $id;
        }

        $definition = json_encode([
            'source' => 'sales',
            'columns' => ['id', 'sale_number', 'occurred_at', 'currency_code', 'total_minor', 'status'],
            'title' => 'Informe integral de empresa',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $insert = $this->connection->prepare(
            "INSERT INTO tbl_16_m17_report_definitions(company_id, module_code, report_code, report_name, description, definition_version, definition_json, status)
             VALUES(NULL, 'M17', 'COMPANY_COMPREHENSIVE', 'Informe integral de empresa', 'Plantilla compartida para informes por empresa.', 1, :definition, 'ACTIVE')"
        );
        $insert->execute([':definition' => $definition]);
        return (int) $this->connection->lastInsertId();
    }

    /** @return list<list<bool>> */
    private function companyQrMatrix(int $companyId): array
    {
        $context=$this->tenantContext;
        if($this->qr===null||$context===null||$context->companyId!==$companyId){
            throw new \LogicException('No se puede incluir el QR empresarial sin el servicio y el contexto de la empresa activa.');
        }
        $this->qr->setTenantContext($context);
        return QrCodeRenderer::matrix($this->qr->companyPortalUrl($companyId));
    }

    private function validReportDate(?string $value, string $label): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d') !== $value) {
            throw new ValidationException($label . ' no es válida.');
        }
        return $value;
    }

    private function isPrivateReportField(string $label): bool
    {
        return preg_match('/(?:^id$|identificador|c[oó]digo de empresa|company[_ ]code|company[_ ]id|identificaci[oó]n tributaria|\bruc\b|\btax\b|direcci[oó]n|domicilio|tel[eé]fono|\bphone\b|correo|\be-?mail\b|contrase[nñ]a|password|credential|credencial|token|secret|secreto|usuario|\buser\b|administrador|responsable|actor|contacto|resumen|descripci[oó]n|observaci[oó]n|\bnotes?\b|\bmessage\b|mensaje|\breference\b|referencia|motivo|\bsummary\b)/iu', $label) === 1;
    }

    private function reportValue(mixed $value): string
    {
        if ($value === null) return '—';
        if (is_bool($value)) return $value ? 'Sí' : 'No';
        $text = (string) $value;
        $translations = [
            'ACTIVE' => 'Activo', 'INACTIVE' => 'Inactivo', 'DISABLED' => 'Deshabilitado',
            'PLANNED' => 'Planificado', 'IN_PROGRESS' => 'En curso', 'BLOCKED' => 'Bloqueado',
            'DRAFT' => 'Borrador', 'COMPLETED' => 'Completado', 'FAILED' => 'Fallido',
            'CANCELLED' => 'Cancelado', 'CANCELED' => 'Cancelado', 'PENDING' => 'Pendiente',
            'RECEIVED' => 'Recibido', 'POSTED' => 'Contabilizado', 'APPROVED' => 'Aprobado',
            'REJECTED' => 'Rechazado', 'ISSUED' => 'Emitido', 'OPEN' => 'Abierto', 'CLOSED' => 'Cerrado',
            'RUNNING' => 'En ejecución', 'SUCCESS' => 'Correcto', 'FAILURE' => 'Error', 'ERROR' => 'Error',
            'DENIED' => 'Denegado', 'GOOD' => 'Correcto', 'SIMULATED' => 'Simulado',
            'SIMULATED_FILE' => 'Archivo de simulación', 'PUBLIC' => 'Público', 'PRIVATE' => 'Privado',
            'CASH' => 'Efectivo', 'CARD' => 'Tarjeta', 'TRANSFER' => 'Transferencia', 'STORE' => 'Tienda',
            'DISTRIBUTION' => 'Distribución', 'TRANSIT' => 'Tránsito', 'OTHER' => 'Otro',
            'WEB' => 'Aplicación web', 'MANUAL' => 'Manual', 'AUTOMATIC' => 'Automático',
            'CASH_IN' => 'Ingreso de efectivo', 'CASH_OUT' => 'Salida de efectivo',
            'DOCUMENT' => 'Documento', 'RETIRED' => 'Retirado', 'ARCHIVED' => 'Archivado',
            'ESC_POS' => 'Impresión térmica', 'INFO' => 'Información', 'WARNING' => 'Advertencia',
            'CRITICAL' => 'Crítico', 'HIGH' => 'Alto', 'MEDIUM' => 'Medio', 'LOW' => 'Bajo',
            'EMAIL' => 'Correo electrónico', 'CALL' => 'Llamada', 'CHAT' => 'Conversación',
            'VISIT' => 'Visita', 'PHOTO' => 'Fotografía', 'VIDEO' => 'Video', 'NOTE' => 'Nota',
            'LINK' => 'Enlace', 'PREVENTIVE' => 'Preventivo', 'CORRECTIVE' => 'Correctivo',
            'INSPECTION' => 'Inspección', 'ADJUSTMENT' => 'Ajuste', 'REFUNDED' => 'Reembolsado',
            'VOIDED' => 'Anulado', 'VOID' => 'Anulado', 'VOUCHER' => 'Comprobante',
        ];
        if (isset($translations[$text])) return $translations[$text];
        if (preg_match('/^[A-Z][A-Z0-9_ -]{1,60}$/', $text) === 1) {
            $tokens = preg_split('/[_ ]+/', $text) ?: [];
            foreach ($tokens as $token) {
                if (!isset($translations[$token])) return $text;
            }
            return implode(' ', array_map(static fn (string $token): string => $translations[$token], $tokens));
        }
        return $text;
    }

    private array $lastActionResult=[];
    public function consumeActionResult():?array{$result=$this->lastActionResult?:null;$this->lastActionResult=[];return $result;}

    /** @return array<string,array{table:string,columns:list<string>,date:string|null}> */
    private function datasets():array
    {return [
        'sales'=>['table'=>'tbl_16_m12_sales','columns'=>['id','sale_number','occurred_at','currency_code','subtotal_minor','discount_minor','tax_minor','total_minor','status'],'date'=>'occurred_at'],
        'electronic_invoices'=>['table'=>'tbl_16_m16_electronic_invoices','columns'=>['id','invoice_number','issued_at','currency_code','subtotal_minor','tax_minor','total_minor','status'],'date'=>'issued_at'],
        'purchase_orders'=>['table'=>'tbl_16_m11_purchase_orders','columns'=>['id','order_number','order_date','currency_code','status'],'date'=>'order_date'],
        'inventory_movements'=>['table'=>'tbl_16_m4_inventory_movements','columns'=>['id','movement_type','quantity_delta','unit_cost_minor','occurred_at'],'date'=>'occurred_at'],
        'hseq_incidents'=>['table'=>'tbl_16_m9_hseq_incidents','columns'=>['id','incident_code','incident_type','severity','status','occurred_at'],'date'=>'occurred_at'],
    ];}

    private function collectRows(array $spec,int $company):array
    {
        $datasets=$this->datasets();$source=(string)$spec['source'];if(!isset($datasets[$source]))throw new ValidationException('Origen de reporte no permitido.');$dataset=$datasets[$source];
        $columns=$spec['columns']??$dataset['columns'];if(!is_array($columns)||$columns===[]||count($columns)>12)throw new ValidationException('Seleccione entre 1 y 12 columnas para el reporte.');
        foreach($columns as $column)if(!is_string($column)||!in_array($column,$dataset['columns'],true))throw new ValidationException('Una columna del reporte no está permitida.');
        $sql='SELECT '.implode(',',array_map(static fn($c)=>'"'.$c.'"',$columns)).' FROM '.$dataset['table'].' WHERE company_id=:company';$params=[':company'=>$company];
        $filters=$spec['filters']??[];if(!is_array($filters))throw new ValidationException('Los filtros del reporte no son válidos.');
        foreach($filters as $column=>$value){if(!in_array($column,$dataset['columns'],true)||$column==='id'||!is_scalar($value))throw new ValidationException('Un filtro del reporte no está permitido.');$sql.=' AND "'.$column.'"=:f'.count($params);$params[':f'.count($params)]=$value;}
        if(isset($spec['from'])||isset($spec['to'])){$date=$dataset['date'];if($date===null)throw new ValidationException('Este origen no admite filtros por fecha.');if(isset($spec['from'])){$sql.=' AND "'.$date.'">=:from';$params[':from']=(string)$spec['from'];}if(isset($spec['to'])){$sql.=' AND "'.$date.'"<=:to';$params[':to']=(string)$spec['to'];}}
        $limit=max(1,min(500,(int)($spec['limit']??200)));$sql.=' ORDER BY id DESC LIMIT '.$limit;$q=$this->connection->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function download(int $artifactId):array
    {
        $company=$this->tenantContext?->companyId??0;$q=$this->connection->prepare('SELECT storage_uri,file_name,mime_type,checksum_sha256 FROM tbl_16_m17_pdf_artifacts WHERE id=:id AND company_id=:company');$q->execute([':id'=>$artifactId,':company'=>$company]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($row))throw new ValidationException('El reporte no existe.');
        if(preg_match('/^informe-empresa-[0-9]+-[0-9]+-[a-f0-9]+\.pdf$/i',(string)$row['file_name'])===1)throw new ValidationException('Este informe usa una versión anterior sin filtros de privacidad. Genere uno nuevo para descargarlo.');
        $uri=(string)$row['storage_uri'];
        $newPattern='/^'.preg_quote((string)$company,'/').'\/informe-empresa-v2-[0-9]+-[a-f0-9]{32}\.pdf$/';
        if(preg_match($newPattern,$uri)===1){
            $path=$this->storageRoot.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$uri);$real=realpath($path);$root=realpath($this->storageRoot);
            if($real===false||$root===false||!str_starts_with($real,$root.DIRECTORY_SEPARATOR))throw new ValidationException('El archivo PDF no está disponible.');
            $bytes=file_get_contents($real);if($bytes===false||!hash_equals((string)$row['checksum_sha256'],hash('sha256',$bytes)))throw new \RuntimeException('La integridad del PDF no coincide.');
            return ['bytes'=>$bytes,'name'=>$row['file_name'],'mime'=>$row['mime_type']];
        }
        $legacyCustomPattern='/^'.preg_quote((string)$company,'/').'\/reporte-[0-9]+-[0-9]+-[a-f0-9]+\.pdf$/';
        if(preg_match($legacyCustomPattern,$uri)!==1)throw new \RuntimeException('La ubicación del informe no es válida.');
        $path=$this->storageRoot.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$uri);$real=realpath($path);$root=realpath($this->storageRoot);
        if($real===false||$root===false||!str_starts_with($real,$root.DIRECTORY_SEPARATOR))throw new ValidationException('El archivo PDF no está disponible.');
        $bytes=file_get_contents($real);if($bytes===false||!hash_equals((string)$row['checksum_sha256'],hash('sha256',$bytes)))throw new \RuntimeException('La integridad del PDF no coincide.');
        return ['bytes'=>$bytes,'name'=>$row['file_name'],'mime'=>$row['mime_type']];
    }
}
