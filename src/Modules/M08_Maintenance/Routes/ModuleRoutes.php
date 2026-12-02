<?php
declare(strict_types=1);
namespace App\Modules\M08_Maintenance\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M08_Maintenance\Controllers\MaintenanceController;
final class ModuleRoutes { public static function register(Router $router,MaintenanceController $controller):void { $router->get('/modules/m8',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); $router->post('/modules/m8',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); } }
