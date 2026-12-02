<?php
declare(strict_types=1);

namespace App\Modules\M05_UserAccess\Views;


use App\Presentation\Shared\Components\UiText;
use App\Core\Security\CsrfToken;

final class UserAccessInsightsView
{
    public static function renderPermissionAssignment(array $assignment, array $filters = []): string
    {
        $e = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $selectedUserId = (int)$assignment['selected_user_id'];
        $html = '<details class="module-panel permission-assignment"' . ($selectedUserId > 0 ? ' open' : '') . '><summary>Asignar permisos por usuario</summary>'
            . '<p>Elige una cuenta y marca los permisos por mÃ³dulo. Se guardarÃ¡n en un rol individual del usuario; sus demÃ¡s roles seguirÃ¡n vigentes.</p>'
            . (($filters['saved'] ?? '') === 'permissions' ? '<p class="notice" role="status">Los permisos se guardaron correctamente.</p>' : '')
            . '<form method="get" action="/modules/m5" class="permission-user-picker"><input type="hidden" name="entity" value="permissions">'
            . '<label class="form-field">Usuario<select name="permission_user_id" required><option value="">Selecciona un usuario</option>';
        foreach ($assignment['users'] as $user) {
            $userId = (int)$user['id'];
            $html .= '<option value="' . $userId . '"' . ($selectedUserId === $userId ? ' selected' : '') . '>'
                . $e($user['display_name'] . ' (' . $user['username'] . ')') . '</option>';
        }
        $html .= '</select></label><button class="button button-secondary">Cargar permisos</button></form>';
        if ($assignment['users'] === []) {
            $html .= '<p class="empty-state">No hay usuarios activos en esta empresa.</p>';
        } elseif ($selectedUserId > 0) {
            $granted = array_fill_keys($assignment['granted_permission_ids'], true);
            $html .= '<form method="post" action="/modules/m5" class="permission-assignment-form">'
                . '<input type="hidden" name="csrf_token" value="' . $e(CsrfToken::get()) . '">'
                . '<input type="hidden" name="action" value="assign_user_permissions">'
                . '<input type="hidden" name="user_id" value="' . $selectedUserId . '">';
            foreach ($assignment['modules'] as $moduleCode => $permissions) {
                $html .= '<fieldset class="permission-module"><legend>' . $e($moduleCode) . '</legend><div class="permission-options">';
                foreach ($permissions as $permission) {
                    $permissionId = (int)$permission['id'];
                    $label = $permission['description'] ?: $permission['permission_code'];
                    $html .= '<label><input type="checkbox" name="permission_ids[]" value="' . $permissionId . '"'
                        . (isset($granted[$permissionId]) ? ' checked' : '') . '> <span>' . $e($label)
                        . ' <small>(' . $e($permission['resource_code'] . ':' . $permission['action_code']) . ')</small></span></label>';
                }
                $html .= '</div></fieldset>';
            }
            $html .= '<button class="button button-primary">Guardar permisos del usuario</button></form>';
        }
        return $html . '</details>';
    }

