<?php
declare(strict_types=1);

namespace App\Core\Http;

use App\Modules\M05_UserAccess\Services\AuthService;

final readonly class AuthenticationMiddleware implements Middleware
{
    public function __construct(private AuthService $auth) {}

    public function handle(Request $request, callable $next): Response
    {
        $path = $request->path;
        if (in_array($path, [
            '/', '/modules/m1', '/modules/m1/register', '/access',
            '/modules/m5/login', '/modules/m5/reset', '/modules/m5/setup',
        ], true) || str_starts_with($path, '/assets/')) {
            return $next($request);
        }
        if (preg_match('~^/modules/m(?:[2-9]|1[0-9]|20)(?:/|$)~', $path) !== 1) {
            return $next($request);
        }
        if ($this->auth->currentIdentity() === null) {
            return new Response('', 303, ['Location' => '/access?expired=1&next=' . rawurlencode($path)]);
        }
        return $next($request);
    }
}
