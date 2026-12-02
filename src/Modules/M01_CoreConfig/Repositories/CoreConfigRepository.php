<?php
declare(strict_types=1);
namespace App\Modules\M01_CoreConfig\Repositories;
use App\Core\Support\EntityRepository;
use App\Modules\M01_CoreConfig\Models\ModuleCatalog;
use PDO;
final readonly class CoreConfigRepository extends EntityRepository
{
    public function __construct(PDO $connection)
    {
        parent::__construct($connection, ModuleCatalog::load());
    }

    public function options(string $entity, array $context = []): array
    {
        if ($entity === 'companies') {
            return $this->connection->query("SELECT id, company_code || ' — ' || legal_name AS label FROM tbl_16_m1_companies ORDER BY label LIMIT 500")->fetchAll();
        }
        if ($entity === 'branches') {
            $sql = "SELECT id, branch_code || ' — ' || branch_name AS label FROM tbl_16_m1_branches";
            $statement = $this->connection->prepare($sql . (isset($context['company_id']) ? ' WHERE company_id = :company_id' : '') . ' ORDER BY label LIMIT 500');
            $statement->execute(isset($context['company_id']) ? [':company_id' => (int) $context['company_id']] : []);
            return $statement->fetchAll();
        }
        return parent::options($entity, $context);
    }
}
