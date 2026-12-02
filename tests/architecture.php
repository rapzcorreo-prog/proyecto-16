<?php
declare(strict_types=1);

use App\Core\Config\EnvironmentConfig;
use App\Core\Database\DatabaseManager;
use App\Core\Database\MigrationRunner;
use App\Core\Http\Request;
use App\Core\Logging\Logger;
use App\Core\Security\TenantContext;
use App\Core\Security\AeadSecretCipher;
use App\Core\Security\SecretKeyProvider;
use App\Modules\M01_CoreConfig\Controllers\CoreConfigController;
use App\Modules\M01_CoreConfig\Services\CoreConfigService;
use App\Modules\M02_Operations\Controllers\OperationsController;
use App\Modules\M02_Operations\Services\OperationsService;
use App\Modules\M03_Telemetry\Controllers\TelemetryController;
use App\Modules\M03_Telemetry\Services\TelemetryService;
use App\Presentation\Shared\Components\RecordPage;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "Falta pdo_sqlite.\n");
    exit(1);
}

$temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sistema16-architecture-' . bin2hex(random_bytes(6));
if (!mkdir($temporaryDirectory, 0700)) {
    throw new RuntimeException('No se pudo crear el directorio temporal.');
}
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException('Prueba arquitectónica fallida: ' . $message);
};

