<?php
declare(strict_types=1);
namespace App\Modules\M20_Analytics\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M20_Analytics\Controllers\AnalyticsController;
final class ModuleRoutes
{
    public static function register(Router $router,AnalyticsController $controller):void
    {
        $router->get('/modules/m20',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->post('/modules/m20',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->get('/modules/m20/download',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
    }
}
