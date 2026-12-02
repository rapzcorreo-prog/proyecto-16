<?php
declare(strict_types=1);
namespace App\Modules\M03_Telemetry\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M03_Telemetry\Controllers\TelemetryController;
final class ModuleRoutes
{
    public static function register(Router $router, TelemetryController $controller): void
    {
        $router->get('/modules/m3', static fn (Request $request): \App\Core\Http\Response => $controller->handle($request));
        $router->post('/modules/m3', static fn (Request $request): \App\Core\Http\Response => $controller->handle($request));
    }
}