<?php
declare(strict_types=1);
namespace App\Modules\M19_QRTraceability\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M19_QRTraceability\Controllers\QRTraceabilityController;
final class ModuleRoutes
{
    public static function register(Router $router,QRTraceabilityController $controller):void
    {
        $router->get('/modules/m19',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->get('/modules/m19/qr',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->get('/modules/m19/download',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->get('/modules/m19/print',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->get('/qr/product',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->get('/qr/company',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
    }
}
