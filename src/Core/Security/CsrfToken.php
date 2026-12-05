<?php
declare(strict_types=1);

namespace App\Core\Security;

use RuntimeException;

final class CsrfToken
{
    public static function get(): string
    {
        self::startSession();
        if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public static function verify(mixed $token): bool
    {
        if (!is_string($token) || $token === '') {
            return false;
        }
        self::startSession();
        return isset($_SESSION['csrf_token'])
            && is_string($_SESSION['csrf_token'])
            && hash_equals($_SESSION['csrf_token'], $token);
    }

    private static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (headers_sent()) {
            throw new RuntimeException('No se pudo iniciar la sesión de protección.');
        }
        session_name('S16DEMO');
        session_set_cookie_params([
            'httponly' => true,
            'secure' => (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])) === 'https',
            'samesite' => 'Lax',
            'path' => '/',
        ]);
        if (!session_start()) {
            throw new RuntimeException('No se pudo iniciar la sesión de protección.');
        }
    }
}
