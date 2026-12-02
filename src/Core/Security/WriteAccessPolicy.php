<?php
declare(strict_types=1);

namespace App\Core\Security;

use App\Core\Http\Request;
use App\Core\Support\PublicBaseUrl;

final class WriteAccessPolicy
{
    public static function allows(Request $request, string $environment): bool
    {
        if ($environment === 'development' && self::isLoopback($request->server)) {
            return true;
        }

        return PublicBaseUrl::matchesRequestOrigin($request->server, true);
    }

    private static function isLoopback(array $server): bool
    {
        $host = $server['HTTP_HOST'] ?? null;
        $remote = $server['REMOTE_ADDR'] ?? null;
        if (!is_string($host) || !is_string($remote)) {
            return false;
        }

        $host = strtolower(preg_replace('/:\d+$/', '', $host) ?? $host);
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            && in_array($remote, ['127.0.0.1', '::1'], true);
    }
}
