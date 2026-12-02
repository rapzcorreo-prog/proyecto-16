<?php
declare(strict_types=1);

namespace App\Core\Security;

use InvalidArgumentException;

readonly class CompanyContext
{
    /** @param array<string,mixed> $identity @param array<string> $roles @param array<string> $permissions */
    protected function __construct(
        public int $userId,
        public int $companyId,
        public ?int $branchId,
        public array $identity,
        public array $roles,
        public array $permissions,
    ) {
        if ($userId < 1 || $companyId < 1 || ($branchId !== null && $branchId < 1)) {
            throw new InvalidArgumentException('La identidad empresarial no es válida.');
        }
    }

    /** @param array<string,mixed> $identity @param array<string> $roles @param array<string> $permissions */
    public static function fromIdentity(array $identity, array $roles = [], array $permissions = []): static
    {
        if (!isset($identity['id'], $identity['company_id'])) {
            throw new InvalidArgumentException('La identidad no contiene usuario y empresa.');
        }

        return new static(
            (int) $identity['id'],
            (int) $identity['company_id'],
            isset($identity['default_branch_id']) && $identity['default_branch_id'] !== null
                ? (int) $identity['default_branch_id']
                : null,
            $identity,
            array_values(array_unique(array_map('strval', $roles))),
            array_values(array_unique(array_map('strval', $permissions))),
        );
    }

    public function allows(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    public function branchAllowed(?int $branchId): bool
    {
        return $branchId === null || $branchId === $this->branchId;
    }
}
