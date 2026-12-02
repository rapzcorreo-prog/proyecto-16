<?php
declare(strict_types=1);
namespace App\Modules\M10_Finance\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M10_Finance\Controllers\FinanceController;
final class ModuleRoutes { public static function register(Router $router,FinanceController $controller):void { $router->get('/modules/m10',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); $router->post('/modules/m10',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); } }
