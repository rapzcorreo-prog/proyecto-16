<?php
declare(strict_types=1);
namespace App\Modules\M14_Documents\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M14_Documents\Controllers\DocumentsController;
final class ModuleRoutes { public static function register(Router $router,DocumentsController $controller):void { $router->get('/modules/m14',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); $router->post('/modules/m14',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); $router->post('/modules/m14/upload',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); $router->get('/modules/m14/download',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r)); } }
