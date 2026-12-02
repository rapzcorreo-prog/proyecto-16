# Diccionario de datos M12–M20 — implementación 0014

**Estado:** la definición física implementada y autoritativa es [`migrations/0014_m12_m20_schema.php`](../migrations/0014_m12_m20_schema.php). Las fichas heredadas de las secciones 3–5 son el borrador previo y no deben usarse como sustituto del DDL: algunos nombres, nulabilidades y restricciones se resolvieron al cotejar las relaciones y probar el esquema.  
**Alcance:** 49 tablas de negocio solicitadas, sin `tbl_16_m14_documents`, que ya existe.  
**Base de partida:** 71 tablas de negocio y migraciones 0001–0013. La migración 0014 añade las 49 tablas y sus índices, claves foráneas y triggers de tenant.

## 1. Cómo leer este diccionario

Las etiquetas **PROPUESTO** de las secciones 3–5 describen el análisis inicial, no el estado actual. Para el esquema vigente, consultar primero el DDL de 0014 y el inventario final en [`Inventario_Esquema_M12_M20.md`](Inventario_Esquema_M12_M20.md).

En las fichas originales, cada columna, restricción y regla usa una categoría:

- **VERIFICADO**: comprobado en migraciones/DDL existentes o establecido expresamente en el contrato de esta tarea. No implica que una nueva columna esté ya instalada.
- **PROPUESTO**: decisión de diseño de este borrador, pendiente de aprobación.
- **PENDIENTE DE DECISIÓN**: requiere aprobación funcional, de seguridad u otra materia externa al esquema.
- **NO APLICABLE**: el concepto no corresponde al objeto.

El sufijo `[P]` abrevia **PROPUESTO** en las fichas históricas. Las decisiones incorporadas al DDL se resumen en la sección 10 y son verificables en la migración y en `tests/m12_m20_schema.php`.

### Fuentes y límites de verificación

Se inspeccionaron `Auditoria_Discrepancias_M12_M20.md`, las migraciones 0001–0013, el DDL real de las tablas parentales relevantes y los documentos relacionales. La migración 0014 y su prueba temporal son la fuente del estado actual; los nombres de actor se alinearon donde correspondía (`processed_by_user_id`, `handled_by_user_id`, `issued_by_user_id`), y se resolvieron relaciones opcionales de sucursal/dispositivo, iniciador de workflow y definición de reporte.

El PDF `Auditoria_Relaciones_120_Tablas_Sistema16.pdf` fue cotejado en las páginas 9–18 para las relaciones y dependencias de M12–M20. El DDL también fue probado sobre una copia temporal, incluyendo integridad, FKs, idempotencia y aislamiento entre empresas.

La convención `INTEGER PRIMARY KEY` en fichas nuevas se marca propuesta: SQLite permite que sea alias de `rowid`; no se añade `AUTOINCREMENT`. Las cantidades monetarias se proponen como enteros en unidad menor (`*_minor`) siguiendo el precedente M10. No se fijan códigos tributarios, estados normativos, moneda por defecto ni zona horaria para módulos nuevos.

## 2. Convenciones comunes propuestas

1. En una tabla dueña de tenant: `id INTEGER NOT NULL [P]`, `company_id INTEGER NOT NULL [P]`, `UNIQUE(id,company_id) [P]`, FK `company_id → tbl_16_m1_companies(id)` con `RESTRICT/RESTRICT [P]`.
2. En tabla hija multiempresa: conservar `company_id` y apuntar a padres multiempresa con `(parent_id,company_id) → parent(id,company_id)`. No usar FK únicamente por `id` si el padre es tenantado.
3. Las FKs a M05 se componen con `company_id`, excepto entidades globales (M01 module registry, M04 units of measure y catálogo fiscal propuesto global/tenant). Las FK a sucursal usan `(branch_id,company_id)`.
4. En todos los nuevos objetos, `created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP [P]`; `updated_at` se propone solo en registros editables. Eventos, intentos, lecturas y valores históricos son append-only y no llevan `updated_at`.
5. `ON UPDATE RESTRICT ON DELETE RESTRICT [P]` es la política predeterminada; borrado lógico se representa con estado si se aprueba. No proponer cascadas que borren ventas, facturas, auditoría, eventos, archivos o lecturas.
6. Índices en toda FK y para claves de consulta temporal/estado. Índices concretos que dependan de selectividad están propuestos.
7. La igualdad de tenant se declara con FK compuesta cuando el padre ofrece `UNIQUE(id,company_id)`. Las referencias polimórficas no tienen FK a la entidad destino; la aplicación validará módulo, tipo, existencia y tenant.

En las fichas, `NULL`/`NOT NULL` describen la nulabilidad propuesta; `—` significa sin default. Todas las columnas de nueva creación llevan `[P]`, incluso `id` y `company_id`. Por convención de lectura, **toda PK, FK física, UNIQUE, CHECK, índice y política ON DELETE/ON UPDATE descrita en una ficha es [P]**, salvo cuando se marque expresamente **VERIFICADO** o **PENDIENTE DE DECISIÓN**. Una relación contractual verificada puede tener una materialización física aún propuesta.

## 3. Fichas de tablas

### M12 — CRM, ventas y atención a clientes

**Decisión común M12:** los valores de estado y las transiciones de clientes, terminales, sesiones, ventas, pagos, devoluciones y reclamos son **PENDIENTE DE DECISIÓN**. No se fija una máquina de estados tributaria ni de caja. No se borran físicamente operaciones contabilizadas. La precisión de cantidades y el tratamiento de descuentos, impuestos, redondeo y reembolsos también requieren contrato funcional.

#### `tbl_16_m12_customers`
- Propósito: identidad de cliente por empresa. Nombre y propósito: **VERIFICADO** por catálogo/encargo.
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `customer_code TEXT NOT NULL —`; `customer_type TEXT NOT NULL —`; `display_name TEXT NOT NULL —`; `legal_name TEXT NULL —`; `tax_identifier TEXT NULL —`; `email TEXT NULL —`; `phone TEXT NULL —`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- PK propuesta: `id`. FK propuesta: `company_id → M01 companies(id)`. UNIQUE: `(id,company_id)`, `(company_id,customer_code)`; CHECK: ninguno hasta aprobar dominios. Índices: `(company_id,status)`, `(company_id,email)` no único.
- Borrado/actualización: RESTRICT/RESTRICT. Alcance empresa: obligatorio. Tipo de cliente, unicidad de identificador fiscal/correo, consentimiento y estados: **PENDIENTE DE DECISIÓN**. No almacenar datos de pago.

#### `tbl_16_m12_customer_addresses`
- Propósito: direcciones asociadas a cliente. **VERIFICADO** por catálogo/encargo.
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `customer_id INTEGER NOT NULL —`; `address_type TEXT NOT NULL —`; `recipient_name TEXT NULL —`; `address_line1 TEXT NOT NULL —`; `address_line2 TEXT NULL —`; `district TEXT NULL —`; `city TEXT NULL —`; `region TEXT NULL —`; `postal_code TEXT NULL —`; `country_code TEXT NOT NULL —`; `is_default INTEGER NOT NULL 0`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- PK `id`; FK `(customer_id,company_id) → customers(id,company_id)`; UNIQUE `(id,company_id)`; CHECK `is_default IN (0,1)`; índices `(company_id,customer_id)`, `(company_id,customer_id,address_type)`.
- RESTRICT/RESTRICT; tenant tomado del cliente. Máximo una dirección default por tipo requeriría índice parcial y decisión de semántica: **PENDIENTE DE DECISIÓN**.

#### `tbl_16_m12_sales_channels`
- Propósito: catálogo de canales por empresa. **VERIFICADO** por catálogo/encargo.
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `channel_code TEXT NOT NULL —`; `channel_name TEXT NOT NULL —`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- PK `id`; FK company a M01; UNIQUE `(id,company_id)`, `(company_id,channel_code)`; índice `(company_id,status)`; sin CHECK de estado hasta decisión.
- RESTRICT/RESTRICT; empresa obligatoria. Canales base y si un canal es global o empresarial: **PENDIENTE DE DECISIÓN**.