    public static function render(array $data): string
    {
        $e = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $filters = $data['filters'];
        $view = in_array(($filters['view'] ?? ''), ['overview', 'users', 'roles', 'sessions'], true)
            ? (string)($filters['view'] ?? 'overview')
            : 'overview';
        $html = '<section class="module-summary"><p class="eyebrow">M05 · Usuarios y acceso</p><h2>Administración y consulta de accesos</h2><p>Usuarios, asignaciones vigentes, sesiones y permisos efectivos de la empresa activa.</p></section>';
        $html .= '<nav class="module-tabs" aria-label="Consultas de usuarios y acceso">';
        foreach (['overview' => 'Resumen', 'users' => 'Usuarios', 'roles' => 'Roles y permisos', 'sessions' => 'Sesiones'] as $key => $label) {
            if ($key === 'roles' && !$data['can_manage_roles']) {
                continue;
            }
            $html .= '<a class="tab-link' . ($view === $key ? ' is-active' : '') . '" href="/modules/m5?view=' . $e($key) . '">' . $e($label) . '</a>';
        }
        $html .= '</nav><section class="metric-grid" aria-label="Indicadores de acceso">';
        foreach ($data['summary'] as $label => $value) {
            $html .= '<article class="metric-card"><span>' . $e($label) . '</span><strong>' . $e($value) . '</strong></article>';
        }
        $html .= '</section>';

        if ($view === 'roles') {
            $assignment = $data['permission_assignment'] ?? null;
            if (is_array($assignment)) {
                $selectedUserId = (int)$assignment['selected_user_id'];
                $html .= '<details class="module-panel permission-assignment"' . ($selectedUserId > 0 ? ' open' : '') . '><summary>Asignar permisos por usuario</summary>'
                    . '<p>Elige una cuenta y marca los permisos por módulo. Se guardarán en un rol individual del usuario; sus demás roles seguirán vigentes.</p>'
                    . (($filters['saved'] ?? '') === 'permissions' ? '<p class="notice" role="status">Los permisos se guardaron correctamente.</p>' : '')
                    . '<form method="get" action="/modules/m5" class="permission-user-picker"><input type="hidden" name="view" value="roles">'
                    . '<label class="form-field">Usuario<select name="permission_user_id" required><option value="">Selecciona un usuario</option>';
                foreach ($assignment['users'] as $user) {
                    $userId = (int)$user['id'];
                    $html .= '<option value="' . $userId . '"' . ($selectedUserId === $userId ? ' selected' : '') . '>'
                        . $e($user['display_name'] . ' (' . $user['username'] . ')') . '</option>';
                }
                $html .= '</select></label><button class="button button-secondary">Cargar permisos</button></form>';
                if ($assignment['users'] === []) {
                    $html .= '<p class="empty-state">No hay usuarios activos en esta empresa.</p>';
                } elseif ($selectedUserId > 0) {
                    $granted = array_fill_keys($assignment['granted_permission_ids'], true);
                    $html .= '<form method="post" action="/modules/m5" class="permission-assignment-form">'
                        . '<input type="hidden" name="csrf_token" value="' . $e(CsrfToken::get()) . '">'
                        . '<input type="hidden" name="action" value="assign_user_permissions">'
                        . '<input type="hidden" name="user_id" value="' . $selectedUserId . '">';
                    foreach ($assignment['modules'] as $moduleCode => $permissions) {
                        $html .= '<fieldset class="permission-module"><legend>' . $e($moduleCode) . '</legend><div class="permission-options">';
                        foreach ($permissions as $permission) {
                            $permissionId = (int)$permission['id'];
                            $label = $permission['description'] ?: $permission['permission_code'];
                            $html .= '<label><input type="checkbox" name="permission_ids[]" value="' . $permissionId . '"'
                                . (isset($granted[$permissionId]) ? ' checked' : '') . '> <span>' . $e($label)
                                . ' <small>(' . $e($permission['resource_code'] . ':' . $permission['action_code']) . ')</small></span></label>';
                        }
                        $html .= '</div></fieldset>';
                    }
                    $html .= '<button class="button button-primary">Guardar permisos del usuario</button></form>';
                }
                $html .= '</details>';
            }
            $html .= '<section class="module-panel"><header class="panel-heading"><h2>Roles de la empresa</h2><a class="button button-secondary" href="/modules/m5?entity=roles">Administrar roles</a></header>';
            if ($data['roles'] === []) {
                $html .= '<p class="empty-state">No hay roles configurados.</p>';
            } else {
                $html .= '<div class="table-wrap"><table><thead><tr><th>Rol</th><th>Código</th><th>Estado</th><th>Tipo</th><th>Usuarios asignados</th><th>Permisos efectivos</th></tr></thead><tbody>';
                foreach ($data['roles'] as $role) {
                    $html .= '<tr><td><a href="/modules/m5?' . $e(http_build_query(['view' => 'roles', 'role_id' => $role['id']])) . '">' . $e($role['role_name']) . '</a></td><td>' . $e($role['role_code']) . '</td><td>' . $e(UiText::value($role['status'])) . '</td><td>' . ((int)$role['is_system'] === 1 ? 'Sistema' : 'Personalizado') . '</td><td>' . $e($role['user_count']) . '</td><td>' . $e($role['permission_count']) . '</td></tr>';
                }
                $html .= '</tbody></table></div>';
            }
            if (is_array($data['role_detail'])) {
                $role = $data['role_detail'];
                $html .= '<section class="module-panel"><header class="panel-heading"><h3>' . $e($role['role_name']) . '</h3><a class="button button-secondary" href="/modules/m5?entity=roles&amp;action=view&amp;id=' . $e($role['id']) . '">Administrar rol</a></header><dl class="record-details"><dt>Código</dt><dd>' . $e($role['role_code']) . '</dd><dt>Estado</dt><dd>' . $e(UiText::value($role['status'])) . '</dd><dt>Descripción</dt><dd>' . $e($role['description'] ?? '—') . '</dd></dl><h3>Permisos concedidos</h3>';
                if ($role['permissions'] === []) {
                    $html .= '<p class="empty-state">Este rol no tiene permisos asignados.</p>';
                } else {
                    $html .= '<div class="table-wrap"><table><thead><tr><th>Permiso</th><th>Módulo</th><th>Recurso</th><th>Acción</th><th>Activo</th><th>Concedido</th></tr></thead><tbody>';
                    foreach ($role['permissions'] as $permission) {
                        $html .= '<tr><td>' . $e($permission['permission_code']) . '</td><td>' . $e($permission['module_code']) . '</td><td>' . $e($permission['resource_code']) . '</td><td>' . $e($permission['action_code']) . '</td><td>' . ((int)$permission['is_active'] === 1 ? 'Sí' : 'No') . '</td><td>' . $e($permission['granted_at']) . '</td></tr>';
                    }
                    $html .= '</tbody></table></div>';
                }
                $html .= '</section>';
            } elseif ((int)($filters['role_id'] ?? 0) > 0) {
                $html .= '<p class="empty-state">El rol no existe en la empresa activa.</p>';
            }
            return $html . '</section>';
        }

        if ($view === 'sessions') {
            $html .= '<section class="module-panel"><header class="panel-heading"><h2>Sesiones recientes</h2></header>';
            if ($data['sessions'] === []) {
                $html .= '<p class="empty-state">No hay sesiones para los usuarios visibles.</p>';
            } else {
                $html .= '<div class="table-wrap"><table><thead><tr><th>Usuario</th><th>Estado usuario</th><th>Inicio</th><th>Último uso</th><th>Vence</th><th>Estado sesión</th><th>Motivo</th></tr></thead><tbody>';
                foreach ($data['sessions'] as $session) {
                    $state = $session['revoked_at'] !== null ? 'Revocada' : (strtotime((string)$session['expires_at']) <= time() ? 'Vencida' : 'Vigente');
                    $html .= '<tr><td>' . $e($session['display_name'] . ' (' . $session['username'] . ')') . '</td><td>' . $e($session['user_status']) . '</td><td>' . $e($session['created_at']) . '</td><td>' . $e($session['last_seen_at']) . '</td><td>' . $e($session['expires_at']) . '</td><td>' . $e($state) . '</td><td>' . $e($session['revocation_reason']) . '</td></tr>';
                }
                $html .= '</tbody></table></div>';
            }
            return $html . '</section>';
        }

        $html .= '<section class="module-panel"><header class="panel-heading"><h2>Usuarios</h2>' . ($data['can_manage_users'] ? '<a class="button button-primary" href="/modules/m5?entity=users">Administrar usuarios</a>' : '') . '</header>';
        $html .= '<form class="filter-form" method="get" action="/modules/m5"><input type="hidden" name="view" value="users">';
        $html .= '<label>Buscar usuario<input type="search" name="q" value="' . $e($filters['q'] ?? '') . '" placeholder="Nombre, usuario o correo"></label>';
        $html .= '<label>Estado<select name="status"><option value="">Todos</option>';
        foreach (['ACTIVE' => 'Activo', 'INACTIVE' => 'Inactivo', 'LOCKED' => 'Bloqueado'] as $key => $label) {
            $selected = ($filters['status'] ?? '') === $key ? ' selected' : '';
            $html .= '<option value="' . $e($key) . '"' . $selected . '>' . $e($label) . '</option>';
        }
        $html .= '</select></label><label>Sucursal accesible<select name="branch_id"><option value="">Todas las accesibles</option>';
        foreach ($data['branches'] as $branch) {
            $selected = (string)($filters['branch_id'] ?? '') === (string)$branch['id'] ? ' selected' : '';
            $html .= '<option value="' . $e($branch['id']) . '"' . $selected . '>' . $e($branch['branch_code'] . ' — ' . $branch['branch_name']) . '</option>';
        }
        $html .= '</select></label><button class="button button-secondary">Filtrar</button></form>';
        if ($data['users']['rows'] === []) {
            $html .= '<p class="empty-state">No hay usuarios para los filtros seleccionados.</p>';
        } else {
            $html .= '<div class="table-wrap"><table><thead><tr><th>Usuario</th><th>Correo</th><th>Estado</th><th>Sucursal predeterminada</th><th>Sucursales visibles</th>' . ($data['can_manage_roles'] ? '<th>Roles activos</th>' : '') . '<th>Último acceso</th><th></th></tr></thead><tbody>';
            foreach ($data['users']['rows'] as $user) {
                $href = '/modules/m5?' . http_build_query(['view' => 'users', 'user_id' => $user['id'], 'q' => $filters['q'] ?? '', 'status' => $filters['status'] ?? '', 'branch_id' => $filters['branch_id'] ?? '']);
                $html .= '<tr><td>' . $e($user['display_name'] . ' (' . $user['username'] . ')') . '</td><td>' . $e($user['email']) . '</td><td>' . $e(UiText::value($user['status'])) . '</td><td>' . $e($user['default_branch_name'] ?? '—') . '</td><td>' . $e($user['branch_count']) . '</td>' . ($data['can_manage_roles'] ? '<td>' . $e($user['active_role_count']) . '</td>' : '') . '<td>' . $e($user['last_login_at'] ?? 'Nunca') . '</td><td><a href="' . $e($href) . '">Detalle</a></td></tr>';
            }
            $html .= '</tbody></table></div><p class="table-count">' . $e($data['users']['total']) . ' usuarios · página ' . $e($data['users']['page']) . ' de ' . $e($data['users']['pages']) . '</p>';
            if ($data['users']['pages'] > 1) {
                $previous = http_build_query(array_merge($filters, ['page' => max(1, $data['users']['page'] - 1)]));
                $next = http_build_query(array_merge($filters, ['page' => min($data['users']['pages'], $data['users']['page'] + 1)]));
                $html .= '<nav class="pagination"><a href="/modules/m5?' . $e($previous) . '">Anterior</a> · <a href="/modules/m5?' . $e($next) . '">Siguiente</a></nav>';
            }
        }
        $html .= '</section>';

        $detail = $data['detail'];
        if (is_array($detail)) {
            $html .= '<section class="module-panel"><header class="panel-heading"><h2>Detalle de ' . $e($detail['display_name']) . '</h2><a class="button button-secondary" href="/modules/m5?entity=users&amp;action=view&amp;id=' . $e($detail['id']) . '">Ver ficha de usuario</a></header>';
            $html .= '<dl class="record-details"><dt>Usuario</dt><dd>' . $e($detail['username']) . '</dd><dt>Correo</dt><dd>' . $e($detail['email']) . '</dd><dt>Estado</dt><dd>' . $e(UiText::value($detail['status'])) . '</dd><dt>Sucursal predeterminada</dt><dd>' . $e($detail['default_branch_name'] ?? '—') . '</dd><dt>Último acceso</dt><dd>' . $e($detail['last_login_at'] ?? 'Nunca') . '</dd><dt>Creado</dt><dd>' . $e($detail['created_at']) . '</dd></dl>';
            $html .= '<h3>Asignaciones de sucursal accesibles</h3>';
            if ($detail['branches'] === []) {
                $html .= '<p class="empty-state">No tiene asignaciones vigentes en las sucursales accesibles.</p>';
            } else {
                $html .= '<div class="table-wrap"><table><thead><tr><th>Sucursal</th><th>Código</th><th>Concedido</th><th>Vigente hasta</th></tr></thead><tbody>';
                foreach ($detail['branches'] as $branch) {
                    $html .= '<tr><td>' . $e($branch['branch_name']) . '</td><td>' . $e($branch['branch_code']) . '</td><td>' . $e($branch['granted_at']) . '</td><td>' . $e($branch['valid_until'] ?? 'Sin vencimiento') . '</td></tr>';
                }
                $html .= '</tbody></table></div>';
            }
            if ($data['can_manage_roles']) {
                $html .= '<h3>Roles vigentes</h3>';
                if ($detail['roles'] === []) {
                    $html .= '<p class="empty-state">Sin roles vigentes.</p>';
                } else {
                    $html .= '<ul class="related-records">';
                    foreach ($detail['roles'] as $role) {
                        $html .= '<li>' . $e($role['role_name'] . ' (' . $role['role_code'] . ')') . ' · asignado ' . $e($role['assigned_at']) . '</li>';
                    }
                    $html .= '</ul>';
                }
                $html .= '<h3>Permisos efectivos</h3>';
                if ($detail['permissions'] === []) {
                    $html .= '<p class="empty-state">No hay permisos efectivos en asignaciones vigentes.</p>';
                } else {
                    $html .= '<div class="table-wrap"><table><thead><tr><th>Permiso</th><th>Módulo</th><th>Recurso</th><th>Acción</th><th>Descripción</th></tr></thead><tbody>';
                    foreach ($detail['permissions'] as $permission) {
                        $html .= '<tr><td>' . $e($permission['permission_code']) . '</td><td>' . $e($permission['module_code']) . '</td><td>' . $e($permission['resource_code']) . '</td><td>' . $e($permission['action_code']) . '</td><td>' . $e($permission['description']) . '</td></tr>';
                    }
                    $html .= '</tbody></table></div>';
                }
            }
            $html .= '<h3>Sesiones recientes</h3>';
            if ($detail['sessions'] === []) {
                $html .= '<p class="empty-state">Sin sesiones registradas.</p>';
            } else {
                $html .= '<div class="table-wrap"><table><thead><tr><th>Inicio</th><th>Último uso</th><th>Vence</th><th>Revocada</th><th>Motivo</th></tr></thead><tbody>';
                foreach ($detail['sessions'] as $session) {
                    $html .= '<tr><td>' . $e($session['created_at']) . '</td><td>' . $e($session['last_seen_at']) . '</td><td>' . $e($session['expires_at']) . '</td><td>' . $e($session['revoked_at'] ?? 'No') . '</td><td>' . $e($session['revocation_reason'] ?? '—') . '</td></tr>';
                }
                $html .= '</tbody></table></div>';
            }
            if ($data['can_manage_users']) {
                $html .= '<form class="inline-action" method="post" action="/modules/m5"><input type="hidden" name="csrf_token" value="' . $e(CsrfToken::get()) . '"><input type="hidden" name="entity" value="users"><input type="hidden" name="id" value="' . $e($detail['id']) . '"><input type="hidden" name="action" value="revoke_sessions"><button class="button button-secondary">Revocar sesiones vigentes</button></form>';
            }
            $html .= '</section>';
        } elseif ((int)($filters['user_id'] ?? 0) > 0) {
            $html .= '<section class="module-panel"><p class="empty-state">El usuario no existe en la empresa activa o no pertenece a una sucursal accesible.</p></section>';
        }
        return $html;
    }
}
