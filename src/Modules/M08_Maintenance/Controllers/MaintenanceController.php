<?php
declare(strict_types=1);
namespace App\Modules\M08_Maintenance\Controllers;
use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Modules\M08_Maintenance\Services\MaintenanceService;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Presentation\Shared\Controllers\RecordModuleController;
final readonly class MaintenanceController { private RecordModuleController $records; public function __construct(MaintenanceService $service,AuthService $auth,EnvironmentConfig $environment,Logger $logger){$this->records=new RecordModuleController($service,$auth,$environment,$logger,'M08','Mantenimiento','/modules/m8','M08:maintenance:read','M08:maintenance:manage');} public function handle(Request $request):Response{return $this->records->handle($request);} }
