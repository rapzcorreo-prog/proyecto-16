<?php
declare(strict_types=1);
namespace App\Modules\M04_Inventory\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M04_Inventory\Controllers\InventoryController;
final class ModuleRoutes{public static function register(Router $router,InventoryController $controller):void{$router->get('/modules/m4',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));$router->post('/modules/m4',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));}}