#### `tbl_16_m12_pos_terminals`
- Propósito: terminal POS de sucursal/canal. **VERIFICADO** por encargo.
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `branch_id INTEGER NOT NULL —`; `sales_channel_id INTEGER NOT NULL —`; `terminal_code TEXT NOT NULL —`; `terminal_name TEXT NULL —`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- PK `id`; FKs `(branch_id,company_id) → M01 branches`, `(sales_channel_id,company_id) → sales_channels`; UNIQUE `(id,company_id)`, `(company_id,branch_id,terminal_code)`; índices `(company_id,sales_channel_id)`, `(company_id,status)`.
- RESTRICT/RESTRICT; todos los objetos tenantados comparten empresa. Estado operativo y si una terminal puede servir múltiples canales: **PENDIENTE DE DECISIÓN**.

#### `tbl_16_m12_cash_register_sessions`
- Propósito: sesión de caja por terminal y cajero. **VERIFICADO** por encargo.
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `pos_terminal_id INTEGER NOT NULL —`; `opened_by_user_id INTEGER NOT NULL —`; `closed_by_user_id INTEGER NULL —`; `opened_at TEXT NOT NULL CURRENT_TIMESTAMP`; `closed_at TEXT NULL —`; `opening_amount_minor INTEGER NOT NULL 0`; `counted_amount_minor INTEGER NULL —`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- PK `id`; FKs `(pos_terminal_id,company_id) → pos_terminals`, `(opened_by_user_id,company_id)` y opcional `(closed_by_user_id,company_id) → M05 users`; UNIQUE `(id,company_id)`; CHECK no negativo para montos y coherencia `closed_at` con estado solo tras aprobar estados; índices `(company_id,pos_terminal_id,status)`, `(company_id,opened_at)`.
- RESTRICT/RESTRICT; tenant obligatorio. Exclusión de sesiones simultáneas por terminal, moneda y límites de caja: **PENDIENTE DE DECISIÓN**; un índice parcial requiere estado oficial.

#### `tbl_16_m12_cash_register_movements`
- Propósito: entradas/salidas de efectivo asociadas a sesión y usuario. **VERIFICADO** por encargo.
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `cash_register_session_id INTEGER NOT NULL —`; `recorded_by_user_id INTEGER NOT NULL —`; `movement_type TEXT NOT NULL —`; `amount_minor INTEGER NOT NULL —`; `occurred_at TEXT NOT NULL CURRENT_TIMESTAMP`; `reference TEXT NULL —`; `description TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- PK `id`; FKs compuestas a sesión y M05 user; UNIQUE `(id,company_id)`; CHECK `amount_minor > 0`; índices `(company_id,cash_register_session_id,occurred_at)`, `(company_id,recorded_by_user_id)`.
- RESTRICT/RESTRICT; inmutable una vez contabilizado es **VERIFICADO** por regla del encargo para movimientos de inventario, pero su extensión a caja queda **PENDIENTE DE DECISIÓN**. Tipos entrada/salida y signo: pendiente.

#### `tbl_16_m12_sales`
- Propósito: cabecera de venta tenantada y asociada a contexto POS. **VERIFICADO** por encargo.
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `branch_id INTEGER NOT NULL —`; `customer_id INTEGER NULL —`; `sales_channel_id INTEGER NOT NULL —`; `pos_terminal_id INTEGER NULL —`; `cash_register_session_id INTEGER NULL —`; `cashier_user_id INTEGER NULL —`; `document_sequence_id INTEGER NULL —`; `sale_number TEXT NOT NULL —`; `occurred_at TEXT NOT NULL CURRENT_TIMESTAMP`; `currency_code TEXT NOT NULL —`; `subtotal_minor INTEGER NOT NULL 0`; `discount_minor INTEGER NOT NULL 0`; `tax_minor INTEGER NOT NULL 0`; `total_minor INTEGER NOT NULL 0`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- PK `id`; FKs compuestas a M01 branch, customers, channel, terminal, sesión, M05 user y M01 document_sequences (`id,company_id`, pendiente verificar unique de destino antes de DDL). UNIQUE `(id,company_id)`, `(company_id,sale_number)`; CHECK montos `>=0`, `discount_minor<=subtotal_minor`, `total_minor>=0`; índices por tenant/fecha, branch/fecha, customer/fecha y estado.
- Opcionales: FK compuesta opcional exige ambos componentes nulos o presentes; CHECK **[P]** de paridad. RESTRICT/RESTRICT. Fórmula de total, secuencia, estados y nulabilidades oficiales: **PENDIENTE DE DECISIÓN**. Venta contabilizada inmutable salvo mecanismo de reverso aprobado.

#### `tbl_16_m12_sale_lines`
- Propósito: detalle de productos vendidos. **VERIFICADO** por encargo.
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `sale_id INTEGER NOT NULL —`; `line_number INTEGER NOT NULL —`; `product_id INTEGER NOT NULL —`; `unit_id INTEGER NOT NULL —`; `description TEXT NULL —`; `quantity TEXT NOT NULL —`; `unit_price_minor INTEGER NOT NULL —`; `discount_minor INTEGER NOT NULL 0`; `tax_minor INTEGER NOT NULL 0`; `line_total_minor INTEGER NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- PK `id`; FKs `(sale_id,company_id) → sales`, `(product_id,company_id) → M04 products`, `unit_id → M04 units_of_measure(id)` global; UNIQUE `(id,company_id)`, `(id,sale_id,product_id,company_id)`, `(sale_id,line_number)`; CHECK línea>0, cantidad numérica positiva (validación de decimal SQLite limitada) y montos no negativos; índices por sale/product.
- RESTRICT/RESTRICT. Unidad compatible con producto, escala decimal, precisión y cálculo de impuesto: **PENDIENTE DE DECISIÓN**. `quantity TEXT` es propuesta para no imponer precisión binaria; comparación aritmética exige servicio/decimal canónico.

#### `tbl_16_m12_sale_payments`
- Propósito: pagos aplicados a venta. **VERIFICADO** por encargo.
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `sale_id INTEGER NOT NULL —`; `payment_method TEXT NOT NULL —`; `amount_minor INTEGER NOT NULL —`; `currency_code TEXT NOT NULL —`; `payment_reference TEXT NULL —`; `status TEXT NOT NULL —`; `paid_at TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- PK `id`; FK `(sale_id,company_id) → sales`; UNIQUE `(id,company_id)`; CHECK `amount_minor>0`; índices `(company_id,sale_id,status)`, `(company_id,paid_at)`.
- RESTRICT/RESTRICT; métodos, estados, conciliación y reembolso requieren **PENDIENTE DE DECISIÓN**. No almacenar PAN, CVV ni credenciales del proveedor.

#### `tbl_16_m12_sales_returns`
- Propósito: devolución ligada a venta, sucursal y usuario. **VERIFICADO** por encargo.
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `sale_id INTEGER NOT NULL —`; `branch_id INTEGER NOT NULL —`; `requested_by_user_id INTEGER NOT NULL —`; `return_number TEXT NOT NULL —`; `status TEXT NOT NULL —`; `reason TEXT NULL —`; `occurred_at TEXT NOT NULL CURRENT_TIMESTAMP`; `total_minor INTEGER NOT NULL 0`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- PK `id`; FKs compuestas a sales, M01 branch y M05 user; UNIQUE `(id,company_id)`, `(id,sale_id,company_id)`, `(company_id,return_number)`; CHECK total>=0; índices sale/fecha y branch/status.
- RESTRICT/RESTRICT. Ciclo de autorización, recepción, reembolso y cancelación: **PENDIENTE DE DECISIÓN**.

#### `tbl_16_m12_sales_return_lines`
- Propósito: líneas trazables a línea original y producto. **VERIFICADO** por encargo.
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `sales_return_id INTEGER NOT NULL —`; `sale_id INTEGER NOT NULL —`; `sale_line_id INTEGER NOT NULL —`; `product_id INTEGER NOT NULL —`; `quantity TEXT NOT NULL —`; `refund_amount_minor INTEGER NOT NULL —`; `reason TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- PK `id`; FKs `(sales_return_id,sale_id,company_id) → sales_returns`, `(sale_id,company_id) → sales`, `(sale_line_id,sale_id,product_id,company_id) → sale_lines` (requiere UNIQUE compuestas equivalentes en ambos padres), `(product_id,company_id) → M04 products`; UNIQUE `(id,company_id)`; CHECK refund>=0, cantidad>0; índices por devolución y venta original.
- RESTRICT/RESTRICT. Las claves únicas adicionales prueban que devolución y producto corresponden a la venta y a su línea; son propuestas y se cotejarán con el contrato relacional antes de aprobación.

