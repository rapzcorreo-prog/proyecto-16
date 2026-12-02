<?php
declare(strict_types=1);
namespace App\Modules\M12_CRM_Sales\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M12_CRM_Sales\Controllers\CRMSalesController;
final class ModuleRoutes { public static function register(Router $router,CRMSalesController $controller):void { $router->get('/modules/m12',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); $router->post('/modules/m12',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); } }
