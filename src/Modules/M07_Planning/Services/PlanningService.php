<?php
declare(strict_types=1);

namespace App\Modules\M07_Planning\Services;

use App\Core\Support\EntityService;
use App\Core\Support\ValidationException;
use App\Core\Security\CompanyContext;
use App\Modules\M07_Planning\Models\ModuleCatalog;
use App\Modules\M07_Planning\Repositories\PlanningRepository;
use PDO;

final class PlanningService extends EntityService
{
    public function __construct(PDO $connection){parent::__construct($connection,ModuleCatalog::load(),new PlanningRepository($connection));}
    public function options(string $entity,array $context=[]):array
    {
        if($this->tenantContext!==null){$context['company_id']=$this->tenantContext->companyId;}
        return $this->repository->options($entity,$context);
    }
    protected function validateDomainValues(string $entity,array $values,?int $id):void
    {
        if($entity==='operational_shifts'){
            foreach(['start_local_time','end_local_time'] as $field)if(preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/',(string)$values[$field])!==1)throw new ValidationException('Las horas deben tener formato HH:MM válido.');
        }
        if($entity==='operational_calendars'){$days=json_decode((string)$values['working_days_json'],true);if(!is_array($days)||!array_is_list($days)||array_diff($days,range(0,6))!==[]||count(array_unique($days))!==count($days))throw new ValidationException('Los días laborables deben ser una lista JSON de 0 a 6 sin repeticiones.');try{new \DateTimeZone((string)$values['timezone']);}catch(\Throwable){throw new ValidationException('La zona horaria debe ser un identificador IANA válido.');}}
        if($entity==='operational_schedules'&&(!$this->validDate((string)$values['period_start'])||!$this->validDate((string)$values['period_end'])||$values['period_end']<$values['period_start']))throw new ValidationException('El periodo requiere fechas válidas y un fin igual o posterior al inicio.');
        if($entity==='schedule_assignments'&&$values['assignment_start']!==null&&$values['assignment_end']!==null&&(!$this->validDateTime((string)$values['assignment_start'])||!$this->validDateTime((string)$values['assignment_end'])||$values['assignment_end']<=$values['assignment_start']))throw new ValidationException('La asignación requiere fechas válidas y un final posterior al inicio.');
    }
    protected function prepareDomainValues(string $entity,array &$values,?int $id):void
    {
        if($entity==='operational_shifts')$this->requireRow('tbl_16_m7_operational_calendars',(int)$values['calendar_id']);
        if($entity==='operational_schedules'){
            $this->assertCompanyBranch((int)$values['company_id'],(int)$values['branch_id']);$calendar=$this->requireRow('tbl_16_m7_operational_calendars',(int)$values['calendar_id']);if((int)$calendar['company_id']!==(int)$values['company_id'])throw new ValidationException('El calendario pertenece a otra empresa.');
            if($values['shift_id']!==null){$shift=$this->requireRow('tbl_16_m7_operational_shifts',(int)$values['shift_id']);if((int)$shift['calendar_id']!==(int)$values['calendar_id'])throw new ValidationException('El turno debe pertenecer al calendario elegido.');}
        }
        if($entity==='schedule_assignments'){
            $schedule=$this->requireRow('tbl_16_m7_operational_schedules',(int)$values['schedule_id']);$user=$this->requireRow('tbl_16_m5_users',(int)$values['user_id']);if((int)$schedule['company_id']!==(int)$user['company_id'])throw new ValidationException('El usuario y la programación deben pertenecer a la misma empresa.');
            $branch=$this->connection->prepare('SELECT COUNT(*) FROM rel_16_m5_user_branch_access WHERE user_id=:user AND branch_id=:branch AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)');$branch->execute([':user'=>(int)$values['user_id'],':branch'=>(int)$schedule['branch_id'],':company'=>(int)$schedule['company_id']]);if((int)$branch->fetchColumn()!==1)throw new ValidationException('El usuario no tiene acceso vigente a la sucursal de la programación.');
            if($values['asset_id']!==null){$asset=$this->requireRow('tbl_16_m8_assets',(int)$values['asset_id']);if((int)$asset['company_id']!==(int)$schedule['company_id']||(int)$asset['branch_id']!==(int)$schedule['branch_id'])throw new ValidationException('El activo debe pertenecer a la empresa y sucursal de la programación.');}
        }
        if($entity==='assets')$this->assertCompanyBranch((int)$values['company_id'],(int)$values['branch_id']);
    }
    public function transitionSchedule(int $id,string $action):void
    {
        $allowed=['publish'=>['DRAFT','PUBLISHED'],'close'=>['PUBLISHED','CLOSED'],'cancel'=>['DRAFT|PUBLISHED','CANCELLED']];
        if(!isset($allowed[$action]))throw new ValidationException('La transición no está disponible.');
        $sql='SELECT status,company_id FROM tbl_16_m7_operational_schedules WHERE id=:id';$params=[':id'=>$id];
        if($this->tenantContext!==null){$sql.=' AND company_id=:company';$params[':company']=$this->tenantContext->companyId;}
        $stmt=$this->connection->prepare($sql);$stmt->execute($params);$schedule=$stmt->fetch();
        if(!is_array($schedule))throw new ValidationException('La programación no existe o no pertenece a la empresa activa.');
        $current=(string)$schedule['status'];[$from,$to]=$allowed[$action];
        if(!in_array($current,explode('|',$from),true))throw new ValidationException('La programación no admite esa transición desde su estado actual.');
        $update=$this->connection->prepare('UPDATE tbl_16_m7_operational_schedules SET status=:status,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND company_id=:company');
        $update->execute([':status'=>$to,':id'=>$id,':company'=>(int)$schedule['company_id']]);
    }
    public function dashboardSummary():array
    {
        if(!$this->tenantContext instanceof CompanyContext)return ['Programaciones activas'=>0,'Programaciones en borrador'=>0,'Asignaciones activas'=>0,'Activos de referencia'=>0];
        $params=[':company'=>$this->tenantContext->companyId,':user'=>$this->tenantContext->userId];
        $scope='company_id=:company AND branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        $read=function(string $sql)use($params):int{$statement=$this->connection->prepare($sql);$statement->execute($params);return (int)$statement->fetchColumn();};
        return [
            'Programaciones activas'=>$read("SELECT COUNT(*) FROM tbl_16_m7_operational_schedules WHERE $scope AND status='PUBLISHED'"),
            'Programaciones en borrador'=>$read("SELECT COUNT(*) FROM tbl_16_m7_operational_schedules WHERE $scope AND status='DRAFT'"),
            'Asignaciones activas'=>$read("SELECT COUNT(*) FROM rel_16_m7_schedule_assignments a JOIN tbl_16_m7_operational_schedules s ON s.id=a.schedule_id WHERE a.status='ACTIVE' AND s.$scope"),
            'Activos de referencia'=>$read("SELECT COUNT(*) FROM tbl_16_m8_assets WHERE $scope AND status='ACTIVE'"),
        ];
    }
    public function analyticsData(array $filters=[]):array
    {
        $context=$this->reportingContext();
        $branchId=$this->reportingBranch($filters,$context);
        $params=[':company'=>$context->companyId,':user'=>$context->userId];
        $branchScope='s.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        if($branchId!==null){$branchScope.=' AND s.branch_id=:branch';$params[':branch']=$branchId;}
        $status=trim((string)($filters['status']??''));
        if($status!==''&&!in_array($status,['DRAFT','PUBLISHED','CLOSED','CANCELLED'],true))throw new ValidationException('El estado de programación no es válido.');
        $statusScope=$status!==''?' AND s.status=:status':'';
        if($status!=='')$params[':status']=$status;
        $schedules=$this->connection->prepare(
            "SELECT s.id,s.schedule_code,s.period_start,s.period_end,s.status,s.notes,
                    b.branch_code,b.branch_name,c.calendar_code,c.calendar_name,sh.shift_name,
                    (SELECT COUNT(*) FROM rel_16_m7_schedule_assignments a WHERE a.schedule_id=s.id AND a.status='ACTIVE') active_assignments,
                    (SELECT COUNT(*) FROM rel_16_m7_schedule_assignments a WHERE a.schedule_id=s.id AND a.status='COMPLETED') completed_assignments
             FROM tbl_16_m7_operational_schedules s
             JOIN tbl_16_m1_branches b ON b.id=s.branch_id AND b.company_id=s.company_id
             JOIN tbl_16_m7_operational_calendars c ON c.id=s.calendar_id AND c.company_id=s.company_id
             LEFT JOIN tbl_16_m7_operational_shifts sh ON sh.id=s.shift_id AND sh.calendar_id=s.calendar_id
             WHERE s.company_id=:company AND $branchScope$statusScope
             ORDER BY s.period_start DESC,s.id DESC LIMIT 200"
        );
        $schedules->execute($params);
        $assignmentParams=[':company'=>$context->companyId,':user'=>$context->userId];
        if($branchId!==null)$assignmentParams[':branch']=$branchId;
        $assignments=$this->connection->prepare(
            "SELECT a.id,a.assignment_start,a.assignment_end,a.assignment_role,a.status,
                    s.schedule_code,s.period_start,s.period_end,s.status schedule_status,b.branch_name,
                    u.display_name user_name,u.username,a.asset_id,COALESCE(x.asset_code,'') asset_code,
                    COALESCE(x.asset_name,'') asset_name
             FROM rel_16_m7_schedule_assignments a
             JOIN tbl_16_m7_operational_schedules s ON s.id=a.schedule_id
             JOIN tbl_16_m1_branches b ON b.id=s.branch_id AND b.company_id=s.company_id
             JOIN tbl_16_m5_users u ON u.id=a.user_id AND u.company_id=s.company_id
             LEFT JOIN tbl_16_m8_assets x ON x.id=a.asset_id AND x.company_id=s.company_id
             WHERE s.company_id=:company AND $branchScope"
             .($status!==''?' AND s.status=:status':'')
             ." ORDER BY s.period_start DESC,u.display_name LIMIT 300"
        );
        $assignmentParams[':status']=$status;
        unset($assignmentParams[':status']);
        if($status!=='')$assignmentParams[':status']=$status;
        $assignments->execute($assignmentParams);
        $scheduleMetrics=$this->connection->prepare(
            "SELECT COUNT(*) total,
                    SUM(CASE WHEN s.status='PUBLISHED' THEN 1 ELSE 0 END) published,
                    SUM(CASE WHEN s.status='PUBLISHED' AND s.period_end<date('now') THEN 1 ELSE 0 END) overdue
             FROM tbl_16_m7_operational_schedules s
             WHERE s.company_id=:company AND $branchScope$statusScope"
        );
        $scheduleMetrics->execute($params);$scheduleTotals=$scheduleMetrics->fetch(PDO::FETCH_ASSOC);
        $assignmentWhere='s.company_id=:company AND '.$branchScope;
        if($status!=='')$assignmentWhere.=' AND s.status=:status';
        $assignmentMetrics=$this->connection->prepare(
            "SELECT COUNT(*) total,
                    SUM(CASE WHEN a.status='ACTIVE' THEN 1 ELSE 0 END) active,
                    SUM(CASE WHEN a.status='COMPLETED' THEN 1 ELSE 0 END) completed
             FROM rel_16_m7_schedule_assignments a
             JOIN tbl_16_m7_operational_schedules s ON s.id=a.schedule_id
             WHERE $assignmentWhere"
        );
        $assignmentMetrics->execute($assignmentParams);$assignmentTotals=$assignmentMetrics->fetch(PDO::FETCH_ASSOC);
        $branches=$this->connection->prepare(
            "SELECT b.id,b.branch_code,b.branch_name FROM tbl_16_m1_branches b
             WHERE b.company_id=:company AND b.status='ACTIVE'
               AND b.id IN (SELECT branch_id FROM rel_16_m5_user_branch_access
                 WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
             ORDER BY b.branch_name"
        );
        $branches->execute([':company'=>$context->companyId,':user'=>$context->userId]);
        $calendars=$this->connection->prepare("SELECT id,calendar_code,calendar_name,timezone,status FROM tbl_16_m7_operational_calendars WHERE company_id=:company ORDER BY calendar_name");
        $calendars->execute([':company'=>$context->companyId]);
        $scheduleRows=$schedules->fetchAll(PDO::FETCH_ASSOC);
        $assignmentRows=$assignments->fetchAll(PDO::FETCH_ASSOC);
        $shifts=$this->connection->prepare(
            'SELECT sh.shift_code,sh.shift_name,sh.start_local_time,sh.end_local_time,sh.crosses_midnight,sh.status,c.calendar_name
             FROM tbl_16_m7_operational_shifts sh
             JOIN tbl_16_m7_operational_calendars c ON c.id=sh.calendar_id
             WHERE c.company_id=:company
             ORDER BY c.calendar_name,sh.start_local_time,sh.shift_name'
        );
        $shifts->execute([':company'=>$context->companyId]);
        return [
            'filters'=>['branch_id'=>$branchId,'status'=>$status],
            'branches'=>$branches->fetchAll(PDO::FETCH_ASSOC),
            'calendars'=>$calendars->fetchAll(PDO::FETCH_ASSOC),
            'shifts'=>$shifts->fetchAll(PDO::FETCH_ASSOC),
            'schedules'=>$scheduleRows,
            'assignments'=>$assignmentRows,
            'summary'=>[
                'Programaciones'=>(int)$scheduleTotals['total'],
                'Publicadas'=>(int)$scheduleTotals['published'],
                'Asignaciones activas'=>(int)$assignmentTotals['active'],
                'Asignaciones completadas'=>(int)$assignmentTotals['completed'],
                'Programaciones vencidas'=>(int)$scheduleTotals['overdue'],
            ],
        ];
    }
    private function reportingContext():CompanyContext
    {if(!$this->tenantContext instanceof CompanyContext)throw new ValidationException('Se requiere el contexto empresarial autenticado.');return $this->tenantContext;}
    private function reportingBranch(array $filters,CompanyContext $context):?int
    {$branch=(int)($filters['branch_id']??0);if($branch<1)return null;$statement=$this->connection->prepare('SELECT 1 FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND branch_id=:branch AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)');$statement->execute([':user'=>$context->userId,':company'=>$context->companyId,':branch'=>$branch]);if($statement->fetchColumn()===false)throw new ValidationException('La sucursal no está disponible para su usuario.');return $branch;}
    private function requireRow(string $table,int $id):array{$tenantTables=['tbl_16_m7_operational_calendars','tbl_16_m7_operational_schedules','tbl_16_m5_users','tbl_16_m8_assets'];$sql='SELECT * FROM '.$table.' WHERE id=:id';if($this->tenantContext!==null&&in_array($table,$tenantTables,true))$sql.=' AND company_id=:company';$s=$this->connection->prepare($sql);$s->bindValue(':id',$id,PDO::PARAM_INT);if($this->tenantContext!==null&&in_array($table,$tenantTables,true))$s->bindValue(':company',$this->tenantContext->companyId,PDO::PARAM_INT);$s->execute();$row=$s->fetch();if(!is_array($row))throw new ValidationException('La referencia seleccionada no existe.');return $row;}
    private function assertCompanyBranch(int $company,int $branch):void{$s=$this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m1_branches WHERE id=:branch AND company_id=:company');$s->execute([':branch'=>$branch,':company'=>$company]);if((int)$s->fetchColumn()!==1)throw new ValidationException('La sucursal debe pertenecer a la empresa seleccionada.');if($this->tenantContext!==null){$access=$this->connection->prepare('SELECT 1 FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND branch_id=:branch AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)');$access->execute([':user'=>$this->tenantContext->userId,':company'=>$company,':branch'=>$branch]);if($access->fetchColumn()===false)throw new ValidationException('No tiene acceso vigente a la sucursal seleccionada.');}}
    private function validDate(string $value):bool{$date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);return $date!==false&&$date->format('Y-m-d')===$value;}
    private function validDateTime(string $value):bool{$date=\DateTimeImmutable::createFromFormat('!Y-m-d H:i',$value)?:\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value);return $date!==false;}
}
