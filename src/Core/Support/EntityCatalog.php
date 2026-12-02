<?php
declare(strict_types=1);

namespace App\Core\Support;

use RuntimeException;

final readonly class EntityCatalog
{
    /** @param array<string, array<string, mixed>> $entities */
    public function __construct(private array $entities)
    {
    }

    public static function fromFile(string $path): self
    {
        $json = file_get_contents($path);
        if ($json === false) {
            throw new RuntimeException('No se pudo leer el catálogo del módulo.');
        }
        $json = preg_replace('/^\xEF\xBB\xBF/', '', $json) ?? $json;
        $entities = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($entities)) {
            throw new RuntimeException('El catálogo del módulo no es válido.');
        }
        return new self($entities);
    }

    public function all(): array
    {
        return $this->entities;
    }

    public function get(string $key): array
    {
        if (!isset($this->entities[$key])) {
            throw new ValidationException('La entidad solicitada no está disponible en este módulo.');
        }
        return $this->entities[$key];
    }

    public function has(string $key): bool
    {
        return isset($this->entities[$key]);
    }
}
