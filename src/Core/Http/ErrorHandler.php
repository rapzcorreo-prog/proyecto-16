<?php
declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Logging\Logger;
use ErrorException;
use Throwable;

final readonly class ErrorHandler
{
    public function __construct(private Logger $logger)
    {
    }

    public function register(): void
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        set_exception_handler(function (Throwable $exception): void {
            $this->logger->error('http', 'La solicitud terminó con un error no controlado.', [
                'exception' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            if (!headers_sent()) {
                (new Response(
                    '<!doctype html><html lang="es"><meta charset="utf-8"><title>Error</title>'
                    . '<h1>No se pudo completar la solicitud</h1><p>Consulte el registro técnico.</p></html>',
                    500,
                ))->send();
                return;
            }

            http_response_code(500);
        });
    }
}
