<?php
declare(strict_types=1);
namespace App\Modules\M13_IoT\Controllers;
use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Modules\M13_IoT\Services\IoTService;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Presentation\Shared\Controllers\RecordModuleController;
final readonly class IoTController { private RecordModuleController $records; public function __construct(IoTService $service,AuthService $auth,EnvironmentConfig $environment,Logger $logger){$this->records=new RecordModuleController($service,$auth,$environment,$logger,'M13','IoT y dispositivos','/modules/m13','M13:iot:read','M13:iot:manage');} public function handle(Request $request):Response{return $this->records->handle($request);} }
