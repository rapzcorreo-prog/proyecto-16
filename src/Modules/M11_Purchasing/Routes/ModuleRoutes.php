<?php
declare(strict_types=1);
namespace App\Modules\M11_Purchasing\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M11_Purchasing\Controllers\PurchasingController;
final class ModuleRoutes { public static function register(Router $router,PurchasingController $controller):void { $router->get('/modules/m11',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); $router->post('/modules/m11',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); } }
