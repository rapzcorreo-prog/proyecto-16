<?php
declare(strict_types=1);

namespace App\Core\Security;

use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Support\PublicBaseUrl;
use Throwable;

/**
 * Habilita escrituras en desarrollo local o en una demo pública con HTTPS,
 * habilitada explícitamente y limitada al dominio configurado.
 * Cada controlador conserva sus validaciones de sesión, permiso, empresa y CSRF.
 */
final class PublicDemoWriteAccess
{
    public static function allows(Request $request, EnvironmentConfig $environment): bool
    {
        if (self::isLocalDevelopment($request, $environment)) {
            return true;
        }

        if (
            $environment->environment !== 'production'
            || getenv('APP_DEMO_PUBLIC_ACCESS') !== '1'
            || getenv('APP_DEMO_PUBLIC_WRITES') !== '1'
        ) {
            return false;
        }

        try {
            $base = parse_url(PublicBaseUrl::get());
        } catch (Throwable) {
            return false;
        }

        if (!is_array($base) || strtolower((string)($base['scheme'] ?? '')) !== 'https' || empty($base['host'])) {
            return false;
        }

        $hostHeader = trim((string)($request->server['HTTP_HOST'] ?? ''));
        if ($hostHeader === '' || preg_match('/[\x00-\x20\x7f]/', $hostHeader) === 1) {
            return false;
        }
        $requestHost = parse_url('https://' . $hostHeader);
        if (!is_array($requestHost) || empty($requestHost['host'])) {
            return false;
        }

        $baseHost = strtolower((string)$base['host']);
        if (!hash_equals($baseHost, strtolower((string)$requestHost['host']))) {
            return false;
        }

        // Render termina TLS en su proxy y comunica el esquema original.
        $forwardedProto = strtolower(trim(explode(',', (string)($request->server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        $directHttps = !empty($request->server['HTTPS']) && strtolower((string)$request->server['HTTPS']) !== 'off';
        if ($forwardedProto !== 'https' && !$directHttps) {
            return false;
        }

        $basePort = (int)($base['port'] ?? 443);
        $requestPort = (int)($requestHost['port'] ?? 443);
        if ($basePort !== $requestPort) {
            return false;
        }

        // Si el navegador envía Origin, debe corresponder al mismo sitio HTTPS.
        $originHeader = trim((string)($request->server['HTTP_ORIGIN'] ?? ''));
        if ($originHeader !== '' && $originHeader !== 'null') {
            $origin = parse_url($originHeader);
            if (
                !is_array($origin)
                || strtolower((string)($origin['scheme'] ?? '')) !== 'https'
                || strtolower((string)($origin['host'] ?? '')) !== $baseHost
                || (int)($origin['port'] ?? 443) !== $basePort
                || isset($origin['user'])
                || isset($origin['pass'])
            ) {
                return false;
            }
        }

        return true;
    }

    private static function isLocalDevelopment(Request $request, EnvironmentConfig $environment): bool
    {
        if ($environment->environment !== 'development') {
            return false;
        }

        $host = strtolower((string)($request->server['HTTP_HOST'] ?? ''));
        $host = preg_replace('/:\\d+$/', '', $host) ?? $host;
        $remote = (string)($request->server['REMOTE_ADDR'] ?? '');

        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            && in_array($remote, ['127.0.0.1', '::1'], true);
    }
}
