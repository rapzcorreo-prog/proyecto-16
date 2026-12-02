<?php
declare(strict_types=1);

namespace App\Core\Support;

use RuntimeException;

final class PublicBaseUrl
{
    public static function matchesRequestOrigin(array $server, bool $requireHttps = false): bool
    {
        try {
            $base = parse_url(self::get());
        } catch (RuntimeException) {
            return false;
        }

        $hostValue = $server['HTTP_HOST'] ?? null;
        if (!is_string($hostValue) || $hostValue === '' || preg_match('/[\x00-\x20\x7f\/\\\\?#@]/', $hostValue) === 1) {
            return false;
        }
        $requestHost = parse_url('http://' . $hostValue);
        $httpsValue = $server['HTTPS'] ?? '';
        if (!is_scalar($httpsValue)) {
            return false;
        }
        if (!is_array($base) || !is_array($requestHost) || !isset($base['host'], $requestHost['host'])
            || isset($requestHost['user']) || isset($requestHost['pass']) || isset($requestHost['path'])
            || isset($requestHost['query']) || isset($requestHost['fragment'])) {
            return false;
        }

        $baseScheme = strtolower((string)($base['scheme'] ?? ''));
        $httpsValue = strtolower((string)$httpsValue);
        $requestScheme = $httpsValue !== '' && $httpsValue !== 'off' && $httpsValue !== '0'
            ? 'https'
            : 'http';
        if ($baseScheme !== $requestScheme || ($requireHttps && $baseScheme !== 'https')
            || strtolower((string)$base['host']) !== strtolower((string)$requestHost['host'])) {
            return false;
        }

        $basePort = (int)($base['port'] ?? ($baseScheme === 'https' ? 443 : 80));
        $requestPort = (int)($requestHost['port'] ?? ($requestScheme === 'https' ? 443 : 80));
        return $basePort === $requestPort;
    }

    public static function get(): string
    {
        $configured = getenv('APP_PUBLIC_BASE_URL');
        if (is_string($configured) && trim($configured) !== '') {
            $baseUrl = trim($configured);
            $parts = parse_url($baseUrl);
            $scheme = strtolower((string)($parts['scheme'] ?? ''));
            if (
                !is_array($parts)
                || !in_array($scheme, ['http', 'https'], true)
                || empty($parts['host'])
                || isset($parts['user'])
                || isset($parts['pass'])
                || isset($parts['query'])
                || isset($parts['fragment'])
                || !in_array((string)($parts['path'] ?? ''), ['', '/'], true)
                || preg_match('/[\x00-\x20\x7f]/', $baseUrl) === 1
            ) {
                throw new RuntimeException('APP_PUBLIC_BASE_URL debe ser el origen HTTP(S) público del ERP, sin ruta ni credenciales.');
            }
            if (strtolower((string)(getenv('APP_ENV') ?: 'development')) === 'production' && $scheme !== 'https') {
                throw new RuntimeException('APP_PUBLIC_BASE_URL debe usar HTTPS en producción.');
            }
            return rtrim($baseUrl, '/');
        }

        $environment = strtolower((string)(getenv('APP_ENV') ?: 'development'));
        if (!in_array($environment, ['development', 'testing'], true)) {
            throw new RuntimeException('Configure APP_PUBLIC_BASE_URL antes de generar códigos QR en producción.');
        }

        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        if (preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::([1-9]\d{0,4}))?$/i', $host, $matches) !== 1) {
            throw new RuntimeException('Configure APP_PUBLIC_BASE_URL para esta dirección del servidor.');
        }
        if (isset($matches[1]) && (int)$matches[1] > 65535) {
            throw new RuntimeException('La dirección local del servidor contiene un puerto no válido.');
        }
        $scheme = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off' ? 'https' : 'http';
        return $scheme . '://' . $host;
    }
}
