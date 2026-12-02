<?php
declare(strict_types=1);
namespace App\Modules\M02_Operations\Models;
use App\Core\Support\EntityCatalog as CoreEntityCatalog;
final class ModuleCatalog
{
    public static function load(): CoreEntityCatalog
    {
        return CoreEntityCatalog::fromFile(__DIR__ . DIRECTORY_SEPARATOR . 'EntityCatalog.json');
    }
}