<?php
declare(strict_types=1);
namespace App\Modules\M09_HSEQ\Repositories;
use App\Core\Support\EntityRepository;
use App\Core\Support\EntityCatalog;
use PDO;
final readonly class ModuleRepository extends EntityRepository
{
    public function __construct(PDO $db,EntityCatalog $catalog){parent::__construct($db,$catalog);}
    public function options(string $entity,array $context=[]):array
    {
        $company=(int)($context['company_id']??0);$user=(int)($context['user_id']??0);
        $lookups=[
            'm9_hseq_inspections'=>"SELECT i.id,i.inspection_code || ' — ' || i.status label FROM tbl_16_m9_hseq_inspections i WHERE i.company_id=:company AND i.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) ORDER BY i.inspection_date DESC LIMIT 500",
            'm9_hseq_incidents'=>"SELECT i.id,i.incident_code || ' — ' || i.incident_type label FROM tbl_16_m9_hseq_incidents i WHERE i.company_id=:company AND i.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) ORDER BY i.occurred_at DESC LIMIT 500",
        ];
        if(!isset($lookups[$entity]))return parent::options($entity,$context);
        if($company<1||$user<1)return [];
        $statement=$this->connection->prepare($lookups[$entity]);$statement->execute([':company'=>$company,':user'=>$user]);return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