#### `tbl_16_m12_customer_interactions`
- Propósito: historial de contacto de cliente asociado opcionalmente a sucursal/venta/actor. **VERIFICADO** por encargo.
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `customer_id INTEGER NOT NULL —`; `branch_id INTEGER NULL —`; `sale_id INTEGER NULL —`; `user_id INTEGER NULL —`; `interaction_type TEXT NOT NULL —`; `occurred_at TEXT NOT NULL CURRENT_TIMESTAMP`; `summary TEXT NOT NULL —`; `details TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- PK `id`; FKs compuestas a customers, M01 branches, sales y M05 users; UNIQUE `(id,company_id)`; índices customer/fecha, sale y user/fecha.
- RESTRICT/RESTRICT; las FK compuestas opcionales tienen CHECK de componentes todo-nulo/todos-informados. Retención y tratamiento de datos personales: **PENDIENTE DE DECISIÓN**.

#### `tbl_16_m12_customer_claims`
- Propósito: reclamación de cliente relacionada opcionalmente a sucursal/venta/usuario. **VERIFICADO** por encargo.
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `customer_id INTEGER NOT NULL —`; `branch_id INTEGER NULL —`; `sale_id INTEGER NULL —`; `assigned_user_id INTEGER NULL —`; `claim_number TEXT NOT NULL —`; `subject TEXT NOT NULL —`; `description TEXT NOT NULL —`; `status TEXT NOT NULL —`; `opened_at TEXT NOT NULL CURRENT_TIMESTAMP`; `closed_at TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- PK `id`; FKs compuestas a customers, branches, sales, users; UNIQUE `(id,company_id)`, `(company_id,claim_number)`; índices status/fecha, customer y asignado.
- RESTRICT/RESTRICT. Estados, SLA, consentimiento, plazos y retención: **PENDIENTE DE DECISIÓN**.

### M13 — IoT, sensores y dispositivos

**Decisiones M13:** almacenamiento numérico, lista de magnitudes/unidades, timestamp UTC, precisión, frecuencia, retención/particionado y política de anonimización: **PENDIENTE DE DECISIÓN**. Timestamp ISO-8601 UTC TEXT y medición `value_text` se ofrecen como propuesta portable; no se presupone retención ilimitada.

#### `tbl_16_m13_iot_devices`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `branch_id INTEGER NOT NULL —`; `asset_id INTEGER NULL —`; `device_code TEXT NOT NULL —`; `device_name TEXT NULL —`; `device_type TEXT NOT NULL —`; `manufacturer TEXT NULL —`; `model TEXT NULL —`; `serial_number TEXT NULL —`; `status TEXT NOT NULL —`; `last_seen_at TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- Propósito/relaciones **VERIFICADO** por encargo: empresa/sucursal y asociación opcional M08 asset. PK `id`; FKs company, `(branch_id,company_id)`, `(asset_id,company_id) → M08 assets`; UNIQUE `(id,company_id)`, `(company_id,device_code)`; índices branch/status y asset. RESTRICT/RESTRICT. Protocolo/credenciales externas y estados: **PENDIENTE**; secretos fuera de SQLite.

#### `tbl_16_m13_iot_sensors`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `device_id INTEGER NOT NULL —`; `unit_id INTEGER NULL —`; `sensor_code TEXT NOT NULL —`; `sensor_type TEXT NOT NULL —`; `measurement_code TEXT NOT NULL —`; `unit_symbol TEXT NULL —`; `precision_scale INTEGER NULL —`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- Propósito/relaciones **VERIFICADO**: dispositivo requerido, unidad M04 opcional. PK `id`; FK `(device_id,company_id) → devices`, `unit_id → M04 units`; UNIQUE `(id,company_id)`, `(id,device_id)`, `(company_id,device_id,sensor_code)`; CHECK scale>=0; índices device/status y measurement. RESTRICT/RESTRICT. Catálogo de medidas/unidades y calibración: **PENDIENTE**.

#### `rel_16_m13_device_assignments`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `device_id INTEGER NOT NULL —`; `asset_id INTEGER NULL —`; `branch_id INTEGER NULL —`; `warehouse_location_id INTEGER NULL —`; `valid_from TEXT NOT NULL CURRENT_TIMESTAMP`; `valid_to TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- Propósito **VERIFICADO**: asignación a exactamente un destino entre activo/sucursal/ubicación (R05 en el encargo). PK `id`; FK `(device_id,company_id) → devices`, `(asset_id,company_id) → M08 assets`, `(branch_id,company_id) → M01 branches`; `warehouse_location_id → M04 warehouse_locations(id)` solo garantiza existencia, no tenant; validar almacén→empresa en servicio/trigger aprobado. UNIQUE `(id,company_id)`; CHECK XOR: `((asset_id IS NOT NULL)+(branch_id IS NOT NULL)+(warehouse_location_id IS NOT NULL))=1`; CHECK `valid_to IS NULL OR valid_to>valid_from`; índices device/validity, asset, branch, location.
- RESTRICT/RESTRICT. Exclusividad temporal y asociación tenant de ubicaciones: **PENDIENTE DE DECISIÓN**; la FK de ubicación sola no prueba tenant.

#### `tbl_16_m13_iot_readings`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `device_id INTEGER NOT NULL —`; `sensor_id INTEGER NOT NULL —`; `observed_at TEXT NOT NULL —`; `received_at TEXT NOT NULL CURRENT_TIMESTAMP`; `value_text TEXT NOT NULL —`; `quality_code TEXT NULL —`; `raw_payload_hash TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- Propósito **VERIFICADO**: lectura vinculada a sensor y dispositivo correspondiente. FKs `(device_id,company_id) → devices`, `(sensor_id,device_id) → sensors` (requiere UNIQUE sensor `(id,device_id)`, propuesto en la ficha de sensores); UNIQUE `(id,company_id)`; CHECK hash SHA-256 64 hex si se usa; índices `(company_id,sensor_id,observed_at)`, `(company_id,device_id,observed_at)`. RESTRICT/RESTRICT.
- Retención, deduplicación y si `value_text` se sustituye por un tipo numérico escalado: **PENDIENTE DE DECISIÓN**.

#### `tbl_16_m13_iot_device_events`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `device_id INTEGER NOT NULL —`; `event_type TEXT NOT NULL —`; `occurred_at TEXT NOT NULL —`; `received_at TEXT NOT NULL CURRENT_TIMESTAMP`; `severity TEXT NULL —`; `message TEXT NULL —`; `payload_json TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- Propósito/relación device **VERIFICADO**. FK `(device_id,company_id) → devices`; UNIQUE `(id,company_id)`; CHECK JSON válido si `payload_json` contiene JSON (requiere SQLite JSON1); índice device/occurred_at y tipo/fecha. RESTRICT/RESTRICT. Catálogo de evento y límites payload: **PENDIENTE**.

### M14 — Gestión documental

#### `tbl_16_m14_document_versions`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `document_id INTEGER NOT NULL —`; `version_number INTEGER NOT NULL —`; `file_name TEXT NULL —`; `mime_type TEXT NULL —`; `file_size_bytes INTEGER NULL —`; `storage_uri TEXT NOT NULL —`; `checksum_sha256 TEXT NOT NULL —`; `created_by_user_id INTEGER NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `change_note TEXT NULL —`.
- Propósito y parent document existente **VERIFICADO**. FK `(document_id,company_id) → tbl_16_m14_documents(id,company_id)` y opcional `(created_by_user_id,company_id) → M05 users`; UNIQUE `(id,company_id)`, `(document_id,version_number)`; CHECK version>0, bytes>=0, hash 64 hexadecimal; índices document/version y tenant/date.
- RESTRICT/RESTRICT. Almacenamiento externo, inmutabilidad, retención y si metadatos actuales del documento duplican versión: **PENDIENTE DE DECISIÓN**. No guardar binarios por defecto.

#### `rel_16_m14_document_entity_links`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `document_id INTEGER NOT NULL —`; `module_code TEXT NOT NULL —`; `entity_type TEXT NOT NULL —`; `entity_id INTEGER NOT NULL —`; `relationship_code TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- Propósito **VERIFICADO**: enlace documental polimórfico y module code a M01 registry. FK `(document_id,company_id) → documents`, `module_code → M01 module_registry(module_code)`; UNIQUE `(document_id,module_code,entity_type,entity_id,relationship_code)` propuesta; índices tenant/module/entity y documento.
- RESTRICT/RESTRICT para FKs físicas. No FK a `entity_id`. Catálogo entity_type y validación módulo activo/existencia/tenant: **PENDIENTE DE DECISIÓN** y futura validación de aplicación.

### M15 — Automatización de workflows

