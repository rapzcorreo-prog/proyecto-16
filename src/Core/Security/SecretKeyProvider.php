<?php
declare(strict_types=1);

namespace App\Core\Security;

interface SecretKeyProvider
{
    /** @return array{id: string, key: string} Current key material, loaded from an external secure store. */
    public function current(): array;

    /** Return a historical key by version for decryption/rotation. */
    public function byId(string $id): string;
}
