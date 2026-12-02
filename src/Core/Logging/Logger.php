<?php
declare(strict_types=1);

namespace App\Core\Logging;

use RuntimeException;

final class Logger
{
    public function __construct(private readonly string $filePath)
    {
    }

    public function error(string $component, string $message, array $context = []): void
    {
        $this->write('error', $component, $message, $context);
    }

    public function info(string $component, string $message, array $context = []): void
    {
        $this->write('info', $component, $message, $context);
    }

    private function write(string $level, string $component, string $message, array $context): void
    {
        $directory = dirname($this->filePath);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('No se pudo crear el directorio de registros.');
        }

        $record = [
            'timestamp' => gmdate(DATE_ATOM),
            'level' => $level,
            'component' => $component,
            'message' => $message,
            'context' => $context,
        ];
        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        if (file_put_contents($this->filePath, $line . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('No se pudo escribir el registro técnico.');
        }
    }
}
