<?php
declare(strict_types=1);

namespace App\Modules\M01_CoreConfig\Controllers;

use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Core\Security\CsrfToken;
use App\Core\Security\WriteAccessPolicy;
use App\Core\Support\ValidationException;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M01_CoreConfig\Services\CoreConfigService;
use App\Modules\M01_CoreConfig\Views\CoreConfigView;
use App\Presentation\Shared\Views\BaseLayout;
use Throwable;

final readonly class CoreConfigController
{
    public function __construct(private CoreConfigService $service, private EnvironmentConfig $environment, private Logger $logger, private ?AuthService $auth = null)
    {
    }

    public function register(Request $request): Response
    {
        $mode = $this->string($request->method === 'POST' ? $request->form : $request->query, 'mode');
        if ($mode === 'branch' && $this->auth?->currentIdentity() !== null) {
            return $this->page($request, 'Acción deshabilitada', '<p class="notice">Agregar sucursales está deshabilitado durante una sesión de empresa.</p>', 403);
        }
        if ($mode === '') {
            $branchOption = $this->localAccessAllowed($request)
                ? '<a class="button button-secondary" href="/modules/m1/register?mode=branch">Agregar sucursal a una empresa</a>'
                : '<p class="muted">Agregar sucursales está disponible desde la administración local.</p>';
            $body = '<section class="module-panel registration-menu"><header class="panel-heading"><div><p class="eyebrow">M01 · Empresas</p>'
                . '<h2>Registrar empresa / sucursal</h2><p>Elige qué deseas registrar.</p></div></header>'
                . '<div class="registration-choices"><article><h3>Empresa nueva</h3>'
                . '<p>Registra la empresa y su primera sucursal en una sola operación.</p>'
                . '<a class="button" href="/modules/m1/register?mode=company">Crear empresa y sucursal</a></article>'
                . '<article><h3>Sucursal de empresa existente</h3><p>La sucursal se vincula a una empresa ya registrada.</p>'
                . $branchOption . '</article></div></section>';
            return $this->page($request, 'M01 · Registrar empresa / sucursal', $body);
        }
        if (!in_array($mode, ['company', 'branch'], true)) {
            return $this->page($request, 'Registro no disponible', '<p class="notice">El tipo de registro solicitado no existe.</p>', 404);
        }
        if ($mode === 'company' && !$this->companyOnboardingAllowed($request)) {
            return $this->page($request, 'Se requiere HTTPS público', '<p class="notice">El aprovisionamiento inicial de empresas requiere acceso local o el origen HTTPS público configurado.</p>', 403);
        }
        if ($mode === 'branch' && !$this->localAccessAllowed($request)) {
            return $this->page($request, 'Acceso local requerido', '<p class="notice">La administración de empresas y sucursales solo está disponible desde localhost durante el desarrollo.</p>', 403);
        }

        $error = null;
        $created = null;
        if ($request->method === 'POST') {
            if (!$this->localWriteAllowed($request)) {
                return $this->page($request, 'Registro no disponible', '<p class="notice">El aprovisionamiento de empresas requiere acceso local o el origen HTTPS público configurado.</p>', 403);
            }
            if (!CsrfToken::verify($request->form['csrf_token'] ?? null)) {
                return $this->page($request, 'Solicitud no válida', '<p class="notice">CSRF rechazado. Recargue el formulario.</p>', 403);
            }
            try {
                $branches = $this->branchRows($request->form);
                if ($mode === 'branch') {
                    if (count($branches) !== 1) {
                        throw new ValidationException('Registre una sucursal por formulario.');
                    }
                    $companyId = filter_var($this->string($request->form, 'company_id'), FILTER_VALIDATE_INT);
                    $branchId = $this->service->registerBranch(
                        is_int($companyId) ? $companyId : 0,
                        $branches[0],
                    );
                    return new Response('', 303, [
                        'Location' => '/modules/m1?entity=companies&saved=branch&branch_id=' . $branchId,
                    ]);
                }
                $administrator = null;
                if ($mode === 'company') {
                    if ($this->secret($request->form, 'password') !== $this->secret($request->form, 'password_confirm')) {
                        throw new ValidationException('La confirmación de contraseña no coincide.');
                    }
                    $administrator = [
                        'username' => $this->string($request->form, 'admin_username'),
                        'email' => $this->string($request->form, 'admin_email'),
                        'display_name' => $this->string($request->form, 'admin_name'),
                        'password' => $this->secret($request->form, 'password'),
                    ];
                }
                $created = $this->service->registerCompany($request->form, $branches, $administrator);
            } catch (Throwable $exception) {
                $error = $exception instanceof ValidationException ? $exception->getMessage() : 'No se pudo completar el registro.';
                if (!$exception instanceof ValidationException) $this->logger->error('m1-onboarding', 'Falló el registro público de empresa.', ['exception' => $exception::class]);
            }
        }

        if ($created !== null) {
            $rows = '';
            foreach ($created['branches'] as $branch) {
                $rows .= '<li><strong>' . htmlspecialchars($branch['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                    . '</strong> (' . htmlspecialchars($branch['code'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ')</li>';
            }
            $body = '<section class="module-panel"><h2>Empresa registrada</h2>'
                . '<p><strong>' . htmlspecialchars($created['legal_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong></p>'
                . '<p>Código: ' . htmlspecialchars($created['company_code'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
                . '<p>Sucursales creadas:</p><ul>' . $rows . '</ul>'
                . ($created['admin_username'] !== null
                    ? '<p>Administrador inicial: <strong>' . htmlspecialchars((string) $created['admin_username'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong></p>'
                        . '<p><a class="button" href="/modules/m5/login?company_id=' . (int) $created['company_id'] . '">Ingresar a la empresa</a></p>'
                    : '<p><a class="button" href="/modules/m1?entity=companies">Volver a Empresas</a></p>')
                . '</section>';
            return $this->page($request, 'M01 · Empresa registrada', $body);
        }

        $errorHtml = $error !== null ? '<p class="error-message" role="alert">' . htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>' : '';
        if ($mode === 'branch') {
            $companies = $this->service->options('companies');
            $companyId = $this->string($request->query, 'company_id');
            $companyOptions = '<option value="">Seleccione empresa…</option>';
            foreach ($companies as $company) {
                $companyOptions .= '<option value="' . (int) $company['id'] . '"'
                    . ((string) $company['id'] === $companyId ? ' selected' : '') . '>'
                    . htmlspecialchars((string) $company['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</option>';
            }
            $body = '<section class="module-panel"><header class="panel-heading"><div><p class="eyebrow">M01 · Empresas</p>'
                . '<h2>Agregar sucursal a una empresa</h2><p>Selecciona una empresa existente; la relación se valida al guardar.</p>'
                . '</div><a class="button button-secondary" href="/modules/m1?entity=companies">Volver a Empresas</a></header>'
                . $errorHtml;
            if ($companies === []) {
                $body .= '<div class="empty-state"><p>No hay empresas registradas.</p>'
                    . '<a href="/modules/m1/register?mode=company">Registrar una empresa</a></div>';
            } else {
                $body .= '<form method="post" class="record-form">'
                    . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(CsrfToken::get(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                    . '<input type="hidden" name="mode" value="branch">'
                    . '<label class="form-field">Empresa<select name="company_id" required>' . $companyOptions . '</select></label>'
                    . '<h3>Datos de la sucursal</h3><div class="branch-row">' . $this->branchFormRow(0, false) . '</div>'
                    . '<button class="button">Registrar sucursal</button></form>';
            }
            return $this->page($request, 'M01 · Agregar sucursal', $body);
        }

        $body = '<section class="module-panel"><header class="panel-heading"><div><p class="eyebrow">M01 · Empresas</p>'
            . '<h2>Registrar empresa y administrador inicial</h2><p>La empresa, sus sucursales y su administrador se guardan juntos. Si algún dato no es válido, no se registra ninguna parte.</p>'
            . '</div><a class="button button-secondary" href="/modules/m1?entity=companies">Volver a Empresas</a></header>'
            . $errorHtml . '<form method="post" class="record-form">'
            . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(CsrfToken::get(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
            . '<input type="hidden" name="mode" value="company">'
            . '<h3>Datos de la empresa</h3>'
            . '<label class="form-field">Código de empresa<input name="company_code" required maxlength="50" pattern="[A-Za-z0-9._-]{2,50}"></label>'
            . '<label class="form-field">Razón social<input name="legal_name" required maxlength="255"></label>'
            . '<label class="form-field">Nombre comercial<input name="trade_name" maxlength="255"></label>'
            . '<label class="form-field">Identificador fiscal<input name="tax_identifier" required maxlength="100"></label>'
            . '<div class="form-grid"><label class="form-field">País ISO-2<input name="country_code" maxlength="2"></label>'
            . '<label class="form-field">Moneda ISO-3<input name="default_currency_code" maxlength="3"></label>'
            . '<label class="form-field">Zona horaria<input name="default_timezone" value="UTC" required maxlength="64"></label></div>'
            . '<h3>Primera sucursal</h3><div id="branch-rows">'
            . $this->branchFormRow(0)
            . '</div><button type="button" class="button button-secondary" id="add-branch">Agregar otra sucursal</button>'
            . '<h3>Administrador inicial</h3>'
            . '<label class="form-field">Nombre completo<input name="admin_name" required maxlength="255" autocomplete="name"></label>'
            . '<label class="form-field">Usuario<input name="admin_username" required minlength="3" maxlength="100" autocomplete="username"></label>'
            . '<label class="form-field">Correo electrónico<input name="admin_email" type="email" required maxlength="255" autocomplete="email"></label>'
            . '<label class="form-field">Contraseña<div class="password-field"><input name="password" type="password" required minlength="12" maxlength="1024" autocomplete="new-password"></div></label>'
            . '<label class="form-field">Confirmar contraseña<input name="password_confirm" type="password" required minlength="12" maxlength="1024" autocomplete="new-password"></label>'
            . '<button class="button">Registrar empresa y administrador</button></form></section>'
            . '<script>document.addEventListener("DOMContentLoaded",function(){var rows=document.getElementById("branch-rows");document.getElementById("add-branch").addEventListener("click",function(){var d=document.createElement("div");d.className="branch-row";d.innerHTML='.json_encode($this->branchFormTemplate(), JSON_UNESCAPED_UNICODE).';rows.appendChild(d);});rows.addEventListener("click",function(e){if(e.target&&e.target.matches("[data-remove-branch]")&&rows.querySelectorAll(".branch-row").length>1)e.target.closest(".branch-row").remove();});});</script>';
        return $this->page($request, 'M01 · Registrar empresa', $body);
    }

    public function handle(Request $request): Response
    {
        $identity = $this->auth?->currentIdentity();
        $localAdministrator = $this->localAccessAllowed($request);
        if (!$localAdministrator) {
            if ($identity === null) {
                return $request->method === 'GET'
                    ? $this->publicMenu($request)
                    : $this->page($request, 'Acceso denegado', '<p class="error-message">La administración de M01 requiere una sesión o acceso local de desarrollo.</p>', 403);
            }
            $tenant = $this->auth->companyContext();
            if ($tenant === null) return $this->publicMenu($request);
            $this->service->setTenantContext($tenant);
            if (!$this->auth->allows((int) $identity['id'], 'M01:config:read')) {
                return $request->method === 'GET'
                    ? $this->publicMenu($request)
                    : $this->page($request, 'Acceso denegado', '<p class="error-message">No tiene permiso de consulta para M01.</p>', 403);
            }
        } else {
            $this->service->setTenantContext(null);
        }

        $entity = $this->string($request->method === 'POST' ? $request->form : $request->query, 'entity');
        if ($entity === '') {
            $entity = 'companies';
        }
        if ($entity === 'document_sequences') {
            return $this->page($request, 'Sección no disponible', '<p class="notice">Las secuencias documentales no se administran desde la interfaz de M01.</p>', 404);
        }
        if ($entity === 'module_registry' && !$localAdministrator) {
            return $this->page($request, 'Acceso denegado', '<p class="error-message">El registro de módulos es una configuración global y no puede modificarse desde una empresa.</p>', 403);
        }
        $requestedMode = $this->string($request->query, 'action');
        if ($entity === 'companies' && $request->method === 'GET' && $requestedMode === 'new') {
            return new Response('', 303, ['Location' => '/modules/m1/register?mode=company']);
        }
        if ($entity === 'branches' && ($request->method === 'GET'
            ? !in_array($requestedMode, ['edit', 'view'], true) || (int) ($request->query['id'] ?? 0) < 1
            : (int) ($request->form['id'] ?? 0) < 1)) {
            return new Response('', 303, ['Location' => '/modules/m1?entity=companies']);
        }
        if (!in_array($entity, ['companies', 'branches', 'settings', 'module_registry'], true)) {
            return $this->page($request, 'Sección no disponible', '<p class="notice">La sección solicitada no existe.</p>', 404);
        }

        if ($identity !== null && $entity === 'companies' && $requestedMode === 'edit') {
            return $this->page($request, 'Acción deshabilitada', '<p class="notice">Editar empresas está deshabilitado durante una sesión de empresa.</p>', 403);
        }

        $error = null;
        if ($request->method === 'POST') {
            if (!$localAdministrator && !$this->auth->allows((int) $identity['id'], 'M01:config:manage')) {
                return $this->page($request, 'Acceso denegado', '<p class="error-message">No tiene autorización administrativa para M01.</p>', 403);
            }
            if (!$this->localWriteAllowed($request)) return $this->page($request, 'Escritura no disponible', '<p class="notice">Las escrituras requieren el origen HTTPS público configurado o acceso local de desarrollo.</p>', 403);
            if (!CsrfToken::verify($request->form['csrf_token'] ?? null)) return $this->page($request, 'Solicitud no válida', '<p class="notice">CSRF rechazado. Recargue el formulario.</p>', 403);
            try {
                $action = $this->string($request->form, 'action');
                $id = (int) ($request->form['id'] ?? 0);
                if ($identity !== null && $action === 'save'
                    && (($entity === 'companies' && $id > 0) || ($entity === 'branches' && $id < 1))) {
                    return $this->page($request, 'Acción deshabilitada', '<p class="notice">Editar empresas y agregar sucursales está deshabilitado durante una sesión de empresa.</p>', 403);
                }
                if ($action === 'save' && $entity === 'companies' && $id < 1) {
                    throw new ValidationException('Use el flujo Registrar empresa / sucursal para crear una empresa.');
                }
                if ($action === 'save') {
                    $this->service->save($entity, $request->form, $id > 0 ? $id : null);
                } elseif ($action === 'archive') {
                    $this->service->archive($entity, $id);
                } elseif ($action === 'status' && $entity === 'module_registry') {
                    $this->service->setModuleStatus(
                        $this->string($request->form, 'module_code'),
                        $this->string($request->form, 'implementation_status'),
                    );
                } else {
                    throw new ValidationException('La acción solicitada no está disponible.');
                }
                $returnEntity = $entity === 'branches' ? 'companies' : $entity;
                return new Response('', 303, ['Location' => $request->path . '?entity=' . $returnEntity]);
            } catch (Throwable $exception) {
                $error = $exception instanceof ValidationException ? $exception->getMessage() : 'La operación no pudo completarse.';
                if (!$exception instanceof ValidationException) {
                    $this->logger->error('m01', 'Falló una operación de configuración central.', ['exception' => $exception::class]);
                }
            }
        }

        try {
            $entities = $this->service->entities();
            $definition = $this->service->entity($entity);
            $mode = $requestedMode;
            $record = null;
            $listing = ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
            if ($request->method === 'POST' && $error !== null) {
                $id = (int) ($request->form['id'] ?? 0);
                $mode = $id > 0 ? 'edit' : 'new';
                $record = $id > 0 ? $this->service->find($entity, $id) : null;
            } elseif (in_array($mode, ['edit', 'view'], true)) {
                $id = (int) ($request->query['id'] ?? 0);
                $record = $id > 0 ? $this->service->find($entity, $id) : null;
                if ($record === null) {
                    return $this->page($request, 'Registro no encontrado', '<p class="notice">El registro solicitado no existe.</p>', 404);
                }
            } elseif ($mode === 'new') {
                $record = null;
            }

            if ($entity === 'companies' && !in_array($mode, ['new', 'edit', 'view'], true)) {
                $listing = $this->service->companiesWithBranches($request->query);
                $notice = ($request->query['saved'] ?? '') === 'branch' ? 'La sucursal se registró correctamente.' : null;
                $content = CoreConfigView::renderCompanies(
                    $entities,
                    $listing,
                    $request->query,
                    $error,
                    $notice,
                    $identity === null,
                );
            } else {
                if (!in_array($mode, ['new', 'edit', 'view'], true)) {
                    $listing = $this->service->list($entity, $request->query);
                }
                $content = CoreConfigView::render(
                    'M01 · Núcleo y configuración',
                    'Configuración central',
                    $entities,
                    $entity,
                    $definition,
                    $listing,
                    $record,
                    in_array($mode, ['edit', 'new'], true) ? 'form' : ($mode === 'view' ? 'detail' : 'list'),
                    $error,
                    fn (string $lookup, array $context = []): array => $this->service->options($lookup, $context),
                    [],
                    $request->query,
                );
            }
            return $this->page($request, 'M01 · Núcleo y configuración', $content);
        } catch (Throwable $exception) {
            $this->logger->error('m01', 'No se pudo cargar la pantalla de configuración.', ['exception' => $exception::class]);
            return $this->page($request, 'Sección no disponible', '<p class="notice">La sección solicitada no existe.</p>', 404);
        }
    }

    private function branchRows(array $form): array
    {
        $codes = is_array($form['branch_code'] ?? null) ? $form['branch_code'] : [];
        $names = is_array($form['branch_name'] ?? null) ? $form['branch_name'] : [];
        $types = is_array($form['branch_type'] ?? null) ? $form['branch_type'] : [];
        $statuses = is_array($form['branch_status'] ?? null) ? $form['branch_status'] : [];
        $rows = [];
        foreach ($codes as $index => $code) {
            $rows[] = [
                'branch_code' => is_scalar($code) ? (string) $code : '',
                'branch_name' => is_scalar($names[$index] ?? null) ? (string) $names[$index] : '',
                'branch_type' => is_scalar($types[$index] ?? null) ? (string) $types[$index] : 'STORE',
                'status' => is_scalar($statuses[$index] ?? null) ? (string) $statuses[$index] : 'ACTIVE',
                'address_line' => is_scalar($form['address_line'][$index] ?? null) ? (string) $form['address_line'][$index] : '',
                'district' => is_scalar($form['district'][$index] ?? null) ? (string) $form['district'][$index] : '',
                'city' => is_scalar($form['city'][$index] ?? null) ? (string) $form['city'][$index] : '',
                'region' => is_scalar($form['region'][$index] ?? null) ? (string) $form['region'][$index] : '',
                'postal_code' => is_scalar($form['postal_code'][$index] ?? null) ? (string) $form['postal_code'][$index] : '',
                'country_code' => is_scalar($form['branch_country_code'][$index] ?? null) ? (string) $form['branch_country_code'][$index] : '',
                'phone' => is_scalar($form['phone'][$index] ?? null) ? (string) $form['phone'][$index] : '',
                'email' => is_scalar($form['branch_email'][$index] ?? null) ? (string) $form['branch_email'][$index] : '',
                'timezone' => is_scalar($form['branch_timezone'][$index] ?? null) ? (string) $form['branch_timezone'][$index] : 'UTC',
            ];
        }
        return $rows;
    }

    private function branchFormRow(int $index, bool $canRemove = true): string
    {
        $s = (string) $index;
        $removeButton = $canRemove
            ? '<button type="button" class="button button-secondary" data-remove-branch="' . $s . '">Retirar sucursal</button>'
            : '';
        return '<div class="branch-row">'
            . '<div class="form-grid">'
            . '<label class="form-field">Código<input name="branch_code[]" required maxlength="50"></label>'
            . '<label class="form-field">Nombre<input name="branch_name[]" required maxlength="255"></label>'
            . '<label class="form-field">Tipo<select name="branch_type[]"><option value="HEAD_OFFICE">Casa matriz</option><option value="STORE" selected>Tienda</option><option value="WAREHOUSE">Almacén</option><option value="DISTRIBUTION_CENTER">Centro distribución</option><option value="OTHER">Otro</option></select></label>'
            . '<label class="form-field">Estado<select name="branch_status[]"><option value="ACTIVE">ACTIVA</option><option value="INACTIVE">INACTIVA</option></select></label>'
            . '</div><div class="form-grid">'
            . '<label class="form-field">Dirección<input name="address_line[]"></label>'
            . '<label class="form-field">Distrito<input name="district[]"></label>'
            . '<label class="form-field">Ciudad<input name="city[]"></label>'
            . '<label class="form-field">Región<input name="region[]"></label>'
            . '<label class="form-field">Código postal<input name="postal_code[]"></label>'
            . '<label class="form-field">País ISO-2<input name="branch_country_code[]" maxlength="2"></label>'
            . '<label class="form-field">Teléfono<input name="phone[]"></label>'
            . '<label class="form-field">Correo<input name="branch_email[]" type="email"></label>'
            . '<label class="form-field">Zona horaria<input name="branch_timezone[]" value="UTC"></label>'
            . '</div>' . $removeButton . '</div>';
    }

    private function branchFormTemplate(): string
    {
        return $this->branchFormRow(0);
    }

    private function publicMenu(Request $request): Response
    {
        try {
            $entities = $this->service->entities();
            $entity = $this->string($request->query, 'entity');
            if ($entity === '') {
                $entity = 'companies';
            }
            if (in_array($entity, ['branches', 'document_sequences'], true)) {
                return $this->page($request, 'Sección no disponible', '<p class="notice">La sección solicitada no está disponible.</p>', 404);
            }
            $definition = $entity !== '' ? $this->service->entity($entity) : null;
            if ($definition !== null) {
                $definition['readOnly'] = true;
                $definition['fields'] = [];
            }
            $listing = ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
            $content = CoreConfigView::render(
                'M01 · Núcleo y configuración',
                'Menú de configuraciones',
                $entities,
                $entity,
                $definition,
                $listing,
                null,
                'list',
                null,
                static fn (): array => [],
            );
            if ($entity === 'companies') {
                $content .= '<p><a class="button button-secondary" href="/modules/m1/register">Registrar empresa / sucursal</a></p>';
            }
            return $this->page($request, 'M01 · Núcleo y configuración', $content);
        } catch (Throwable $exception) {
            return $this->page($request, 'Sección no disponible', '<p class="notice">La sección solicitada no existe.</p>', 404);
        }
    }

    private function page(Request $request,string $title,string $content,int $status=200):Response{return new Response(BaseLayout::render($title,$content,$request->path,$this->auth?->currentIdentity()),$status);}
    private function localWriteAllowed(Request $request):bool
    {
        return WriteAccessPolicy::allows($request,$this->environment->environment);
    }

    private function companyOnboardingAllowed(Request $request):bool
    {
        return WriteAccessPolicy::allows($request,$this->environment->environment);
    }

    private function localAccessAllowed(Request $request):bool{if($this->environment->environment!=='development')return false;$host=strtolower((string)($request->server['HTTP_HOST']??''));$remote=(string)($request->server['REMOTE_ADDR']??'');$host=preg_replace('/:\d+$/','',$host)??$host;return in_array($host,['localhost','127.0.0.1','[::1]'],true)&&in_array($remote,['127.0.0.1','::1'],true);}
    private function string(array $values,string $key):string{$value=$values[$key]??'';return is_scalar($value)?trim((string)$value):'';}
    private function secret(array $values,string $key):string{return is_string($values[$key]??null)?$values[$key]:'';}
}