**Decisión M15:** contrato de lenguaje/forma de condiciones y payload, reglas de concurrencia, retención de eventos, timeout y semántica de reintentos: **PENDIENTE DE DECISIÓN**. Campos JSON se proponen como TEXT con `json_valid` solo si se confirma soporte JSON1 en el SQLite distribuido.

#### `tbl_16_m15_workflow_definitions`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `workflow_code TEXT NOT NULL —`; `workflow_name TEXT NOT NULL —`; `description TEXT NULL —`; `status TEXT NOT NULL —`; `created_by_user_id INTEGER NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FK company M01; creador `(created_by_user_id,company_id) → M05 users`; UNIQUE `(id,company_id)`, `(company_id,workflow_code)`; índices tenant/status. RESTRICT/RESTRICT. Estados y activación: pendiente.

#### `tbl_16_m15_workflow_versions`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `workflow_definition_id INTEGER NOT NULL —`; `version_number INTEGER NOT NULL —`; `status TEXT NOT NULL —`; `definition_json TEXT NOT NULL —`; `published_at TEXT NULL —`; `created_by_user_id INTEGER NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FK `(workflow_definition_id,company_id) → definitions`, creador M05; UNIQUE `(id,company_id)`, `(workflow_definition_id,version_number)`; CHECK version>0; índice definition/status. RESTRICT/RESTRICT. Publicación inmutable/versionado y formato JSON: **PENDIENTE**.

#### `tbl_16_m15_workflow_steps`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `workflow_version_id INTEGER NOT NULL —`; `step_code TEXT NOT NULL —`; `step_name TEXT NOT NULL —`; `step_order INTEGER NOT NULL —`; `step_type TEXT NOT NULL —`; `configuration_json TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FK `(workflow_version_id,company_id) → versions`; UNIQUE `(id,workflow_version_id)`, `(workflow_version_id,step_code)`, `(workflow_version_id,step_order)`; CHECK order>0; index version/order. RESTRICT/RESTRICT. Tipos de paso y validador JSON: **PENDIENTE**.

#### `tbl_16_m15_workflow_instances`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `workflow_version_id INTEGER NOT NULL —`; `started_by_user_id INTEGER NOT NULL —`; `source_module_code TEXT NULL —`; `source_entity_id INTEGER NULL —`; `status TEXT NOT NULL —`; `started_at TEXT NOT NULL CURRENT_TIMESTAMP`; `completed_at TEXT NULL —`; `context_json TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FK version+tenant, starter M05; optional module_code M01 registry; `source_entity_id` polimórfico sin FK. UNIQUE `(id,company_id)`; CHECK source module/entity both null or both present; indexes version/status, module/entity, started_at. RESTRICT/RESTRICT. Cierre/errores/compensación: **PENDIENTE**.

#### `tbl_16_m15_workflow_instance_steps`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `workflow_instance_id INTEGER NOT NULL —`; `workflow_version_id INTEGER NOT NULL —`; `workflow_step_id INTEGER NOT NULL —`; `status TEXT NOT NULL —`; `entered_at TEXT NULL —`; `completed_at TEXT NULL —`; `result_json TEXT NULL —`; `attempt_count INTEGER NOT NULL 0`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FKs `(workflow_instance_id,company_id) → instances`, `(workflow_version_id,company_id) → versions`, `(workflow_step_id,workflow_version_id) → steps`; UNIQUE `(id,company_id)`, `(id,workflow_instance_id,company_id)`, `(workflow_instance_id,workflow_step_id)`; CHECK attempts>=0; indexes instance/status. RESTRICT/RESTRICT. Las claves compuestas propuestas prueban que el paso corresponde a la versión y a la instancia; confirmar que se conserva esta redundancia de FK.

#### `tbl_16_m15_workflow_approvals`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `workflow_instance_step_id INTEGER NOT NULL —`; `approver_user_id INTEGER NOT NULL —`; `decision TEXT NOT NULL —`; `comment TEXT NULL —`; `decided_at TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FK step `(id,company_id)` y usuario `(id,company_id)`; UNIQUE `(id,company_id)`; UNIQUE step/user propuesto para aprobación única; index tenant/approver/date. RESTRICT/RESTRICT. Aprobación por grupo, delegación y valores de decisión: **PENDIENTE**.

#### `tbl_16_m15_workflow_events`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `workflow_instance_id INTEGER NOT NULL —`; `workflow_instance_step_id INTEGER NULL —`; `actor_user_id INTEGER NULL —`; `event_type TEXT NOT NULL —`; `event_at TEXT NOT NULL CURRENT_TIMESTAMP`; `event_payload_json TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FKs tenant compuestas a instance y actor; usar FK `(workflow_instance_step_id,workflow_instance_id,company_id)` a una clave única equivalente de instance_steps para probar que el paso pertenece a la instancia del evento. UNIQUE `(id,company_id)`; índices instance/event_at, step/event_at, actor/event_at. RESTRICT/RESTRICT. Retención y catálogo de eventos: **PENDIENTE**.

### M16 — Facturación electrónica e impuestos

**Decisiones M16:** país, jurisdicción, autoridad normativa, versión, proveedor, firma, numeración fiscal, tipos de documento, reglas de tasa y estados de transmisión son **PENDIENTE DE DECISIÓN**. No declarar cumplimiento tributario. El catálogo de tipos fiscales se plantea con alcance global o por empresa; no se define precedencia ni catálogo inicial. Secretos/certificados fuera de SQLite.

#### `tbl_16_m16_tax_document_types`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NULL —`; `country_code TEXT NOT NULL —`; `document_type_code TEXT NOT NULL —`; `document_type_name TEXT NOT NULL —`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FK opcional company→M01; UNIQUE `(id,company_id)` no vale para company NULL en clave FK estándar; si requiere FK tenant se necesita `scope_key` normalizado o separación global/tenant. Propuesta UNIQUE parcial `(country_code,document_type_code) WHERE company_id IS NULL` y `(company_id,country_code,document_type_code) WHERE company_id IS NOT NULL`; índice company/status. RESTRICT/RESTRICT. Alcance y códigos: pendiente.

#### `tbl_16_m16_tax_rates`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NULL —`; `country_code TEXT NOT NULL —`; `tax_code TEXT NOT NULL —`; `tax_name TEXT NOT NULL —`; `rate_basis_points INTEGER NOT NULL —`; `valid_from TEXT NOT NULL —`; `valid_to TEXT NULL —`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- UNIQUE parcial de código global/empresa como anterior; CHECK rate>=0 y `valid_to IS NULL OR valid_to>valid_from`; índices país/código/vigencia y empresa. FK company opcional M01. RESTRICT/RESTRICT.
- Evitar solapamiento de vigencias no es una restricción CHECK fila-local; requiere trigger o validación transaccional. Política y escala/tasa compuesta/exenta: **PENDIENTE**.

#### `tbl_16_m16_electronic_invoices`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `branch_id INTEGER NOT NULL —`; `sale_id INTEGER NULL —`; `customer_id INTEGER NULL —`; `tax_document_type_id INTEGER NOT NULL —`; `document_sequence_id INTEGER NOT NULL —`; `created_by_user_id INTEGER NULL —`; `invoice_number TEXT NOT NULL —`; `issued_at TEXT NOT NULL —`; `currency_code TEXT NOT NULL —`; `subtotal_minor INTEGER NOT NULL 0`; `tax_minor INTEGER NOT NULL 0`; `total_minor INTEGER NOT NULL 0`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FKs branch, sale, customer, type (alcance global/empresa por resolver), sequence y creator. UNIQUE `(id,company_id)`, `(company_id,invoice_number)`; CHECK importes no negativos; indexes sale, branch/date, status. RESTRICT/RESTRICT.
- Composición exacta de tipo global/tenant y FK a secuencia requieren ajuste de clave padre; nulabilidad/estado tributario **PENDIENTE**.

#### `tbl_16_m16_electronic_invoice_lines`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `electronic_invoice_id INTEGER NOT NULL —`; `line_number INTEGER NOT NULL —`; `sale_id INTEGER NULL —`; `sale_line_id INTEGER NULL —`; `product_id INTEGER NULL —`; `tax_rate_id INTEGER NULL —`; `description TEXT NOT NULL —`; `quantity TEXT NOT NULL —`; `unit_amount_minor INTEGER NOT NULL —`; `tax_amount_minor INTEGER NOT NULL 0`; `line_total_minor INTEGER NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FKs invoice, optional sale/product/tax; línea de venta con pareja `(sale_line_id,sale_id)` para garantizar pertenencia; UNIQUE `(id,company_id)`, `(electronic_invoice_id,line_number)`; CHECK line>0, cantidades positivas y montos >=0; indexes FK. RESTRICT/RESTRICT. Datos exigidos por jurisdicción pendiente.

