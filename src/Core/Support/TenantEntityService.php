<?php
declare(strict_types=1);

namespace App\Core\Support;

use PDO;
use App\Modules\M05_UserAccess\Services\AuthService;
use App\Modules\M06_Audit\Models\AuditEvent;
use App\Modules\M06_Audit\Services\AuditPublisher;
use Throwable;

/** Shared tenant/reference guard for modules with schema-backed entity catalogs. */
abstract class TenantEntityService extends EntityService
{
    public function __construct(PDO $connection,EntityCatalog $catalog,EntityRepository $repository,private readonly ?AuditPublisher $audit=null,private readonly ?AuthService $auth=null)
    {parent::__construct($connection,$catalog,$repository);}

    public function options(string $entity,array $context=[]):array
    {if($this->tenantContext!==null){$context['company_id']=$this->tenantContext->companyId;$context['user_id']=$this->tenantContext->userId;}return $this->repository->options($entity,$context);}

    protected function currentActorId():?int{$identity=$this->auth?->currentIdentity();return is_array($identity)?(int)$identity['id']:null;}
    protected function publishAudit(string $action,string $entity,string $id,?int $company,array $metadata=[]):void{$actor=$this->currentActorId();$table=(string)$this->catalog->get($entity)['table'];$module='M'.str_pad((string)(int)substr($table,8,2),2,'0',STR_PAD_LEFT);$this->audit?->publish(new AuditEvent($module,$action,$entity,$id,$actor===null?null:(string)$actor,$metadata,$company,null,'SUCCESS','WEB','Operación completada en '.$entity));}

    protected function prepareDomainValues(string $entity,array &$values,?int $id):void
    {
        if($this->tenantContext===null)return;
        $company=$this->tenantContext->companyId;
        if(isset($values['company_id'])&&(int)$values['company_id']!==$company)throw new ValidationException('El registro debe pertenecer a la empresa activa.');
        if(isset($values['branch_id'])&&$values['branch_id']!==null){$access=$this->connection->prepare('SELECT 1 FROM rel_16_m5_user_branch_access WHERE user_id=:user AND branch_id=:branch AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP) LIMIT 1');$access->execute([':user'=>$this->tenantContext->userId,':branch'=>(int)$values['branch_id'],':company'=>$company]);if($access->fetchColumn()===false)throw new ValidationException('No tiene acceso vigente a la sucursal seleccionada.');}
        $table=(string)$this->catalog->get($entity)['table'];
        $statement=$this->connection->prepare('PRAGMA foreign_key_list('.$table.')');$statement->execute();$fks=$statement->fetchAll(PDO::FETCH_ASSOC);
        $groups=[];foreach($fks as $fk)$groups[(string)$fk['id']][]=$fk;
        foreach($groups as $parts){$parent=(string)$parts[0]['table'];$where=[];$params=[];$complete=true;foreach($parts as $part){$from=(string)$part['from'];if(!array_key_exists($from,$values)||$values[$from]===null){$complete=false;break;}$to=(string)($part['to']?:'id');$where[]=$to.'=:v'.count($params);$params[':v'.count($params)]=$values[$from];}if(!$complete)continue;
            $parentColumns=$this->connection->query('PRAGMA table_info('.$parent.')')->fetchAll(PDO::FETCH_ASSOC);$hasCompany=false;foreach($parentColumns as $column)if($column['name']==='company_id')$hasCompany=true;
            if($parent==='tbl_16_m1_companies'){$where[]='id=:active_company';$params[':active_company']=$company;}
            elseif($hasCompany){$companyNullable=false;foreach($parentColumns as $parentColumn){if($parentColumn['name']==='company_id'){$companyNullable=(int)$parentColumn['notnull']===0;break;}}$where[]=$companyNullable?'(company_id=:active_company OR company_id IS NULL)':'company_id=:active_company';$params[':active_company']=$company;}
            elseif($parent==='tbl_16_m4_warehouse_locations'){$where[]='warehouse_id IN (SELECT id FROM tbl_16_m4_warehouses WHERE company_id=:active_company)';$params[':active_company']=$company;}
            elseif($parent==='tbl_16_m8_maintenance_plan_tasks'){$where[]='maintenance_plan_id IN (SELECT id FROM tbl_16_m8_maintenance_plans WHERE company_id=:active_company)';$params[':active_company']=$company;}
            elseif($parent==='tbl_16_m9_hseq_inspection_results'){$where[]='inspection_id IN (SELECT id FROM tbl_16_m9_hseq_inspections WHERE company_id=:active_company)';$params[':active_company']=$company;}
            if($this->tenantContext!==null&&in_array('branch_id',array_column($parentColumns,'name'),true)){$where[]='(branch_id IS NULL OR branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:active_user AND company_id=:active_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))';$params[':active_user']=$this->tenantContext->userId;$params[':active_company']=$company;}
            $check=$this->connection->prepare('SELECT 1 FROM '.$parent.' WHERE '.implode(' AND ',$where).' LIMIT 1');$check->execute($params);if($check->fetchColumn()===false)throw new ValidationException('La referencia a '.$parent.' no existe o pertenece a otra empresa o sucursal.');
        }
    }

    protected function afterSave(string $entity,int $id,array $values,bool $created):void
    {$company=isset($values['company_id'])?(int)$values['company_id']:$this->tenantContext?->companyId;$this->publishAudit($created?'ENTITY_CREATED':'ENTITY_UPDATED',$entity,(string)$id,$company,['fields'=>array_keys($values)]);}
}
