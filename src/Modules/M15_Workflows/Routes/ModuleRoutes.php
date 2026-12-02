<?php
declare(strict_types=1);
namespace App\Modules\M15_Workflows\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M15_Workflows\Controllers\WorkflowsController;
final class ModuleRoutes { public static function register(Router $router,WorkflowsController $controller):void { $router->get('/modules/m15',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); $router->post('/modules/m15',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); } }