#### `tbl_16_m16_electronic_invoice_submissions`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `electronic_invoice_id INTEGER NOT NULL —`; `provider_code TEXT NOT NULL —`; `submission_number INTEGER NOT NULL —`; `status TEXT NOT NULL —`; `submitted_at TEXT NULL —`; `external_reference TEXT NULL —`; `request_hash_sha256 TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FK invoice; UNIQUE `(id,company_id)`, `(electronic_invoice_id,submission_number)`; CHECK number>0 y hash; indexes status/date, invoice. RESTRICT/RESTRICT. Proveedor y estados: **PENDIENTE**; payload sensible y credenciales no se guardan aquí.

#### `tbl_16_m16_electronic_invoice_responses`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `submission_id INTEGER NOT NULL —`; `response_code TEXT NULL —`; `response_status TEXT NOT NULL —`; `received_at TEXT NOT NULL CURRENT_TIMESTAMP`; `message TEXT NULL —`; `response_hash_sha256 TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FK `(submission_id,company_id) → submissions`; UNIQUE `(id,company_id)`; CHECK hash; índice submission/received. RESTRICT/RESTRICT. Respuesta raw, firma, retención y cardinalidad (una/muchas respuestas): **PENDIENTE**.

#### `tbl_16_m16_credit_debit_notes`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `original_invoice_id INTEGER NOT NULL —`; `related_invoice_id INTEGER NULL —`; `tax_document_type_id INTEGER NOT NULL —`; `document_sequence_id INTEGER NOT NULL —`; `note_number TEXT NOT NULL —`; `note_kind TEXT NOT NULL —`; `reason_code TEXT NOT NULL —`; `reason_text TEXT NULL —`; `issued_at TEXT NOT NULL —`; `amount_minor INTEGER NOT NULL —`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FKs compuestas a invoices original/related, tax type y sequence; UNIQUE `(id,company_id)`, `(company_id,note_number)`; CHECK amount>=0; índice original/status. RESTRICT/RESTRICT. Si nota referencia factura externa o debe haber líneas propias: **PENDIENTE**.

### M17 — Reportes PDF

**Decisión M17:** backend de almacenamiento, URI permitidos, expiración y política de acceso/retención son **PENDIENTE DE DECISIÓN**. El archivo binario se recomienda fuera de SQLite.

#### `tbl_16_m17_report_definitions`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NULL —`; `module_code TEXT NULL —`; `report_code TEXT NOT NULL —`; `report_name TEXT NOT NULL —`; `description TEXT NULL —`; `definition_version INTEGER NOT NULL 1`; `definition_json TEXT NOT NULL —`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FK `module_code → M01 module_registry`; company opcional. UNIQUE `(id,company_id)` no es clave estable con NULL; resolver global/empresa con scope key o claves parciales. UNIQUE parcial global y `(company_id,report_code)` tenant; CHECK version>0; índices module/status. RESTRICT/RESTRICT. Definición JSON y ejecutabilidad segura pendientes.

#### `tbl_16_m17_pdf_log`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `report_definition_id INTEGER NULL —`; `branch_id INTEGER NULL —`; `requested_by_user_id INTEGER NOT NULL —`; `status TEXT NOT NULL —`; `requested_at TEXT NOT NULL CURRENT_TIMESTAMP`; `started_at TEXT NULL —`; `completed_at TEXT NULL —`; `error_code TEXT NULL —`; `parameters_json TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FKs report definition (scope pendiente), branch y M05 user; UNIQUE `(id,company_id)`; índices tenant/requested_at, report/status, user/date. RESTRICT/RESTRICT. Error detail no debe filtrar datos sensibles; estados/reintentos pendientes.

#### `tbl_16_m17_pdf_artifacts`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `pdf_log_id INTEGER NOT NULL —`; `storage_uri TEXT NOT NULL —`; `file_name TEXT NOT NULL —`; `mime_type TEXT NOT NULL 'application/pdf'`; `file_size_bytes INTEGER NOT NULL —`; `checksum_sha256 TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `expires_at TEXT NULL —`.
- FK `(pdf_log_id,company_id) → pdf_log`; UNIQUE `(id,company_id)`; CHECK bytes>=0, hash de 64 hex, mime exacto propuesto; índices log, tenant/date, expires. RESTRICT/RESTRICT. El hash verifica identidad, no autenticidad; almacenamiento inmutable/versionado y retención pendientes.

### M18 — Impresión térmica ESC/POS

**Decisión M18:** transporte, red/USB, secretos de conexión, perfiles ESC/POS y códigos de estado del fabricante requieren aprobación. No guardar credenciales de impresora en SQLite.

#### `tbl_16_m18_thermal_printers`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `branch_id INTEGER NOT NULL —`; `printer_code TEXT NOT NULL —`; `printer_name TEXT NOT NULL —`; `connection_type TEXT NOT NULL —`; `connection_uri TEXT NOT NULL —`; `escpos_profile TEXT NULL —`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FK branch/company; UNIQUE `(id,company_id)`, `(company_id,branch_id,printer_code)`; index branch/status. RESTRICT/RESTRICT. Connection URI debe excluir secreto; cifrado/secret manager y URI schema allowlist pendientes.

#### `tbl_16_m18_print_templates`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NULL —`; `module_code TEXT NULL —`; `template_code TEXT NOT NULL —`; `template_name TEXT NOT NULL —`; `template_version INTEGER NOT NULL 1`; `content_format TEXT NOT NULL —`; `template_body TEXT NOT NULL —`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FK module_code registry; scope global/tenant con índices parciales, no FK dinámica. UNIQUE `(id,company_id)` se debe resolver para globales antes de usarla desde trabajos. CHECK version>0; index module/status. RESTRICT/RESTRICT. Contenido ejecutable/inyección y formatos permitidos pendientes.

#### `tbl_16_m18_print_jobs`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `printer_id INTEGER NOT NULL —`; `template_id INTEGER NULL —`; `requested_by_user_id INTEGER NOT NULL —`; `source_module_code TEXT NULL —`; `source_entity_id INTEGER NULL —`; `status TEXT NOT NULL —`; `copies INTEGER NOT NULL 1`; `payload_hash_sha256 TEXT NULL —`; `requested_at TEXT NOT NULL CURRENT_TIMESTAMP`; `completed_at TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FKs printer, template scope a resolver, M05 user y module registry; source entity polimórfica. CHECK copies>0 y módulo/entity pareados; UNIQUE `(id,company_id)`; índices printer/status/date, source, requester/date. RESTRICT/RESTRICT. Payload sensible, reintentos y estados pendientes.

#### `tbl_16_m18_print_job_attempts`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `print_job_id INTEGER NOT NULL —`; `attempt_number INTEGER NOT NULL —`; `started_at TEXT NOT NULL CURRENT_TIMESTAMP`; `finished_at TEXT NULL —`; `status TEXT NOT NULL —`; `printer_response_code TEXT NULL —`; `error_summary TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FK `(print_job_id,company_id) → print_jobs`; UNIQUE `(id,company_id)`, `(print_job_id,attempt_number)`; CHECK number>0; index job/status. RESTRICT/RESTRICT. Historial append-only; texto de error debe evitar secretos.

### M19 — QR y trazabilidad criptográfica

**Decisión M19:** algoritmos, longitud/aleatoriedad, expiración, revocación, claves permitidas y mecanismo de firma requieren revisión de seguridad. Guardar referencias/identificadores y ubicación de secreto externo únicamente, nunca secretos ni material privado en SQLite.

#### `tbl_16_m19_cryptographic_key_references`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NULL —`; `key_reference_code TEXT NOT NULL —`; `provider_code TEXT NOT NULL —`; `external_key_uri TEXT NOT NULL —`; `algorithm_code TEXT NOT NULL —`; `key_purpose TEXT NOT NULL —`; `status TEXT NOT NULL —`; `valid_from TEXT NULL —`; `valid_to TEXT NULL —`; `created_by_user_id INTEGER NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FKs company opcional M01 y creador M05 compuesto si tenantado (global requiere creador nullable o scope distinto). UNIQUE parcial global/tenant para código; CHECK vigencia; índices provider/status, company. RESTRICT/RESTRICT. URI referencia recurso; no incluir key bytes, private key, certificate private key, password ni token. Política de rotación/revocación y owner global: **PENDIENTE**.

