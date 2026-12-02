# Informe funcional M08–M15

Fecha: 30-11-2026. Estado: implementación parcial; no se declara completo el alcance del encargo.

## 1. Estado inicial

Se encontró el esquema empresarial ya aplicado, catálogos JSON basados en tablas reales y controladores genéricos compartidos. M08–M15 tenían servicios mayormente vacíos; no se encontró en M11, M12 y M15 un flujo de negocio suficiente. El esquema verificado está en las migraciones aplicadas y la base de trabajo; no se ejecutaron migraciones ni cambios de esquema.

## 2. Tablas utilizadas

- M08: `tbl_16_m8_assets`, `maintenance_plans`, `maintenance_plan_tasks`, `work_orders`, `work_order_tasks`, `rel_16_m8_work_order_parts`.
- M09: `tbl_16_m9_hseq_checklist_templates`, `checklist_items`, `inspections`, `inspection_results`, `incidents`, `corrective_actions`, `evidence`.
- M10: `tbl_16_m10_cost_centers`, `expense_categories`, `financial_documents`, `financial_document_lines`, `cost_allocations`, `financial_payment_records`.
- M11: proveedores/contactos/productos, solicitudes/líneas, órdenes/líneas y recepciones/líneas (`tbl_16_m11_*`, `rel_16_m11_*`).
- M12: clientes/direcciones/canales/terminales, sesiones y movimientos de caja, ventas/líneas/pagos/devoluciones, interacciones y reclamos (`tbl_16_m12_*`).
- M13: dispositivos, sensores, lecturas, eventos y sus relaciones (`tbl_16_m13_*`).
- M14: documentos, versiones y relaciones polimórficas (`tbl_16_m14_*`).
- M15: definiciones, versiones, pasos, instancias, pasos de ejecución, aprobaciones y eventos (`tbl_16_m15_*`).

Las tablas se conservan. La lista se verificó contra los catálogos y el esquema disponible.

## 3–5. Archivos y arquitectura

Se añadieron catálogos, repositorios, servicios, controladores y rutas por módulo para M08–M15. Se añadieron `TenantEntityService.php` y el soporte de acciones de dominio en `RecordModuleController.php`. Se modificaron `EntityRepository.php`, `EntityService.php`, `Request.php`, `public/index.php`, catálogo M04 y permisos de M05 para aislamiento/refs, archivos HTTP, rutas y lectura/gestión M08–M15. Se añadió `tests/modules_m08_m15.php` y se actualizan los README de módulos.

Servicios principales: `MaintenanceService`, `HSEQService`, `FinanceService`, `PurchasingService`, `CRMSalesService`, `IoTService`, `DocumentsService`, `WorkflowsService`. Los controladores M08–M15 se registran en rutas protegidas por M05 y usan el contexto de tenant.

## 6–9. Funciones e integraciones implementadas

- M08: activos/órdenes/tareas tenant-scoped; transiciones de orden y tareas; bloqueo de cierre con tareas abiertas; consumo de repuesto mediante `InventoryService` M04 y transacción, nunca actualizando saldos directamente.
- M09: CRUD tenant-scoped, transiciones de inspección/incidente/acción correctiva; resultados solo durante inspección en curso; cierre exige resultados requeridos y acciones cerradas.
- M10: centros de costo sin ciclos; documentos borrador y publicación/anulación según flujo disponible; publicación valida conciliación de líneas con el total. La distribución y conciliación de pagos quedan pendientes.
- M11: catálogos, referencias y CRUD tenant-scoped. No está implementado el proceso solicitud→orden→recepción ni la entrada de inventario M04.
- M12: catálogos, referencias y CRUD tenant-scoped. No está implementado el cierre de caja/venta/pago/devolución conectado a M04.
- M13: registro manual de lecturas asociadas a dispositivo/sensor, hash SHA-256 calculado por servicio e historial inmutable. No se requiere hardware.
- M14: carga privada con límites y MIME allowlist, nombre interno opaco, SHA-256, metadatos/versiones y descarga comprobada por tenant/hash. La carga real multipart no tuvo prueba automatizada de extremo a extremo; faltan los enlaces polimórficos completos con validación por servicio permitido.
- M15: versionado de borrador y publicación, motor secuencial determinista TASK/APPROVAL/END, instancias, asignaciones de aprobadores de la empresa, decisión única, cancelación y eventos históricos. No ejecuta código del usuario. CONDITION y NOTIFICATION están rechazados al definir versiones porque aún no tienen runtime.

Validaciones comunes: empresa desde `TenantContext`, referencias por FKs y tenant, sucursal accesible, consultas preparadas; operaciones multi-registro con transacciones. M14 guarda archivos fuera de `public/`.

## 10–11. Rutas y pruebas

Se incorporaron `/modules/m8` … `/modules/m15`; M14 agrega rutas POST de carga y GET de descarga. Las rutas pasan por el router/control de permisos existente.

Se ejecutaron suites sobre copias temporales:

- `tests/run.php`: 26 verificaciones.
- `tests/modules.php`: 317.
- `tests/architecture.php`: 24.
- `tests/public_access_flow.php`: 60.
- `tests/company_onboarding_m05.php`: 20.
- `tests/m05_security.php`: 10.
- `tests/multitenant_m05.php`: 9.
- `tests/migrations_m04_m07.php`: 40.
- `tests/modules_m08_m15.php`: 77.

Todas finalizaron con OK. Se observaron avisos Windows de `unlink/rmdir` al limpiar bases temporales abiertas en `architecture.php`, `multitenant_m05.php` y `migrations_m04_m07.php`; no fallaron las aserciones. La nueva suite prueba M08, M09, M10, M13 y ejecución M15. La verificación CRUD/catalogo cubre los ocho módulos.

## 12–13. Limitaciones y trabajo pendiente

M11 y M12 no satisfacen aún el criterio de módulo operativo integrado; su estado es CRUD guardado con validaciones comunes. M10 no implementa distribución completa ni consultas de pagos. M09 no completa el flujo de evidencias/M14. M14 no tiene relación polimórfica completa de entidades ni prueba multipart real. M15 solo ejecuta TASK, APPROVAL y END de forma secuencial; no implementa condiciones, notificaciones ni integraciones operativas con M08–M12. M08 no tiene programador en segundo plano; vencimientos se consultan manualmente.

Motivo: el esquema no fue alterado y estas funciones requieren lógica adicional y pruebas de integración específicas; no se inventaron columnas, tablas, pasarelas, hardware ni permisos. README conserva estos estados como parciales. El usuario puede hacer la revisión funcional/visual final en el navegador; no se generaron capturas.

## Integridad de la base

No se ejecutaron migraciones, DDL, reinicios ni escrituras en la base operativa. Las pruebas utilizaron copias temporales.

