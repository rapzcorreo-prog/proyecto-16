<?php
declare(strict_types=1);
namespace App\Modules\M13_IoT\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M13_IoT\Controllers\IoTController;
final class ModuleRoutes { public static function register(Router $router,IoTController $controller):void { $router->get('/modules/m13',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); $router->post('/modules/m13',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); } }
