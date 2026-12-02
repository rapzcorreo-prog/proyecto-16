<?php
declare(strict_types=1);
namespace App\Modules\M16_EInvoicing\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M16_EInvoicing\Controllers\EInvoicingController;
final class ModuleRoutes
{
    public static function register(Router $router,EInvoicingController $controller):void
    {
        $router->get('/modules/m16',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->post('/modules/m16',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
    }
}
