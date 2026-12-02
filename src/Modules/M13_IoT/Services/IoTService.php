<?php
declare(strict_types=1);
namespace App\Modules\M13_IoT\Services;
use App\Core\Support\TenantEntityService;
use App\Core\Support\EntityCatalog;
use App\Modules\M13_IoT\Models\ModuleCatalog;
use App\Modules\M13_IoT\Repositories\ModuleRepository;
use App\Core\Support\ValidationException;
use PDO;
use App\Modules\M06_Audit\Services\AuditPublisher;
use App\Modules\M05_UserAccess\Services\AuthService;
final class IoTService extends TenantEntityService
{
    public function __construct(PDO $db,?AuditPublisher $audit=null,?AuthService $auth=null){$catalog=ModuleCatalog::load(); parent::__construct($db,$catalog,new ModuleRepository($db,$catalog),$audit,$auth);}
    public function insightsData(array $filters = []): array
    {
        $context = $this->tenantContext;
        if ($context === null) throw new ValidationException('Se requiere el contexto empresarial autenticado.');
        $branchId = (int)($filters['branch_id'] ?? 0);
        $branches = $this->connection->prepare("SELECT b.id,b.branch_code,b.branch_name FROM tbl_16_m1_branches b WHERE b.company_id=:company AND b.id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:access_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) ORDER BY b.branch_name");
        $branches->execute([':company'=>$context->companyId,':user'=>$context->userId,':access_company'=>$context->companyId]);
        $allowed = array_map('intval', $branches->fetchAll(PDO::FETCH_COLUMN));
        if ($branchId > 0 && !in_array($branchId, $allowed, true)) throw new ValidationException('La sucursal no está disponible para su usuario.');
        $scope = $branchId > 0 ? ' AND d.branch_id=:branch' : ' AND d.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        $params = [':company'=>$context->companyId];
        if ($branchId > 0) $params[':branch'] = $branchId;
        else { $params[':user']=$context->userId; $params[':branch_company']=$context->companyId; }

        $deviceCount = $this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m13_iot_devices d WHERE d.company_id=:company AND d.status='ACTIVE' $scope");
        $deviceCount->execute($params);
        $sensorCount = $this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m13_iot_sensors s JOIN tbl_16_m13_iot_devices d ON d.id=s.device_id AND d.company_id=s.company_id WHERE s.company_id=:company AND s.status='ACTIVE' $scope");
        $sensorCount->execute($params);
        $readingCount = $this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m13_iot_readings r JOIN tbl_16_m13_iot_devices d ON d.id=r.device_id AND d.company_id=r.company_id WHERE r.company_id=:company AND r.received_at>=datetime('now','-24 hours') $scope");
        $readingCount->execute($params);
        $eventCount = $this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m13_iot_device_events e JOIN tbl_16_m13_iot_devices d ON d.id=e.device_id AND d.company_id=e.company_id WHERE e.company_id=:company AND e.occurred_at>=datetime('now','-7 days') AND lower(e.severity) IN('high','critical','error') $scope");
        $eventCount->execute($params);

        $devices = $this->connection->prepare("SELECT d.device_code,d.device_name,d.device_type,d.status,d.last_seen_at,b.branch_name,COUNT(DISTINCT s.id) sensor_count,MAX(r.received_at) last_reading FROM tbl_16_m13_iot_devices d JOIN tbl_16_m1_branches b ON b.id=d.branch_id AND b.company_id=d.company_id LEFT JOIN tbl_16_m13_iot_sensors s ON s.device_id=d.id AND s.company_id=d.company_id LEFT JOIN tbl_16_m13_iot_readings r ON r.device_id=d.id AND r.sensor_id=s.id AND r.company_id=d.company_id WHERE d.company_id=:company $scope GROUP BY d.id ORDER BY d.device_name LIMIT 30");
        $devices->execute($params);
        $events = $this->connection->prepare("SELECT d.device_name,e.event_type,e.severity,e.message,e.occurred_at FROM tbl_16_m13_iot_device_events e JOIN tbl_16_m13_iot_devices d ON d.id=e.device_id AND d.company_id=e.company_id WHERE e.company_id=:company $scope ORDER BY e.occurred_at DESC,e.id DESC LIMIT 20");
        $events->execute($params);
        $deviceRows = array_map(static fn(array $r):array => [$r['device_code'].' · '.$r['device_name'],$r['device_type'],$r['branch_name'],$r['status'],$r['sensor_count'],$r['last_reading'] ?? $r['last_seen_at'] ?? 'Sin lectura'], $devices->fetchAll(PDO::FETCH_ASSOC));
        $eventRows = array_map(static fn(array $r):array => [$r['device_name'],$r['event_type'],$r['severity'],$r['message'],$r['occurred_at']], $events->fetchAll(PDO::FETCH_ASSOC));
        return [
            'summary'=>[
                'Dispositivos activos'=>(int)$deviceCount->fetchColumn(),
                'Sensores activos'=>(int)$sensorCount->fetchColumn(),
                'Lecturas últimas 24 horas'=>(int)$readingCount->fetchColumn(),
                'Eventos críticos últimos 7 días'=>(int)$eventCount->fetchColumn(),
            ],
            'sections'=>[
                ['title'=>'Dispositivos y sensores por sucursal','headers'=>['Dispositivo','Tipo','Sucursal','Estado','Sensores','Última lectura'],'rows'=>$deviceRows],
                ['title'=>'Eventos recientes','headers'=>['Dispositivo','Evento','Severidad','Detalle','Fecha'],'rows'=>$eventRows],
            ],
        ];
    }

    public function dashboardSummary():array{$company=$this->tenantContext?->companyId??0;$s=$this->connection->prepare("SELECT (SELECT COUNT(*) FROM tbl_16_m13_iot_devices WHERE company_id=:company AND status='ACTIVE') devices,(SELECT COUNT(*) FROM tbl_16_m13_iot_sensors WHERE company_id=:company AND status='ACTIVE') sensors,(SELECT COUNT(*) FROM tbl_16_m13_iot_readings WHERE company_id=:company AND received_at>=datetime('now','-24 hours')) readings");$s->execute([':company'=>$company]);$row=$s->fetch(PDO::FETCH_ASSOC);return ['Dispositivos activos'=>(int)$row['devices'],'Sensores activos'=>(int)$row['sensors'],'Lecturas últimas 24 h'=>(int)$row['readings']];}
    protected function prepareDomainValues(string $entity,array &$values,?int $id):void
    {parent::prepareDomainValues($entity,$values,$id);if($entity==='m13_iot_readings'){if($id!==null)throw new ValidationException('Las lecturas IoT son inmutables; registre una lectura nueva.');$device=$this->connection->prepare("SELECT status FROM tbl_16_m13_iot_devices WHERE id=:id AND company_id=:company");$device->execute([':id'=>(int)$values['device_id'],':company'=>$this->tenantContext?->companyId??0]);if($device->fetchColumn()!=='ACTIVE')throw new ValidationException('El dispositivo debe estar activo para recibir lecturas.');$values['raw_payload_hash']=hash('sha256',implode('|',[(string)$values['device_id'],(string)$values['sensor_id'],(string)$values['observed_at'],(string)$values['value_text']]));}}
}