#### `tbl_16_m19_qr_identifiers`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `module_code TEXT NOT NULL —`; `entity_type TEXT NOT NULL —`; `entity_id INTEGER NOT NULL —`; `key_reference_id INTEGER NULL —`; `qr_token_hash TEXT NOT NULL —`; `created_by_user_id INTEGER NULL —`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `expires_at TEXT NULL —`; `revoked_at TEXT NULL —`.
- FKs company, `module_code → module_registry`, key reference scope (resolver global/tenant), user. No FK a destino polimórfico. UNIQUE `(id,company_id)`, `(company_id,qr_token_hash)`; CHECK vencimiento>creación; indexes module/entity, status/expiry, key. RESTRICT/RESTRICT. Guardar hash del token, no necesariamente token QR; política criptográfica pendiente.

#### `tbl_16_m19_qr_validation_events`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `qr_identifier_id INTEGER NOT NULL —`; `validated_by_user_id INTEGER NULL —`; `validation_result TEXT NOT NULL —`; `reason_code TEXT NULL —`; `validated_at TEXT NOT NULL CURRENT_TIMESTAMP`; `source_ip_hash TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FKs `(qr_identifier_id,company_id) → qr_identifiers`, user M05 optional; UNIQUE `(id,company_id)`; indexes identifier/date, tenant/result/date. RESTRICT/RESTRICT. IP raw no guardar por defecto; retención y anonimización pendientes.

### M20 — Analytics, KPI y dashboards

**Decisión M20:** las fórmulas, origen SQL/API, granularidad, periodicidad, calendario/fuso horario, dimensiones y método de recálculo son **PENDIENTE DE DECISIÓN**. No permitir SQL arbitrario almacenado como fórmula ejecutable sin contrato de seguridad. Versión inmutable de definición se propone explícitamente.

#### `tbl_16_m20_kpi_definitions`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NULL —`; `source_module_code TEXT NOT NULL —`; `kpi_code TEXT NOT NULL —`; `kpi_name TEXT NOT NULL —`; `description TEXT NULL —`; `unit_code TEXT NOT NULL —`; `periodicity_code TEXT NOT NULL —`; `formula_version INTEGER NOT NULL 1`; `formula_spec TEXT NOT NULL —`; `status TEXT NOT NULL —`; `created_by_user_id INTEGER NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FK module registry, company opcional, creator tenant-aware a resolver. UNIQUE scope parcial; CHECK version>0; indexes module/status, company/code. RESTRICT/RESTRICT. Fórmula y catálogo de unidades/periodicidad pendientes.

#### `tbl_16_m20_kpi_values`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `kpi_definition_id INTEGER NOT NULL —`; `definition_version INTEGER NOT NULL —`; `branch_id INTEGER NULL —`; `period_start TEXT NOT NULL —`; `period_end TEXT NOT NULL —`; `dimension_key TEXT NOT NULL '{}'`; `value_numeric TEXT NULL —`; `value_text TEXT NULL —`; `calculated_at TEXT NOT NULL CURRENT_TIMESTAMP`; `source_watermark TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FKs KPI (requiere scope tenant/global), branch/company; UNIQUE `(id,company_id)`, `(kpi_definition_id,definition_version,branch_id,period_start,dimension_key)` propuesta, con NULL branch duplicable: preferir `scope_branch_id INTEGER NOT NULL` normalizado a 0 requiere evitar ID sentinel; diseño pendiente. CHECK end>start y exactamente un value; índices KPI/period, tenant/branch/period. RESTRICT/RESTRICT.
- Tipo numérico y regla de valores nulos/dimensión/versionado: **PENDIENTE**. No asumir que valor numérico almacena precisión exacta en REAL.

#### `tbl_16_m20_dashboard_definitions`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `dashboard_code TEXT NOT NULL —`; `dashboard_name TEXT NOT NULL —`; `owner_user_id INTEGER NOT NULL —`; `visibility TEXT NOT NULL —`; `configuration_json TEXT NULL —`; `status TEXT NOT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FKs company y owner `(id,company_id) → M05 users`; UNIQUE `(id,company_id)`, `(company_id,dashboard_code)`; índices owner/status. RESTRICT/RESTRICT. Compartición y controles de acceso requieren aprobación.

#### `tbl_16_m20_dashboard_widgets`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `dashboard_id INTEGER NOT NULL —`; `kpi_definition_id INTEGER NOT NULL —`; `widget_code TEXT NOT NULL —`; `widget_type TEXT NOT NULL —`; `position_x INTEGER NOT NULL 0`; `position_y INTEGER NOT NULL 0`; `width INTEGER NOT NULL 1`; `height INTEGER NOT NULL 1`; `configuration_json TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`; `updated_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FKs `(dashboard_id,company_id) → dashboards`; KPI global/tenant scope a resolver; UNIQUE `(id,company_id)`, `(dashboard_id,widget_code)`; CHECK x/y>=0,width/height>0; indexes dashboard/position y/x y KPI. RESTRICT/RESTRICT. Alcance KPI compatible con dashboard y tipos de widget pendientes.

#### `tbl_16_m20_analytics_export_jobs`
- Columnas **[P]**: `id INTEGER NOT NULL —`; `company_id INTEGER NOT NULL —`; `requested_by_user_id INTEGER NOT NULL —`; `dashboard_id INTEGER NULL —`; `report_log_id INTEGER NULL —`; `export_format TEXT NOT NULL —`; `status TEXT NOT NULL —`; `requested_at TEXT NOT NULL CURRENT_TIMESTAMP`; `completed_at TEXT NULL —`; `artifact_uri TEXT NULL —`; `created_at TEXT NOT NULL CURRENT_TIMESTAMP`.
- FKs user M05, dashboard M20, report generation M17 PDF log; UNIQUE `(id,company_id)`; CHECK dashboard/report al menos uno presente (propuesta que permite ambos; cardinalidad debe decidirse); índices requester/date, status/date, dashboard. RESTRICT/RESTRICT. Formatos, expiración y posible duplicidad con artifacts M17 pendientes.

## 4. Confrontación relacional y comprobación de padres

Las relaciones parentales descritas en el encargo se mapearon a columnas existentes con PRAGMA `table_info`/`foreign_key_list` y DDL de migración. La clave referenciada requiere índice UNIQUE/PK exacto en SQLite. Estado:

| Referencia | Estado del padre observado | Tratamiento propuesto |
|---|---|---|
| M01 companies | `id` PK | FK simple de tenant; VERIFIED como destino. |
| M01 branches | clave `id`, clave única compuesta `(id,company_id)` | FK compuesta tenant. |
| M01 module_registry | `module_code` PK | FK física solo al módulo; entidad destino polimórfica sin FK. |
| M01 document_sequences | `id`, `company_id`; debe confirmarse índice UNIQUE `(id,company_id)` antes de DDL | No crear FK compuesta hasta confirmar índice exacto. |
| M04 products | `id`, `company_id`, clave compuesta única observada | FK compuesta para venta/línea. |
| M04 units_of_measure | `id` PK, catálogo global sin company_id | FK simple global; compatibilidad dimensional a nivel aplicación. |
| M04 warehouse_locations | `id` PK, sin `company_id`; el tenant se obtiene por warehouse | FK por id solo no aísla tenant. Requiere incorporar warehouse_id y validar asociación o agregar mecanismo aprobado. |
| M05 users | `id`, `company_id`, clave compuesta única observada | FK compuesta a usuario tenantado. |
| M08 assets | `id`, `company_id`, clave compuesta única observada | FK compuesta tenant. |
| M12 sale_lines | no existe | Para devoluciones, asegurar referencia a línea dentro de venta con una clave única compuesta explícita. |
| M14 documents | `id`, `company_id`, clave compuesta observada | FK compuesta para versiones/enlaces. |
| M17 pdf_log | no existe | `pdf_artifacts` y exports apuntarán a `(id,company_id)` propuesto. |

**Hallazgos de consistencia a resolver antes del DDL:** (1) Opcionales compuestos exigen CHECK de paridad de nulos. (2) M04 warehouse location no posee tenant propio, así que FK a su ID no demuestra aislamiento. (3) Las tablas scope global/tenant no pueden usar sin más `UNIQUE(id,company_id)` como destino si `company_id` es NULL: SQLite permite varias filas con NULL y las FKs compuestas con NULL no verifican tenant. Adoptar scope-key no nulo o rediseñar relaciones. (4) Para devolución→línea original se requiere clave que incorpore venta y línea, o trigger validado; dos FKs independientes no aseguran que coincida el mismo sale_id. (5) Para workflow instance-step, guardar versión en la tabla hija permite FK compuesta que prueba pertenencia a la misma versión. (6) Para M20 valores, unicidad con branch opcional requiere normalización o índices parciales por ámbito; UNIQUE con NULL no evita duplicados. (7) El solapamiento de tasas vigentes necesita trigger/servicio transaccional; un CHECK no puede comparar otras filas.

