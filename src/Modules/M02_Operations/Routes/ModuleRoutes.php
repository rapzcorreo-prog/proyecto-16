<?php
declare(strict_types=1);
namespace App\Modules\M02_Operations\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M02_Operations\Controllers\OperationsController;
final class ModuleRoutes
{
    public static function register(Router $router, OperationsController $controller): void
    {
        $router->get('/modules/m2', static fn (Request $request): \App\Core\Http\Response => $controller->handle($request));
        $router->post('/modules/m2', static fn (Request $request): \App\Core\Http\Response => $controller->handle($request));
    }
}