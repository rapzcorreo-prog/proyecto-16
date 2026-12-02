<?php
declare(strict_types=1);

use App\Presentation\Shared\Components\ModuleIdentity;
use App\Presentation\Shared\Views\BaseLayout;
use App\Presentation\Shared\Views\ModuleLandingView;
use App\Presentation\Shared\Views\OperationalInsightsView;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

$workspaceLayouts = [];
for ($number = 1; $number <= 20; $number++) {
    $code = 'M' . str_pad((string)$number, 2, '0', STR_PAD_LEFT);
    $path = '/modules/m' . $number;
    $module = ModuleIdentity::forPath($path);
    if ($module === null || $module['code'] !== $code) {
        throw new RuntimeException($code . ' no tiene identidad visual configurada.');
    }

    $html = BaseLayout::render($code, '<p>Contenido de prueba</p>', $path);
    foreach (['<body data-module="' . $code . '">', '<main data-module="' . $code . '">', 'module-masthead', $module['description']] as $expected) {
        if (!str_contains($html, $expected)) {
            throw new RuntimeException($code . ' no presenta el marco visual esperado.');
        }
    }

    $workspace = OperationalInsightsView::render($code, [
        'summary' => ['Registros consultados' => '2'],
        'sections' => [['title' => 'Actividad reciente', 'headers' => ['Código'], 'rows' => [['R-1']]]],
    ]);
    if (!str_contains($workspace, 'operational-insights--' . strtolower($code))
        || !str_contains($workspace, 'data-workspace-layout=')
        || !str_contains($workspace, 'Actividad reciente')
        || !str_contains($workspace, 'R-1')) {
        throw new RuntimeException($code . ' no representa su espacio de consulta y los datos recibidos.');
    }
    if (preg_match('/data-workspace-layout="([^"]+)"/', $workspace, $layoutMatch) !== 1) {
        throw new RuntimeException($code . ' no declara su distribución de interfaz.');
    }
    $workspaceLayouts[$layoutMatch[1]] = true;

    $landing = ModuleLandingView::render($code, $path, [
        'sample_records' => ['title' => 'Registros', 'readOnly' => true],
    ], [
        'records' => ['title' => 'Consultas', 'entities' => ['sample_records']],
    ]);
    if (!str_contains($landing, 'module-landing--' . strtolower($code))
        || !str_contains($landing, 'href="' . $path . '?entity=sample_records"')
        || !str_contains($landing, 'Consultar información')) {
        throw new RuntimeException($code . ' no presenta accesos de consulta para sus secciones.');
    }
}

if (count($workspaceLayouts) !== 20) {
    throw new RuntimeException('Cada módulo debe conservar una distribución de consulta propia.');
}

if (ModuleIdentity::forPath('/') !== null || ModuleIdentity::forCode('M21') !== null) {
    throw new RuntimeException('La identidad visual debe limitarse a los módulos existentes.');
}

echo "OK: identidad visual y espacios de consulta diferenciados para los 20 módulos.\n";
