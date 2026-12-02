<?php
declare(strict_types=1);
namespace App\Modules\M02_Operations\Views;
use App\Presentation\Shared\Components\RecordPage;
final class OperationsView
{
    public static function render(string $module, string $title, array $entities, string $entity, ?array $definition, array $listing, ?array $record, string $mode, ?string $error, callable $options, array $related = [], array $query = [], array $formValues = []): string
    {
        return RecordPage::render($module, $title, '/modules/m2', $entities, $entity, $definition, $listing, $record, $mode, $error, $options, $related, query: $query, formValues: $formValues);
    }
}