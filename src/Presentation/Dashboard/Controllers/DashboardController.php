<?php
declare(strict_types=1);

namespace App\Presentation\Dashboard\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Presentation\Dashboard\Services\DashboardService;
use App\Presentation\Dashboard\Views\DashboardView;
use App\Presentation\Shared\Views\BaseLayout;
use PDO;
use Throwable;

final readonly class DashboardController
{
    public function __construct(private ?AuthService $auth = null, private ?PDO $connection = null)
    {
    }

    public function index(?Request $request = null): Response
    {
        $identity = $this->auth?->currentIdentity();
        if ($identity === null) {
            return new Response('', 303, ['Location' => '/access']);
        }
        if ($this->connection === null || $this->auth === null) {
            return new Response(BaseLayout::render('Panel principal', '<p>Bienvenido al sistema de gestión de su empresa.</p>', '/', $identity));
        }

        try {
            $context = $this->auth->companyContext();
            if ($context === null) return new Response('', 303, ['Location' => '/access']);
            $query = (string)($request?->query['q'] ?? '');
            $data = (new DashboardService($this->connection))->overview($context, $query, $request?->query ?? []);
            $content = DashboardView::renderCompany($data);
        } catch (Throwable) {
            $content = '<section class="notice notice-danger"><strong>No fue posible consultar el panel.</strong><p>Verifique sus permisos y la configuración de la base de datos. El detalle técnico quedó reservado para los registros del servidor.</p></section>';
        }

        return new Response(BaseLayout::render('Panel principal', $content, '/', $identity));
    }
}
