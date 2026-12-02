<?php
declare(strict_types=1);

namespace App\Modules\M05_UserAccess\Repositories;

use App\Core\Support\EntityRepository;
use App\Modules\M05_UserAccess\Models\ModuleCatalog;
use PDO;

final readonly class UserAccessRepository extends EntityRepository
{
    public function __construct(PDO $connection) { parent::__construct($connection, ModuleCatalog::load()); }

    public function options(string $entity,array $context=[]):array
    {
        $map=[
            'companies'=>['tbl_16_m1_companies',"company_code || ' — ' || legal_name"],
            'branches'=>['tbl_16_m1_branches',"branch_code || ' — ' || branch_name"],
            'users'=>['tbl_16_m5_users',"username || ' — ' || display_name"],
            'roles'=>['tbl_16_m5_roles',"role_code || ' — ' || role_name"],
            'permissions'=>['tbl_16_m5_permissions',"permission_code || ' — ' || description"],
        ];
        if(!isset($map[$entity])) return parent::options($entity,$context);
        [$table,$label]=$map[$entity];$sql='SELECT id, '.$label.' AS label FROM '.$table;$params=[];$where=[];
        if(isset($context['company_id'])&&ctype_digit((string)$context['company_id'])){
            if($entity==='companies'){$where[]='id=:company_id';$params[':company_id']=(int)$context['company_id'];}
            elseif($entity!=='permissions'){$where[]='company_id=:company_id';$params[':company_id']=(int)$context['company_id'];}
        }
        if($entity==='branches'&&isset($context['company_id']))$where[]='status=\'ACTIVE\'';
        if($entity==='users'&&isset($context['company_id']))$where[]='status=\'ACTIVE\'';
        if($entity==='permissions')$where[]='is_active=1';
        if($where!==[])$sql.=' WHERE '.implode(' AND ',$where);
        $statement=$this->connection->prepare($sql.' ORDER BY label LIMIT 500');$statement->execute($params);return $statement->fetchAll();
    }
}
