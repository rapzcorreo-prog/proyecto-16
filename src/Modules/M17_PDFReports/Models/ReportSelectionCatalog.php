<?php
declare(strict_types=1);

namespace App\Modules\M17_PDFReports\Models;

final class ReportSelectionCatalog
{
    /** @return array<string, array{title:string,description:string}> */
    public static function sections(): array
    {
        return [
            'company' => ['title' => 'Datos generales de la empresa', 'description' => 'Razón social, moneda y configuración principal, sin identificadores fiscales.'],
            'branches' => ['title' => 'Sucursales y sedes', 'description' => 'Nombre, tipo y estado de cada sucursal; sin contactos ni direcciones.'],
            'products' => ['title' => 'Catálogo de productos', 'description' => 'Códigos, nombres, categorías, unidades y estado.'],
            'prices' => ['title' => 'Precios y listas comerciales', 'description' => 'Precios vigentes, moneda y períodos de validez.'],
            'availability' => ['title' => 'Disponibilidad y existencias', 'description' => 'Existencias por producto, almacén, sucursal y ubicación.'],
            'sales' => ['title' => 'Ventas realizadas', 'description' => 'Operaciones de venta, importes, impuestos, descuentos y estado.'],
            'sale_lines' => ['title' => 'Detalle de productos vendidos', 'description' => 'Cantidades, precios, descuentos e importes por línea de venta.'],
            'returns' => ['title' => 'Devoluciones y reembolsos', 'description' => 'Devoluciones registradas y sus importes.'],
            'purchases' => ['title' => 'Órdenes de compra y proveedores', 'description' => 'Proveedores, órdenes, sucursales, moneda y estado.'],
            'purchase_lines' => ['title' => 'Detalle de compras', 'description' => 'Productos, cantidades, costos unitarios y notas de compra.'],
            'inventory_movements' => ['title' => 'Movimientos de inventario', 'description' => 'Entradas, salidas, ajustes, cantidades, almacenes y fechas.'],
            'financial_documents' => ['title' => 'Movimientos y documentos financieros', 'description' => 'Ingresos, egresos, documentos, centros de costo e importes.'],
            'financial_payments' => ['title' => 'Pagos y registros financieros', 'description' => 'Pagos aplicados, fechas, medios y referencias.'],
            'cash_register_movements' => ['title' => 'Movimientos de caja y cobros', 'description' => 'Ingresos, retiros, importes, terminales y referencias de caja.'],
            'hseq_incidents' => ['title' => 'Incidentes y seguridad de la empresa', 'description' => 'Incidentes reportados, gravedad, sucursal, activo relacionado y estado.'],
            'device_events' => ['title' => 'Eventos de equipos conectados', 'description' => 'Eventos registrados por dispositivo, fecha, tipo y gravedad.'],
            'electronic_invoices' => ['title' => 'Comprobantes electrónicos', 'description' => 'Comprobantes emitidos, ventas relacionadas e importes.'],
            'maintenance' => ['title' => 'Activos y mantenimiento', 'description' => 'Activos de la empresa y órdenes de mantenimiento.'],
            'devices' => ['title' => 'Dispositivos y equipos conectados', 'description' => 'Equipos registrados, ubicación, estado y última comunicación.'],
            'audit_events' => ['title' => 'Actividad y movimientos de la empresa', 'description' => 'Fechas, módulos, acciones operativas y resultados; se excluyen eventos de acceso.'],
        ];
    }
}