## 5. Matriz de trazabilidad de las 49 tablas

`P` = campos/restricciones en estado **PROPUESTO**; `PD` = decisión pendiente. Las FKs a padres que existen se contrastaron contra sus columnas reales; las FKs entre tablas nuevas son contratos propuestos y aún necesitan cotejo con páginas 8–18 del PDF.

| Tabla oficial | Columnas propuestas | PK | FKs principales | UNIQUE / CHECK | Dependencias | PD principal |
|---|---|---|---|---|---|---|
| `tbl_16_m12_customers` | id, company_id, code, type, names, tax id, contacts, status, timestamps | id | M01 company | tenant/code | M01 | tipo, privacidad, estados |
| `tbl_16_m12_customer_addresses` | id, company, customer, address, default, timestamps | id | M12 customer | default bool | customers | address types/default |
| `tbl_16_m12_sales_channels` | id, company, code/name/status, timestamps | id | M01 company | tenant/code | M01 | catálogo/globalidad |
| `tbl_16_m12_pos_terminals` | id, company, branch, channel, code/name/status, timestamps | id | M01 branch; M12 channel | tenant/code | M01, channels | terminal multi-channel |
| `tbl_16_m12_cash_register_sessions` | id, tenant, terminal, open/close users/times, amounts/status | id | terminal; M05 users | amount>=0 | POS, M05 | estados, exclusión sesión |
| `tbl_16_m12_cash_register_movements` | id, tenant, session/user, type, amount/time/reference | id | session; M05 | amount>0 | session, M05 | signo, estados, inmutabilidad |
| `tbl_16_m12_sales` | id, tenant, branch/customer/channel/POS/session/cashier/sequence, number, amounts, state | id | M01, M05, M12 | tenant/number, amounts | M01, M05, M12 | nulabilidades, lifecycle, totals |
| `tbl_16_m12_sale_lines` | id, tenant, sale/product/unit, line, quantity/prices/tax | id | sale; M04 product/unit | sale/line, amounts | sale, M04 | precisión, tax, quantity |
| `tbl_16_m12_sale_payments` | id, tenant, sale, method, amount/currency/state/time | id | sale | amount>0 | sale | payment methods/refund |
| `tbl_16_m12_sales_returns` | id, tenant, sale/branch/user, number/state/reason/amount | id | sale, M01, M05 | tenant/number | sales | authorization/refund state |
| `tbl_16_m12_sales_return_lines` | id, tenant, return/sale/sale line/product, qty/refund | id | return, sale, sale line, M04 | amount/qty | returns, lines, M04 | enforce line belongs to sale |
| `tbl_16_m12_customer_interactions` | id, tenant, customer, optional branch/sale/user, type/time/text | id | customer, M01, sales, M05 | optional FK parity | M12, M01, M05 | retention/privacy |
| `tbl_16_m12_customer_claims` | id, tenant, customer, optional branch/sale/assignee, number/state/text/time | id | customer, M01, M12, M05 | tenant/claim no. | M12, M01, M05 | statuses, SLA/retention |
| `tbl_16_m13_iot_devices` | id, tenant, branch/optional asset, code/type/model/status/seen | id | M01 branch; M08 asset | tenant/code | M01, M08 | protocol, secrets, lifecycle |
| `tbl_16_m13_iot_sensors` | id, tenant, device, optional unit, code/type/measure/precision | id | M13 device; M04 unit | device/code | M13, M04 | measurement catalogue |
| `rel_16_m13_device_assignments` | id, tenant, device, asset/branch/location, validity | id | device, M08, M01, M04 location | exact-one XOR; validity | M13, M08, M01, M04 | location tenant, overlap |
| `tbl_16_m13_iot_readings` | id, tenant, device/sensor, observed/received, value/quality/hash | id | M13 device/sensor | time indexes | M13 | value type, retention |
| `tbl_16_m13_iot_device_events` | id, tenant, device/type/time/severity/payload | id | M13 device | JSON/hash checks | M13 | event catalogue/retention |
| `tbl_16_m14_document_versions` | id, tenant, document/version, file metadata, URI/hash/user/time | id | M14 document; M05 | document/version, hash | M14, M05 | storage/version immutability |
| `rel_16_m14_document_entity_links` | id, tenant, document/module/entity type+id/relation | id | M14 document; M01 module | link uniqueness | M14, M01 | allowed entity types |
| `tbl_16_m15_workflow_definitions` | id, tenant, code/name/status/creator/timestamps | id | M01, M05 | tenant/code | M01, M05 | states |
| `tbl_16_m15_workflow_versions` | id, tenant, definition/version/status/spec/publisher | id | definitions; M05 | definition/version | M15, M05 | version immutability/spec format |
| `tbl_16_m15_workflow_steps` | id, tenant, version/code/name/order/type/config | id | versions | version/code & order | M15 | step types/config |
| `tbl_16_m15_workflow_instances` | id, tenant, version/starter/source module+entity/state/times/context | id | version; M05; M01 module | source parity | M15, M05, M01 | lifecycle, source allowlist |
| `tbl_16_m15_workflow_instance_steps` | id, tenant, instance/version/step/state/times/result/retries | id | instance; step/version | per-instance step | M15 | version FK, retry states |
| `tbl_16_m15_workflow_approvals` | id, tenant, instance step/approver/decision/comment/time | id | instance step; M05 | optional unique approver | M15, M05 | quorum/delegation/decision |
| `tbl_16_m15_workflow_events` | id, tenant, instance/optional step/actor/type/time/payload | id | M15 instance/step; M05 | event indexes | M15, M05 | retention/event types |
| `tbl_16_m16_tax_document_types` | id, optional tenant, country/code/name/status | id | M01 optional | scoped partial unique | M01 | jurisdiction/catalog scope |
| `tbl_16_m16_tax_rates` | id, optional tenant, country/code/name/rate/validity/status | id | M01 optional | scope/code, date checks | M01 | tax rules/overlap |
| `tbl_16_m16_electronic_invoices` | id, tenant, branch/sale/customer/type/sequence/user/number/totals/status | id | M01, M12, M05, M16 | tenant/number, amounts | M01, M12, M16 | country/provider/state |
| `tbl_16_m16_electronic_invoice_lines` | id, tenant, invoice, optional sale line/product/tax, quantity/amounts | id | M16, M12, M04 | invoice/line, amounts | M16, M12, M04 | line linkage/tax jurisdiction |
| `tbl_16_m16_electronic_invoice_submissions` | id, tenant, invoice/provider/attempt/state/reference/hash/time | id | M16 invoice | invoice/attempt | M16 | provider/state/retries |
| `tbl_16_m16_electronic_invoice_responses` | id, tenant, submission/code/state/time/message/hash | id | submission | hash/index | M16 | cardinality/raw retention |
| `tbl_16_m16_credit_debit_notes` | id, tenant, original/related invoice/type/sequence/no/reason/amount/state | id | M16 invoices/type/sequence | tenant/number | M16 | mandatory lines/external reference |
| `tbl_16_m17_report_definitions` | id, optional tenant, module, code/name/version/spec/status | id | M01 module; optional M01 company | scoped partial unique | M01 | definition/scope/JSON safety |
| `tbl_16_m17_pdf_log` | id, tenant, report/branch/requester/state/times/params | id | report; M01; M05 | indexes | M17, M01, M05 | report scope/error retention |
| `tbl_16_m17_pdf_artifacts` | id, tenant, log/URI/file/MIME/bytes/SHA/time/expiry | id | M17 pdf_log | SHA/MIME/size checks | M17 | object storage/retention |
| `tbl_16_m18_thermal_printers` | id, tenant, branch/code/name/connection/profile/state | id | M01 branch | tenant/code | M01 | transport/secrets |
| `tbl_16_m18_print_templates` | id, optional tenant, module/code/version/format/body/status | id | M01 module | scoped partial unique | M01 | format/security/scope |
| `tbl_16_m18_print_jobs` | id, tenant, printer/template/requester/source polymorphic/state/copies/hash/times | id | M18 printer/template; M05; M01 module | source parity/copies | M18, M05, M01 | status/retry/payload privacy |
| `tbl_16_m18_print_job_attempts` | id, tenant, job/attempt/times/state/response/error | id | M18 job | job/attempt, attempt>0 | M18 | printer status/error retention |
| `tbl_16_m19_qr_identifiers` | id, tenant, module/entity/key/hash/creator/status/expiry/revocation | id | M01, M19 key, M05 | tenant/token hash | M01, M05, M19 | token crypto/expiry/rotation |
| `tbl_16_m19_qr_validation_events` | id, tenant, QR/user/result/reason/time/IP hash | id | QR; M05 | indexes | M19, M05 | result/retention/IP policy |
| `tbl_16_m19_cryptographic_key_references` | id, optional tenant, code/provider/external URI/algorithm/purpose/status/validity/user | id | M01, M05 optional | scoped unique | M01, M05 | KMS/rotation/ownership |
| `tbl_16_m20_kpi_definitions` | id, optional tenant, source module/code/name/unit/period/formula version/spec/status/creator | id | M01, M05 | scoped unique/version | M01, M05 | formula/unit/period/source |
| `tbl_16_m20_kpi_values` | id, tenant, KPI/version/branch/period/dimension/value/calculated/watermark | id | KPI; M01 branch | scope-period uniqueness | M20, M01 | numeric type/null scope/recalc |
| `tbl_16_m20_dashboard_definitions` | id, tenant, code/name/owner/visibility/config/status | id | M01, M05 | tenant/code | M01, M05 | sharing/access |
| `tbl_16_m20_dashboard_widgets` | id, tenant, dashboard/KPI/code/type/position/size/config | id | dashboard/KPI | dashboard/code, positive size | M20 | KPI scope/widget types |
| `tbl_16_m20_analytics_export_jobs` | id, tenant, requester/dashboard/report/format/status/times/artifact URI | id | M05, M20 dashboard, M17 log | dashboard/report presence | M05, M17, M20 | format/retention/which parent |

