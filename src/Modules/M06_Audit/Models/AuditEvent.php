<?php
declare(strict_types=1);

namespace App\Modules\M06_Audit\Models;

final readonly class AuditEvent
{
    public function __construct(
        public string $moduleCode,
        public string $action,
        public string $entityType = '',
        public string $entityReference = '',
        public ?string $actorReference = null,
        public array $metadata = [],
        public ?int $companyId = null,
        public ?int $branchId = null,
        public string $outcome = 'SUCCESS',
        public string $source = 'WEB',
        public ?string $summary = null,
        public ?string $requestId = null,
        public ?string $correlationId = null,
    ) {
    }
}
