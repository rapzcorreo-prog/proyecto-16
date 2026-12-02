<?php
declare(strict_types=1);

namespace App\Modules\M04_Inventory\Views;

use App\Presentation\Shared\Components\RecordPage;

final class InventoryView
{
    public static function render(string $module, string $title, array $entities, string $entity, ?array $definition, array $listing, ?array $record, string $mode, ?string $error, callable $options, array $related = []): string
    {
        return RecordPage::render($module, $title, '/modules/m4', $entities, $entity, $definition, $listing, $record, $mode, $error, $options, $related);
    }
}
