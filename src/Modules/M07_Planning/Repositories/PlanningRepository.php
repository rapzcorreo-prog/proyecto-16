<?php
declare(strict_types=1);

namespace App\Modules\M07_Planning\Repositories;

use App\Core\Support\EntityRepository;
use App\Modules\M07_Planning\Models\ModuleCatalog;
use PDO;

final readonly class PlanningRepository extends EntityRepository
{
    public function __construct(PDO $connection){parent::__construct($connection,ModuleCatalog::load());}
    public function options(string $entity,array $context=[]):array
    {
        $lookups=[
            'companies'=>['tbl_16_m1_companies',"company_code || ' — ' || legal_name",'active_company'],
            'branches'=>['tbl_16_m1_branches',"branch_code || ' — ' || branch_name",'company_id'],
            'operational_calendars'=>['tbl_16_m7_operational_calendars',"calendar_code || ' — ' || calendar_name",'company_id'],
            'operational_shifts'=>['tbl_16_m7_operational_shifts',"shift_code || ' — ' || shift_name",'calendar_id'],
            'operational_schedules'=>['tbl_16_m7_operational_schedules',"schedule_code || ' — ' || status",'company_id'],
            'users'=>['tbl_16_m5_users',"username || ' — ' || display_name",'company_id'],
            'assets'=>['tbl_16_m8_assets',"asset_code || ' — ' || asset_name",'company_id'],
            'warehouse_locations'=>['tbl_16_m4_warehouse_locations',"location_code || ' — ' || COALESCE(location_name,'')",'warehouse_id'],
        ];
        if(!isset($lookups[$entity]))return parent::options($entity,$context);
        [$table,$label,$scope]=$lookups[$entity];$sql='SELECT id, '.$label.' AS label FROM '.$table;$where=[];$params=[];
        $company=isset($context['company_id'])?(int)$context['company_id']:null;
        $user=isset($context['user_id'])?(int)$context['user_id']:null;
        $scopeValue=$context[$scope]??null;
        if($entity==='companies'){
            if($company===null)return [];
            $where[]='id=:company';$params[':company']=$company;
        }elseif(in_array($entity,['branches','operational_calendars','operational_schedules','users','assets'],true)){
            if($company===null)return [];
            $where[]='company_id=:company';$params[':company']=$company;
        }elseif($entity==='operational_shifts'){
            if($company===null)return [];
            if($scopeValue!==null&&$scopeValue!==''){$where[]='calendar_id IN (SELECT id FROM tbl_16_m7_operational_calendars WHERE company_id=:company AND id=:calendar)';$params[':calendar']=(int)$scopeValue;}
            else $where[]='calendar_id IN (SELECT id FROM tbl_16_m7_operational_calendars WHERE company_id=:company)';
            $params[':company']=$company;
        }elseif($scopeValue!==null&&$scopeValue!==''){
            $where[]=$scope.'=:scope';$params[':scope']=(int)$scopeValue;
        }
        if(in_array($entity,['users','assets','operational_calendars','operational_shifts'],true))$where[]="status='ACTIVE'";
        if($user!==null&&$company!==null&&in_array($entity,['branches','operational_schedules','users','assets'],true)){
            $branchIds='SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)';
            if($entity==='branches')$where[]='id IN('.$branchIds.')';
            elseif($entity==='operational_schedules')$where[]='branch_id IN('.$branchIds.')';
            elseif($entity==='assets')$where[]='branch_id IN('.$branchIds.')';
            elseif($entity==='users')$where[]='id IN (SELECT user_id FROM rel_16_m5_user_branch_access WHERE company_id=:company AND branch_id IN('.$branchIds.') AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
            $params[':user']=$user;$params[':company']=$company;
        }
        if($entity==='warehouse_locations'&&$company!==null)$where[]='warehouse_id IN(SELECT id FROM tbl_16_m4_warehouses WHERE company_id=:company)';
        if($where!==[])$sql.=' WHERE '.implode(' AND ',$where);
        $statement=$this->connection->prepare($sql.' ORDER BY label LIMIT 500');$statement->execute($params);return $statement->fetchAll();
    }
}