try {
    $root = dirname(__DIR__);
    $configuration = EnvironmentConfig::load($root, [
        'APP_ENV' => 'development',
        'APP_DB_PATH' => $temporaryDirectory . DIRECTORY_SEPARATOR . 'architecture.sqlite',
    ]);
    $connection = (new DatabaseManager($configuration))->initialize();
    $logger = new Logger($temporaryDirectory . DIRECTORY_SEPARATOR . 'architecture.log');
    $runner = new MigrationRunner($connection, $root . DIRECTORY_SEPARATOR . 'migrations', $logger);
    $assert($runner->migrate() === ['0001_m1_core','0002_m2_operations','0003_m3_telemetry','0004_m5_user_access','0005_m4_inventory','0006_m6_audit','0007_m8_assets_minimum','0008_m7_planning','0009_m11_purchasing','0010_m8_maintenance','0011_m14_documents','0012_m9_hseq','0013_m10_finance','0014_m12_m20_schema','0015_module_runtime_permissions','0016_permissions_and_company_reports'], 'las migraciones se aplican únicamente a SQLite temporal');

    $keyProvider = new class implements SecretKeyProvider {
        private string $key = '0123456789abcdef0123456789abcdef';
        public function current(): array { return ['id' => 'test-key-v1', 'key' => $this->key]; }
        public function byId(string $id): string { return $id === 'test-key-v1' ? $this->key : ''; }
    };
    $cipher = new AeadSecretCipher($keyProvider);
    $encrypted = $cipher->encrypt('dato confidencial', 'settings:company:1');
    $assert($cipher->decrypt($encrypted, 'settings:company:1') === 'dato confidencial', 'cifrado autenticado permite recuperar secretos con la clave de prueba');
    try {
        $cipher->decrypt($encrypted, 'settings:company:2');
        $assert(false, 'cifrado autenticado rechaza un contexto diferente');
    } catch (RuntimeException) {
        $assert(true, 'cifrado autenticado rechaza un contexto diferente');
    }

    $m1 = new CoreConfigService($connection);
    $m2 = new OperationsService($connection);
    $m3 = new TelemetryService($connection);
    $company = $m1->save('companies', ['company_code'=>'ARCH','legal_name'=>'Empresa Arquitectura','default_timezone'=>'UTC','status'=>'ACTIVE']);
    $branch = $m1->save('branches', ['company_id'=>$company,'branch_code'=>'ARCH-01','branch_name'=>'Sucursal Arquitectura','branch_type'=>'STORE','timezone'=>'UTC','status'=>'ACTIVE']);
    $assert($m1->find('companies',$company)['legal_name']==='Empresa Arquitectura','M01 persiste y consulta su propio dominio');
    $setting=$m1->save('settings',['company_id'=>$company,'branch_id'=>$branch,'parameter_key'=>'arch.mode','value_type'=>'STRING','value_text'=>'safe','is_secret'=>'1','version'=>'1','is_active'=>'1']);
    $m1->save('settings',['company_id'=>$company,'branch_id'=>$branch,'parameter_key'=>'arch.mode','value_type'=>'STRING','value_text'=>'','is_secret'=>'1','version'=>'1','is_active'=>'1'],$setting);
    $assert($m1->find('settings',$setting)['value_text']==='safe','M01 mantiene valor secreto al editarlo vacío');
    $sequence=$m1->save('document_sequences',['company_id'=>$company,'branch_id'=>$branch,'document_type'=>'TEST','series'=>'AT','next_number'=>'7','number_width'=>'4','reset_period'=>'NEVER','is_active'=>'1']);
    $assert($m1->issueDocumentNumber($sequence)==='AT-0007','M01 reserva y formatea secuencias');
    $m1->setModuleStatus('M04','IN_PROGRESS');

    $process=$m2->save('process_definitions',['company_id'=>$company,'branch_id'=>$branch,'process_code'=>'ARCH-P','process_name'=>'Proceso de prueba','process_category'=>'GENERAL','version'=>'1','status'=>'ACTIVE']);
    $step=$m2->save('process_steps',['process_definition_id'=>$process,'step_code'=>'ARCH-S','step_name'=>'Paso inicial','sequence_number'=>'1','step_type'=>'TASK','is_required'=>'1','status'=>'ACTIVE']);
    $instance=$m2->save('process_instances',['process_definition_id'=>$process,'branch_id'=>$branch,'instance_code'=>'ARCH-I','priority'=>'NORMAL']);
    $task=$m2->save('process_tasks',['instance_id'=>$instance,'process_step_id'=>$step,'task_code'=>'ARCH-T','title'=>'Tarea inicial','priority'=>'NORMAL']);
    $m2->transition('process_tasks',$task,'start','Inicio de prueba');
    $m2->transition('process_tasks',$task,'complete','Finalización de prueba');
    $assert(count($m2->taskHistory($task))===3,'M02 registra creación y transiciones cronológicas de tarea');
    $m2->transition('process_instances',$instance,'start');
    $assert($m2->find('process_instances',$instance)['status']==='IN_PROGRESS','M02 valida y aplica transición de instancia');
    $definitionForm=RecordPage::render(module:'M02',title:'Operaciones',path:'/modules/m2',entities:$m2->entities(),entity:'process_definitions',definition:$m2->entity('process_definitions'),listing:['rows'=>[],'total'=>0,'page'=>1,'pages'=>1],record:null,mode:'form',error:null,options:static fn(string $lookup,array $context=[]):array=>[],query:['entity'=>'process_definitions']);
    $assert(str_contains($definitionForm,'field-help')&&str_contains($definitionForm,'identifica el proceso')&&str_contains($definitionForm,'advanced-fields')&&!str_contains($definitionForm,'name="company_id"')&&!str_contains($definitionForm,'name="process_code"')&&!str_contains($definitionForm,'name="version"')&&!str_contains($definitionForm,'name="status"'),'M02 explica los campos y oculta los valores automáticos de definiciones');

    $otherCompany=$m1->save('companies',['company_code'=>'ARCH-OTHER','legal_name'=>'Otra empresa de arquitectura','default_timezone'=>'UTC','status'=>'ACTIVE']);
    $connection->prepare('INSERT INTO tbl_16_m5_users(id,company_id,default_branch_id,username,email,display_name,password_hash) VALUES(9001,:company,:branch,:username,:email,:name,:hash)')
        ->execute([':company'=>$company,':branch'=>$branch,':username'=>'architecture.tenant',':email'=>'architecture.tenant@example.invalid',':name'=>'Architecture tenant',':hash'=>'test-hash']);
    $connection->prepare('INSERT INTO rel_16_m5_user_branch_access(user_id,branch_id,company_id) VALUES(9001,:branch,:company)')
        ->execute([':branch'=>$branch,':company'=>$company]);
    $tenantM2=new OperationsService($connection);
    $tenantM2->setTenantContext(TenantContext::fromIdentity(['id'=>9001,'company_id'=>$company]));
    $tenantDefinition=$tenantM2->save('process_definitions',['company_id'=>$otherCompany,'process_code'=>'SPOOFED','process_name'=>'Definición tenant','process_category'=>'OPERATIONS','version'=>'9','status'=>'ACTIVE']);
    $tenantRow=$tenantM2->find('process_definitions',$tenantDefinition);
    $assert((int)$tenantRow['company_id']===$company&&preg_match('/^PROC-\\d{6,}$/',$tenantRow['process_code'])===1&&$tenantRow['status']==='DRAFT'&&(int)$tenantRow['version']===1&&$tenantRow['process_category']==='GENERAL','M02 deriva empresa, código, versión, categoría y borrador del servidor');
    $activationRejected=false;
    try{$tenantM2->transition('process_definitions',$tenantDefinition,'activate');}catch(\App\Core\Support\ValidationException){$activationRejected=true;}
    $assert($activationRejected,'M02 impide activar una definición sin pasos activos');
    $tenantStep=$tenantM2->save('process_steps',['process_definition_id'=>$tenantDefinition,'step_code'=>'SPOOFED','step_name'=>'Paso validado','sequence_number'=>'1','step_type'=>'TASK','is_required'=>'1','status'=>'INACTIVE']);
    $tenantM2->transition('process_definitions',$tenantDefinition,'activate');
    $tenantInstance=$tenantM2->save('process_instances',['process_definition_id'=>$tenantDefinition,'instance_code'=>'SPOOFED','priority'=>'NORMAL']);
    $tenantTask=$tenantM2->save('process_tasks',['instance_id'=>$tenantInstance,'process_step_id'=>$tenantStep,'task_code'=>'SPOOFED','title'=>'Tarea generada','priority'=>'NORMAL']);
    $assert(preg_match('/^STEP-\\d{6,}$/',$tenantM2->find('process_steps',$tenantStep)['step_code'])===1&&preg_match('/^RUN-\\d{6,}$/',$tenantM2->find('process_instances',$tenantInstance)['instance_code'])===1&&preg_match('/^TASK-\\d{6,}$/',$tenantM2->find('process_tasks',$tenantTask)['task_code'])===1,'M02 genera códigos de pasos, ejecuciones y tareas');
    $foreignDefinition=$m2->save('process_definitions',['company_id'=>$otherCompany,'process_code'=>'FOREIGN','process_name'=>'Definición ajena','process_category'=>'GENERAL','version'=>'1','status'=>'ACTIVE']);
    $tenantDefinitions=$tenantM2->list('process_definitions',[])['rows'];
    $tenantOptions=$tenantM2->options('process_definitions');
    $assert(count($tenantDefinitions)===2&&count(array_filter($tenantDefinitions,static fn(array $row):bool=>(int)$row['company_id']===$company))===2&&count($tenantOptions)===2&&$tenantM2->dashboardSummary()['Procesos activos']===2&&$foreignDefinition>0,'M02 limita listados, opciones y resumen al tenant autenticado');
    $restrictedBranch=$m1->save('branches',['company_id'=>$company,'branch_code'=>'ARCH-02','branch_name'=>'Sucursal restringida','branch_type'=>'STORE','timezone'=>'UTC','status'=>'ACTIVE']);
    $restrictedProcess=$m2->save('process_definitions',['company_id'=>$company,'branch_id'=>$restrictedBranch,'process_code'=>'ARCH-R','process_name'=>'Proceso restringido','process_category'=>'GENERAL','version'=>'1','status'=>'ACTIVE']);
    $restrictedStep=$m2->save('process_steps',['process_definition_id'=>$restrictedProcess,'step_code'=>'ARCH-RS','step_name'=>'Paso restringido','sequence_number'=>'1','step_type'=>'TASK','is_required'=>'1','status'=>'ACTIVE']);
    $restrictedInstance=$m2->save('process_instances',['process_definition_id'=>$restrictedProcess,'branch_id'=>$restrictedBranch,'instance_code'=>'ARCH-RI','priority'=>'NORMAL']);
    $restrictedTask=$m2->save('process_tasks',['instance_id'=>$restrictedInstance,'process_step_id'=>$restrictedStep,'task_code'=>'ARCH-RT','title'=>'Tarea restringida','priority'=>'NORMAL']);
    $assert($tenantM2->find('process_tasks',$restrictedTask)===null&&$tenantM2->taskHistory($restrictedTask)===[],'M02 restringe tareas e historial a sucursales autorizadas');
    $activeEditRejected=false;
    try{$tenantM2->save('process_definitions',['company_id'=>$otherCompany,'process_name'=>'Edición no permitida'], $tenantDefinition);}catch(\App\Core\Support\ValidationException){$activeEditRejected=true;}
    $assert($activeEditRejected,'M02 protege definiciones activas de cambios que alteren su historial');

    $rule=$m3->save('monitoring_rules',['company_id'=>$company,'branch_id'=>$branch,'process_definition_id'=>$process,'rule_code'=>'ARCH-R','rule_name'=>'Regla manual','source_type'=>'MANUAL','metric_key'=>'temperature','comparison_operator'=>'GT','threshold_value'=>'8','severity'=>'WARNING','evaluation_window_seconds'=>'0','cooldown_seconds'=>'300','is_enabled'=>'1']);
    $alert=$m3->evaluateRule($rule,'9.4','manual-device');
    $same=$m3->evaluateRule($rule,'9.8','manual-device');
    $assert($alert!==null&&$same===$alert,'M03 deduplica alerta repetida durante cooldown');
    $assert(count($m3->alertEvents((int)$alert))===2,'M03 conserva eventos TRIGGERED y COMMENTED');
    $m3->transition('monitoring_alerts',(int)$alert,'acknowledge','Atendida');
    $assert($m3->find('monitoring_alerts',(int)$alert)['status']==='ACKNOWLEDGED','M03 cambia estado de alerta con evento');

    $request = new Request('GET','/modules/m1',['entity'=>'companies']);
    $response = (new CoreConfigController($m1,$configuration,$logger))->handle($request);
    $assert($response->status===200&&str_contains($response->body,'Menú de configuraciones')&&str_contains($response->body,'Registrar empresa / sucursal'),'M01 sin sesión muestra su navegación y el alta pública');
    $assert(!str_contains($response->body,'Empresa Arquitectura'),'M01 público no expone registros de empresa');
    $request = new Request('GET','/modules/m2',['entity'=>'process_tasks']);
    $response = (new OperationsController($m2,$configuration,$logger))->handle($request);
    $assert($response->status===303&&($response->headers['Location']??'')==='/access','M02 requiere una sesión aunque se invoque el controlador directamente');
    $request = new Request('GET','/modules/m3',['entity'=>'monitoring_alerts']);
    $response = (new TelemetryController($m3,$configuration,$logger))->handle($request);
    $assert($response->status===303&&($response->headers['Location']??'')==='/access','M03 requiere una sesión aunque se invoque el controlador directamente');
    $assert($connection->query('PRAGMA integrity_check')->fetchColumn()==='ok','integridad SQLite del entorno temporal');
    $assert($connection->query('PRAGMA foreign_key_check')->fetchAll()===[],'integridad referencial del entorno temporal');
    $connection=null;
    echo 'OK: ' . $assertions . " comprobaciones de la arquitectura modular.\n";
} finally {
    unset($m1, $m2, $m3, $runner, $manager);
    $connection = null;
    gc_collect_cycles();
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporaryDirectory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) {
        if ($entry->isDir()) rmdir($entry->getPathname()); else unlink($entry->getPathname());
    }
    rmdir($temporaryDirectory);
}
