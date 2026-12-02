<?php
declare(strict_types=1);

namespace App\Core\Config;

use InvalidArgumentException;
use RuntimeException;

final readonly class EnvironmentConfig
{
    private function __construct(
        public string $projectRoot,
        public string $environment,
        public string $databasePath,
        public int $busyTimeoutMs,
        public string $applicationName,
        public string $applicationVersion,
    ) {
    }

    public static function load(string $projectRoot, ?array $values = null): self
    {
        if (PHP_VERSION_ID < 80300) {
            throw new RuntimeException('Sistema 16 requiere PHP 8.3 o posterior.');
        }

        $root = realpath($projectRoot);
        if ($root === false) {
            throw new RuntimeException('No se pudo resolver el directorio del proyecto.');
        }

        $read = static function (string $key, string $default) use ($values): string {
            if ($values !== null) {
                return array_key_exists($key, $values) ? (string) $values[$key] : $default;
            }

            $value = getenv($key);
            return $value === false ? $default : $value;
        };

        $environment = strtolower(trim($read('APP_ENV', 'development')));
        if (!in_array($environment, ['development', 'testing', 'production'], true)) {
            throw new InvalidArgumentException('APP_ENV debe ser development, testing o production.');
        }

        $timeoutValue = $read('APP_BUSY_TIMEOUT_MS', '5000');
        if (!preg_match('/^\d+$/', $timeoutValue)) {
            throw new InvalidArgumentException('APP_BUSY_TIMEOUT_MS debe ser un entero no negativo.');
        }
        $busyTimeoutMs = (int) $timeoutValue;
        if ($busyTimeoutMs > 60000) {
            throw new InvalidArgumentException('APP_BUSY_TIMEOUT_MS no puede superar 60000.');
        }

        $configuredPath = trim($read('APP_DB_PATH', 'var/data/system16.sqlite'));
        if ($configuredPath === '') {
            throw new InvalidArgumentException('APP_DB_PATH no puede estar vacía.');
        }

        if (preg_match('/^(?:[a-zA-Z]:[\\\\\/]|\\\\\\\\|\/)/', $configuredPath) === 1) {
            $databasePath = $configuredPath;
        } else {
            $segments = preg_split('~[\\\\/]~', $configuredPath);
            if ($segments === false || in_array('..', $segments, true)) {
                throw new InvalidArgumentException('APP_DB_PATH relativa no puede salir del proyecto.');
            }
            $databasePath = $root . DIRECTORY_SEPARATOR
                . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $configuredPath);
        }

        return new self(
            $root,
            $environment,
            $databasePath,
            $busyTimeoutMs,
            'Sistema 16 | Retail ERP',
            '1.0.0',
        );
    }

    public function isProduction(): bool
    {
        return $this->environment === 'production';
    }
}
