<?php
declare(strict_types=1);

namespace App\Modules\M05_UserAccess\Views;

final class RetailAuthView
{
    public static function layout(string $title, string $content): string
    {
        $safeTitle = self::escape($title);
        return '<!doctype html><html lang="es"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="theme-color" content="#0e315a"><title>' . $safeTitle . ' | RETAIL ERP</title>'
            . '<link rel="stylesheet" href="/assets/vendor/tabler.min.css">'
            . '<link rel="stylesheet" href="/assets/retail-auth.css">'
            . '<script src="/assets/retail-auth.js" defer></script></head>'
            . '<body class="retail-auth-body"><main class="retail-auth-shell">'
            . self::brandPanel() . '<section class="retail-auth-workspace">'
            . '<div class="retail-auth-topline"><span class="retail-security-badge">'
            . self::icon('shield-check') . '<span>Conexión segura</span></span>'
            . '<span class="retail-language">' . self::icon('globe') . ' Español</span></div>'
            . '<div class="retail-auth-content">' . $content . '</div>'
            . '<footer class="retail-auth-footer"><span>RETAIL ERP</span><span aria-hidden="true">·</span>'
            . '<span>Sistema de gestión empresarial</span></footer></section></main></body></html>';
    }

    public static function selector(array $companies, string $csrf, string $next, string $notice = ''): string
    {
        $html = '<div class="retail-auth-heading"><span class="retail-heading-mark">' . self::brandMark('blue')
            . '</span><p class="retail-eyebrow">Acceso a Retail ERP</p><h1>Selecciona tu empresa</h1>'
            . '<p>Elige la empresa a la que deseas ingresar.</p></div>';
        if ($notice !== '') {
            $html .= '<div class="retail-alert retail-alert-warning" role="status">' . self::icon('clock')
                . '<span>' . self::escape($notice) . '</span></div>';
        }
        $html .= '<form class="retail-company-form" method="post" action="/access/select" data-company-selection>'
            . '<input type="hidden" name="csrf_token" value="' . self::escape($csrf) . '">'
            . '<input type="hidden" name="next" value="' . self::escape($next) . '">'
            . '<label class="retail-search input-icon"><span class="input-icon-addon">' . self::icon('search') . '</span>'
            . '<input class="form-control" type="search" name="company_search" placeholder="Buscar empresa..."'
            . ' aria-label="Buscar empresa" autocomplete="off" data-company-search>'
            . '<span class="retail-search-hint" aria-hidden="true">Buscar</span></label>';
        if ($companies === []) {
            $html .= '<div class="retail-empty-state"><span class="retail-empty-icon">' . self::icon('building') . '</span>'
                . '<h2>No hay empresas activas</h2><p>No se encontraron empresas disponibles para iniciar sesión.</p></div>';
        } else {
            $html .= '<fieldset class="retail-company-list"><legend class="visually-hidden">Empresas disponibles</legend>';
            foreach ($companies as $company) {
                $name = trim((string) ($company['trade_name'] ?? '')) ?: (string) $company['legal_name'];
                $identifier = trim((string) ($company['tax_identifier'] ?? ''));
                if ($identifier === '') {
                    $identifier = 'Código ' . (string) $company['company_code'];
                } else {
                    $identifier = 'ID ' . $identifier;
                }
                $search = mb_strtolower($name . ' ' . $company['legal_name'] . ' ' . $identifier . ' ' . $company['company_code'], 'UTF-8');
                $html .= '<label class="retail-company-option" data-company-card data-search-value="'
                    . self::escape($search) . '"><input type="radio" name="company_id" required value="'
                    . (int) $company['id'] . '"><span class="retail-company-check" aria-hidden="true">'
                    . self::icon('check') . '</span><span class="retail-company-logo">';
                if (!empty($company['logo_url'])) {
                    $html .= '<img src="' . self::escape($company['logo_url']) . '" alt="" loading="lazy">';
                } else {
                    $html .= self::icon('building');
                }
                $html .= '</span><span class="retail-company-copy"><strong>' . self::escape($name)
                    . '</strong><small>' . self::escape($identifier) . '</small></span><span class="retail-company-state">'
                    . (!empty($company['has_users']) ? 'Acceso disponible' : 'Alta inicial') . '</span></label>';
            }
            $html .= '</fieldset><p class="retail-no-results" data-company-empty hidden>No hay empresas que coincidan con la búsqueda.</p>';
        }
        $html .= '<button class="btn btn-primary retail-primary-button" type="submit" data-selection-submit disabled>Continuar '
            . self::icon('arrow-right') . '</button>'
            . '<p class="retail-auth-caption">Tus datos se mantienen protegidos dentro de la empresa seleccionada.</p>'
            . '<div class="retail-auth-live" role="status" aria-live="polite" data-auth-status></div>'
            . '<p class="retail-register-link"><a href="/modules/m1/register">Registrar una empresa nueva</a></p>';
        return $html . '</form>';
    }

