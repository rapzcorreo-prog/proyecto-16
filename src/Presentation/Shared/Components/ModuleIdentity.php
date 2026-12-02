<?php
declare(strict_types=1);

namespace App\Presentation\Shared\Components;

final class ModuleIdentity
{
    private const MODULES = [
        'M01' => ['name' => 'Núcleo y configuración', 'area' => 'Gobierno empresarial', 'description' => 'Empresas, sucursales y parámetros centrales.', 'symbol' => '⌂'],
        'M02' => ['name' => 'Operaciones', 'area' => 'Ejecución operativa', 'description' => 'Procesos, actividades y seguimiento del trabajo.', 'symbol' => '↗'],
        'M03' => ['name' => 'Supervisión y monitoreo', 'area' => 'Telemetría', 'description' => 'Lecturas, dispositivos y atención de alertas.', 'symbol' => '∿'],
        'M04' => ['name' => 'Inventario', 'area' => 'Centro de inventarios', 'description' => 'Productos, almacenes, existencias y movimientos.', 'symbol' => '▤'],
        'M05' => ['name' => 'Usuarios y acceso', 'area' => 'Administración de identidad', 'description' => 'Usuarios, roles, permisos y sesiones.', 'symbol' => '♙'],
        'M06' => ['name' => 'Auditoría', 'area' => 'Trazabilidad', 'description' => 'Historial verificable de acciones del sistema.', 'symbol' => '≡'],
        'M07' => ['name' => 'Planificación', 'area' => 'Calendario operativo', 'description' => 'Programaciones, asignaciones y cumplimiento.', 'symbol' => '▦'],
        'M08' => ['name' => 'Mantenimiento', 'area' => 'Gestión de activos', 'description' => 'Equipos, planes preventivos y órdenes de trabajo.', 'symbol' => '⚙'],
        'M09' => ['name' => 'Seguridad y calidad', 'area' => 'HSEQ', 'description' => 'Inspecciones, riesgos, incidentes y acciones.', 'symbol' => '✚'],
        'M10' => ['name' => 'Finanzas operativas', 'area' => 'Control financiero', 'description' => 'Ingresos, egresos, pagos y períodos registrados.', 'symbol' => '¤'],
        'M11' => ['name' => 'Proveedores y compras', 'area' => 'Abastecimiento', 'description' => 'Proveedores, solicitudes, órdenes y recepciones.', 'symbol' => '⇄'],
        'M12' => ['name' => 'CRM y ventas', 'area' => 'Centro comercial', 'description' => 'Clientes, ventas, caja y devoluciones.', 'symbol' => '◉'],
        'M13' => ['name' => 'IoT y dispositivos', 'area' => 'Conectividad', 'description' => 'Dispositivos, sensores y lecturas operativas.', 'symbol' => '⌁'],
        'M14' => ['name' => 'Documentos', 'area' => 'Gestión documental', 'description' => 'Archivos privados, versiones y verificaciones.', 'symbol' => '▧'],
        'M15' => ['name' => 'Flujos de trabajo', 'area' => 'Orquestación de procesos', 'description' => 'Etapas, tareas, aprobaciones e historial.', 'symbol' => '⋈'],
        'M16' => ['name' => 'Facturación electrónica', 'area' => 'Documentos tributarios', 'description' => 'Facturas, líneas, tasas y respuestas registradas.', 'symbol' => '▣'],
        'M17' => ['name' => 'Informes PDF', 'area' => 'Información empresarial', 'description' => 'Selección, generación y consulta de informes.', 'symbol' => '▥'],
        'M18' => ['name' => 'Impresión térmica', 'area' => 'Cola de impresión', 'description' => 'Plantillas, trabajos y estados de impresión.', 'symbol' => '▤'],
        'M19' => ['name' => 'Trazabilidad QR', 'area' => 'Identificación de productos', 'description' => 'Códigos QR, consultas y fichas de trazabilidad.', 'symbol' => '⌗'],
        'M20' => ['name' => 'Analítica', 'area' => 'Inteligencia empresarial', 'description' => 'Indicadores, períodos, tableros y exportaciones.', 'symbol' => '∑'],
    ];

    public static function forPath(?string $path): ?array
    {
        if ($path === null || preg_match('~^/modules/m(20|1[0-9]|[1-9])(?:/|$)~', $path, $matches) !== 1) {
            return null;
        }

        return self::forCode('M' . str_pad($matches[1], 2, '0', STR_PAD_LEFT));
    }

    public static function forCode(string $code): ?array
    {
        if (!isset(self::MODULES[$code])) {
            return null;
        }

        return ['code' => $code, 'slug' => strtolower($code), ...self::MODULES[$code]];
    }
}
