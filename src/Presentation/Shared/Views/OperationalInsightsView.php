<?php
declare(strict_types=1);

namespace App\Presentation\Shared\Views;

use App\Presentation\Shared\Components\ModuleIdentity;
use App\Presentation\Shared\Components\UiText;

/** Renderer de consultas de lectura de módulos con estructura uniforme. */
final class OperationalInsightsView
{
    private const PRESENTATIONS = [
        'M01' => ['layout' => 'foundation', 'title' => 'Estructura y parámetros empresariales', 'description' => 'Consulta la configuración central y la estructura de sucursales.'],
        'M02' => ['layout' => 'operations', 'title' => 'Ejecución de procesos y tareas', 'description' => 'Sigue el avance operativo y las actividades registradas.'],
        'M03' => ['layout' => 'signals', 'title' => 'Supervisión de alertas y señales', 'description' => 'Revisa reglas de monitoreo, eventos y alertas registradas.'],
        'M04' => ['layout' => 'stock', 'title' => 'Existencias y movimientos', 'description' => 'Consulta productos, disponibilidad y actividad de inventario.'],
        'M05' => ['layout' => 'access', 'title' => 'Identidades y control de acceso', 'description' => 'Supervisa usuarios, roles y permisos de la empresa activa.'],
        'M06' => ['layout' => 'audit', 'title' => 'Registro de auditoría', 'description' => 'Examina los eventos y cambios registrados en el sistema.'],
        'M07' => ['layout' => 'calendar', 'title' => 'Programación operativa', 'description' => 'Consulta calendarios, asignaciones y estados de planificación.'],
        'M08' => ['layout' => 'maintenance', 'title' => 'Activos y órdenes de mantenimiento', 'description' => 'Da seguimiento a equipos, planes y órdenes de trabajo.'],
        'M09' => ['layout' => 'safety', 'title' => 'Seguridad, salud y calidad', 'description' => 'Consulta inspecciones, incidentes, riesgos y acciones.'],
        'M10' => ['layout' => 'finance', 'title' => 'Actividad financiera', 'description' => 'Analiza documentos, pagos y períodos registrados.'],
        'M11' => ['layout' => 'supply', 'title' => 'Abastecimiento y proveedores', 'description' => 'Revisa solicitudes, órdenes de compra y recepciones.'],
        'M12' => ['layout' => 'commerce', 'title' => 'Clientes y actividad comercial', 'description' => 'Consulta ventas, clientes y movimientos comerciales.'],
        'M13' => ['layout' => 'devices', 'title' => 'Dispositivos y conectividad', 'description' => 'Consulta dispositivos registrados y sus lecturas disponibles.'],
        'M14' => ['layout' => 'documents', 'title' => 'Repositorio documental', 'description' => 'Revisa documentos, versiones y verificaciones disponibles.'],
        'M15' => ['layout' => 'workflow', 'title' => 'Procesos y aprobaciones', 'description' => 'Sigue flujos, tareas pendientes e historial de ejecución.'],
        'M16' => ['layout' => 'invoices', 'title' => 'Comprobantes electrónicos', 'description' => 'Consulta documentos tributarios y sus respuestas registradas.'],
        'M17' => ['layout' => 'reports', 'title' => 'Informes y estadísticas', 'description' => 'Explora definiciones y resultados de informes disponibles.'],
        'M18' => ['layout' => 'printing', 'title' => 'Cola de impresión', 'description' => 'Revisa trabajos, plantillas y estados de impresión.'],
        'M19' => ['layout' => 'traceability', 'title' => 'Identificación y trazabilidad', 'description' => 'Consulta identificadores QR y sus referencias registradas.'],
        'M20' => ['layout' => 'analytics', 'title' => 'Indicadores empresariales', 'description' => 'Explora indicadores, tableros y períodos disponibles.'],
    ];

    public static function render(string $moduleCode, array $data): string
    {
        $e = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $module = ModuleIdentity::forCode($moduleCode);
        $slug = $module['slug'] ?? 'module';
        $presentation = self::PRESENTATIONS[$moduleCode] ?? [
            'layout' => 'general',
            'title' => 'Estado y actividad registrados',
            'description' => 'Información obtenida de la base de datos de la empresa activa.',
        ];
        $layout = $e($presentation['layout']);
        $html = '<section class="module-panel operational-insights operational-insights--' . $e($slug)
            . ' operational-insights--layout-' . $layout . '" data-workspace-layout="' . $layout . '"><header class="insight-heading"><div><p class="eyebrow">'
            . $e($moduleCode . ' · ' . ($module['area'] ?? 'Consulta automática'))
            . '</p><h2>' . $e($presentation['title']) . '</h2><p>' . $e($presentation['description']) . '</p></div></header>';
        $html .= '<section class="metric-grid insights-metrics" aria-label="Indicadores del módulo">';
        foreach (($data['summary'] ?? []) as $label => $value) {
            $html .= '<article class="metric-card insight-metric"><span>' . $e($label) . '</span><strong>' . $e($value) . '</strong></article>';
        }
        $html .= '</section>';
        $html .= '<div class="insight-board">';
        foreach (($data['sections'] ?? []) as $index => $section) {
            $rows = $section['rows'] ?? [];
            $html .= '<section class="insight-data-section insight-data-section--' . (int)$index . '" data-insight-index="' . (int)$index . '"><header class="insight-section-heading"><h3>'
                . $e($section['title'] ?? 'Registros relacionados') . '</h3><span class="insight-row-count">' . $e(count($rows)) . ' registros</span></header>';
            $headers = $section['headers'] ?? [];
            if ($rows === []) {
                $html .= '<p class="empty-state">No hay registros para mostrar.</p>';
            } else {
                $html .= '<div class="table-wrap"><table><thead><tr>';
                foreach ($headers as $header) $html .= '<th>' . $e($header) . '</th>';
                $html .= '</tr></thead><tbody>';
                foreach ($rows as $row) {
                    $html .= '<tr>';
                    foreach ($row as $cell) $html .= '<td>' . $e(UiText::value($cell)) . '</td>';
                    $html .= '</tr>';
                }
                $html .= '</tbody></table></div>';
            }
            $html .= '</section>';
        }
        return $html . '</div></section>';
    }
}
