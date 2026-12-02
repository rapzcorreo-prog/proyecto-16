<?php
declare(strict_types=1);
namespace App\Modules\M05_UserAccess\Routes;
use App\Core\Http\Request;
use App\Core\Http\Router;
use App\Modules\M05_UserAccess\Controllers\AuthController;
use App\Modules\M05_UserAccess\Controllers\UserAccessController;
final class ModuleRoutes
{
    public static function register(Router $router,UserAccessController $controller,AuthController $auth): void
    {
        $router->get('/access',static fn(Request $r):\App\Core\Http\Response=>$auth->selector($r));
        $router->post('/access/select',static fn(Request $r):\App\Core\Http\Response=>$auth->selectCompany($r));
        $router->get('/modules/m5',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->post('/modules/m5',static fn(Request $r):\App\Core\Http\Response=>$controller->handle($r));
        $router->get('/modules/m5/login',static fn(Request $r):\App\Core\Http\Response=>$auth->login($r));
        $router->post('/modules/m5/login',static fn(Request $r):\App\Core\Http\Response=>$auth->login($r));
        $router->get('/modules/m5/setup',static fn(Request $r):\App\Core\Http\Response=>$auth->setup($r));
        $router->post('/modules/m5/setup',static fn(Request $r):\App\Core\Http\Response=>$auth->setup($r));
        $router->post('/modules/m5/logout',static fn(Request $r):\App\Core\Http\Response=>$auth->logout($r));
        $router->get('/modules/m5/reset',static fn(Request $r):\App\Core\Http\Response=>$auth->reset($r));
        $router->post('/modules/m5/reset',static fn(Request $r):\App\Core\Http\Response=>$auth->reset($r));
        $router->post('/modules/m5/reset-token',static fn(Request $r):\App\Core\Http\Response=>$auth->issueReset($r));
    }
}
