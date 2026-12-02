<?php
declare(strict_types=1);
namespace App\Modules\M07_Planning\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M07_Planning\Controllers\PlanningController;
final class ModuleRoutes{public static function register(Router $router,PlanningController $controller):void{$router->get('/modules/m7',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));$router->post('/modules/m7',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));}}
