<?php
declare(strict_types=1);
namespace App\Modules\M08_Maintenance\Repositories;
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
            'm8_assets'=>["SELECT a.id,a.asset_code || ' — ' || a.asset_name label FROM tbl_16_m8_assets a WHERE a.company_id=:company AND a.status='ACTIVE' AND a.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) ORDER BY label LIMIT 500"],
            'm8_maintenance_plans'=>["SELECT p.id,p.plan_code || ' — ' || p.plan_name label FROM tbl_16_m8_maintenance_plans p JOIN tbl_16_m8_assets a ON a.id=p.asset_id AND a.company_id=p.company_id WHERE p.company_id=:company AND p.status='ACTIVE' AND a.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) ORDER BY label LIMIT 500"],
            'm8_work_orders'=>["SELECT w.id,w.work_order_number || ' — ' || w.status label FROM tbl_16_m8_work_orders w WHERE w.company_id=:company AND w.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) ORDER BY w.id DESC LIMIT 500"],
        ];
        if(!isset($lookups[$entity]))return parent::options($entity,$context);
        if($company<1||$user<1)return [];
        $statement=$this->connection->prepare($lookups[$entity][0]);$statement->execute([':company'=>$company,':user'=>$user]);return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
