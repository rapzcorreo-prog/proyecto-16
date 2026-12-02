<?php
declare(strict_types=1);

namespace App\Modules\M17_PDFReports\Controllers;

use App\Core\Config\EnvironmentConfig;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use App\Core\Security\CsrfToken;
use App\Core\Support\ValidationException;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M17_PDFReports\Models\ReportSelectionCatalog;
use App\Modules\M17_PDFReports\Services\PDFReportsService;
use App\Presentation\Shared\Controllers\RecordModuleController;
use App\Presentation\Shared\Views\BaseLayout;
use Throwable;

final readonly class PDFReportsController
{
    private RecordModuleController $records;

    public function __construct(
        private PDFReportsService $service,
        private AuthService $auth,
        EnvironmentConfig $environment,
        Logger $logger,
    ) {
        $this->records = new RecordModuleController(
            $service, $auth, $environment, $logger,
            'M17', 'Informes PDF', '/modules/m17',
            'M17:pdf_reports:read', 'M17:pdf_reports:manage',
        );
    }

    public function handle(Request $request): Response
    {
        if ($request->path === '/modules/m17/download' && $request->method === 'GET') {
            return $this->download($request);
        }
        if ($request->path === '/modules/m17/generate-company-report' && $request->method === 'POST') {
            return $this->generateCompanyReport($request);
        }

        $response = $this->records->handle($request);
        if ($request->path === '/modules/m17' && $request->method === 'GET' && $response->status === 200) {
            $identity = $this->auth->currentIdentity();
            if ($identity !== null) {
                $wizard = $this->companyReportWizard($identity);
                return new Response(
                    str_replace('<div class="module-content">', '<div class="module-content">' . $wizard, $response->body),
                    $response->status,
                    $response->headers,
                );
            }
        }
        return $response;
    }

    private function generateCompanyReport(Request $request): Response
    {
        $identity = $this->auth->currentIdentity();
        if ($identity === null) {
            return new Response('', 303, ['Location' => '/modules/m5/login']);
        }
        $userId = (int) $identity['id'];
        if (!$this->auth->allows($userId, 'M17:pdf_reports:manage')) {
            return $this->message('Acceso denegado', 'Su cuenta no tiene autorización para generar informes.', 403);
        }
        if (!CsrfToken::verify($request->form['csrf_token'] ?? null)) {
            return $this->message('Solicitud no válida', 'La verificación de seguridad venció. Recargue la página e inténtelo nuevamente.', 403);
        }

        $this->setTenant();
        try {
            $sections = $request->form['sections'] ?? [];
            if (!is_array($sections)) {
                throw new ValidationException('La selección de secciones no es válida.');
            }
            $result = $this->service->generateCompanyReport(
                $sections,
                isset($request->form['date_from']) ? (string) $request->form['date_from'] : null,
                isset($request->form['date_to']) ? (string) $request->form['date_to'] : null,
            );
            // La descarga ocurre en esta misma respuesta y conserva la comprobación de empresa e integridad.
            $file = $this->service->download((int) $result['artifact_id']);
            $name = str_replace(["\r", "\n", '"'], '_', basename((string) $file['name']));
            return new Response($file['bytes'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Length' => (string) strlen($file['bytes']),
                'Content-Disposition' => 'attachment; filename="' . $name . '"',
                'Cache-Control' => 'private, no-store',
            ]);
        } catch (ValidationException $exception) {
            return $this->message('No se pudo generar el informe', $exception->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->message('No se pudo generar el informe', 'Ocurrió un error al reunir los datos. Revise el registro de actividad del sistema.', 500);
        }
    }

    private function download(Request $request): Response
    {
        $identity = $this->auth->currentIdentity();
        if ($identity === null) {
            return new Response('', 303, ['Location' => '/modules/m5/login']);
        }
        if (!$this->auth->allows((int) $identity['id'], 'M17:pdf_reports:read')) {
            return $this->message('Acceso denegado', 'Su cuenta no tiene autorización para descargar informes.', 403);
        }
        $this->setTenant();
        try {
            $file = $this->service->download((int) ($request->query['id'] ?? 0));
            $name = str_replace(["\r", "\n", '"'], '_', basename((string) $file['name']));
            return new Response($file['bytes'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Length' => (string) strlen($file['bytes']),
                'Content-Disposition' => 'attachment; filename="' . $name . '"',
                'Cache-Control' => 'private, no-store',
            ]);
        } catch (Throwable) {
            return $this->message('Informe no disponible', 'El archivo no existe para su empresa, no está autorizado o no superó la comprobación de integridad.', 404);
        }
    }

    private function setTenant(): void
    {
        $context = $this->auth->companyContext();
        if ($context === null) throw new \LogicException('Se requiere una empresa autenticada.');
        $this->service->setTenantContext($context);
    }

    private function companyReportWizard(array $identity): string
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $sections = ReportSelectionCatalog::sections();
        $canGenerate = $this->auth->allows((int) $identity['id'], 'M17:pdf_reports:manage');
        $html = '<section class="module-panel company-report-wizard">'
            . '<p class="eyebrow">INFORME PERSONALIZADO POR EMPRESA</p>'
            . '<h2>Preparar informe integral en PDF</h2>'
            . '<p>Seleccione la información que desea reunir en un solo archivo. El informe solo consultará los datos de la empresa de esta sesión; no permite elegir ni cambiar otra empresa.</p>';

        if (isset($_GET['report_ready']) && (int) $_GET['report_ready'] > 0) {
            $html .= '<p class="notice" role="status">El informe se generó correctamente. Puede descargarlo desde el siguiente enlace.</p>'
                . '<p><a class="button button-primary" href="/modules/m17/download?id=' . (int) $_GET['report_ready'] . '">Descargar informe PDF</a></p>';
        }

        if (!$canGenerate) {
            return $html . '<p class="notice">Su cuenta puede consultar los informes, pero no tiene autorización para generarlos.</p></section>';
        }

        $html .= '<form method="post" action="/modules/m17/generate-company-report" class="company-report-form">'
            . '<input type="hidden" name="csrf_token" value="' . $escape(CsrfToken::get()) . '">'
            . '<fieldset><legend>¿Qué desea incluir en el documento?</legend>'
            . '<p class="field-help">Marque una o varias secciones. Todas quedarán reunidas en un único PDF.</p>'
            . '<div class="form-actions"><button class="button button-secondary" type="button" data-report-select-all>Seleccionar todas</button><button class="button button-secondary" type="button" data-report-clear>Quitar todas</button></div>'
            . '<div class="report-section-grid">';
        foreach ($sections as $key => $section) {
            $html .= '<label class="report-section-option"><input type="checkbox" name="sections[]" value="' . $escape($key) . '">'
                . '<span><strong>' . $escape($section['title']) . '</strong><small>' . $escape($section['description']) . '</small></span></label>';
        }
        $html .= '</div></fieldset>'
            . '<fieldset><legend>Período de consulta (opcional)</legend>'
            . '<div class="report-date-grid"><label>Desde<input type="date" name="date_from"></label>'
            . '<label>Hasta<input type="date" name="date_to"></label></div>'
            . '<p class="field-help">El período se aplica a los registros que tienen fecha de operación. Los datos generales, sucursales y catálogo se muestran completos.</p>'
            . '</fieldset><div class="form-actions"><button class="button button-primary" type="submit">Generar y descargar informe en PDF</button></div>'
            . '</form></section>';
        return $html;
    }

    private function message(string $title, string $message, int $status): Response
    {
        $content = '<section class="module-panel"><p class="error-message">'
            . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</p><a class="button button-secondary" href="/modules/m17">Volver a informes</a></section>';
        return new Response(BaseLayout::render($title, $content, '/modules/m17', $this->auth->currentIdentity()), $status);
    }
}
