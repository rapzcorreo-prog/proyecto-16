<?php
declare(strict_types=1);

namespace App\Presentation\Shared\Views;

use App\Presentation\Shared\Components\ModuleIdentity;
use App\Presentation\Shared\Components\UiText;

final class ModuleLandingView
{
    public static function render(string $moduleCode, string $path, array $entities, array $navigationGroups = []): string
    {
        $e = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $identity = ModuleIdentity::forCode($moduleCode);
        $layout = strtolower($moduleCode);
        $name = $identity['name'] ?? 'módulo';
        $groups = [];
        $groupedEntities = [];

        foreach ($navigationGroups as $key => $group) {
            $items = [];
            foreach (($group['entities'] ?? []) as $entityKey) {
                if (!isset($entities[$entityKey])) continue;
                $items[$entityKey] = $entities[$entityKey];
                $groupedEntities[$entityKey] = true;
            }
            if ($items !== []) $groups[] = ['key' => (string)$key, 'title' => (string)($group['title'] ?? ''), 'entities' => $items];
        }

        if ($navigationGroups === []) {
            if ($entities !== []) $groups[] = ['key' => 'records', 'title' => 'Consultas disponibles', 'entities' => $entities];
        } else {
            $ungrouped = array_diff_key($entities, $groupedEntities);
            if ($ungrouped !== []) $groups[] = ['key' => 'other', 'title' => 'Otras consultas', 'entities' => $ungrouped];
        }

        $html = '<section class="module-landing module-landing--' . $e($layout) . '" data-module-layout="' . $e($layout) . '">'
            . '<header class="module-landing-heading"><div><p class="eyebrow">Centro de consultas · ' . $e($moduleCode) . '</p>'
            . '<h2>Explora ' . $e($name) . '</h2><p>Accede a registros y detalles autorizados de la empresa activa.</p></div>'
            . '<span class="module-landing-mark" aria-hidden="true">' . $e($identity['symbol'] ?? '•') . '</span></header>';

        foreach ($groups as $index => $group) {
            $html .= '<section class="module-landing-group module-landing-group--' . $index . '"><header><span aria-hidden="true">▦</span><h3>'
                . $e(UiText::label($group['title'])) . '</h3></header>'
                . '<div class="module-landing-links">';
            foreach ($group['entities'] as $key => $definition) {
                $readOnly = (bool)($definition['readOnly'] ?? false);
                $url = $path . '?' . http_build_query(['entity' => (string)$key]);
                $html .= '<a class="module-landing-link" href="' . $e($url) . '"><span class="module-landing-link-icon" aria-hidden="true">'
                    . $e($readOnly ? '↗' : '▤') . '</span><span class="module-landing-link-copy"><strong>'
                    . $e(UiText::label((string)($definition['title'] ?? $key))) . '</strong><small>'
                    . ($readOnly ? 'Consultar información' : 'Ver registros disponibles') . '</small></span><span class="module-landing-arrow" aria-hidden="true">→</span></a>';
            }
            $html .= '</div></section>';
        }

        if ($groups === []) $html .= '<p class="empty-state">No hay secciones disponibles para esta cuenta.</p>';
        return $html . '</section>';
    }
}
