<?php
declare(strict_types=1);

namespace App\Modules\M03_Telemetry\Services;

use App\Core\Support\EntityService;
use App\Core\Support\ValidationException;
use App\Modules\M03_Telemetry\Models\ModuleCatalog;
use App\Modules\M03_Telemetry\Repositories\TelemetryRepository;
use App\Modules\M01_CoreConfig\Services\CoreConfigService;
use App\Modules\M02_Operations\Services\OperationsService;
use PDO;

final class TelemetryService extends EntityService
{
    public function __construct(PDO $connection)
    {
        $catalog = ModuleCatalog::load();
        parent::__construct($connection, $catalog, new TelemetryRepository($connection));
    }

    public function options(string $entity, array $context = []): array
    {
        if ($this->tenantContext !== null) {
            $context['company_id'] = $this->tenantContext->companyId;
            $context['user_id'] = $this->tenantContext->userId;
        }
        if (in_array($entity, ['companies', 'branches'], true)) {
            if ($this->tenantContext !== null && $entity === 'companies') {
                $query = $this->connection->prepare("SELECT id,company_code || ' — ' || legal_name AS label FROM tbl_16_m1_companies WHERE id=:company");
                $query->execute([':company' => $this->tenantContext->companyId]);
                return $query->fetchAll(PDO::FETCH_ASSOC);
            }
            if ($this->tenantContext !== null && $entity === 'branches') {
                $query = $this->connection->prepare(
                    "SELECT b.id,b.branch_code || ' — ' || b.branch_name AS label
                     FROM tbl_16_m1_branches b JOIN rel_16_m5_user_branch_access a
                       ON a.branch_id=b.id AND a.company_id=b.company_id
                     WHERE b.company_id=:company AND b.status='ACTIVE' AND a.user_id=:user
                       AND (a.valid_until IS NULL OR a.valid_until>CURRENT_TIMESTAMP)
                     ORDER BY label LIMIT 500",
                );
                $query->execute([':company' => $this->tenantContext->companyId, ':user' => $this->tenantContext->userId]);
                return $query->fetchAll(PDO::FETCH_ASSOC);
            }
            return (new CoreConfigService($this->connection))->options($entity, $context);
        }
        if (in_array($entity, ['process_definitions', 'process_instances'], true)) {
            $operations = new OperationsService($this->connection);
            $operations->setTenantContext($this->tenantContext);
            return $operations->options($entity, $context);
        }
        return parent::options($entity, $context);
    }

    protected function validateDomainValues(string $entity, array $values, ?int $id): void
    {
        if ($entity === 'monitoring_rules' && in_array($values['comparison_operator'] ?? '', ['BETWEEN', 'OUTSIDE'], true)
            && ($values['threshold_value'] === null || $values['secondary_threshold_value'] === null)) {
            throw new ValidationException('Las reglas BETWEEN y OUTSIDE requieren ambos umbrales.');
        }
        if ($entity === 'monitoring_alerts') {
            $rule = $this->connection->prepare('SELECT company_id,severity,branch_id,process_definition_id FROM tbl_16_m3_monitoring_rules WHERE id=:id');
            $rule->execute([':id'=>(int)$values['rule_id']]);
            $row=$rule->fetch();
            if(!is_array($row))throw new ValidationException('La regla de monitoreo indicada no existe.');
            if((int)$values['company_id']!==(int)$row['company_id'])throw new ValidationException('La alerta y su regla deben pertenecer a la misma empresa.');
            if($values['severity']!==null&&$values['severity']!==$row['severity'])throw new ValidationException('La severidad de la alerta debe coincidir con la regla.');
            if($values['process_instance_id']!==null){
                $instance=$this->connection->prepare('SELECT company_id,process_definition_id,branch_id FROM tbl_16_m2_process_instances WHERE id=:id');
                $instance->execute([':id'=>(int)$values['process_instance_id']]);$scope=$instance->fetch();
                if(!is_array($scope)||(int)$scope['company_id']!==(int)$row['company_id']||($row['process_definition_id']!==null&&(int)$scope['process_definition_id']!==(int)$row['process_definition_id'])||($row['branch_id']!==null&&(int)$scope['branch_id']!==(int)$row['branch_id']))throw new ValidationException('La ejecución no pertenece al ámbito de la regla.');
            }
        }
    }

    protected function prepareDomainValues(string $entity, array &$values, ?int $id): void
    {
        if ($entity === 'monitoring_rules') {
            if ($id !== null) {
                $current = $this->find($entity, $id);
                if ($current === null) throw new ValidationException('La regla no existe en la empresa activa.');
                $values['rule_code'] = $current['rule_code'];
            }
            return;
        }
        if ($entity !== 'monitoring_alerts') return;
        $rule=$this->connection->prepare('SELECT company_id,branch_id,severity,threshold_value FROM tbl_16_m3_monitoring_rules WHERE id=:id');
        $rule->execute([':id'=>(int)$values['rule_id']]);$row=$rule->fetch();
        if(!is_array($row))throw new ValidationException('La regla de monitoreo indicada no existe.');
        $values['company_id']=(int)$row['company_id'];
        $values['source_type']='MANUAL';
        $values['severity']=(string)$row['severity'];
        if ($id !== null) {
            $current = $this->find($entity, $id);
            if ($current === null) throw new ValidationException('La alerta no existe en la empresa activa.');
            $values['alert_code'] = $current['alert_code'];
            $values['threshold_value'] = (int)$current['rule_id'] === (int)$values['rule_id']
                ? $current['threshold_value']
                : $row['threshold_value'];
        } else {
            $values['threshold_value'] = $row['threshold_value'];
        }
        if(($values['branch_id']??null)===null)$values['branch_id']=$row['branch_id'];
    }

