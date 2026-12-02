<?php
declare(strict_types=1);

namespace App\Core\Config;

use InvalidArgumentException;

final readonly class ConfigurationService
{
    public function __construct(private EnvironmentConfig $config)
    {
    }

    public function get(string $key): string|int|bool
    {
        return match ($key) {
            'app.name' => $this->config->applicationName,
            'app.version' => $this->config->applicationVersion,
            'app.environment' => $this->config->environment,
            'database.path' => $this->config->databasePath,
            'database.busy_timeout_ms' => $this->config->busyTimeoutMs,
            default => throw new InvalidArgumentException('Clave de configuración no reconocida.'),
        };
    }

    public function environment(): EnvironmentConfig
    {
        return $this->config;
    }
}
