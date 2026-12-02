<?php
declare(strict_types=1);

namespace App\Modules;

use App\Core\Support\ValidationException;
use App\Modules\M01_CoreConfig\Services\CoreConfigService;
use App\Modules\M02_Operations\Services\OperationsService;
use App\Modules\M03_Telemetry\Services\TelemetryService;
use PDO;

/** @deprecated Compatibility façade. Production routes use each module service directly. */
final class RetailModuleService
{
    private CoreConfigService $m1;
    private OperationsService $m2;
    private TelemetryService $m3;

    public function __construct(PDO $connection, ?RetailModuleRepository $repository = null)
    {
        $this->m1 = new CoreConfigService($connection);
        $this->m2 = new OperationsService($connection);
        $this->m3 = new TelemetryService($connection);
    }

    public function entities(string $module): array
    {
        return match (strtolower($module)) {
            'm1' => $this->m1->entities(),
            'm2' => $this->m2->entities(),
            'm3' => $this->m3->entities(),
            default => throw new ValidationException('El módulo solicitado no existe.'),
        };
    }

    public function entity(string $key): array
    {
        return $this->serviceFor($key)->entity($key);
    }

    public function setModuleStatus(string $moduleCode, string $status): void
    {
        $this->m1->setModuleStatus($moduleCode, $status);
    }

    public function issueDocumentNumber(int $sequenceId): string
    {
        return $this->m1->issueDocumentNumber($sequenceId);
    }

    public function summary(): array
    {
        return [
            'm1' => $this->m1->dashboardSummary(),
            'm2' => $this->m2->dashboardSummary(),
            'm3' => $this->m3->dashboardSummary(),
        ];
    }

    public function list(string $entity, array $query): array
    {
        return $this->serviceFor($entity)->list($entity, $query);
    }

    public function find(string $entity, int $id): ?array
    {
        return $this->serviceFor($entity)->find($entity, $id);
    }

    public function options(string $entity, array $context = []): array
    {
        return $this->serviceFor($entity)->options($entity, $context);
    }

    public function save(string $entity, array $input, ?int $id = null): int
    {
        return $this->serviceFor($entity)->save($entity, $input, $id);
    }

    public function archive(string $entity, int $id): void
    {
        $this->serviceFor($entity)->archive($entity, $id);
    }

    public function evaluateRule(int $ruleId, string $observedValue, ?string $sourceReference = null, ?int $processInstanceId = null): ?int
    {
        return $this->m3->evaluateRule($ruleId, $observedValue, $sourceReference, $processInstanceId);
    }

    public function transition(string $entity, int $id, string $action, string $notes = '', ?string $assignedToReference = null): void
    {
        if ($entity === 'monitoring_alerts') {
            $this->m3->transition($entity, $id, $action, $notes);
            return;
        }
        $this->m2->transition($entity, $id, $action, $notes, $assignedToReference);
    }

    private function serviceFor(string $entity): CoreConfigService|OperationsService|TelemetryService
    {
        if ($this->m1->entityExists($entity)) return $this->m1;
        if ($this->m2->entityExists($entity)) return $this->m2;
        if ($this->m3->entityExists($entity)) return $this->m3;
        throw new ValidationException('La entidad solicitada no existe.');
    }
}
