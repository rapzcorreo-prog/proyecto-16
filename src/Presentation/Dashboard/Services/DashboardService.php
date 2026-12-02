<?php
declare(strict_types=1);

namespace App\Presentation\Dashboard\Services;

use App\Core\Security\CompanyContext;
use App\Core\Support\ValidationException;
use PDO;

/** Consultas de lectura del tablero principal, siempre aisladas por empresa y sucursal. */
final readonly class DashboardService
{
    public function __construct(private PDO $connection)
    {
    }

    public function overview(CompanyContext $context, string $query = '', array $filters = []): array
    {
        $company = $this->connection->prepare("SELECT id, company_code, legal_name, trade_name, default_currency_code, status FROM tbl_16_m1_companies WHERE id=:company AND status='ACTIVE'");
        $company->execute([':company' => $context->companyId]);
        $companyRow = $company->fetch(PDO::FETCH_ASSOC);
        if (!is_array($companyRow)) {
            throw new ValidationException('La empresa activa no está disponible.');
        }

        $branchesQuery = $this->connection->prepare(
            "SELECT b.id,b.branch_code,b.branch_name,b.city,b.status
             FROM tbl_16_m1_branches b
             JOIN rel_16_m5_user_branch_access a ON a.branch_id=b.id AND a.company_id=b.company_id
             WHERE b.company_id=:company AND a.user_id=:user
               AND (a.valid_until IS NULL OR a.valid_until>CURRENT_TIMESTAMP)
               AND b.status='ACTIVE'
             ORDER BY b.branch_name COLLATE NOCASE",
        );
        $branchesQuery->execute([':company' => $context->companyId, ':user' => $context->userId]);
        $branches = $branchesQuery->fetchAll(PDO::FETCH_ASSOC);
        $allowedBranchIds = array_map(static fn(array $branch): int => (int) $branch['id'], $branches);
        $requestedBranch = (int) ($filters['branch_id'] ?? 0);
        $branchId = $requestedBranch > 0 && in_array($requestedBranch, $allowedBranchIds, true) ? $requestedBranch : 0;
        $dateFrom = $this->validDate($filters['date_from'] ?? null);
        $dateTo = $this->validDate($filters['date_to'] ?? null);
        if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
            $dateFrom = null;
            $dateTo = null;
        }
        $selectedBranch = $branchId > 0 ? [':selected_branch' => $branchId] : [];
        $dateBindings = [];
        if ($dateFrom !== null) $dateBindings[':date_from'] = $dateFrom . ' 00:00:00';
        if ($dateTo !== null) $dateBindings[':date_to'] = date('Y-m-d', strtotime($dateTo . ' +1 day')) . ' 00:00:00';

        $metrics = [];
        $alerts = [];
        $salesTrend = [];
        $branchPerformance = [];
        $currencyTotals = [];
        $recentActivity = [];

        $scope = ' IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';
        $base = [':company' => $context->companyId, ':branch_user' => $context->userId, ':branch_company' => $context->companyId] + $selectedBranch;

        if ($context->allows('M01:config:read')) {
            $metrics[] = ['label' => 'Sucursales autorizadas', 'value' => count($branches), 'detail' => 'Sucursales activas disponibles para su usuario', 'path' => '/modules/m1'];
        }

        if ($context->allows('M04:inventory:read')) {
            $products = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m4_products WHERE company_id=:company AND status='ACTIVE'",
                [':company' => $context->companyId],
            );
            $stock = $this->scalar(
                "SELECT COALESCE(SUM(CAST(bal.quantity_on_hand AS REAL)),0)
                 FROM tbl_16_m4_inventory_balances bal
                 JOIN tbl_16_m4_warehouses w ON w.id=bal.warehouse_id AND w.company_id=bal.company_id
                 WHERE bal.company_id=:company AND w.branch_id $scope" . ($branchId > 0 ? ' AND w.branch_id=:selected_branch' : ''),
                $base,
            );
            $empty = $this->scalar(
                "SELECT COUNT(DISTINCT p.id) FROM tbl_16_m4_products p
                 WHERE p.company_id=:company AND p.status='ACTIVE' AND NOT EXISTS(
                    SELECT 1 FROM tbl_16_m4_inventory_balances bal
                    JOIN tbl_16_m4_warehouses w ON w.id=bal.warehouse_id AND w.company_id=bal.company_id
                    WHERE bal.company_id=p.company_id AND bal.product_id=p.id
                      AND w.branch_id $scope AND CAST(bal.quantity_on_hand AS REAL)>0" . ($branchId > 0 ? ' AND w.branch_id=:selected_branch' : '') . '
                 )',
                $base,
            );
            $metrics[] = ['label' => 'Productos activos', 'value' => $products, 'detail' => 'Catálogo de la empresa', 'path' => '/modules/m4'];
            $metrics[] = ['label' => 'Unidades disponibles', 'value' => $this->number($stock), 'detail' => 'Existencias en sucursales autorizadas', 'path' => '/modules/m4?view=overview'];
            if ($empty > 0) {
                $alerts[] = ['level' => 'warning', 'label' => 'Productos sin existencias', 'value' => $empty, 'path' => '/modules/m4?view=overview'];
            }
        }

        if ($context->allows('M12:crm_sales:read')) {
            $salesToday = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m12_sales s WHERE s.company_id=:company AND s.branch_id $scope" . ($branchId > 0 ? ' AND s.branch_id=:selected_branch' : '') . " AND date(s.occurred_at)=date('now') AND s.status IN('COMPLETED','PARTIALLY_REFUNDED','REFUNDED')",
                $base,
            );
            $salesMonth = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m12_sales s WHERE s.company_id=:company AND s.branch_id $scope" . ($branchId > 0 ? ' AND s.branch_id=:selected_branch' : '') . " AND strftime('%Y-%m',s.occurred_at)=strftime('%Y-%m','now') AND s.status IN('COMPLETED','PARTIALLY_REFUNDED','REFUNDED')",
                $base,
            );
            $metrics[] = ['label' => 'Ventas de hoy', 'value' => $salesToday, 'detail' => 'Operaciones completadas', 'path' => '/modules/m12?view=queries'];
            $metrics[] = ['label' => 'Ventas del mes', 'value' => $salesMonth, 'detail' => 'Operaciones completadas', 'path' => '/modules/m12?view=analysis'];

            $totals = $this->connection->prepare(
                "SELECT s.currency_code,COUNT(*) sale_count,COALESCE(SUM(s.total_minor),0) total_minor
                 FROM tbl_16_m12_sales s WHERE s.company_id=:company AND s.branch_id $scope" . ($branchId > 0 ? ' AND s.branch_id=:selected_branch' : '') . "
                   " . ($dateFrom !== null ? ' AND s.occurred_at>=:date_from' : ($dateTo !== null ? '' : " AND strftime('%Y-%m',s.occurred_at)=strftime('%Y-%m','now')")) . ($dateTo !== null ? ' AND s.occurred_at<:date_to' : '') . "
                   AND s.status IN('COMPLETED','PARTIALLY_REFUNDED','REFUNDED')
                 GROUP BY s.currency_code ORDER BY s.currency_code",
            );
            $totals->execute($base + $dateBindings);
            $currencyTotals = $totals->fetchAll(PDO::FETCH_ASSOC);

            $trend = $this->connection->prepare(
                "SELECT strftime('%Y-%m',s.occurred_at) period,s.currency_code,COUNT(*) sale_count,COALESCE(SUM(s.total_minor),0) total_minor
                 FROM tbl_16_m12_sales s WHERE s.company_id=:company AND s.branch_id $scope" . ($branchId > 0 ? ' AND s.branch_id=:selected_branch' : '') . "
                   " . ($dateFrom !== null ? ' AND s.occurred_at>=:date_from' : " AND s.occurred_at>=date('now','start of month','-5 months')") . ($dateTo !== null ? ' AND s.occurred_at<:date_to' : '') . "
                   AND s.status IN('COMPLETED','PARTIALLY_REFUNDED','REFUNDED')
                 GROUP BY period,s.currency_code ORDER BY period,s.currency_code",
            );
            $trend->execute($base + $dateBindings);
            $salesTrend = $trend->fetchAll(PDO::FETCH_ASSOC);

            $byBranch = $this->connection->prepare(
                "SELECT b.branch_name,s.currency_code,COUNT(*) sale_count,COALESCE(SUM(s.total_minor),0) total_minor
                 FROM tbl_16_m12_sales s JOIN tbl_16_m1_branches b ON b.id=s.branch_id AND b.company_id=s.company_id
                 WHERE s.company_id=:company AND s.branch_id $scope" . ($branchId > 0 ? ' AND s.branch_id=:selected_branch' : '') . "
                   " . ($dateFrom !== null ? ' AND s.occurred_at>=:date_from' : ($dateTo !== null ? '' : " AND s.occurred_at>=date('now','start of month')")) . ($dateTo !== null ? ' AND s.occurred_at<:date_to' : '') . "
                   AND s.status IN('COMPLETED','PARTIALLY_REFUNDED','REFUNDED')
                 GROUP BY b.id,s.currency_code ORDER BY total_minor DESC,b.branch_name LIMIT 12",
            );
            $byBranch->execute($base + $dateBindings);
            $branchPerformance = $byBranch->fetchAll(PDO::FETCH_ASSOC);
        }

        if ($context->allows('M11:purchasing:read')) {
            $pendingOrders = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m11_purchase_orders po WHERE po.company_id=:company AND po.branch_id $scope" . ($branchId > 0 ? ' AND po.branch_id=:selected_branch' : '') . " AND po.status IN('ISSUED','PARTIALLY_RECEIVED')",
                $base,
            );
            $pendingReceipts = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m11_goods_receipts r WHERE r.company_id=:company AND r.branch_id $scope" . ($branchId > 0 ? ' AND r.branch_id=:selected_branch' : '') . " AND r.status='DRAFT'",
                $base,
            );
            $metrics[] = ['label' => 'Órdenes por recibir', 'value' => $pendingOrders, 'detail' => 'Órdenes emitidas o parcialmente recibidas', 'path' => '/modules/m11?view=purchases'];
            if ($pendingReceipts > 0) {
                $alerts[] = ['level' => 'warning', 'label' => 'Recepciones pendientes', 'value' => $pendingReceipts, 'path' => '/modules/m11?view=purchases'];
            }
        }

        if ($context->allows('M08:maintenance:read')) {
            $workOrders = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m8_work_orders wo WHERE wo.company_id=:company AND wo.branch_id $scope" . ($branchId > 0 ? ' AND wo.branch_id=:selected_branch' : '') . " AND wo.status IN('PLANNED','IN_PROGRESS','ON_HOLD')",
                $base,
            );
            $metrics[] = ['label' => 'Órdenes de mantenimiento', 'value' => $workOrders, 'detail' => 'Programadas, en curso o detenidas', 'path' => '/modules/m8'];
            if ($workOrders > 0) {
                $alerts[] = ['level' => 'info', 'label' => 'Mantenimientos por atender', 'value' => $workOrders, 'path' => '/modules/m8'];
            }
        }

        if ($context->allows('M09:hseq:read')) {
            $incidents = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m9_hseq_incidents i WHERE i.company_id=:company AND i.branch_id $scope" . ($branchId > 0 ? ' AND i.branch_id=:selected_branch' : '') . " AND i.status NOT IN('CLOSED','CANCELLED','RESOLVED')",
                $base,
            );
            $metrics[] = ['label' => 'Incidentes abiertos', 'value' => $incidents, 'detail' => 'Registros que requieren seguimiento', 'path' => '/modules/m9'];
            if ($incidents > 0) {
                $alerts[] = ['level' => 'danger', 'label' => 'Incidentes sin cerrar', 'value' => $incidents, 'path' => '/modules/m9'];
            }
        }

        if ($context->allows('M02:operations:read')) {
            $activeProcesses = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m2_process_instances i WHERE i.company_id=:company
                 AND (i.branch_id IS NULL OR i.branch_id $scope)" . ($branchId > 0 ? ' AND (i.branch_id IS NULL OR i.branch_id=:selected_branch)' : '') . " AND i.status IN('PENDING','IN_PROGRESS','PAUSED')",
                $base,
            );
            $metrics[] = ['label' => 'Procesos en ejecución', 'value' => $activeProcesses, 'detail' => 'Procesos pendientes, activos o en pausa', 'path' => '/modules/m2'];
        }

        if ($context->allows('M03:telemetry:read')) {
            $openAlerts = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m3_monitoring_alerts a WHERE a.company_id=:company
                 AND (a.branch_id IS NULL OR a.branch_id $scope)" . ($branchId > 0 ? ' AND (a.branch_id IS NULL OR a.branch_id=:selected_branch)' : '') . " AND a.status IN('OPEN','ACKNOWLEDGED')",
                $base,
            );
            $metrics[] = ['label' => 'Alertas de supervisión', 'value' => $openAlerts, 'detail' => 'Alertas abiertas o reconocidas', 'path' => '/modules/m3'];
            if ($openAlerts > 0) $alerts[] = ['level' => 'warning', 'label' => 'Alertas de supervisión pendientes', 'value' => $openAlerts, 'path' => '/modules/m3'];
        }

        if ($context->allows('M05:users:read')) {
            $activeUsers = $this->scalar("SELECT COUNT(*) FROM tbl_16_m5_users WHERE company_id=:company AND status='ACTIVE'", [':company' => $context->companyId]);
            $metrics[] = ['label' => 'Usuarios activos', 'value' => $activeUsers, 'detail' => 'Cuentas habilitadas en la empresa', 'path' => '/modules/m5'];
        }

        if ($context->allows('M07:planning:manage')) {
            $schedules = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m7_operational_schedules s WHERE s.company_id=:company
                 AND s.branch_id $scope" . ($branchId > 0 ? ' AND s.branch_id=:selected_branch' : '') . " AND s.status='PUBLISHED' AND s.period_end>=date('now')",
                $base,
            );
            $metrics[] = ['label' => 'Programaciones vigentes', 'value' => $schedules, 'detail' => 'Turnos publicados que siguen vigentes', 'path' => '/modules/m7'];
        }

        if ($context->allows('M13:iot:read')) {
            $devices = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m13_iot_devices d WHERE d.company_id=:company AND d.status='ACTIVE'
                 AND (d.branch_id IS NULL OR d.branch_id $scope)" . ($branchId > 0 ? ' AND (d.branch_id IS NULL OR d.branch_id=:selected_branch)' : ''),
                $base,
            );
            $metrics[] = ['label' => 'Dispositivos activos', 'value' => $devices, 'detail' => 'Dispositivos registrados y habilitados', 'path' => '/modules/m13'];
        }

        if ($context->allows('M14:documents:read')) {
            $documents = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m14_documents d WHERE d.company_id=:company AND d.status='ACTIVE'
                 AND (d.branch_id IS NULL OR d.branch_id $scope)" . ($branchId > 0 ? ' AND (d.branch_id IS NULL OR d.branch_id=:selected_branch)' : ''),
                $base,
            );
            $metrics[] = ['label' => 'Documentos vigentes', 'value' => $documents, 'detail' => 'Documentos activos de la empresa', 'path' => '/modules/m14'];
        }

        if ($context->allows('M15:workflows:read')) {
            $runningWorkflows = $this->scalar("SELECT COUNT(*) FROM tbl_16_m15_workflow_instances WHERE company_id=:company AND status='RUNNING'", [':company' => $context->companyId]);
            $metrics[] = ['label' => 'Flujos en ejecución', 'value' => $runningWorkflows, 'detail' => 'Procesos de aprobación pendientes de finalizar', 'path' => '/modules/m15'];
        }

        if ($context->allows('M16:einvoicing:read')) {
            $pendingInvoices = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m16_electronic_invoices i WHERE i.company_id=:company AND i.branch_id $scope" . ($branchId > 0 ? ' AND i.branch_id=:selected_branch' : '') . " AND i.status IN('PENDING','SENT')",
                $base,
            );
            $metrics[] = ['label' => 'Comprobantes por respuesta', 'value' => $pendingInvoices, 'detail' => 'Documentos pendientes o enviados al proveedor configurado', 'path' => '/modules/m16'];
        }

        if ($context->allows('M17:pdf_reports:read')) {
            $pendingReports = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m17_pdf_log r WHERE r.company_id=:company AND (r.branch_id IS NULL OR r.branch_id $scope)" . ($branchId > 0 ? ' AND (r.branch_id IS NULL OR r.branch_id=:selected_branch)' : '') . " AND r.status IN('QUEUED','RUNNING')",
                $base,
            );
            $metrics[] = ['label' => 'Informes en preparación', 'value' => $pendingReports, 'detail' => 'Solicitudes de PDF pendientes o en proceso', 'path' => '/modules/m17'];
        }

        if ($context->allows('M18:printing:read')) {
            $printJobs = $this->scalar(
                "SELECT COUNT(*) FROM tbl_16_m18_print_jobs j JOIN tbl_16_m18_thermal_printers p ON p.id=j.printer_id AND p.company_id=j.company_id
                 WHERE j.company_id=:company AND (p.branch_id IS NULL OR p.branch_id $scope)" . ($branchId > 0 ? ' AND (p.branch_id IS NULL OR p.branch_id=:selected_branch)' : '') . " AND j.status IN('QUEUED','RUNNING','FAILED')",
                $base,
            );
            $metrics[] = ['label' => 'Trabajos de impresión', 'value' => $printJobs, 'detail' => 'Trabajos en cola, ejecución o con error', 'path' => '/modules/m18'];
            if ($printJobs > 0) $alerts[] = ['level' => 'info', 'label' => 'Revisar cola de impresión', 'value' => $printJobs, 'path' => '/modules/m18'];
        }

        if ($context->allows('M19:qr_traceability:read')) {
            $activeQr = $this->scalar("SELECT COUNT(*) FROM tbl_16_m19_qr_identifiers WHERE company_id=:company AND status='ACTIVE' AND (expires_at IS NULL OR expires_at>CURRENT_TIMESTAMP)", [':company' => $context->companyId]);
            $metrics[] = ['label' => 'Identificadores QR vigentes', 'value' => $activeQr, 'detail' => 'Códigos activos y no vencidos', 'path' => '/modules/m19'];
        }

        if ($context->allows('M20:analytics:read')) {
            $kpis = $this->scalar("SELECT COUNT(*) FROM tbl_16_m20_kpi_definitions WHERE (company_id=:company OR company_id IS NULL) AND status='ACTIVE'", [':company' => $context->companyId]);
            $metrics[] = ['label' => 'Indicadores configurados', 'value' => $kpis, 'detail' => 'Fórmulas disponibles para analizar la empresa', 'path' => '/modules/m20'];
        }

        if ($context->allows('M10:finance:read')) {
            $finance = $this->connection->prepare(
                "SELECT document_type,currency_code,COUNT(*) document_count,COALESCE(SUM(total_minor),0) total_minor
                 FROM tbl_16_m10_financial_documents d WHERE d.company_id=:company AND d.branch_id $scope" . ($branchId > 0 ? ' AND d.branch_id=:selected_branch' : '') . "
                   AND d.status='POSTED'" . ($dateFrom !== null ? ' AND d.document_date>=:date_from' : ($dateTo !== null ? '' : " AND strftime('%Y-%m',d.document_date)=strftime('%Y-%m','now')")) . ($dateTo !== null ? ' AND d.document_date<:date_to' : '') . "
                 GROUP BY document_type,currency_code ORDER BY document_type,currency_code",
            );
            $finance->execute($base + $dateBindings);
            $financeTotals = $finance->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $financeTotals = [];
        }

        if ($context->allows('M06:audit:read')) {
            $activity = $this->connection->prepare(
                "SELECT module_code,action_code,entity_type,entity_id,summary,occurred_at,outcome
                 FROM tbl_16_m6_audit_events e WHERE e.company_id=:company
                   AND (e.branch_id IS NULL OR e.branch_id $scope)" . ($branchId > 0 ? ' AND (e.branch_id IS NULL OR e.branch_id=:selected_branch)' : '') . "
                 ORDER BY e.occurred_at DESC,e.id DESC LIMIT 8",
            );
            $activity->execute($base);
            $recentActivity = $activity->fetchAll(PDO::FETCH_ASSOC);
        }

        $query = trim($query);
        if (preg_match('/^.{0,100}/us', $query, $matched) === 1) {
            $query = $matched[0];
        } else {
            $query = '';
        }
        $searchResults = $query !== '' && strlen($query) >= 2 ? $this->search($context, $query) : [];

        return [
            'company' => $companyRow,
            'branches' => $branches,
            'metrics' => $metrics,
            'alerts' => $alerts,
            'currency_totals' => $currencyTotals,
            'sales_trend' => $salesTrend,
            'branch_performance' => $branchPerformance,
            'finance_totals' => $financeTotals,
            'recent_activity' => $recentActivity,
            'query' => $query,
            'search_results' => $searchResults,
            'has_search' => $query !== '',
            'filters' => ['branch_id' => $branchId, 'date_from' => $dateFrom ?? '', 'date_to' => $dateTo ?? ''],
            'can' => [
                'company' => $context->allows('M01:config:read'),
                'operations' => $context->allows('M02:operations:read'),
                'telemetry' => $context->allows('M03:telemetry:read'),
                'inventory' => $context->allows('M04:inventory:read'),
                'users' => $context->allows('M05:users:read'),
                'audit' => $context->allows('M06:audit:read'),
                'planning' => $context->allows('M07:planning:manage'),
                'maintenance' => $context->allows('M08:maintenance:read'),
                'hseq' => $context->allows('M09:hseq:read'),
                'finance' => $context->allows('M10:finance:read'),
                'purchasing' => $context->allows('M11:purchasing:read'),
                'sales' => $context->allows('M12:crm_sales:read'),
                'iot' => $context->allows('M13:iot:read'),
                'documents' => $context->allows('M14:documents:read'),
                'workflows' => $context->allows('M15:workflows:read'),
                'einvoicing' => $context->allows('M16:einvoicing:read'),
                'reports' => $context->allows('M17:pdf_reports:read'),
                'printing' => $context->allows('M18:printing:read'),
                'qr' => $context->allows('M19:qr_traceability:read'),
                'analytics' => $context->allows('M20:analytics:read'),
            ],
        ];
    }

    /** @return list<array{type:string,label:string,detail:string,path:string}> */
    private function search(CompanyContext $context, string $query): array
    {
        $company = $context->companyId;
        $user = $context->userId;
        $like = '%' . $query . '%';
        $results = [];
        $run = function (string $sql, array $params, string $type, string $path, callable $map) use (&$results): void {
            $statement = $this->connection->prepare($sql);
            $statement->execute($params);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (count($results) >= 30) {
                    return;
                }
                $results[] = $map($row) + ['type' => $type, 'path' => $path];
            }
        };

        if ($context->allows('M04:inventory:read')) {
            $run("SELECT id,sku,product_name,status FROM tbl_16_m4_products WHERE company_id=:company AND (sku LIKE :like_sku OR product_name LIKE :like_name) ORDER BY product_name LIMIT 5",
                [':company'=>$company,':like_sku'=>$like,':like_name'=>$like], 'Producto', '/modules/m4', static fn(array $r):array=>['label'=>$r['product_name'],'detail'=>'Código '.$r['sku'].' · '.$r['status'],'path'=>'/modules/m4?view=relations&product_id='.(int)$r['id']]);
        }
        if ($context->allows('M12:crm_sales:read')) {
            $run("SELECT id,customer_code,display_name,status FROM tbl_16_m12_customers WHERE company_id=:company AND (customer_code LIKE :like_code OR display_name LIKE :like_name OR email LIKE :like_email) ORDER BY display_name LIMIT 5",
                [':company'=>$company,':like_code'=>$like,':like_name'=>$like,':like_email'=>$like], 'Cliente', '/modules/m12', static fn(array $r):array=>['label'=>$r['display_name'],'detail'=>'Código '.$r['customer_code'].' · '.$r['status'],'path'=>'/modules/m12?view=relations&customer_id='.(int)$r['id']]);
            $run("SELECT s.id,s.sale_number,s.occurred_at,s.status,COALESCE(c.display_name,'Consumidor final') customer_name
                 FROM tbl_16_m12_sales s LEFT JOIN tbl_16_m12_customers c ON c.id=s.customer_id AND c.company_id=s.company_id
                 WHERE s.company_id=:company AND s.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
                   AND (s.sale_number LIKE :like_number OR c.display_name LIKE :like_customer) ORDER BY s.occurred_at DESC LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_number'=>$like,':like_customer'=>$like], 'Venta', '/modules/m12', static fn(array $r):array=>['label'=>'Venta '.$r['sale_number'],'detail'=>$r['customer_name'].' · '.$r['occurred_at'].' · '.$r['status'],'path'=>'/modules/m12?entity=m12_sales&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M11:purchasing:read')) {
            $run("SELECT id,supplier_code,supplier_name,status FROM tbl_16_m11_suppliers WHERE company_id=:company AND (supplier_code LIKE :like_code OR supplier_name LIKE :like_name OR tax_id LIKE :like_tax) ORDER BY supplier_name LIMIT 5",
                [':company'=>$company,':like_code'=>$like,':like_name'=>$like,':like_tax'=>$like], 'Proveedor', '/modules/m11', static fn(array $r):array=>['label'=>$r['supplier_name'],'detail'=>'Código '.$r['supplier_code'].' · '.$r['status'],'path'=>'/modules/m11?view=relations&supplier_id='.(int)$r['id']]);
            $run("SELECT po.id,po.order_number,po.order_date,po.status,s.supplier_name FROM tbl_16_m11_purchase_orders po JOIN tbl_16_m11_suppliers s ON s.id=po.supplier_id AND s.company_id=po.company_id WHERE po.company_id=:company AND po.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) AND (po.order_number LIKE :like_number OR s.supplier_name LIKE :like_supplier) ORDER BY po.order_date DESC LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_number'=>$like,':like_supplier'=>$like], 'Orden de compra', '/modules/m11', static fn(array $r):array=>['label'=>'Orden '.$r['order_number'],'detail'=>$r['supplier_name'].' · '.$r['order_date'].' · '.$r['status'],'path'=>'/modules/m11?entity=m11_purchase_orders&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M01:config:read')) {
            $run("SELECT id,branch_code,branch_name,city,status FROM tbl_16_m1_branches WHERE company_id=:company AND id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) AND (branch_code LIKE :like_code OR branch_name LIKE :like_name OR city LIKE :like_city) ORDER BY branch_name LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_code'=>$like,':like_name'=>$like,':like_city'=>$like], 'Sucursal', '/modules/m1', static fn(array $r):array=>['label'=>$r['branch_name'],'detail'=>$r['branch_code'].' · '.(string)$r['city'].' · '.$r['status'],'path'=>'/modules/m1']);
        }
        if ($context->allows('M08:maintenance:read')) {
            $run("SELECT wo.id,wo.work_order_number,wo.status,wo.priority,a.asset_name FROM tbl_16_m8_work_orders wo JOIN tbl_16_m8_assets a ON a.id=wo.asset_id AND a.company_id=wo.company_id WHERE wo.company_id=:company AND wo.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) AND (wo.work_order_number LIKE :like_number OR a.asset_name LIKE :like_asset) ORDER BY wo.created_at DESC LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_number'=>$like,':like_asset'=>$like], 'Orden de mantenimiento', '/modules/m8', static fn(array $r):array=>['label'=>'Orden '.$r['work_order_number'],'detail'=>$r['asset_name'].' · '.$r['priority'].' · '.$r['status'],'path'=>'/modules/m8?entity=m8_work_orders&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M10:finance:read')) {
            $run("SELECT id,document_number,document_type,document_date,status,currency_code,total_minor FROM tbl_16_m10_financial_documents WHERE company_id=:company AND branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) AND (document_number LIKE :like_number OR description LIKE :like_description) ORDER BY document_date DESC LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_number'=>$like,':like_description'=>$like], 'Documento financiero', '/modules/m10', static fn(array $r):array=>['label'=>$r['document_type'].' '.$r['document_number'],'detail'=>$r['document_date'].' · '.$r['currency_code'].' '.number_format(((int)$r['total_minor'])/100,2).' · '.$r['status'],'path'=>'/modules/m10?entity=m10_financial_documents&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M14:documents:read')) {
            $run("SELECT id,document_code,title,status,created_at FROM tbl_16_m14_documents WHERE company_id=:company AND (branch_id IS NULL OR branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))) AND (document_code LIKE :like_code OR title LIKE :like_title OR description LIKE :like_description) ORDER BY created_at DESC LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_code'=>$like,':like_title'=>$like,':like_description'=>$like], 'Documento', '/modules/m14', static fn(array $r):array=>['label'=>$r['title'],'detail'=>$r['document_code'].' · '.$r['created_at'].' · '.$r['status'],'path'=>'/modules/m14?entity=m14_documents&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M13:iot:read')) {
            $run("SELECT id,device_code,device_name,device_type,status,last_seen_at FROM tbl_16_m13_iot_devices WHERE company_id=:company AND branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) AND (device_code LIKE :like_code OR device_name LIKE :like_name OR serial_number LIKE :like_serial) ORDER BY device_name LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_code'=>$like,':like_name'=>$like,':like_serial'=>$like], 'Dispositivo', '/modules/m13', static fn(array $r):array=>['label'=>$r['device_name'],'detail'=>$r['device_code'].' · '.$r['device_type'].' · '.$r['status'],'path'=>'/modules/m13?entity=m13_iot_devices&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M16:einvoicing:read')) {
            $run("SELECT i.id,i.invoice_number,i.issued_at,i.status,i.total_minor,i.currency_code,COALESCE(c.display_name,c.legal_name,'Consumidor final') customer_name FROM tbl_16_m16_electronic_invoices i LEFT JOIN tbl_16_m12_customers c ON c.id=i.customer_id AND c.company_id=i.company_id WHERE i.company_id=:company AND i.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)) AND (i.invoice_number LIKE :like_number OR c.display_name LIKE :like_customer) ORDER BY i.issued_at DESC LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_number'=>$like,':like_customer'=>$like], 'Comprobante electrónico', '/modules/m16', static fn(array $r):array=>['label'=>$r['invoice_number'],'detail'=>$r['customer_name'].' · '.$r['issued_at'].' · '.$r['currency_code'].' '.number_format(((int)$r['total_minor'])/100,2).' · '.$r['status'],'path'=>'/modules/m16?entity=m16_electronic_invoices&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M18:printing:read')) {
            $run("SELECT j.id,j.source_module_code,j.source_entity_id,j.status,j.requested_at,p.printer_name FROM tbl_16_m18_print_jobs j LEFT JOIN tbl_16_m18_thermal_printers p ON p.id=j.printer_id AND p.company_id=j.company_id WHERE j.company_id=:company AND (p.branch_id IS NULL OR p.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))) AND (CAST(j.id AS TEXT) LIKE :like_id OR j.source_entity_id LIKE :like_entity OR p.printer_name LIKE :like_printer) ORDER BY j.requested_at DESC LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_id'=>$like,':like_entity'=>$like,':like_printer'=>$like], 'Trabajo de impresión', '/modules/m18', static fn(array $r):array=>['label'=>'Trabajo #'.$r['id'],'detail'=>$r['source_module_code'].' / '.$r['source_entity_id'].' · '.($r['printer_name']??'Sin impresora').' · '.$r['status'],'path'=>'/modules/m18?entity=m18_print_jobs&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M19:qr_traceability:read')) {
            $run("SELECT id,module_code,entity_type,entity_id,status,created_at FROM tbl_16_m19_qr_identifiers WHERE company_id=:company AND (CAST(id AS TEXT) LIKE :like_id OR module_code LIKE :like_module OR entity_type LIKE :like_type OR CAST(entity_id AS TEXT) LIKE :like_entity) ORDER BY created_at DESC LIMIT 5",
                [':company'=>$company,':like_id'=>$like,':like_module'=>$like,':like_type'=>$like,':like_entity'=>$like], 'Identificador QR', '/modules/m19', static fn(array $r):array=>['label'=>$r['module_code'].' · '.$r['entity_type'].' #'.$r['entity_id'],'detail'=>'Código '.$r['id'].' · '.$r['status'].' · '.$r['created_at'],'path'=>'/modules/m19?entity=m19_qr_identifiers&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M20:analytics:read')) {
            $run("SELECT id,kpi_code,kpi_name,unit_code,status FROM tbl_16_m20_kpi_definitions WHERE (company_id=:company OR company_id IS NULL) AND status='ACTIVE' AND (kpi_code LIKE :like_code OR kpi_name LIKE :like_name) ORDER BY kpi_name LIMIT 5",
                [':company'=>$company,':like_code'=>$like,':like_name'=>$like], 'Indicador empresarial', '/modules/m20', static fn(array $r):array=>['label'=>$r['kpi_name'],'detail'=>$r['kpi_code'].' · '.$r['unit_code'].' · '.$r['status'],'path'=>'/modules/m20?entity=m20_kpi_definitions&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M06:audit:read')) {
            $run("SELECT id,module_code,action_code,entity_type,entity_id,summary,occurred_at FROM tbl_16_m6_audit_events WHERE company_id=:company AND (branch_id IS NULL OR branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))) AND (summary LIKE :like_summary OR entity_type LIKE :like_entity OR entity_id LIKE :like_id) ORDER BY occurred_at DESC LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_summary'=>$like,':like_entity'=>$like,':like_id'=>$like], 'Movimiento auditado', '/modules/m6', static fn(array $r):array=>['label'=>$r['summary'] ?: ($r['entity_type'].' #'.$r['entity_id']),'detail'=>$r['module_code'].' · '.$r['action_code'].' · '.$r['occurred_at'],'path'=>'/modules/m6']);
        }
        if ($context->allows('M02:operations:read')) {
            $run("SELECT i.id,i.instance_code,i.instance_name,i.status,i.priority,i.started_at,d.process_name
                 FROM tbl_16_m2_process_instances i
                 LEFT JOIN tbl_16_m2_process_definitions d ON d.id=i.process_definition_id AND d.company_id=i.company_id
                 WHERE i.company_id=:company AND i.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
                   AND (i.instance_code LIKE :like_code OR i.instance_name LIKE :like_name OR d.process_name LIKE :like_process)
                 ORDER BY i.created_at DESC LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_code'=>$like,':like_name'=>$like,':like_process'=>$like], 'Proceso operativo', '/modules/m2', static fn(array $r):array=>['label'=>$r['instance_name'] ?: $r['instance_code'],'detail'=>($r['process_name'] ?: 'Proceso').' · '.$r['instance_code'].' · '.$r['status'],'path'=>'/modules/m2?entity=process_instances&action=view&id='.(int)$r['id']]);
            $run("SELECT t.id,t.task_code,t.title,t.status,t.priority,t.due_at,i.instance_code
                 FROM tbl_16_m2_process_tasks t JOIN tbl_16_m2_process_instances i ON i.id=t.instance_id AND i.company_id=t.company_id
                 WHERE t.company_id=:company AND i.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
                   AND (t.task_code LIKE :like_code OR t.title LIKE :like_title OR i.instance_code LIKE :like_instance)
                 ORDER BY t.created_at DESC LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_code'=>$like,':like_title'=>$like,':like_instance'=>$like], 'Tarea operativa', '/modules/m2', static fn(array $r):array=>['label'=>$r['title'],'detail'=>$r['task_code'].' · '.$r['instance_code'].' · '.$r['status'],'path'=>'/modules/m2?entity=process_tasks&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M03:telemetry:read')) {
            $run("SELECT id,alert_code,title,severity,status,triggered_at,message FROM tbl_16_m3_monitoring_alerts
                 WHERE company_id=:company AND branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
                   AND (alert_code LIKE :like_code OR title LIKE :like_title OR message LIKE :like_message)
                 ORDER BY triggered_at DESC LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_code'=>$like,':like_title'=>$like,':like_message'=>$like], 'Alerta de supervisión', '/modules/m3', static fn(array $r):array=>['label'=>$r['title'],'detail'=>$r['alert_code'].' · '.$r['severity'].' · '.$r['status'].' · '.$r['triggered_at'],'path'=>'/modules/m3?entity=monitoring_alerts&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M05:users:read')) {
            $run("SELECT u.id,u.username,u.email,u.display_name,u.status,b.branch_name
                 FROM tbl_16_m5_users u LEFT JOIN tbl_16_m1_branches b ON b.id=u.default_branch_id AND b.company_id=u.company_id
                 WHERE u.company_id=:company AND (u.default_branch_id IS NULL OR u.default_branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))
                   AND (u.username LIKE :like_user OR u.email LIKE :like_email OR u.display_name LIKE :like_name)
                 ORDER BY u.display_name COLLATE NOCASE LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_user'=>$like,':like_email'=>$like,':like_name'=>$like], 'Usuario', '/modules/m5', static fn(array $r):array=>['label'=>$r['display_name'],'detail'=>$r['username'].' · '.($r['branch_name'] ?: 'Sin sucursal predeterminada').' · '.$r['status'],'path'=>'/modules/m5?entity=users&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M07:planning:manage')) {
            $run("SELECT s.id,s.schedule_code,s.period_start,s.period_end,s.status,c.calendar_name,sh.shift_name,b.branch_name
                 FROM tbl_16_m7_operational_schedules s JOIN tbl_16_m7_operational_calendars c ON c.id=s.calendar_id AND c.company_id=s.company_id
                 LEFT JOIN tbl_16_m7_operational_shifts sh ON sh.id=s.shift_id AND sh.calendar_id=s.calendar_id
                 JOIN tbl_16_m1_branches b ON b.id=s.branch_id AND b.company_id=s.company_id
                 WHERE s.company_id=:company AND s.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
                   AND (s.schedule_code LIKE :like_code OR c.calendar_name LIKE :like_calendar OR sh.shift_name LIKE :like_shift)
                 ORDER BY s.period_start DESC LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_code'=>$like,':like_calendar'=>$like,':like_shift'=>$like], 'Programación', '/modules/m7', static fn(array $r):array=>['label'=>$r['schedule_code'].' · '.$r['calendar_name'],'detail'=>$r['branch_name'].' · '.($r['shift_name'] ?: 'Sin turno').' · '.$r['period_start'].' a '.$r['period_end'].' · '.$r['status'],'path'=>'/modules/m7?entity=operational_schedules&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M09:hseq:read')) {
            $run("SELECT id,incident_code,incident_type,severity,status,occurred_at,description FROM tbl_16_m9_hseq_incidents
                 WHERE company_id=:company AND branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
                   AND (incident_code LIKE :like_code OR incident_type LIKE :like_type OR description LIKE :like_description)
                 ORDER BY occurred_at DESC LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_code'=>$like,':like_type'=>$like,':like_description'=>$like], 'Incidente HSEQ', '/modules/m9', static fn(array $r):array=>['label'=>$r['incident_code'].' · '.$r['incident_type'],'detail'=>$r['severity'].' · '.$r['status'].' · '.$r['occurred_at'],'path'=>'/modules/m9?entity=m9_hseq_incidents&action=view&id='.(int)$r['id']]);
            $run("SELECT id,inspection_code,inspection_date,status,findings FROM tbl_16_m9_hseq_inspections
                 WHERE company_id=:company AND branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:branch_user AND company_id=:branch_company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))
                   AND (inspection_code LIKE :like_code OR findings LIKE :like_findings)
                 ORDER BY inspection_date DESC LIMIT 5",
                [':company'=>$company,':branch_user'=>$user,':branch_company'=>$company,':like_code'=>$like,':like_findings'=>$like], 'Inspección HSEQ', '/modules/m9', static fn(array $r):array=>['label'=>$r['inspection_code'],'detail'=>$r['inspection_date'].' · '.$r['status'].' · '.($r['findings'] ?: 'Sin hallazgos descritos'),'path'=>'/modules/m9?entity=m9_hseq_inspections&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M15:workflows:read')) {
            $run("SELECT id,workflow_code,workflow_name,status,description FROM tbl_16_m15_workflow_definitions
                 WHERE company_id=:company AND (workflow_code LIKE :like_code OR workflow_name LIKE :like_name OR description LIKE :like_description)
                 ORDER BY workflow_name LIMIT 5",
                [':company'=>$company,':like_code'=>$like,':like_name'=>$like,':like_description'=>$like], 'Flujo de trabajo', '/modules/m15', static fn(array $r):array=>['label'=>$r['workflow_name'],'detail'=>$r['workflow_code'].' · '.$r['status'],'path'=>'/modules/m15?entity=m15_workflow_definitions&action=view&id='.(int)$r['id']]);
            $run("SELECT i.id,i.module_code,i.source_entity_id,i.status,i.started_at,d.workflow_code,d.workflow_name FROM tbl_16_m15_workflow_instances i
                 JOIN tbl_16_m15_workflow_versions v ON v.id=i.workflow_version_id AND v.company_id=i.company_id
                 JOIN tbl_16_m15_workflow_definitions d ON d.id=v.workflow_definition_id AND d.company_id=i.company_id
                 WHERE i.company_id=:company AND (i.module_code LIKE :like_module OR i.source_entity_id LIKE :like_source OR d.workflow_name LIKE :like_name)
                 ORDER BY i.started_at DESC LIMIT 5",
                [':company'=>$company,':like_module'=>$like,':like_source'=>$like,':like_name'=>$like], 'Ejecución de flujo', '/modules/m15', static fn(array $r):array=>['label'=>$r['workflow_name'].' · '.$r['source_entity_id'],'detail'=>$r['module_code'].' · '.$r['status'].' · '.$r['started_at'],'path'=>'/modules/m15?entity=m15_workflow_instances&action=view&id='.(int)$r['id']]);
        }
        if ($context->allows('M17:pdf_reports:read')) {
            $run("SELECT id,report_code,report_name,status,module_code,description FROM tbl_16_m17_report_definitions
                 WHERE company_id=:company AND (report_code LIKE :like_code OR report_name LIKE :like_name OR description LIKE :like_description)
                 ORDER BY report_name LIMIT 5",
                [':company'=>$company,':like_code'=>$like,':like_name'=>$like,':like_description'=>$like], 'Definición de informe', '/modules/m17', static fn(array $r):array=>['label'=>$r['report_name'],'detail'=>$r['report_code'].' · '.$r['module_code'].' · '.$r['status'],'path'=>'/modules/m17?entity=m17_report_definitions&action=view&id='.(int)$r['id']]);
            $run("SELECT l.id,l.status,l.requested_at,l.completed_at,d.report_name FROM tbl_16_m17_pdf_log l
                 LEFT JOIN tbl_16_m17_report_definitions d ON d.id=l.report_definition_id AND d.company_id=l.company_id
                 WHERE l.company_id=:company AND (l.status LIKE :like_status OR d.report_name LIKE :like_report)
                 ORDER BY l.requested_at DESC LIMIT 5",
                [':company'=>$company,':like_status'=>$like,':like_report'=>$like], 'Informe generado', '/modules/m17', static fn(array $r):array=>['label'=>$r['report_name'] ?: 'Informe #'.$r['id'],'detail'=>$r['status'].' · '.$r['requested_at'],'path'=>'/modules/m17']);
        }
        return array_slice($results, 0, 30);
    }

    private function validDate(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') return null;
        $value = trim($value);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format('Y-m-d') !== $value) return null;
        return $value;
    }

    private function scalar(string $sql, array $parameters): int|float
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
        return $statement->fetchColumn() ?: 0;
    }

    private function number(int|float $value): string
    {
        return number_format((float)$value, 3, '.', ',');
    }
}
