<?php
declare(strict_types=1);

use App\Core\Database\Migration;
use App\Core\Security\CompanyContext;
use App\Core\Support\ValidationException;
use App\Modules\M10_Finance\Services\FinanceService;
use App\Modules\M10_Finance\Views\FinanceInsightsView;
use App\Modules\M14_Documents\Services\DocumentsService;
use App\Modules\M14_Documents\Views\DocumentsInsightsView;
use App\Modules\M15_Workflows\Services\WorkflowsService;
use App\Modules\M15_Workflows\Views\WorkflowsInsightsView;

require dirname(__DIR__).DIRECTORY_SEPARATOR.'bootstrap.php';
if(!in_array('sqlite',PDO::getAvailableDrivers(),true))throw new RuntimeException('pdo_sqlite is required.');

$root=dirname(__DIR__);
$checks=0;
$assert=static function(bool $condition,string $message)use(&$checks):void{$checks++;if(!$condition)throw new RuntimeException('Analytics test failed: '.$message);};
$db=new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA foreign_keys=ON');
$files=glob($root.DIRECTORY_SEPARATOR.'migrations'.DIRECTORY_SEPARATOR.'*.php')?:[];
sort($files,SORT_STRING);
foreach($files as $file){
    $migration=require $file;
    if(!$migration instanceof Migration)throw new RuntimeException('Invalid migration: '.basename($file));
    $db->beginTransaction();
    try{$migration->up($db);$db->commit();}
    catch(Throwable $exception){if($db->inTransaction())$db->rollBack();throw $exception;}
}

