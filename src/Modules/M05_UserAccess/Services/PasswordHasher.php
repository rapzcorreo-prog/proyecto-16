<?php
declare(strict_types=1);

namespace App\Modules\M05_UserAccess\Services;

use InvalidArgumentException;
use RuntimeException;

/** Password hashing primitive; persistence and credential flows require the approved M05 schema. */
final readonly class PasswordHasher
{
    public function hash(string $password): string
    {
        if ($password === '') {
            throw new InvalidArgumentException('La contraseña no puede estar vacía.');
        }

        if (PASSWORD_DEFAULT === PASSWORD_BCRYPT && strlen($password) > 72) {
            throw new InvalidArgumentException('La contraseña supera el límite seguro del algoritmo actual.');
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($hash) || $hash === '') {
            throw new RuntimeException('No se pudo calcular el hash de contraseña.');
        }

        return $hash;
    }

    public function verify(string $password, string $hash): bool
    {
        if ($password === '' || $hash === '') {
            return false;
        }

        if (PASSWORD_DEFAULT === PASSWORD_BCRYPT && strlen($password) > 72) {
            return false;
        }

        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return $hash === '' || password_needs_rehash($hash, PASSWORD_DEFAULT);
    }
}
