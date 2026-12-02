<?php
declare(strict_types=1);
namespace App\Modules\M01_CoreConfig\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M01_CoreConfig\Controllers\CoreConfigController;
final class ModuleRoutes
{
    public static function register(Router $router, CoreConfigController $controller): void
    {
        $router->get('/modules/m1', static fn (Request $request): \App\Core\Http\Response => $controller->handle($request));
        $router->post('/modules/m1', static fn (Request $request): \App\Core\Http\Response => $controller->handle($request));
        $router->get('/modules/m1/register', static fn (Request $request): \App\Core\Http\Response => $controller->register($request));
        $router->post('/modules/m1/register', static fn (Request $request): \App\Core\Http\Response => $controller->register($request));
    }
}