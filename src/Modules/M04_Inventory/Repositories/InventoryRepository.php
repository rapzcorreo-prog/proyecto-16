<?php
declare(strict_types=1);

namespace App\Modules\M04_Inventory\Repositories;

use App\Core\Support\EntityRepository;
use App\Modules\M04_Inventory\Models\ModuleCatalog;
use PDO;

final readonly class InventoryRepository extends EntityRepository
{
    public function __construct(PDO $connection){parent::__construct($connection,ModuleCatalog::load());}
    public function options(string $entity,array $context=[]):array
    {
        $lookups=[
            'companies'=>['tbl_16_m1_companies',"company_code || ' — ' || legal_name",'company_id'],
            'branches'=>['tbl_16_m1_branches',"branch_code || ' — ' || branch_name",'company_id'],
            'product_categories'=>['tbl_16_m4_product_categories',"category_code || ' — ' || category_name",'company_id'],
            'units_of_measure'=>['tbl_16_m4_units_of_measure',"unit_code || ' — ' || unit_name",null],
            'products'=>['tbl_16_m4_products',"sku || ' — ' || product_name",'company_id'],
            'warehouses'=>['tbl_16_m4_warehouses',"warehouse_code || ' — ' || warehouse_name",'company_id'],
            'warehouse_locations'=>['tbl_16_m4_warehouse_locations',"location_code || ' — ' || COALESCE(location_name,'')",'warehouse_id'],
            'price_lists'=>['tbl_16_m4_price_lists',"price_list_code || ' — ' || price_list_name",'company_id'],
            'inventory_documents'=>['tbl_16_m4_inventory_documents',"document_number || ' — ' || status",'company_id'],
            'inventory_lots'=>['tbl_16_m4_inventory_lots',"lot_code || ' — ' || product_id",'product_id'],
            'inventory_count_sessions'=>['tbl_16_m4_inventory_count_sessions',"session_code || ' — ' || status",'company_id'],
            'users'=>['tbl_16_m5_users',"username || ' — ' || display_name",'company_id'],
        ];
        if($entity==='warehouse_locations'&&isset($context['count_session_id'])){
            $sessionSql='SELECT warehouse_id FROM tbl_16_m4_inventory_count_sessions WHERE id=:session';
            $sessionParams=[':session'=>(int)$context['count_session_id']];
            if(isset($context['company_id'])){
                $sessionSql.=' AND company_id=:company';
                $sessionParams[':company']=(int)$context['company_id'];
            }
            $session=$this->connection->prepare($sessionSql);
            $session->execute($sessionParams);
            $context['warehouse_id']=(int)($session->fetchColumn()?:0);
        }
        if(!isset($lookups[$entity]))return parent::options($entity,$context);[$table,$label,$scope]=$lookups[$entity];$sql='SELECT id, '.$label.' AS label FROM '.$table;$params=[];
        if($entity==='companies'&&isset($context['company_id'])){$sql.=' WHERE id=:scope';$params[':scope']=(int)$context['company_id'];$s=$this->connection->prepare($sql.' ORDER BY label LIMIT 500');$s->execute($params);return $s->fetchAll();}
        if($scope!==null&&isset($context[$scope])&&$context[$scope]!==''){$sql.=' WHERE '.$scope.'=:scope';$params[':scope']=(int)$context[$scope];}
        if($entity==='warehouse_locations'&&isset($context['company_id'])){$sql.=str_contains($sql,' WHERE ')?' AND ':' WHERE ';$sql.='warehouse_id IN (SELECT id FROM tbl_16_m4_warehouses WHERE company_id=:company';$params[':company']=(int)$context['company_id'];if(isset($context['user_id'])){$sql.=' AND branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';$params[':user']=(int)$context['user_id'];}$sql.=')';}
        if($entity==='branches'||$entity==='warehouses'||$entity==='products'||$entity==='users'||$entity==='product_categories')$sql.=str_contains($sql,' WHERE ')?" AND status='ACTIVE'":" WHERE status='ACTIVE'";
        if($entity==='branches'&&isset($context['user_id'])){$sql.=str_contains($sql,' WHERE ')?' AND ':' WHERE ';$sql.='id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';$params[':user']=(int)$context['user_id'];$params[':company']=(int)($context['company_id']??0);}
        if($entity==='warehouses'&&isset($context['user_id'])){$sql.=str_contains($sql,' WHERE ')?' AND ':' WHERE ';$sql.='branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';$params[':user']=(int)$context['user_id'];$params[':company']=(int)($context['company_id']??0);}
        $s=$this->connection->prepare($sql.' ORDER BY label LIMIT 500');$s->execute($params);return $s->fetchAll();
    }
}
