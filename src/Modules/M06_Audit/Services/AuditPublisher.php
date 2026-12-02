<?php
declare(strict_types=1);

namespace App\Modules\M06_Audit\Services;

use App\Modules\M06_Audit\Models\AuditEvent;

/** Published contract only; M06 persistence is intentionally not implemented yet. */
interface AuditPublisher
{
    public function publish(AuditEvent $event): void;
}
