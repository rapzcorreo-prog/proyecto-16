<?php
declare(strict_types=1);
namespace App\Modules\M17_PDFReports\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M17_PDFReports\Controllers\PDFReportsController;
final class ModuleRoutes
{
    public static function register(Router $router,PDFReportsController $controller):void
    {
        $router->get('/modules/m17',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->post('/modules/m17',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->get('/modules/m17/download',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->post('/modules/m17/generate-company-report',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
    }
}
