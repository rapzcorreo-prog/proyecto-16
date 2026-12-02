<?php
declare(strict_types=1);

namespace App\Modules;

use App\Core\Support\ValidationException;
use App\Modules\M01_CoreConfig\Models\ModuleCatalog as M1Catalog;
use App\Modules\M01_CoreConfig\Repositories\CoreConfigRepository;
use App\Modules\M02_Operations\Models\ModuleCatalog as M2Catalog;
use App\Modules\M02_Operations\Repositories\OperationsRepository;
use App\Modules\M03_Telemetry\Models\ModuleCatalog as M3Catalog;
use App\Modules\M03_Telemetry\Repositories\TelemetryRepository;
use PDO;

/** @deprecated Compatibility resolver. Production code injects a domain repository directly. */
final readonly class RetailModuleRepository
{
    public function __construct(private PDO $connection)
    {
    }

    public function repositoryFor(string $entity): CoreConfigRepository|OperationsRepository|TelemetryRepository
    {
        if (M1Catalog::load()->has($entity)) return new CoreConfigRepository($this->connection);
        if (M2Catalog::load()->has($entity)) return new OperationsRepository($this->connection);
        if (M3Catalog::load()->has($entity)) return new TelemetryRepository($this->connection);
        throw new ValidationException('La entidad solicitada no existe.');
    }
}
