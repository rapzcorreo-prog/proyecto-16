<?php
declare(strict_types=1);

namespace App\Core\Http;

use InvalidArgumentException;

final readonly class Request
{
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public array $form = [],
        public array $server = [],
        public array $files = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '' || !str_starts_with($path, '/')) {
            throw new InvalidArgumentException('La ruta de la solicitud no es válida.');
        }

        return new self($method, $path, $_GET, $_POST, $_SERVER, $_FILES);
    }
}
