<?php
declare(strict_types=1);
namespace App\Modules\M18_ThermalPrinting\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M18_ThermalPrinting\Controllers\ThermalPrintingController;
final class ModuleRoutes
{
    public static function register(Router $router,ThermalPrintingController $controller):void
    {
        $router->get('/modules/m18',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->post('/modules/m18',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->get('/modules/m18/download',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
    }
}