    protected function prepareInsertValues(string $entity, array &$values): void
    {
        if ($entity === 'monitoring_rules'
            && ($this->tenantContext !== null || trim((string) ($values['rule_code'] ?? '')) === '')) {
            $values['rule_code'] = $this->nextCode(
                'tbl_16_m3_monitoring_rules',
                'rule_code',
                'RULE',
                (int) $values['company_id'],
            );
        } elseif ($entity === 'monitoring_alerts') {
            if ($this->tenantContext !== null || trim((string) ($values['alert_code'] ?? '')) === '') {
                $values['alert_code'] = $this->nextCode(
                    'tbl_16_m3_monitoring_alerts',
                    'alert_code',
                    'ALERT',
                    (int) $values['company_id'],
                );
            }
            $values['status']='OPEN';
        }
    }

    private function nextCode(string $table, string $column, string $prefix, int $companyId): string
    {
        $next = (int) $this->connection->query('SELECT COALESCE(MAX(id), 0) + 1 FROM ' . $table)->fetchColumn();
        $exists = $this->connection->prepare(
            'SELECT 1 FROM ' . $table . ' WHERE company_id = :company AND ' . $column . ' = :code LIMIT 1',
        );
        do {
            $code = $prefix . '-' . str_pad((string) $next++, 6, '0', STR_PAD_LEFT);
            $exists->execute([':company' => $companyId, ':code' => $code]);
        } while ($exists->fetchColumn() !== false);
        return $code;
    }

    protected function afterInsert(string $entity, int $id, array $values): void
    {
        if($entity==='monitoring_alerts')$this->insertAlertEvent($id,'TRIGGERED',null,'OPEN','Alerta registrada manualmente.');
    }

