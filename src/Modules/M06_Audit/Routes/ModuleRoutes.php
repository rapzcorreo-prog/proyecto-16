<?php
declare(strict_types=1);
namespace App\Modules\M06_Audit\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M06_Audit\Controllers\AuditController;
final class ModuleRoutes{public static function register(Router $router,AuditController $controller):void{$router->get('/modules/m6',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));}}