    public static function login(array $company, string $csrf, string $next, string $error = ''): string
    {
        $name = trim((string) ($company['trade_name'] ?? '')) ?: (string) $company['legal_name'];
        $companyName = $name . ' · ' . (string) $company['company_code'];
        $html = '<div class="retail-login-company"><span class="retail-company-logo retail-company-logo-large">'
            . (!empty($company['logo_url'])
                ? '<img src="' . self::escape($company['logo_url']) . '" alt="">'
                : self::icon('building'))
            . '</span><span><small>Empresa seleccionada</small><strong>' . self::escape($companyName)
            . '</strong></span><a class="retail-change-company" href="/access" aria-label="Volver a seleccionar empresa">'
            . self::icon('arrow-left') . '</a></div>'
            . '<div class="retail-auth-heading retail-login-heading"><span class="retail-heading-mark retail-lock-mark">'
            . self::icon('lock') . '</span><p class="retail-eyebrow">Acceso seguro</p><h1>Iniciar sesión</h1>'
            . '<p>Ingresa tus credenciales para continuar.</p></div>';
        if ($error !== '') {
            $html .= '<div class="retail-alert retail-alert-danger" role="alert">' . self::icon('alert')
                . '<span>' . self::escape($error) . '</span></div>';
        }
        $html .= '<form class="retail-login-form" method="post" action="/modules/m5/login?next='
            . rawurlencode($next) . '" data-auth-form>'
            . '<input type="hidden" name="csrf_token" value="' . self::escape($csrf) . '">'
            . '<label class="retail-field"><span>Usuario o correo electrónico</span><span class="retail-input-wrap">'
            . self::icon('user') . '<input class="form-control" name="login" autocomplete="username" required maxlength="255"'
            . ' placeholder="Tu usuario o correo"></span></label>'
            . '<label class="retail-field"><span>Contraseña</span><span class="retail-input-wrap">'
            . self::icon('lock') . '<input class="form-control" id="retail-password" name="password" type="password"'
            . ' autocomplete="current-password" required placeholder="Tu contraseña">'
            . '<button class="retail-password-toggle" type="button" aria-label="Mostrar contraseña"'
            . ' aria-pressed="false" data-password-toggle="#retail-password">' . self::icon('eye') . '</button></span></label>'
            . '<div class="retail-login-options"><span>' . self::icon('shield-check')
            . ' Sesión protegida por empresa</span><a href="/modules/m5/reset">¿Olvidaste tu contraseña?</a></div>'
            . '<button class="btn btn-primary retail-primary-button" type="submit" data-login-submit>Ingresar '
            . self::icon('arrow-right') . '</button>'
            . '<div class="retail-auth-live" role="status" aria-live="polite" data-auth-status></div>'
            . '</form><p class="retail-back-link"><a href="/access">' . self::icon('arrow-left')
            . ' Regresar a selección de empresa</a></p>'
            . '<p class="retail-security-note">' . self::icon('lock')
            . ' Verificamos tu cuenta dentro de la empresa seleccionada. No compartas tu contraseña.</p>';
        return $html;
    }

    public static function success(string $companyName, string $next): string
    {
        $target = self::escape($next);
        return '<section class="retail-result-state" data-success-redirect="' . $target . '" data-redirect-delay="1200">'
            . '<span class="retail-result-icon retail-result-success">' . self::icon('check') . '</span>'
            . '<p class="retail-eyebrow">Identidad verificada</p><h1>Acceso exitoso</h1>'
            . '<p>Bienvenido a <strong>' . self::escape($companyName) . '</strong>. Te estamos llevando al sistema.</p>'
            . '<div class="retail-progress" aria-hidden="true"><span></span></div>'
            . '<a class="btn btn-primary retail-primary-button" href="' . $target . '">Continuar ahora '
            . self::icon('arrow-right') . '</a></section>';
    }

