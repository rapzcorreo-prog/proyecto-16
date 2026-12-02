<?php
declare(strict_types=1);

namespace App\Modules\M17_PDFReports\Repositories;

use App\Core\Support\ValidationException;
use PDO;

final readonly class CompanyReportRepository
{
    public function __construct(private PDO $connection) {}

    /**
     * Obtiene únicamente registros de la empresa indicada. Todas las consultas están definidas en código;
     * el usuario solo puede elegir claves incluidas en el catálogo del informe.
     *
     * @return list<array<string,mixed>>
     */
    public function rows(string $section, int $companyId, ?string $from, ?string $to): array
    {
        $queries = $this->queries();
        if (!isset($queries[$section])) {
            throw new ValidationException('La sección solicitada no está disponible para el informe.');
        }
        [$sql, $dateColumn] = $queries[$section];
        // PDO puede rechazar el uso repetido de un mismo parámetro con nombre.
        // Cada referencia a la empresa recibe un identificador propio y el mismo valor autenticado.
        $parameters = [];
        $companyParameterIndex = 0;
        $sql = preg_replace_callback(
            '/:company\\b/',
            static function () use (&$parameters, &$companyParameterIndex, $companyId): string {
                $name = ':company_' . $companyParameterIndex++;
                $parameters[$name] = $companyId;
                return $name;
            },
            $sql,
        ) ?? $sql;
        if ($companyParameterIndex === 0) {
            throw new \LogicException('La consulta del informe no limita los datos por empresa.');
        }
        if ($dateColumn !== null && $from !== null) {
            $sql .= ' AND ' . $dateColumn . ' >= :date_from';
            $parameters[':date_from'] = $from . ' 00:00:00';
        }
        if ($dateColumn !== null && $to !== null) {
            $sql .= ' AND ' . $dateColumn . ' < :date_to';
            $parameters[':date_to'] = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
        }
        $sql .= ' ORDER BY 1';
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, array{0:string,1:?string}> */
    private function queries(): array
    {
        return [
            'company' => [
                'SELECT legal_name AS "Razón social", trade_name AS "Nombre comercial", country_code AS "País", default_currency_code AS "Moneda predeterminada", default_timezone AS "Zona horaria", status AS "Estado", created_at AS "Fecha de registro" FROM tbl_16_m1_companies WHERE id = :company',
                null,
            ],
            'branches' => [
                'SELECT branch_name AS "Sucursal", branch_type AS "Tipo", timezone AS "Zona horaria", status AS "Estado", created_at AS "Fecha de registro" FROM tbl_16_m1_branches WHERE company_id = :company',
                null,
            ],
            'products' => [
                'SELECT p.sku AS "Código de producto", p.product_name AS "Producto", COALESCE(c.category_name, "Sin categoría") AS "Categoría", COALESCE(u.unit_name, u.symbol, "") AS "Unidad base", p.description AS "Descripción", CASE WHEN p.tracks_lot = 1 THEN "Sí" ELSE "No" END AS "Control de lotes", p.status AS "Estado", p.created_at AS "Fecha de registro" FROM tbl_16_m4_products p LEFT JOIN tbl_16_m4_product_categories c ON c.id = p.category_id AND c.company_id = :company LEFT JOIN tbl_16_m4_units_of_measure u ON u.id = p.base_unit_id WHERE p.company_id = :company',
                null,
            ],
            'prices' => [
                'SELECT pl.price_list_code AS "Código de lista", pl.price_list_name AS "Lista de precios", p.sku AS "Código de producto", p.product_name AS "Producto", ROUND(pp.amount_minor / 100.0, 2) AS "Precio", pl.currency_code AS "Moneda", pp.valid_from AS "Vigente desde", pp.valid_to AS "Vigente hasta", pl.status AS "Estado de lista" FROM tbl_16_m4_product_prices pp JOIN tbl_16_m4_price_lists pl ON pl.id = pp.price_list_id AND pl.company_id = :company JOIN tbl_16_m4_products p ON p.id = pp.product_id AND p.company_id = :company WHERE pp.company_id = :company',
                null,
            ],
            'availability' => [
                'SELECT p.sku AS "Código de producto", p.product_name AS "Producto", w.warehouse_name AS "Almacén", b.branch_name AS "Sucursal", COALESCE(l.location_code, "") AS "Ubicación", ib.quantity_on_hand AS "Cantidad disponible", ib.updated_at AS "Última actualización" FROM tbl_16_m4_inventory_balances ib JOIN tbl_16_m4_products p ON p.id = ib.product_id AND p.company_id = :company JOIN tbl_16_m4_warehouses w ON w.id = ib.warehouse_id AND w.company_id = :company LEFT JOIN tbl_16_m1_branches b ON b.id = w.branch_id AND b.company_id = :company LEFT JOIN tbl_16_m4_warehouse_locations l ON l.id = ib.warehouse_location_id AND l.warehouse_id = w.id WHERE ib.company_id = :company',
                null,
            ],
            'sales' => [
                'SELECT s.sale_number AS "Número de venta", s.occurred_at AS "Fecha de venta", COALESCE(c.display_name, "Venta sin cliente") AS "Cliente", COALESCE(b.branch_name, "Sin sucursal") AS "Sucursal", COALESCE(ch.channel_name, "Sin canal") AS "Canal", s.currency_code AS "Moneda", ROUND(s.subtotal_minor / 100.0, 2) AS "Subtotal", ROUND(s.discount_minor / 100.0, 2) AS "Descuento", ROUND(s.tax_minor / 100.0, 2) AS "Impuestos", ROUND(s.total_minor / 100.0, 2) AS "Total", s.status AS "Estado" FROM tbl_16_m12_sales s LEFT JOIN tbl_16_m12_customers c ON c.id = s.customer_id AND c.company_id = :company LEFT JOIN tbl_16_m1_branches b ON b.id = s.branch_id AND b.company_id = :company LEFT JOIN tbl_16_m12_sales_channels ch ON ch.id = s.sales_channel_id AND ch.company_id = :company WHERE s.company_id = :company',
                's.occurred_at',
            ],
            'sale_lines' => [
                'SELECT s.sale_number AS "Número de venta", sl.line_number AS "Línea", p.sku AS "Código de producto", COALESCE(p.product_name, sl.description, "Producto") AS "Producto", sl.quantity AS "Cantidad", ROUND(sl.unit_price_minor / 100.0, 2) AS "Precio unitario", ROUND(sl.discount_minor / 100.0, 2) AS "Descuento", ROUND(sl.tax_minor / 100.0, 2) AS "Impuesto", ROUND(sl.line_total_minor / 100.0, 2) AS "Total de línea" FROM tbl_16_m12_sale_lines sl JOIN tbl_16_m12_sales s ON s.id = sl.sale_id AND s.company_id = :company LEFT JOIN tbl_16_m4_products p ON p.id = sl.product_id AND p.company_id = :company WHERE sl.company_id = :company',
                's.occurred_at',
            ],
            'returns' => [
                'SELECT sr.return_number AS "Número de devolución", s.sale_number AS "Venta relacionada", sr.occurred_at AS "Fecha", sr.reason AS "Motivo", ROUND(sr.total_minor / 100.0, 2) AS "Importe devuelto", sr.status AS "Estado" FROM tbl_16_m12_sales_returns sr JOIN tbl_16_m12_sales s ON s.id = sr.sale_id AND s.company_id = :company WHERE sr.company_id = :company',
                'sr.occurred_at',
            ],
            'purchases' => [
                'SELECT po.order_number AS "Número de orden", po.order_date AS "Fecha de orden", sp.supplier_code AS "Código de proveedor", sp.supplier_name AS "Proveedor", b.branch_name AS "Sucursal", po.currency_code AS "Moneda", po.status AS "Estado", po.notes AS "Observaciones" FROM tbl_16_m11_purchase_orders po LEFT JOIN tbl_16_m11_suppliers sp ON sp.id = po.supplier_id AND sp.company_id = :company LEFT JOIN tbl_16_m1_branches b ON b.id = po.branch_id AND b.company_id = :company WHERE po.company_id = :company',
                'po.order_date',
            ],
            'purchase_lines' => [
                'SELECT po.order_number AS "Número de orden", pol.line_number AS "Línea", p.sku AS "Código de producto", p.product_name AS "Producto", pol.quantity AS "Cantidad", ROUND(pol.unit_price_minor / 100.0, 2) AS "Precio unitario", pol.notes AS "Observaciones" FROM tbl_16_m11_purchase_order_lines pol JOIN tbl_16_m11_purchase_orders po ON po.id = pol.purchase_order_id AND po.company_id = :company LEFT JOIN tbl_16_m4_products p ON p.id = pol.product_id AND p.company_id = :company WHERE pol.company_id = :company',
                'po.order_date',
            ],
            'inventory_movements' => [
                'SELECT m.occurred_at AS "Fecha", m.movement_type AS "Tipo de movimiento", p.sku AS "Código de producto", p.product_name AS "Producto", w.warehouse_name AS "Almacén", m.quantity_delta AS "Variación de cantidad", ROUND(m.unit_cost_minor / 100.0, 2) AS "Costo unitario" FROM tbl_16_m4_inventory_movements m LEFT JOIN tbl_16_m4_products p ON p.id = m.product_id AND p.company_id = :company LEFT JOIN tbl_16_m4_warehouses w ON w.id = m.warehouse_id AND w.company_id = :company WHERE m.company_id = :company',
                'm.occurred_at',
            ],
            'financial_documents' => [
                'SELECT fd.document_number AS "Número de documento", fd.document_type AS "Tipo de documento", fd.document_date AS "Fecha", COALESCE(ec.category_name, "Sin categoría") AS "Categoría", COALESCE(cc.cost_center_name, "Sin centro de costo") AS "Centro de costo", b.branch_name AS "Sucursal", fd.currency_code AS "Moneda", ROUND(fd.total_minor / 100.0, 2) AS "Importe", fd.status AS "Estado", fd.description AS "Descripción" FROM tbl_16_m10_financial_documents fd LEFT JOIN tbl_16_m10_expense_categories ec ON ec.id = fd.expense_category_id AND ec.company_id = :company LEFT JOIN tbl_16_m10_cost_centers cc ON cc.id = fd.cost_center_id AND cc.company_id = :company LEFT JOIN tbl_16_m1_branches b ON b.id = fd.branch_id AND b.company_id = :company WHERE fd.company_id = :company',
                'fd.document_date',
            ],
            'financial_payments' => [
                'SELECT fd.document_number AS "Documento", pr.payment_date AS "Fecha de pago", pr.payment_method AS "Medio de pago", ROUND(pr.amount_minor / 100.0, 2) AS "Importe pagado", pr.reference AS "Referencia", pr.status AS "Estado" FROM tbl_16_m10_financial_payment_records pr JOIN tbl_16_m10_financial_documents fd ON fd.id = pr.financial_document_id AND fd.company_id = :company WHERE pr.company_id = :company',
                'pr.payment_date',
            ],
            'cash_register_movements' => [
                'SELECT m.occurred_at AS "Fecha", m.movement_type AS "Tipo de movimiento", ROUND(m.amount_minor / 100.0, 2) AS "Importe", s.id AS "Sesión de caja", t.terminal_code AS "Código de terminal", m.reference AS "Referencia", m.description AS "Descripción" FROM tbl_16_m12_cash_register_movements m JOIN tbl_16_m12_cash_register_sessions s ON s.id = m.cash_register_session_id AND s.company_id = :company LEFT JOIN tbl_16_m12_pos_terminals t ON t.id = s.pos_terminal_id AND t.company_id = :company WHERE m.company_id = :company',
                'm.occurred_at',
            ],
            'hseq_incidents' => [
                'SELECT i.incident_code AS "Código de incidente", i.incident_type AS "Tipo de incidente", i.severity AS "Gravedad", i.status AS "Estado", i.occurred_at AS "Fecha", b.branch_name AS "Sucursal", a.asset_name AS "Activo relacionado", i.description AS "Descripción" FROM tbl_16_m9_hseq_incidents i LEFT JOIN tbl_16_m1_branches b ON b.id = i.branch_id AND b.company_id = :company LEFT JOIN tbl_16_m8_assets a ON a.id = i.asset_id AND a.company_id = :company WHERE i.company_id = :company',
                'i.occurred_at',
            ],
            'device_events' => [
                'SELECT e.occurred_at AS "Fecha del evento", d.device_code AS "Código de dispositivo", d.device_name AS "Dispositivo", e.event_type AS "Tipo de evento", e.severity AS "Gravedad", e.message AS "Mensaje" FROM tbl_16_m13_iot_device_events e LEFT JOIN tbl_16_m13_iot_devices d ON d.id = e.device_id AND d.company_id = :company WHERE e.company_id = :company',
                'e.occurred_at',
            ],
            'electronic_invoices' => [
                'SELECT ei.invoice_number AS "Número de comprobante", ei.issued_at AS "Fecha de emisión", s.sale_number AS "Venta relacionada", COALESCE(c.display_name, "Cliente no indicado") AS "Cliente", b.branch_name AS "Sucursal", ei.currency_code AS "Moneda", ROUND(ei.subtotal_minor / 100.0, 2) AS "Subtotal", ROUND(ei.tax_minor / 100.0, 2) AS "Impuestos", ROUND(ei.total_minor / 100.0, 2) AS "Total", ei.status AS "Estado" FROM tbl_16_m16_electronic_invoices ei LEFT JOIN tbl_16_m12_sales s ON s.id = ei.sale_id AND s.company_id = :company LEFT JOIN tbl_16_m12_customers c ON c.id = ei.customer_id AND c.company_id = :company LEFT JOIN tbl_16_m1_branches b ON b.id = ei.branch_id AND b.company_id = :company WHERE ei.company_id = :company',
                'ei.issued_at',
            ],
            'maintenance' => [
                'SELECT wo.work_order_number AS "Orden de trabajo", wo.work_type AS "Tipo de trabajo", wo.priority AS "Prioridad", wo.status AS "Estado", a.asset_code AS "Código de activo", a.asset_name AS "Activo", b.branch_name AS "Sucursal", wo.scheduled_at AS "Programado para", wo.started_at AS "Fecha de inicio", wo.completed_at AS "Fecha de finalización", wo.description AS "Descripción" FROM tbl_16_m8_work_orders wo LEFT JOIN tbl_16_m8_assets a ON a.id = wo.asset_id AND a.company_id = :company LEFT JOIN tbl_16_m1_branches b ON b.id = wo.branch_id AND b.company_id = :company WHERE wo.company_id = :company',
                'wo.scheduled_at',
            ],
            'devices' => [
                'SELECT d.device_code AS "Código de dispositivo", d.device_name AS "Dispositivo", d.device_type AS "Tipo", d.manufacturer AS "Fabricante", d.model AS "Modelo", d.serial_number AS "Número de serie", b.branch_name AS "Sucursal", d.status AS "Estado", d.last_seen_at AS "Última comunicación" FROM tbl_16_m13_iot_devices d LEFT JOIN tbl_16_m1_branches b ON b.id = d.branch_id AND b.company_id = :company WHERE d.company_id = :company',
                null,
            ],
            'audit_events' => [
                "SELECT occurred_at AS \"Fecha\", module_code AS \"Modulo\", action_code AS \"Accion\", outcome AS \"Resultado\" FROM tbl_16_m6_audit_events WHERE company_id = :company AND module_code <> 'M05' AND lower(entity_type) NOT IN ('user','users','role','user_session','password_reset_token')",
                'occurred_at',
            ],
        ];
    }
}