$db->exec("INSERT INTO tbl_16_m1_companies(id,company_code,legal_name,status) VALUES(1,'ANALYTICS','Analytics test','ACTIVE')");
$db->exec("INSERT INTO tbl_16_m1_companies(id,company_code,legal_name,status) VALUES(2,'OTHERCO','Other company','ACTIVE')");
$db->exec("INSERT INTO tbl_16_m1_branches(id,company_id,branch_code,branch_name) VALUES(1,1,'HQ','Principal'),(2,1,'OTHER','No autorizada')");
$db->exec("INSERT INTO tbl_16_m1_branches(id,company_id,branch_code,branch_name) VALUES(3,2,'OTHER-HQ','Otra empresa')");
$db->exec("INSERT INTO tbl_16_m5_users(id,company_id,default_branch_id,username,email,display_name,password_hash,status) VALUES(1,1,1,'analyst','analyst@example.invalid','Analista','hash','ACTIVE')");
$db->exec("INSERT INTO rel_16_m5_user_branch_access(user_id,branch_id,company_id) VALUES(1,1,1)");
$db->exec("INSERT INTO tbl_16_m10_expense_categories(id,company_id,category_code,category_name) VALUES(1,1,'OPS','Operación')");
$date=date('Y-m-d');
$insert=$db->prepare("INSERT INTO tbl_16_m10_financial_documents(id,company_id,branch_id,expense_category_id,created_by_user_id,document_type,document_number,document_date,currency_code,total_minor,status,posted_at) VALUES(1,1,1,1,1,'EXPENSE','FIN-1',:date,'PEN',250,'POSTED',CURRENT_TIMESTAMP)");
$insert->execute([':date'=>$date]);
$insert=$db->prepare("INSERT INTO tbl_16_m10_financial_documents(id,company_id,branch_id,expense_category_id,created_by_user_id,document_type,document_number,document_date,currency_code,total_minor,status,posted_at) VALUES(2,1,2,1,1,'EXPENSE','FIN-2',:date,'PEN',500,'POSTED',CURRENT_TIMESTAMP)");
$insert->execute([':date'=>$date]);
$insert=$db->prepare("INSERT INTO tbl_16_m10_financial_documents(id,company_id,branch_id,document_type,document_number,document_date,currency_code,total_minor,status,posted_at) VALUES(3,2,3,'INCOME','OTHER-FIN',:date,'PEN',900,'POSTED',CURRENT_TIMESTAMP)");
$insert->execute([':date'=>$date]);
$db->exec("INSERT INTO tbl_16_m10_financial_payment_records(company_id,financial_document_id,recorded_by_user_id,payment_method,amount_minor,payment_date,status) VALUES(1,1,1,'TRANSFER',100,'".$date."','RECORDED')");
$db->exec("INSERT INTO tbl_16_m14_documents(id,company_id,branch_id,owner_user_id,document_code,title,mime_type,file_name,file_size_bytes,storage_uri,checksum_sha256) VALUES(1,1,1,1,'DOC-1','Documento de prueba','text/plain','report.txt',4,'1/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.txt','".str_repeat('a',64)."')");
$db->exec("INSERT INTO tbl_16_m14_document_versions(company_id,document_id,version_number,file_name,mime_type,file_size_bytes,storage_uri,checksum_sha256,created_by_user_id,change_note) VALUES(1,1,1,'report.txt','text/plain',4,'1/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.txt','".str_repeat('a',64)."',1,'Versión inicial')");
$db->exec("INSERT INTO tbl_16_m14_documents(id,company_id,document_code,title,status) VALUES(2,2,'OTHER-DOC','Documento de otra empresa','ACTIVE')");
$module=$db->query("SELECT module_code FROM tbl_16_m1_module_registry WHERE module_code='M10'")->fetchColumn();
if($module!==false)$db->exec("INSERT INTO rel_16_m14_document_entity_links(company_id,document_id,module_code,entity_type,entity_id,relationship_code) VALUES(1,1,'M10','m10_financial_documents',1,'RELATED')");
$db->exec("INSERT INTO tbl_16_m15_workflow_definitions(id,company_id,workflow_code,workflow_name,status,created_by_user_id) VALUES(1,1,'APPROVAL','Aprobación de egreso','ACTIVE',1)");
$db->exec("INSERT INTO tbl_16_m15_workflow_versions(id,company_id,workflow_definition_id,version_number,status,definition_json,published_at,created_by_user_id) VALUES(1,1,1,1,'PUBLISHED','{}',CURRENT_TIMESTAMP,1)");
$db->exec("INSERT INTO tbl_16_m15_workflow_steps(id,company_id,workflow_version_id,step_code,step_name,step_order,step_type) VALUES(1,1,1,'SIGN','Aprobación','1','APPROVAL')");
$db->exec("INSERT INTO tbl_16_m15_workflow_instances(id,company_id,workflow_version_id,started_by_user_id,module_code,source_entity_id,status) VALUES(1,1,1,1,'M10',1,'RUNNING')");
$db->exec("INSERT INTO tbl_16_m15_workflow_instance_steps(id,company_id,workflow_instance_id,workflow_version_id,workflow_step_id,status,entered_at) VALUES(1,1,1,1,1,'IN_PROGRESS',CURRENT_TIMESTAMP)");
$db->exec("INSERT INTO tbl_16_m15_workflow_instances(id,company_id,workflow_version_id,started_by_user_id,module_code,source_entity_id,status) VALUES(2,1,1,1,'M10',2,'RUNNING')");
$db->exec("INSERT INTO tbl_16_m15_workflow_instance_steps(id,company_id,workflow_instance_id,workflow_version_id,workflow_step_id,status,entered_at) VALUES(2,1,2,1,1,'IN_PROGRESS',CURRENT_TIMESTAMP)");
$db->exec("INSERT INTO tbl_16_m15_workflow_approvals(company_id,workflow_instance_step_id,approver_user_id) VALUES(1,1,1)");
$db->exec("INSERT INTO tbl_16_m15_workflow_events(company_id,workflow_instance_id,workflow_instance_step_id,actor_user_id,event_type,event_payload_json) VALUES(1,1,1,1,'STARTED','{}')");
$db->exec("INSERT INTO tbl_16_m5_users(id,company_id,default_branch_id,username,email,display_name,password_hash,status) VALUES(2,2,3,'other','other@example.invalid','Otro usuario','hash','ACTIVE')");
$db->exec("INSERT INTO tbl_16_m15_workflow_definitions(id,company_id,workflow_code,workflow_name,status,created_by_user_id) VALUES(2,2,'OTHER','Otro flujo','ACTIVE',2)");
$db->exec("INSERT INTO tbl_16_m15_workflow_versions(id,company_id,workflow_definition_id,version_number,status,definition_json,published_at,created_by_user_id) VALUES(2,2,2,1,'PUBLISHED','{}',CURRENT_TIMESTAMP,2)");
$db->exec("INSERT INTO tbl_16_m15_workflow_steps(id,company_id,workflow_version_id,step_code,step_name,step_order,step_type) VALUES(3,2,2,'TASK','Otra etapa','1','TASK')");
$db->exec("INSERT INTO tbl_16_m15_workflow_instances(id,company_id,workflow_version_id,started_by_user_id,status) VALUES(3,2,2,2,'RUNNING')");
$db->exec("INSERT INTO tbl_16_m15_workflow_instance_steps(id,company_id,workflow_instance_id,workflow_version_id,workflow_step_id,status,entered_at) VALUES(3,2,3,2,3,'IN_PROGRESS',CURRENT_TIMESTAMP)");

