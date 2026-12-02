<?php
declare(strict_types=1);

namespace App\Modules\M05_UserAccess\Controllers;

use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Core\Security\CsrfToken;
use App\Core\Support\ValidationException;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M05_UserAccess\Services\UserAccessService;
use App\Modules\M05_UserAccess\Views\UserAccessInsightsView;
use App\Presentation\Shared\Controllers\RecordModuleController;
use App\Presentation\Shared\Views\BaseLayout;
use Throwable;

final readonly class UserAccessController
{
    private RecordModuleController $records;

    public function __construct(
        private UserAccessService $service,
        private AuthService $auth,
        private EnvironmentConfig $environment,
        Logger $logger,
    ) {
        $this->records = new RecordModuleController(
            $service,
            $auth,
            $environment,
            $logger,
            'M05',
            'Usuarios y accesos',
            '/modules/m5',
            'M05:users:read',
            'M05:users:manage',
        );
    }

    public function handle(Request $request): Response
    {
        if ($request->method === 'POST' && trim((string)($request->form['action'] ?? '')) === 'assign_user_permissions') {
            return $this->assignUserPermissions($request);
        }
        if ($request->method !== 'GET' || trim((string)($request->query['entity'] ?? '')) !== '') {
            $response = $this->records->handle($request);
            if ($request->method === 'GET' && trim((string)($request->query['entity'] ?? '')) === 'permissions' && $response->status === 200) {
                $context = $this->auth->companyContext();
                if ($context !== null && $context->allows('M05:roles:manage')) {
                    $this->service->setTenantContext($context);
                    $assignment = $this->service->permissionAssignmentData((int)($request->query['permission_user_id'] ?? 0));
                    $block = UserAccessInsightsView::renderPermissionAssignment($assignment, $request->query);
                    return new Response(str_replace('</main>', $block . '</main>', $response->body), $response->status, $response->headers);
                }
            }
            return $response;
        }
        $identity = $this->auth->currentIdentity();
        if ($identity === null) {
            return new Response('', 303, ['Location' => '/modules/m5/login?next=%2Fmodules%2Fm5']);
        }
        $context = $this->auth->companyContext();
        if ($context === null) {
            return new Response('', 303, ['Location' => '/access?next=%2Fmodules%2Fm5']);
        }
        if (!$context->allows('M05:users:read')) {
            return $this->page('Acceso denegado', '<p class="error-message">No tiene permiso para consultar usuarios.</p>', 403);
        }
        $view = trim((string)($request->query['view'] ?? 'overview'));
        if (!in_array($view, ['overview', 'users', 'roles', 'sessions'], true)) {
            return $this->page('Consulta no válida', '<p class="error-message">La consulta solicitada no está disponible.</p>', 422);
        }
        $canManageRoles = $context->allows('M05:roles:manage');
        $canManageUsers = $context->allows('M05:users:manage');
        if ($view === 'roles' && !$canManageRoles) {
            return $this->page('Acceso denegado', '<p class="error-message">No tiene permiso para consultar roles y permisos.</p>', 403);
        }
        $this->service->setTenantContext($context);
        try {
            $data = $this->service->reportingData($request->query, $canManageRoles, $canManageUsers);
            return $this->page('M05 · Usuarios y acceso', UserAccessInsightsView::render($data));
        } catch (ValidationException $exception) {
            $message = htmlspecialchars($exception->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            return $this->page('Consulta no válida', '<p class="error-message">' . $message . '</p><a href="/modules/m5">Volver al panel</a>', 422);
        } catch (Throwable) {
            return $this->page('Sección no disponible', '<p class="error-message">No se pudo cargar el panel de usuarios y acceso.</p>', 500);
        }
    }

    private function page(string $title, string $content, int $status = 200): Response
    {
        return new Response(BaseLayout::render($title, $content, '/modules/m5', $this->auth->currentIdentity()), $status);
    }

    private function assignUserPermissions(Request $request): Response
    {
        $identity = $this->auth->currentIdentity();
        $context = $this->auth->companyContext();
        if ($identity === null || $context === null) {
            return new Response('', 303, ['Location' => '/modules/m5/login?next=%2Fmodules%2Fm5%3Fview%3Droles']);
        }
        if (!$context->allows('M05:roles:manage')) {
            return $this->page('Acceso denegado', '<p class="error-message">No tiene permiso para asignar permisos.</p>', 403);
        }
        if (!$this->localWriteAllowed($request)) {
            return $this->page('Escritura local deshabilitada', '<p class="notice">Las escrituras de demostración solo se permiten desde localhost.</p>', 403);
        }
        if (!CsrfToken::verify($request->form['csrf_token'] ?? null)) {
            return $this->page('Solicitud no válida', '<p class="notice">El token CSRF no es válido. Recargue la página.</p>', 403);
        }
        $userId = filter_var($request->form['user_id'] ?? null, FILTER_VALIDATE_INT);
        if (!is_int($userId) || $userId < 1) {
            return $this->page('Selección no válida', '<p class="error-message">Seleccione un usuario válido.</p>', 422);
        }
        $permissionIds = $request->form['permission_ids'] ?? [];
        if (!is_array($permissionIds)) $permissionIds = [];
        $this->service->setTenantContext($context);
        try {
            $this->service->saveUserPermissions($userId, $permissionIds);
            return new Response('', 303, ['Location' => '/modules/m5?entity=permissions&permission_user_id=' . $userId . '&saved=permissions']);
        } catch (ValidationException $exception) {
            return $this->page('Asignación no válida', '<p class="error-message">' . htmlspecialchars($exception->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p><a href="/modules/m5?entity=permissions&amp;permission_user_id=' . $userId . '">Volver a permisos</a>', 422);
        } catch (Throwable) {
            return $this->page('Sección no disponible', '<p class="error-message">No se pudieron guardar los permisos del usuario.</p>', 500);
        }
    }

    private function localWriteAllowed(Request $request): bool
    {
        if ($this->environment->environment !== 'development') return false;
        $host = strtolower((string)($request->server['HTTP_HOST'] ?? ''));
        $remote = (string)($request->server['REMOTE_ADDR'] ?? '');
        $host = preg_replace('/:\\d+$/', '', $host) ?? $host;
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            && in_array($remote, ['127.0.0.1', '::1'], true);
    }
}