    public function evaluateRule(int $ruleId,string $observedValue,?string $sourceReference=null,?int $processInstanceId=null):?int
    {
        if(!is_numeric($observedValue)||!is_finite((float)$observedValue))throw new ValidationException('El valor observado debe ser numérico y válido.');
        $value=(float)$observedValue;
        $context=$this->tenantContext;
        if($context===null)throw new ValidationException('Se requiere el contexto empresarial autenticado.');
        $rule=$this->connection->prepare("SELECT r.* FROM tbl_16_m3_monitoring_rules r
            LEFT JOIN tbl_16_m2_process_definitions d ON d.id=r.process_definition_id AND d.company_id=r.company_id
            WHERE r.id=:id AND r.company_id=:company AND r.is_enabled=1
              AND (r.branch_id IS NULL OR r.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))
              AND (d.branch_id IS NULL OR d.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))");
        $rule->execute([':id'=>$ruleId,':company'=>$context->companyId,':user'=>$context->userId]);$rule=$rule->fetch();
        if(!is_array($rule))throw new ValidationException('La regla no existe o está deshabilitada.');
        if($rule['threshold_value']===null||(in_array($rule['comparison_operator'],['BETWEEN','OUTSIDE'],true)&&$rule['secondary_threshold_value']===null))throw new ValidationException('La regla no tiene todos sus umbrales configurados.');
        $first=(float)$rule['threshold_value'];$second=$rule['secondary_threshold_value']===null?null:(float)$rule['secondary_threshold_value'];
        $breached=match($rule['comparison_operator']){'GT'=>$value>$first,'GTE'=>$value>=$first,'LT'=>$value<$first,'LTE'=>$value<=$first,'EQ'=>$value===$first,'NEQ'=>$value!==$first,'BETWEEN'=>$value>=min($first,(float)$second)&&$value<=max($first,(float)$second),'OUTSIDE'=>$value<min($first,(float)$second)||$value>max($first,(float)$second),default=>throw new ValidationException('El operador de la regla no es válido.')};
        if(!$breached)return null;
        $reference=trim((string)$sourceReference);if(strlen($reference)>255)throw new ValidationException('La referencia de origen supera 255 caracteres.');
        $instance=null;
        if($processInstanceId!==null){$s=$this->connection->prepare("SELECT i.id,i.company_id,i.process_definition_id,i.branch_id FROM tbl_16_m2_process_instances i JOIN tbl_16_m2_process_definitions d ON d.id=i.process_definition_id AND d.company_id=i.company_id WHERE i.id=:id AND i.company_id=:company AND (i.branch_id IS NULL OR i.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))) AND (d.branch_id IS NULL OR d.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))");$s->execute([':id'=>$processInstanceId,':company'=>$context->companyId,':user'=>$context->userId]);$instance=$s->fetch();if(!is_array($instance)||(int)$instance['company_id']!==(int)$rule['company_id']||($rule['process_definition_id']!==null&&(int)$instance['process_definition_id']!==(int)$rule['process_definition_id'])||($rule['branch_id']!==null&&(int)$instance['branch_id']!==(int)$rule['branch_id']))throw new ValidationException('La ejecución no pertenece al ámbito de la regla.');}
        $scope=$reference!==''?'ref:'.$reference:($processInstanceId!==null?'instance:'.$processInstanceId:($rule['branch_id']!==null?'branch:'.$rule['branch_id']:'company'));
        $dedup='rule:'.$ruleId.':'.hash('sha256',$scope);$message=sprintf('Evaluación manual de %s: %s.',$rule['metric_key'],$observedValue);
        $this->connection->beginTransaction();
        try{
            $priorStatement=$this->connection->prepare('SELECT id,status,triggered_at FROM tbl_16_m3_monitoring_alerts WHERE company_id=:company AND deduplication_key=:dedup ORDER BY triggered_at DESC,id DESC LIMIT 1');
            $priorStatement->execute([':company'=>(int)$rule['company_id'],':dedup'=>$dedup]);$prior=$priorStatement->fetch();
            if(is_array($prior)){$last=strtotime((string)$prior['triggered_at'].' UTC');$cooldown=$last!==false&&(time()-$last)<(int)$rule['cooldown_seconds'];$open=in_array($prior['status'],['OPEN','ACKNOWLEDGED'],true);if($open||$cooldown){$update=$this->connection->prepare('UPDATE tbl_16_m3_monitoring_alerts SET observed_value=:value,updated_at=CURRENT_TIMESTAMP WHERE id=:id');$update->execute([':value'=>$value,':id'=>(int)$prior['id']]);$this->insertAlertEvent((int)$prior['id'],'COMMENTED',(string)$prior['status'],(string)$prior['status'],$message.' Se consolidó con una alerta existente.');$this->connection->commit();return (int)$prior['id'];}}
            $insert=$this->connection->prepare('INSERT INTO tbl_16_m3_monitoring_alerts (company_id,branch_id,rule_id,process_instance_id,alert_code,source_type,source_reference,severity,title,message,observed_value,threshold_value,status,deduplication_key) VALUES (:company,:branch,:rule,:instance,:code,\'MANUAL\',:reference,:severity,:title,:message,:observed,:threshold,\'OPEN\',:dedup)');
            $insert->execute([':company'=>(int)$rule['company_id'],':branch'=>$instance!==null?$instance['branch_id']:$rule['branch_id'],':rule'=>$ruleId,':instance'=>$processInstanceId,':code'=>'M'.$ruleId.'-'.gmdate('YmdHis').'-'.bin2hex(random_bytes(3)),':reference'=>$reference!==''?$reference:null,':severity'=>$rule['severity'],':title'=>$rule['rule_name'],':message'=>$message,':observed'=>$value,':threshold'=>$first,':dedup'=>$dedup]);
            $id=(int)$this->connection->lastInsertId();$this->insertAlertEvent($id,'TRIGGERED',null,'OPEN',$message);$this->connection->commit();return $id;
        }catch(\Throwable $exception){if($this->connection->inTransaction())$this->connection->rollBack();throw $exception;}
    }

    public function transition(string $entity,int $id,string $action,string $notes=''):void
    {
        if($entity!=='monitoring_alerts')throw new ValidationException('La acción de estado no está disponible.');
        $this->connection->beginTransaction();
        try{$alert=$this->find($entity,$id);if($alert===null)throw new ValidationException('La alerta no existe.');
            $map=['acknowledge'=>['OPEN','ACKNOWLEDGED','ACKNOWLEDGED','acknowledged_at'],'resolve'=>['OPEN|ACKNOWLEDGED','RESOLVED','RESOLVED','resolved_at'],'close'=>['RESOLVED','CLOSED','CLOSED','closed_at'],'reopen'=>['RESOLVED|CLOSED','OPEN','REOPENED',null]];
            if(!isset($map[$action]))throw new ValidationException('La acción de alerta no es válida.');[$allowed,$next,$event,$dateColumn]=$map[$action];if(!in_array($alert['status'],explode('|',$allowed),true))throw new ValidationException('La alerta no admite esa transición desde su estado actual.');
            $updates=['status=:status','updated_at=CURRENT_TIMESTAMP'];$params=[':status'=>$next,':id'=>$id];if($dateColumn!==null){$updates[]=$dateColumn.'=:event_date';$params[':event_date']=gmdate('Y-m-d H:i:s');}if($action==='reopen'){$updates[]='acknowledged_at=NULL';$updates[]='resolved_at=NULL';$updates[]='closed_at=NULL';}
            $s=$this->connection->prepare('UPDATE tbl_16_m3_monitoring_alerts SET '.implode(',',$updates).' WHERE id=:id');$s->execute($params);$this->insertAlertEvent($id,$event,(string)$alert['status'],$next,$notes);$this->connection->commit();
        }catch(\Throwable $e){if($this->connection->inTransaction())$this->connection->rollBack();throw $e;}
    }

    public function dashboardSummary():array
    {
        return ['Alertas abiertas'=>$this->countStatus('OPEN'),'Reconocidas'=>$this->countStatus('ACKNOWLEDGED'),'Resueltas'=>$this->countStatus('RESOLVED')];
    }

    public function alertEvents(int $alertId):array
    {
        return $this->list('alert_events',['alert_id'=>(string)$alertId])['rows'];
    }

    public function analyticsData(array $filters = []): array
    {
        $context = $this->tenantContext;
        if ($context === null) throw new ValidationException('Se requiere el contexto empresarial autenticado.');
        $branchQuery = $this->connection->prepare(
            "SELECT b.id,b.branch_code,b.branch_name FROM tbl_16_m1_branches b
             JOIN rel_16_m5_user_branch_access a ON a.branch_id=b.id AND a.company_id=b.company_id
             WHERE b.company_id=:company AND b.status='ACTIVE' AND a.user_id=:user
               AND (a.valid_until IS NULL OR a.valid_until>CURRENT_TIMESTAMP) ORDER BY b.branch_name",
        );
        $branchQuery->execute([':company' => $context->companyId, ':user' => $context->userId]);
        $branches = $branchQuery->fetchAll(PDO::FETCH_ASSOC);
        $allowed = array_map(static fn(array $row): int => (int) $row['id'], $branches);
        $branchId = (int) ($filters['branch_id'] ?? 0);
        if ($branchId > 0 && !in_array($branchId, $allowed, true)) throw new ValidationException('La sucursal no está disponible para su usuario.');
        $branchId = $branchId > 0 ? $branchId : null;
        $dataset = (string) ($filters['dataset'] ?? 'alerts');
        if (!in_array($dataset, ['alerts', 'rules', 'readings', 'events', 'devices'], true)) $dataset = 'alerts';
        $q = trim((string) ($filters['q'] ?? ''));
        if (strlen($q) > 100) throw new ValidationException('La búsqueda supera el límite permitido.');
        $status = trim((string) ($filters['status'] ?? ''));
        $statusOptions = [
            'alerts' => ['OPEN', 'ACKNOWLEDGED', 'RESOLVED', 'CLOSED'],
            'rules' => ['0', '1'],
            'readings' => [],
            'events' => ['INFO', 'WARNING', 'ERROR', 'CRITICAL'],
            'devices' => ['ACTIVE', 'INACTIVE', 'RETIRED'],
        ];
        if ($status !== '' && !in_array($status, $statusOptions[$dataset], true)) throw new ValidationException('El estado seleccionado no es válido.');
        $page = max(1, min(100000, (int) ($filters['page'] ?? 1)));
        $limit = 25;

        $deviceBranch = "COALESCE(d.branch_id,(SELECT COALESCE(a.branch_id,asset.branch_id,w.branch_id)
            FROM rel_16_m13_device_assignments a
            LEFT JOIN tbl_16_m8_assets asset ON asset.id=a.asset_id AND asset.company_id=a.company_id
            LEFT JOIN tbl_16_m4_warehouse_locations loc ON loc.id=a.warehouse_location_id
            LEFT JOIN tbl_16_m4_warehouses w ON w.id=loc.warehouse_id AND w.company_id=a.company_id
            WHERE a.device_id=d.id AND a.company_id=d.company_id
              AND a.valid_from<=CURRENT_TIMESTAMP AND (a.valid_to IS NULL OR a.valid_to>CURRENT_TIMESTAMP)
            ORDER BY CASE WHEN a.valid_to IS NULL THEN 0 ELSE 1 END,a.valid_from DESC,a.id DESC LIMIT 1))";
        $deviceVisible = $branchId === null
            ? '(' . $deviceBranch . ' IS NULL OR ' . $deviceBranch . ' IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))'
            : $deviceBranch . '=:branch';
        $deviceScopeParams = [':company' => $context->companyId];
        if ($branchId === null) $deviceScopeParams[':user'] = $context->userId;
        else $deviceScopeParams[':branch'] = $branchId;
        $alertBranch = 'COALESCE(a.branch_id,i.branch_id,d.branch_id)';
        $ruleBranch = 'COALESCE(r.branch_id,d.branch_id)';
        $allowedBranchSql = ' IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        $alertScope = '((a.branch_id IS NULL OR a.branch_id' . $allowedBranchSql . ') AND (i.branch_id IS NULL OR i.branch_id' . $allowedBranchSql . ') AND (d.branch_id IS NULL OR d.branch_id' . $allowedBranchSql . '))';
        $ruleScope = '((r.branch_id IS NULL OR r.branch_id' . $allowedBranchSql . ') AND (d.branch_id IS NULL OR d.branch_id' . $allowedBranchSql . '))';
        $alertBranchFilter = $branchId === null
            ? $alertScope
            : '((a.branch_id IS NULL OR a.branch_id=:alert_branch) AND (i.branch_id IS NULL OR i.branch_id=:instance_branch) AND (d.branch_id IS NULL OR d.branch_id=:definition_branch))';
        $ruleBranchFilter = $branchId === null
            ? $ruleScope
            : '((r.branch_id IS NULL OR r.branch_id=:rule_branch) AND (d.branch_id IS NULL OR d.branch_id=:definition_branch))';
        $deviceFilter = (int) ($filters['device_id'] ?? 0);
        $sensorFilter = (int) ($filters['sensor_id'] ?? 0);
        if ($deviceFilter > 0) {
            $check = $this->connection->prepare("SELECT 1 FROM tbl_16_m13_iot_devices d WHERE d.id=:id AND d.company_id=:company AND $deviceVisible");
            $check->execute([':id' => $deviceFilter] + $deviceScopeParams);
            if ($check->fetchColumn() === false) throw new ValidationException('El dispositivo no existe en el ámbito autorizado.');
        } else {
            $deviceFilter = 0;
        }
        if ($sensorFilter > 0) {
            $check = $this->connection->prepare("SELECT s.device_id FROM tbl_16_m13_iot_sensors s JOIN tbl_16_m13_iot_devices d ON d.id=s.device_id AND d.company_id=s.company_id WHERE s.id=:id AND s.company_id=:company AND $deviceVisible");
            $check->execute([':id' => $sensorFilter] + $deviceScopeParams);
            $sensorDevice = $check->fetchColumn();
            if ($sensorDevice === false) throw new ValidationException('El sensor no existe en el ámbito autorizado.');
            if ($deviceFilter > 0 && $deviceFilter !== (int) $sensorDevice) throw new ValidationException('El sensor no pertenece al dispositivo seleccionado.');
            if ($deviceFilter === 0) $deviceFilter = (int) $sensorDevice;
        } else {
            $sensorFilter = 0;
        }
        $base = match ($dataset) {
            'alerts' => [
                'from' => " FROM tbl_16_m3_monitoring_alerts a JOIN tbl_16_m3_monitoring_rules r ON r.id=a.rule_id AND r.company_id=a.company_id LEFT JOIN tbl_16_m2_process_instances i ON i.id=a.process_instance_id AND i.company_id=a.company_id LEFT JOIN tbl_16_m2_process_definitions d ON d.id=COALESCE(i.process_definition_id,r.process_definition_id) AND d.company_id=a.company_id LEFT JOIN tbl_16_m1_branches b ON b.id=$alertBranch AND b.company_id=a.company_id WHERE a.company_id=:company AND $alertScope",
                'search' => "(a.alert_code LIKE :query OR a.title LIKE :query OR COALESCE(a.message,'') LIKE :query OR r.rule_name LIKE :query OR COALESCE(a.source_reference,'') LIKE :query)",
            ],
            'rules' => [
                'from' => " FROM tbl_16_m3_monitoring_rules r LEFT JOIN tbl_16_m2_process_definitions d ON d.id=r.process_definition_id AND d.company_id=r.company_id LEFT JOIN tbl_16_m1_branches b ON b.id=$ruleBranch AND b.company_id=r.company_id WHERE r.company_id=:company AND $ruleScope",
                'search' => "(r.rule_code LIKE :query OR r.rule_name LIKE :query OR r.metric_key LIKE :query OR COALESCE(r.source_reference,'') LIKE :query)",
            ],
            'readings' => [
                'from' => " FROM tbl_16_m13_iot_readings x JOIN tbl_16_m13_iot_devices d ON d.id=x.device_id AND d.company_id=x.company_id JOIN tbl_16_m13_iot_sensors s ON s.id=x.sensor_id AND s.device_id=x.device_id AND s.company_id=x.company_id LEFT JOIN tbl_16_m1_branches b ON b.id=$deviceBranch AND b.company_id=d.company_id WHERE x.company_id=:company AND $deviceVisible",
                'search' => "(d.device_code LIKE :query OR s.sensor_code LIKE :query OR s.measurement_code LIKE :query OR x.value_text LIKE :query OR COALESCE(x.quality_code,'') LIKE :query)",
            ],
            'events' => [
                'from' => " FROM tbl_16_m13_iot_device_events x JOIN tbl_16_m13_iot_devices d ON d.id=x.device_id AND d.company_id=x.company_id LEFT JOIN tbl_16_m1_branches b ON b.id=$deviceBranch AND b.company_id=d.company_id WHERE x.company_id=:company AND $deviceVisible",
                'search' => "(d.device_code LIKE :query OR x.event_type LIKE :query OR COALESCE(x.message,'') LIKE :query)",
            ],
            default => [
                'from' => " FROM tbl_16_m13_iot_devices d LEFT JOIN tbl_16_m1_branches b ON b.id=$deviceBranch AND b.company_id=d.company_id WHERE d.company_id=:company AND $deviceVisible",
                'search' => "(d.device_code LIKE :query OR COALESCE(d.device_name,'') LIKE :query OR d.device_type LIKE :query OR COALESCE(d.serial_number,'') LIKE :query)",
            ],
        };
        $params = [':company' => $context->companyId];
        if (str_contains($base['from'], ':user')) $params[':user'] = $context->userId;
        if ($branchId !== null && in_array($dataset, ['readings', 'events', 'devices'], true)) $params[':branch'] = $branchId;
        if ($branchId !== null && $dataset === 'alerts') {
            $params += [':alert_branch' => $branchId, ':instance_branch' => $branchId, ':definition_branch' => $branchId];
        } elseif ($branchId !== null && $dataset === 'rules') {
            $params += [':rule_branch' => $branchId, ':definition_branch' => $branchId];
        }
        $where = '';
        if (in_array($dataset, ['alerts', 'rules'], true) && $sensorFilter > 0) {
            $alias = $dataset === 'alerts' ? 'a' : 'r';
            $where .= ' AND ' . $alias . ".source_type='SENSOR' AND " . $alias . '.source_reference=(SELECT sensor_code FROM tbl_16_m13_iot_sensors WHERE id=:sensor AND company_id=:company)';
            $params[':sensor'] = $sensorFilter;
        } elseif (in_array($dataset, ['alerts', 'rules'], true) && $deviceFilter > 0) {
            $alias = $dataset === 'alerts' ? 'a' : 'r';
            $where .= ' AND ' . $alias . ".source_type='DEVICE' AND " . $alias . '.source_reference=(SELECT device_code FROM tbl_16_m13_iot_devices WHERE id=:device AND company_id=:company)';
            $params[':device'] = $deviceFilter;
        }
        if ($deviceFilter > 0 && in_array($dataset, ['readings', 'events', 'devices'], true)) {
            $where .= ' AND d.id=:device';
            $params[':device'] = $deviceFilter;
        }
        if ($sensorFilter > 0 && in_array($dataset, ['readings', 'events'], true)) {
            $where .= $dataset === 'readings' ? ' AND x.sensor_id=:sensor' : ' AND x.device_id=:sensor_device';
            $params[$dataset === 'readings' ? ':sensor' : ':sensor_device'] = $dataset === 'readings' ? $sensorFilter : $deviceFilter;
        }
        if ($status !== '') {
            $column = match ($dataset) {
                'alerts' => 'a.status',
                'rules' => 'CAST(r.is_enabled AS TEXT)',
                'events' => 'x.severity',
                'devices' => 'd.status',
                default => null,
            };
            if ($column !== null) {
                $where .= ' AND ' . $column . '=:status';
                $params[':status'] = $status;
            }
        }
        if ($branchId !== null && in_array($dataset, ['alerts', 'rules'], true)) {
            $where .= ' AND ' . ($dataset === 'alerts' ? $alertBranchFilter : $ruleBranchFilter);
        }
        if ($q !== '') {
            $where .= ' AND ' . $base['search'];
            $params[':query'] = '%' . $q . '%';
        }
        $select = match ($dataset) {
            'alerts' => 'SELECT a.id,a.alert_code,a.title,a.severity,a.status,a.source_type,a.source_reference,a.observed_value,a.threshold_value,a.triggered_at,r.rule_name,COALESCE(b.branch_name,\'Toda la empresa\') branch_name,i.id process_instance_id,d.process_name',
            'rules' => 'SELECT r.id,r.rule_code,r.rule_name,r.source_type,r.metric_key,r.comparison_operator,r.threshold_value,r.secondary_threshold_value,r.severity,r.is_enabled,r.cooldown_seconds,r.created_at,d.process_name,COALESCE(b.branch_name,\'Toda la empresa\') branch_name',
            'readings' => 'SELECT x.id,x.observed_at,x.received_at,x.value_text,x.quality_code,d.id device_id,d.device_code,d.device_name,s.id sensor_id,s.sensor_code,s.measurement_code,s.unit_symbol,COALESCE(b.branch_name,\'Sin sucursal\') branch_name',
            'events' => 'SELECT x.id,x.occurred_at,x.received_at,x.event_type,x.severity,x.message,d.id device_id,d.device_code,d.device_name,COALESCE(b.branch_name,\'Sin sucursal\') branch_name',
            default => "SELECT d.id,d.device_code,d.device_name,d.device_type,d.status,d.last_seen_at,COALESCE(b.branch_name,'Sin sucursal') branch_name,(SELECT COUNT(*) FROM tbl_16_m13_iot_sensors s WHERE s.device_id=d.id AND s.company_id=d.company_id) sensor_count,(SELECT COUNT(*) FROM tbl_16_m13_iot_readings x WHERE x.device_id=d.id AND x.company_id=d.company_id) reading_count",
        };
        $order = match ($dataset) {
            'alerts' => ' ORDER BY a.triggered_at DESC,a.id DESC',
            'rules' => ' ORDER BY r.updated_at DESC,r.id DESC',
            'readings' => ' ORDER BY x.observed_at DESC,x.id DESC',
            'events' => ' ORDER BY x.occurred_at DESC,x.id DESC',
            default => ' ORDER BY d.last_seen_at DESC,d.id DESC',
        };
        $count = $this->connection->prepare('SELECT COUNT(*)' . $base['from'] . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $limit));
        $page = min($page, $pages);
        $listing = $this->connection->prepare($select . $base['from'] . $where . $order . ' LIMIT :limit OFFSET :offset');
        foreach ($params as $key => $value) $listing->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        $listing->bindValue(':limit', $limit, PDO::PARAM_INT);
        $listing->bindValue(':offset', ($page - 1) * $limit, PDO::PARAM_INT);
        $listing->execute();
        $rows = $listing->fetchAll(PDO::FETCH_ASSOC);
        $severeAlerts = [];
        if ($dataset === 'alerts') {
            $severityOrder = " ORDER BY CASE a.severity WHEN 'CRITICAL' THEN 4 WHEN 'ERROR' THEN 3 WHEN 'WARNING' THEN 2 WHEN 'INFO' THEN 1 ELSE 0 END DESC, CASE a.status WHEN 'OPEN' THEN 1 WHEN 'ACKNOWLEDGED' THEN 2 ELSE 3 END ASC, a.triggered_at DESC,a.id DESC LIMIT 5";
            $severeQuery = $this->connection->prepare($select . $base['from'] . $where . $severityOrder);
            $severeQuery->execute($params);
            $severeAlerts = $severeQuery->fetchAll(PDO::FETCH_ASSOC);
        }
        $summary = [];
        foreach ([
            'Alertas abiertas' => "SELECT COUNT(*) FROM tbl_16_m3_monitoring_alerts a LEFT JOIN tbl_16_m2_process_instances i ON i.id=a.process_instance_id AND i.company_id=a.company_id LEFT JOIN tbl_16_m3_monitoring_rules r ON r.id=a.rule_id AND r.company_id=a.company_id LEFT JOIN tbl_16_m2_process_definitions d ON d.id=COALESCE(i.process_definition_id,r.process_definition_id) AND d.company_id=a.company_id WHERE a.company_id=:company AND a.status='OPEN' AND $alertBranchFilter",
            'Alertas reconocidas' => "SELECT COUNT(*) FROM tbl_16_m3_monitoring_alerts a LEFT JOIN tbl_16_m2_process_instances i ON i.id=a.process_instance_id AND i.company_id=a.company_id LEFT JOIN tbl_16_m3_monitoring_rules r ON r.id=a.rule_id AND r.company_id=a.company_id LEFT JOIN tbl_16_m2_process_definitions d ON d.id=COALESCE(i.process_definition_id,r.process_definition_id) AND d.company_id=a.company_id WHERE a.company_id=:company AND a.status='ACKNOWLEDGED' AND $alertBranchFilter",
            'Reglas habilitadas' => "SELECT COUNT(*) FROM tbl_16_m3_monitoring_rules r LEFT JOIN tbl_16_m2_process_definitions d ON d.id=r.process_definition_id AND d.company_id=r.company_id WHERE r.company_id=:company AND r.is_enabled=1 AND $ruleBranchFilter",
            'Dispositivos visibles' => "SELECT COUNT(*) FROM tbl_16_m13_iot_devices d WHERE d.company_id=:company AND $deviceVisible",
            'Lecturas registradas' => "SELECT COUNT(*) FROM tbl_16_m13_iot_readings x JOIN tbl_16_m13_iot_devices d ON d.id=x.device_id AND d.company_id=x.company_id WHERE x.company_id=:company AND $deviceVisible",
        ] as $label => $sql) {
            $countStatement = $this->connection->prepare($sql);
            $countParams = [':company' => $context->companyId];
            if (str_contains($sql, ':user')) $countParams[':user'] = $context->userId;
            if ($branchId !== null) {
                if ($label === 'Alertas abiertas' || $label === 'Alertas reconocidas') $countParams += [':alert_branch' => $branchId, ':instance_branch' => $branchId, ':definition_branch' => $branchId];
                elseif ($label === 'Reglas habilitadas') $countParams += [':rule_branch' => $branchId, ':definition_branch' => $branchId];
                else $countParams[':branch'] = $branchId;
            }
            $countStatement->execute($countParams);
            $summary[$label] = (int) $countStatement->fetchColumn();
        }
        $deviceOptionsQuery = $this->connection->prepare("SELECT d.id,d.device_code,d.device_name FROM tbl_16_m13_iot_devices d WHERE d.company_id=:company AND $deviceVisible ORDER BY d.device_code LIMIT 500");
        $deviceOptionsQuery->execute($deviceScopeParams);
        $sensorOptionsQuery = $this->connection->prepare("SELECT s.id,s.device_id,s.sensor_code,s.measurement_code FROM tbl_16_m13_iot_sensors s JOIN tbl_16_m13_iot_devices d ON d.id=s.device_id AND d.company_id=s.company_id WHERE s.company_id=:company AND $deviceVisible ORDER BY d.device_code,s.sensor_code LIMIT 1000");
        $sensorOptionsQuery->execute($deviceScopeParams);
        $detail = null;
        $deviceId = (int) ($filters['device_id'] ?? 0);
        $sensorId = (int) ($filters['sensor_id'] ?? 0);
        $alertId = (int) ($filters['alert_id'] ?? 0);
        if ($deviceId > 0) {
            $device = $this->connection->prepare("SELECT d.*,COALESCE(b.branch_name,'Sin sucursal') branch_name FROM tbl_16_m13_iot_devices d LEFT JOIN tbl_16_m1_branches b ON b.id=$deviceBranch AND b.company_id=d.company_id WHERE d.id=:id AND d.company_id=:company AND $deviceVisible");
            $device->execute([':id' => $deviceId] + $deviceScopeParams);
            $deviceRow = $device->fetch(PDO::FETCH_ASSOC);
            if (!is_array($deviceRow)) throw new ValidationException('El dispositivo no existe en el ámbito autorizado.');
            $sensors = $this->connection->prepare('SELECT id,sensor_code,sensor_type,measurement_code,unit_symbol,status FROM tbl_16_m13_iot_sensors WHERE device_id=:device AND company_id=:company ORDER BY sensor_code');
            $sensors->execute([':device' => $deviceId, ':company' => $context->companyId]);
            $assignmentBranch = 'COALESCE(a.branch_id,asset.branch_id,w.branch_id)';
            $assignmentScope = $branchId === null
                ? '(' . $assignmentBranch . ' IS NULL OR ' . $assignmentBranch . ' IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))'
                : '(' . $assignmentBranch . ' IS NULL OR ' . $assignmentBranch . '=:assignment_branch)';
            $assignments = $this->connection->prepare("SELECT a.valid_from,a.valid_to,a.branch_id,b.branch_name,a.asset_id,asset.asset_name,loc.location_code FROM rel_16_m13_device_assignments a LEFT JOIN tbl_16_m1_branches b ON b.id=a.branch_id AND b.company_id=a.company_id LEFT JOIN tbl_16_m8_assets asset ON asset.id=a.asset_id AND asset.company_id=a.company_id LEFT JOIN tbl_16_m4_warehouse_locations loc ON loc.id=a.warehouse_location_id LEFT JOIN tbl_16_m4_warehouses w ON w.id=loc.warehouse_id AND w.company_id=a.company_id WHERE a.device_id=:device AND a.company_id=:company AND $assignmentScope ORDER BY a.valid_from DESC,a.id DESC LIMIT 30");
            $assignmentParams = [':device' => $deviceId, ':company' => $context->companyId];
            if ($branchId === null) $assignmentParams[':user'] = $context->userId;
            else $assignmentParams[':assignment_branch'] = $branchId;
            $assignments->execute($assignmentParams);
            $events = $this->connection->prepare('SELECT id,event_type,occurred_at,severity,message FROM tbl_16_m13_iot_device_events WHERE device_id=:device AND company_id=:company ORDER BY occurred_at DESC,id DESC LIMIT 30');
            $events->execute([':device' => $deviceId, ':company' => $context->companyId]);
            $readings = $this->connection->prepare("SELECT x.id,x.observed_at,x.value_text,x.quality_code,s.sensor_code,s.measurement_code,s.unit_symbol FROM tbl_16_m13_iot_readings x JOIN tbl_16_m13_iot_sensors s ON s.id=x.sensor_id AND s.device_id=x.device_id AND s.company_id=x.company_id WHERE x.device_id=:device AND x.company_id=:company ORDER BY x.observed_at DESC,x.id DESC LIMIT 30");
            $readings->execute([':device' => $deviceId, ':company' => $context->companyId]);
            $detail = ['type' => 'device', 'record' => $deviceRow, 'sensors' => $sensors->fetchAll(PDO::FETCH_ASSOC), 'assignments' => $assignments->fetchAll(PDO::FETCH_ASSOC), 'events' => $events->fetchAll(PDO::FETCH_ASSOC), 'readings' => $readings->fetchAll(PDO::FETCH_ASSOC)];
        } elseif ($sensorId > 0) {
            $sensor = $this->connection->prepare("SELECT s.*,d.device_code,d.device_name,d.id device_id,d.device_type,d.status device_status FROM tbl_16_m13_iot_sensors s JOIN tbl_16_m13_iot_devices d ON d.id=s.device_id AND d.company_id=s.company_id WHERE s.id=:id AND s.company_id=:company AND $deviceVisible");
            $sensor->execute([':id' => $sensorId] + $deviceScopeParams);
            $sensorRow = $sensor->fetch(PDO::FETCH_ASSOC);
            if (!is_array($sensorRow)) throw new ValidationException('El sensor no existe en el ámbito autorizado.');
            $readings = $this->connection->prepare('SELECT id,observed_at,received_at,value_text,quality_code FROM tbl_16_m13_iot_readings WHERE sensor_id=:sensor AND company_id=:company ORDER BY observed_at DESC,id DESC LIMIT 50');
            $readings->execute([':sensor' => $sensorId, ':company' => $context->companyId]);
            $detail = ['type' => 'sensor', 'record' => $sensorRow, 'readings' => $readings->fetchAll(PDO::FETCH_ASSOC)];
        } elseif ($alertId > 0) {
            $alert = $this->connection->prepare("SELECT a.*,r.rule_name,COALESCE(b.branch_name,'Toda la empresa') branch_name,i.instance_code FROM tbl_16_m3_monitoring_alerts a JOIN tbl_16_m3_monitoring_rules r ON r.id=a.rule_id AND r.company_id=a.company_id LEFT JOIN tbl_16_m2_process_instances i ON i.id=a.process_instance_id AND i.company_id=a.company_id LEFT JOIN tbl_16_m2_process_definitions d ON d.id=COALESCE(i.process_definition_id,r.process_definition_id) AND d.company_id=a.company_id LEFT JOIN tbl_16_m1_branches b ON b.id=$alertBranch AND b.company_id=a.company_id WHERE a.id=:id AND a.company_id=:company AND $alertScope");
            $alert->execute([':id' => $alertId, ':company' => $context->companyId, ':user' => $context->userId]);
            $alertRow = $alert->fetch(PDO::FETCH_ASSOC);
            if (!is_array($alertRow)) throw new ValidationException('La alerta no existe en el ámbito autorizado.');
            $events = $this->connection->prepare('SELECT event_type,previous_status,new_status,actor_reference,event_message,occurred_at FROM tbl_16_m3_monitoring_alert_events WHERE alert_id=:id ORDER BY occurred_at DESC,id DESC');
            $events->execute([':id' => $alertId]);
            $detail = ['type' => 'alert', 'record' => $alertRow, 'events' => $events->fetchAll(PDO::FETCH_ASSOC)];
        }
        return [
            'filters' => ['dataset' => $dataset, 'branch_id' => $branchId, 'device_id' => $deviceFilter, 'sensor_id' => $sensorFilter, 'status' => $status, 'q' => $q],
            'branches' => $branches, 'devices' => $deviceOptionsQuery->fetchAll(PDO::FETCH_ASSOC), 'sensors' => $sensorOptionsQuery->fetchAll(PDO::FETCH_ASSOC), 'summary' => $summary, 'rows' => $rows, 'severeAlerts' => $severeAlerts,
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total], 'detail' => $detail,
        ];
    }

    private function countStatus(string $status):int
    {
        if($this->tenantContext===null)return 0;
        $s=$this->connection->prepare("SELECT COUNT(*) FROM tbl_16_m3_monitoring_alerts a
            JOIN tbl_16_m3_monitoring_rules r ON r.id=a.rule_id AND r.company_id=a.company_id
            LEFT JOIN tbl_16_m2_process_instances i ON i.id=a.process_instance_id AND i.company_id=a.company_id
            LEFT JOIN tbl_16_m2_process_definitions d ON d.id=COALESCE(i.process_definition_id,r.process_definition_id) AND d.company_id=a.company_id
            WHERE a.company_id=:company AND a.status=:status
              AND (a.branch_id IS NULL OR a.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))
              AND (r.branch_id IS NULL OR r.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))
              AND (i.branch_id IS NULL OR i.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))
              AND (d.branch_id IS NULL OR d.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))");
        $s->execute([':status'=>$status,':company'=>$this->tenantContext->companyId,':user'=>$this->tenantContext->userId]);return (int)$s->fetchColumn();
    }
    private function insertAlertEvent(int $id,string $event,?string $previous,string $next,?string $message):void{$s=$this->connection->prepare('INSERT INTO tbl_16_m3_monitoring_alert_events (alert_id,event_type,previous_status,new_status,event_message) VALUES (:id,:event,:previous,:next,:message)');$s->execute([':id'=>$id,':event'=>$event,':previous'=>$previous,':next'=>$next,':message'=>$message===''?null:$message]);}
}
