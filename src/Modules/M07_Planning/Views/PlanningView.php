<?php
declare(strict_types=1);

namespace App\Modules\M07_Planning\Views;

use App\Presentation\Shared\Components\RecordPage;

final class PlanningView
{
    public static function render(string $module, string $title, array $entities, string $entity, ?array $definition, array $listing, ?array $record, string $mode, ?string $error, callable $options, array $related = []): string
    {
        return RecordPage::render($module, $title, '/modules/m7', $entities, $entity, $definition, $listing, $record, $mode, $error, $options, $related);
    }
}
