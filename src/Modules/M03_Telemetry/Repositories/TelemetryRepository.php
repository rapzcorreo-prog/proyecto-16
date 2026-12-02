<?php
declare(strict_types=1);
namespace App\Modules\M03_Telemetry\Repositories;
use App\Core\Support\EntityRepository;
use App\Modules\M03_Telemetry\Models\ModuleCatalog;
use PDO;
final readonly class TelemetryRepository extends EntityRepository
{
    public function __construct(PDO $connection)
    {
        parent::__construct($connection, ModuleCatalog::load());
    }

    public function options(string $entity, array $context = []): array
    {
        if ($entity !== 'monitoring_rules') return parent::options($entity, $context);
        $statement = $this->connection->prepare("SELECT id, rule_code || ' — ' || rule_name AS label FROM tbl_16_m3_monitoring_rules" . (isset($context['company_id']) ? ' WHERE company_id = :company_id' : '') . ' ORDER BY label LIMIT 500');
        $statement->execute(isset($context['company_id']) ? [':company_id' => (int) $context['company_id']] : []);
        return $statement->fetchAll();
    }
}
