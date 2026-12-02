<?php
declare(strict_types=1);
namespace App\Modules\M19_QRTraceability\Models;
use App\Core\Support\EntityCatalog;
final class ModuleCatalog { public static function load():EntityCatalog { return EntityCatalog::fromFile(__DIR__.DIRECTORY_SEPARATOR.'EntityCatalog.json'); } }
