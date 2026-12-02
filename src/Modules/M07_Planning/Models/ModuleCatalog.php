<?php
declare(strict_types=1);

namespace App\Modules\M07_Planning\Models;

use App\Core\Support\EntityCatalog;

final class ModuleCatalog
{
    public static function load():EntityCatalog
    {
        $d=static fn(string $table,string $title,array $fields,array $columns,array $search=[],array $filters=[],bool $readOnly=false,?array $archive=null):array=>array_filter(['table'=>$table,'title'=>$title,'fields'=>$fields,'columns'=>$columns,'search'=>$search,'filters'=>$filters,'readOnly'=>$readOnly,'archive'=>$archive],static fn(mixed $v):bool=>$v!==null);
        return new EntityCatalog([
            'operational_calendars'=>$d('tbl_16_m7_operational_calendars','Calendarios',[
                'company_id'=>['Empresa','ref:companies',true],'calendar_code'=>['Código','text',true],'calendar_name'=>['Nombre','text',true],'timezone'=>['Zona horaria','text',true,'UTC'],'week_start_day'=>['Inicio de semana','integer',true,'1'],'working_days_json'=>['Días laborables','json',true,'[1,2,3,4,5]'],'exception_dates_json'=>['Fechas especiales','json',true,'[]'],'status'=>['Estado','enum:ACTIVE|INACTIVE',true,'ACTIVE'],
            ],['company_id'=>'Empresa','calendar_code'=>'Código','calendar_name'=>'Calendario','timezone'=>'Zona','status'=>'Estado'],['calendar_code','calendar_name'],['status'=>['ACTIVE','INACTIVE']],false,['status','INACTIVE'])+[
                'fieldEditors'=>['week_start_day'=>'weekday_start','working_days_json'=>'weekdays','exception_dates_json'=>'date_calendar'],
                'fieldHelp'=>['working_days_json'=>'Marca los días de la semana en que el calendario estará activo.','exception_dates_json'=>'Selecciona en el calendario las fechas especiales que quieras marcar.'],
            ],
            'operational_shifts'=>$d('tbl_16_m7_operational_shifts','Turnos',[
                'calendar_id'=>['Calendario','ref:operational_calendars',true],'shift_code'=>['Código','text',true],'shift_name'=>['Nombre','text',true],'start_local_time'=>['Hora de inicio','time',true],'end_local_time'=>['Hora de fin','time',true],'crosses_midnight'=>['Cruza medianoche','bool',true,'0'],'break_minutes'=>['Descanso en minutos','integer',true,'0'],'status'=>['Estado','enum:ACTIVE|INACTIVE',true,'ACTIVE'],
            ],['calendar_id'=>'Calendario','shift_code'=>'Código','shift_name'=>'Turno','start_local_time'=>'Inicio','end_local_time'=>'Fin','crosses_midnight'=>'Cruza día','status'=>'Estado'],['shift_code','shift_name'],['status'=>['ACTIVE','INACTIVE']],false,['status','INACTIVE'])+['tenantParent'=>['tbl_16_m7_operational_calendars','calendar_id']],
            'operational_schedules'=>$d('tbl_16_m7_operational_schedules','Programaciones',[
                'company_id'=>['Empresa','ref:companies',true],'branch_id'=>['Sucursal','ref:branches',true],'calendar_id'=>['Calendario','ref:operational_calendars',true],'shift_id'=>['Turno (opcional)','ref:operational_shifts',false],'schedule_code'=>['Código','text',true],'period_start'=>['Inicio','text',true],'period_end'=>['Fin','text',true],'notes'=>['Notas','text',false],
            ],['company_id'=>'Empresa','branch_id'=>'Sucursal','calendar_id'=>'Calendario','shift_id'=>'Turno','schedule_code'=>'Código','period_start'=>'Desde','period_end'=>'Hasta','status'=>'Estado'],['schedule_code','notes'],['status'=>['DRAFT','PUBLISHED','CLOSED','CANCELLED']]),
            'schedule_assignments'=>$d('rel_16_m7_schedule_assignments','Asignaciones',[
                'schedule_id'=>['Programación','ref:operational_schedules',true],'user_id'=>['Usuario','ref:users',true],'asset_id'=>['Activo (M08)','ref:assets',false],'assignment_start'=>['Inicio','text',false],'assignment_end'=>['Fin','text',false],'assignment_role'=>['Función','text',false],'status'=>['Estado','enum:ACTIVE|CANCELLED|COMPLETED',true,'ACTIVE'],
            ],['schedule_id'=>'Programación','user_id'=>'Usuario','asset_id'=>'Activo','assignment_start'=>'Inicio','assignment_end'=>'Fin','assignment_role'=>'Función','status'=>'Estado'],['assignment_role'],['status'=>['ACTIVE','CANCELLED','COMPLETED']])+['tenantParent'=>['tbl_16_m7_operational_schedules','schedule_id'],'tenantBranchParent'=>['tbl_16_m7_operational_schedules','schedule_id']],
            'assets'=>$d('tbl_16_m8_assets','Activos necesarios para asignaciones (base M08)',[
                'company_id'=>['Empresa','ref:companies',true],'branch_id'=>['Sucursal','ref:branches',true],'warehouse_location_id'=>['Ubicación física','ref:warehouse_locations',false],'asset_code'=>['Código de activo','text',true],'asset_name'=>['Nombre','text',true],'asset_type'=>['Tipo','text',true,'GENERAL'],'status'=>['Estado','enum:ACTIVE|INACTIVE|RETIRED',true,'ACTIVE'],
            ],['company_id'=>'Empresa','branch_id'=>'Sucursal','asset_code'=>'Código','asset_name'=>'Activo','asset_type'=>'Tipo','status'=>'Estado'],['asset_code','asset_name'],['status'=>['ACTIVE','INACTIVE','RETIRED']],false,['status','RETIRED']),
        ]);
    }
}