$context=CompanyContext::fromIdentity(['id'=>1,'company_id'=>1,'default_branch_id'=>1,'display_name'=>'Analista'],[],[
    'M10:finance:read','M11:purchasing:read','M12:crm_sales:read','M14:documents:read','M15:workflows:read',
]);
$finance=new FinanceService($db);$finance->setTenantContext($context);
$financeData=$finance->analyticsData(['branch_id'=>1,'from'=>$date,'to'=>$date,'type'=>'EXPENSE','status'=>'POSTED','currency'=>'PEN']);
$assert(count($financeData['documents'])===1&&(int)$financeData['documents'][0]['paid_minor']===100&&(int)$financeData['documents'][0]['balance_minor']===150,'finance documents and recorded payment balance');
$financeOverviewData=$finance->analyticsData([]);
$assert(count($financeOverviewData['documents'])===1&&count($financeOverviewData['summary'])===1&&count($financeOverviewData['periods'])===1&&count($financeOverviewData['payments'])===1,'finance overview includes records across all authorized branches by default');
$financeDocumentsView=FinanceInsightsView::render($financeData);
$financeOverviewView=FinanceInsightsView::render($financeOverviewData);
$assert(str_contains($financeDocumentsView,'FIN-1'),'finance view renders documents');
$assert(str_contains($financeOverviewView,'finance-stat-card--expense')&&str_contains($financeOverviewView,'finance-chart-meter'),'finance overview renders data-backed statistics and bar charts');
$assert(!str_contains($financeOverviewView,'style='),'finance chart markup complies with the content security policy');
$assert(!str_contains($financeOverviewView,'Relaciones M11/M12')&&!array_key_exists('cross_module',$financeOverviewData),'finance overview omits the non-relational M11/M12 comparison');
$assert(str_contains($financeOverviewView,'Documentos financieros')&&str_contains($financeOverviewView,'Documentos contabilizados por período')&&!str_contains($financeOverviewView,'?view=documents')&&!str_contains($financeOverviewView,'?view=periods'),'finance overview consolidates all report sections without duplicate navigation tabs');
$assert(!str_contains($financeOverviewView,'name="from"')&&!str_contains($financeOverviewView,'name="to"'),'finance overview omits date filter controls');

$documents=new DocumentsService($db);$documents->setTenantContext($context);
$documentsData=$documents->analyticsData(['branch_id'=>1,'from'=>$date,'to'=>$date]);
$assert(count($documentsData['documents'])===1&&count($documentsData['versions'])===1,'document and version history query excludes other companies');
$assert(count($documentsData['links'])===1&&$documentsData['links'][0]['module_code']==='M10','document entity relationship query');
$assert($documentsData['versions'][0]['actor_name']==='Analista'&&hash_equals(str_repeat('a',64),$documentsData['versions'][0]['checksum_sha256']),'document history actor and hash');
$assert(str_contains(DocumentsInsightsView::render($documentsData,'history'),str_repeat('a',64)),'document view renders SHA-256');
$documentsHome=DocumentsInsightsView::render($documentsData,'home');
$documentsTab=DocumentsInsightsView::render($documentsData,'documents');
$assert(substr_count($documentsHome,'class="metric-card"')===3&&!str_contains($documentsHome,'Panel general')&&!str_contains($documentsHome,'class="filter-form"')&&!str_contains($documentsHome,'<table>'),'M14 landing shows status indicators without report panels or filters');
$assert(str_contains($documentsTab,'DOC-1')&&!str_contains($documentsTab,'Versiones e historial</h2>')&&!str_contains($documentsTab,'name="from"'),'M14 document tab is focused and omits date controls');

$workflows=new WorkflowsService($db);$workflows->setTenantContext($context);
$workflowData=$workflows->analyticsData(['branch_id'=>1,'from'=>$date,'to'=>$date,'status'=>'RUNNING','module'=>'M10','mine'=>'1']);
$assert(count($workflowData['instances'])===1&&count($workflowData['tasks'])===1&&(int)$workflowData['my_pending_approvals']===1,'workflow instance, pending approver and branch filter');
$assert(count($workflowData['stages'])===1&&count($workflowData['approvals'])===1,'workflow stage definitions and approval history query');
$assert(count($workflowData['events'])===1&&str_contains(WorkflowsInsightsView::render($workflowData,'tasks'),'Analista'),'workflow event and responsible render');
$workflowHome=WorkflowsInsightsView::render($workflowData,'home');
$workflowTasks=WorkflowsInsightsView::render($workflowData,'tasks');
$assert(substr_count($workflowHome,'class="metric-card"')===7&&!str_contains($workflowHome,'Panel general')&&!str_contains($workflowHome,'class="filter-form"')&&!str_contains($workflowHome,'<table>'),'M15 landing shows real status indicators only');
$assert(str_contains($workflowTasks,'Tareas pendientes y responsables registrados')&&!str_contains($workflowTasks,'Historial de eventos</h2>')&&!str_contains($workflowTasks,'>Operaciones</h2>')&&!str_contains($workflowTasks,'name="from"'),'M15 tasks tab is focused and omits date controls and duplicate operations');
$assert($workflows->find('m15_workflow_instances',2)===null&&count($workflows->list('m15_workflow_instances',[])['rows'])===1,'workflow entity CRUD views enforce source branch access');
$actionBlocked=false;try{$workflows->performAction('m15_workflow_instances',2,'cancel');}catch(ValidationException){$actionBlocked=true;}
$assert($actionBlocked,'workflow actions reject an instance from an unauthorized branch');

foreach([$finance,$documents,$workflows] as $service){
    $service->setTenantContext($context);
    try{$service->analyticsData(['branch_id'=>2]);throw new RuntimeException('Unauthorized branch was accepted.');}
    catch(ValidationException){}
}
echo 'OK: '.$checks." M10/M14/M15 analytics, filtering, rendering, and branch permission checks.\n";
