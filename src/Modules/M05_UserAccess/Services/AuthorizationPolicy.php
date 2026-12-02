<?php
declare(strict_types=1);

namespace App\Modules\M05_UserAccess\Services;

/** Exact-match, deny-by-default authorization primitive. Role/tenant resolution belongs to M05 persistence. */
final readonly class AuthorizationPolicy
{
    /** @param list<string> $effectivePermissions */
    public function allows(array $effectivePermissions, string $requiredPermission): bool
    {
        if (trim($requiredPermission) === '') {
            return false;
        }

        foreach ($effectivePermissions as $permission) {
            if (is_string($permission) && hash_equals($requiredPermission, $permission)) {
                return true;
            }
        }

        return false;
    }
}