    public static function notice(string $title, string $message, string $backLabel = 'Volver a selección de empresa'): string
    {
        return '<section class="retail-result-state"><span class="retail-result-icon retail-result-warning">'
            . self::icon('alert') . '</span><p class="retail-eyebrow">Retail ERP</p><h1>'
            . self::escape($title) . '</h1><p>' . self::escape($message) . '</p>'
            . '<a class="btn btn-primary retail-primary-button" href="/access">' . self::escape($backLabel)
            . ' ' . self::icon('arrow-right') . '</a></section>';
    }

    public static function activeSession(array $identity): string
    {
        $companyName = trim((string) ($identity['company_trade_name'] ?? '')) ?: (string) $identity['company_legal_name'];
        return '<section class="retail-result-state"><span class="retail-result-icon retail-result-success">'
            . self::icon('check') . '</span><p class="retail-eyebrow">Sesión activa</p><h1>Ya estás dentro</h1>'
            . '<p>Empresa: <strong>' . self::escape($companyName) . '</strong></p><p>Usuario: <strong>'
            . self::escape((string) $identity['display_name']) . '</strong></p>'
            . '<a class="btn btn-primary retail-primary-button" href="/">Ir al sistema ' . self::icon('arrow-right')
            . '</a></section>';
    }

    public static function brandMark(string $color): string
    {
        $fill = $color === 'white' ? '#fff' : '#1265d8';
        return '<svg class="retail-brand-mark" viewBox="0 0 48 48" aria-hidden="true">'
            . '<path fill="' . $fill . '" d="M5 38V25l8-5v18H5Zm12 0V17l8-5v26h-8Zm12 0V9l8-5v34h-8Zm12 0V5h5v33h-5Z"/>'
            . '</svg>';
    }

    private static function brandPanel(): string
    {
        return '<aside class="retail-auth-brand"><img class="retail-auth-photo" src="/assets/retail-auth-building.png"'
            . ' alt="Edificio corporativo de arquitectura moderna"><div class="retail-auth-brand-overlay"></div>'
            . '<div class="retail-auth-brand-content"><a class="retail-wordmark" href="/access" aria-label="RETAIL ERP">'
            . self::brandMark('white') . '<span><strong>RETAIL ERP</strong><small>Gestión inteligente, crecimiento real</small></span></a>'
            . '<div class="retail-brand-message"><p class="retail-brand-kicker">TECNOLOGÍA PARA CRECER</p>'
            . '<h2>Tu aliado en la transformación empresarial</h2><p>Una visión clara de tu operación,'
            . ' con herramientas para gestionar cada día mejor.</p><ul>'
            . '<li>' . self::icon('building') . '<span>Control de tu empresa</span></li>'
            . '<li>' . self::icon('activity') . '<span>Información en tiempo real</span></li>'
            . '<li>' . self::icon('chart') . '<span>Mayor productividad</span></li></ul></div>'
            . '<div class="retail-brand-bottom"><span>RETAIL ERP · Sistema 16</span><span>Gestión empresarial</span></div>'
            . '</div></aside>';
    }

    private static function icon(string $name): string
    {
        $paths = [
            'activity' => '<path d="M3 12h4l3-9 4 18 3-9h4"/>',
            'alert' => '<circle cx="12" cy="12" r="9"/><path d="M12 8v4m0 4h.01"/>',
            'arrow-left' => '<path d="m12 19-7-7 7-7m7 7H5"/>',
            'arrow-right' => '<path d="M5 12h14m-7-7 7 7-7 7"/>',
            'building' => '<path d="M3 21h18M5 21V7l8-4v18m6 0V11l-6-4"/><path d="M8 9v.01M8 12v.01M8 15v.01M8 18v.01M16 13v.01M16 16v.01M16 19v.01"/>',
            'chart' => '<path d="M4 19V5m0 14h16M8 15l3-4 3 2 5-7"/><path d="M16 6h3v3"/>',
            'check' => '<path d="m5 12 4 4L19 6"/>',
            'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
            'eye' => '<path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6-10-6-10-6Z"/><circle cx="12" cy="12" r="3"/>',
            'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/>',
            'lock' => '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3m-4 4v3"/>',
            'search' => '<circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 5 5"/>',
            'shield-check' => '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/>',
            'user' => '<circle cx="12" cy="8" r="4"/><path d="M5 21v-2a7 7 0 0 1 14 0v2"/>',
        ];
        return '<svg class="retail-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
            . ' stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . ($paths[$name] ?? '') . '</svg>';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