## 6. Decisiones funcionales pendientes de módulos

| Tema | Módulo/tablas | Riesgo si no se decide | Decisión necesaria antes del DDL |
|---|---|---|---|
| Sales/customer lifecycle and estados | M12 customers, sessions, sales, payments, returns, claims | CHECKs incompatibles con operaciones y registros cerrados | Enumerar estados/transiciones, cancelación y reapertura permitida. |
| Totals, units and precision | M12 sale/return lines, sales | Errores de redondeo o importes no conciliables | Moneda menor, precisión quantity, fórmula de impuestos/descuento, precio inclusivo/exclusivo. |
| Optional POS/customer/sale roles | M12 sales/interactions/claims | Nulabilidad contradictoria con canales de venta | Matriz canal × sucursal × cliente × terminal × caja × cajero. |
| Tenant of M04 warehouse location | M13 assignments | FK existente por id puede enlazar ubicación de otra empresa | Incorporar warehouse_id y validación/triggers o modificar modelo padre en migración aparte. |
| Sensor value/time/retention | M13 readings/events | almacenamiento incorrecto y crecimiento ilimitado | Tipos medibles/escala/unidad, UTC, dedupe, retención y agregación. |
| Document version/storage | M14 versions/links | integridad/retención huérfana o URI insegura | Backend, versionado, hash, tamaño, retention, tipos polimórficos permitidos. |
| Workflow definition format/lifecycle | M15 todas | especificación ejecutable ambigua o inconsistente | DSL, inmutabilidad de publicación, estados, reintentos, timeouts, aprobación. |
| Tax jurisdiction and provider | M16 todas | falsa conformidad o campos fiscales incorrectos | País, ley/versión/autoridad, proveedor, catálogo, firma, estados y secuencia. |
| Global vs tenant catalog key | M16 tax catalogs, M17 reports, M18 templates, M19 keys, M20 KPIs | NULL en clave compuesta permite omitir validación de tenant | Clave scope no nula o clave física alternativa; escoger un patrón uniforme. |
| Rate validity overlap | M16 tax_rates | tasas ambiguas simultáneas | Si solapamiento prohibido, trigger/servicio transaccional y zona/fecha efectiva. |
| PDF storage/integrity | M17 artifacts | URI no confiable, hash sin bytes verificables, archivo perdido | Almacenamiento, acceso, expiración, MIME, generación y plan de integridad. |
| Printer transport and secret | M18 printers | credenciales o acceso arbitrario expuesto | Tipos de conexión permitidos y gestor externo de credenciales. |
| Cryptographic policy | M19 all | QR falsificable, clave sin ciclo de vida seguro | KMS/HSM, algoritmos, expiración, firma, revocación, rotation y logging. |
| KPI formula/period/dimensions | M20 all | resultados no repetibles ni comparables | Fórmula DSL, versión, periodo UTC, unidad, dimensiones, watermark y recálculo. |
| Shared dashboard/report access | M17/M20 | exposición entre tenant/usuarios | Modelo de propietario, visibilidad, ACL y export access. |
| SQLite feature floor | JSON CHECK/indexes/triggers | migraciones no portables en builds viejas | Versión mínima SQLite real de distribución y JSON1 habilitado. |
| Soft vs physical delete | todos | huérfanos o pérdida de evidencia | Confirmar RESTRICT/RESTRICT y lifecycle lógico por entidad. |

## 7. Dependencias de esquema implementadas

El orden lógico de dependencias guía la implementación. Los bloques se desplegaron juntos en la migración atómica 0014; la lista de tablas concretas está en el inventario final.

| Orden | Módulo | Tablas | Dependencias |
|---:|---|---:|---|
| 1 | M12 | 13 | M01, M04, M05; las ventas/pagos/devoluciones requieren crear primero customers/channels/POS/sessions/sales/lines. |
| 2 | M13 | 5 | M01, M04, M08 y padres device/sensor dentro de M13. |
| 3 | M14 | 2 | `tbl_16_m14_documents` existente, M01 module registry, M05. |
| 4 | M15 | 7 | M01 module registry, M05 y jerarquía definition→version→step→instance→instance-step/approval/event. |
| 5 | M16 | 7 | M01, M05, M12 y catálogos fiscales M16; facturas antes de submissions/responses/notes. |
| 6 | M17 | 3 | M01/M05; report definition→log→artifact. |
| 7 | M18 | 4 | M01/M05; printer/template→job→attempt. |
| 8 | M19 | 3 | M01/M05; key reference antes QR identifier y validation events. |
| 9 | M20 | 5 | M01/M05/M17; KPI definition→values y dashboard→widgets; export job al final. |

## 8. Decisiones de implementación y límites funcionales

- El DDL usa claves foráneas compuestas por empresa cuando el padre es tenantado. Las relaciones polimórficas no verifican entidad destino con FK.
- M01 document sequences tiene una clave candidata compuesta adicional para permitir la referencia desde el modelo de ventas sin editar migraciones anteriores.
- Las ubicaciones de almacén M04 no contienen `company_id`; triggers en 0014 validan que una asignación M13 a ubicación corresponda al tenant del dispositivo.
- Devoluciones referencian su venta y línea original con claves compuestas; los valores KPI también verifican que definición y valor pertenezcan a la misma empresa.
- Dinero se representa en unidades menores enteras. Las cantidades se almacenan como texto JSON numérico y se validan con JSON1.
- Las definiciones fiscales y de workflow son estructuras de datos; no implementan envío a autoridades/proveedores, firma tributaria, ejecución remota ni almacenamiento cloud.
- Impresión queda limitada a `SIMULATED_FILE`; no se abre conexión de red. Referencias criptográficas no contienen claves privadas ni secretos.
- Los estados y validaciones actuales son un esquema técnico inicial; no constituyen una certificación fiscal, contable o normativa. La evolución funcional y las reglas de negocio deben añadirse en servicios/migraciones posteriores.
- No se utiliza `DROP TABLE`, no se deshabilitan FKs y no se modifican las migraciones 0001–0013.

## 9. Verificación

La prueba [`tests/m12_m20_schema.php`](../tests/m12_m20_schema.php) ejecuta 0014 en una copia temporal, confirma exactamente las 49 tablas nuevas y 120 totales, re-ejecución sin cambios, `integrity_check`, `foreign_key_check`, checksums de migraciones previas y rechazos de referencias cruzadas entre empresas. Para el estado de aplicación y los SHA-256 de los respaldos, consultar [`Inventario_Esquema_M12_M20.md`](Inventario_Esquema_M12_M20.md).
