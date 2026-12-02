# Inventario final del esquema M12–M20

## Alcance

La migración [`0014_m12_m20_schema.php`](../migrations/0014_m12_m20_schema.php) añade 49 tablas de negocio. Incluyendo las 71 existentes, el objetivo es 120 tablas. El esquema SQL completo es la fuente canónica de columnas, claves, checks, índices y triggers; esta página registra el inventario y las dependencias.

| Módulo | Tablas | Dependencias principales |
|---|---:|---|
| M12 | 13 | M01, M04, M05; clientes/canales antes de POS, sesiones, ventas, líneas y devoluciones |
| M13 | 5 | M01, M04, M08; dispositivos antes de sensores, asignaciones, lecturas y eventos |
| M14 | 2 | documentos M14 existentes, M01 y M05 |
| M15 | 7 | M01 y M05; definiciones → versiones → pasos/instancias → aprobaciones/eventos |
| M16 | 7 | M01, M05 y M12; catálogos antes de facturas, envíos, respuestas y notas |
| M17 | 3 | M01 y M05; definición de reporte → registro PDF → artefacto |
| M18 | 4 | M01 y M05; impresora/plantilla → trabajo → intentos |
| M19 | 3 | M01 y M05; referencia de clave → identificador QR → eventos de validación |
| M20 | 5 | M01, M05 y M17; definiciones KPI → valores, dashboards → widgets y exportaciones |
| **Total** | **49** | **120 tablas de negocio con el esquema previo** |

## Tablas incorporadas

### M12 — CRM, ventas y atención (13)

- `tbl_16_m12_customers`
- `tbl_16_m12_customer_addresses`
- `tbl_16_m12_sales_channels`
- `tbl_16_m12_pos_terminals`
- `tbl_16_m12_cash_register_sessions`
- `tbl_16_m12_cash_register_movements`
- `tbl_16_m12_sales`
- `tbl_16_m12_sale_lines`
- `tbl_16_m12_sale_payments`
- `tbl_16_m12_sales_returns`
- `tbl_16_m12_sales_return_lines`
- `tbl_16_m12_customer_interactions`
- `tbl_16_m12_customer_claims`

### M13 — IoT y asignaciones (5)

- `tbl_16_m13_iot_devices`
- `tbl_16_m13_iot_sensors`
- `rel_16_m13_device_assignments`
- `tbl_16_m13_iot_readings`
- `tbl_16_m13_iot_device_events`

### M14 — Versionado y vínculos de documentos (2)

- `tbl_16_m14_document_versions`
- `rel_16_m14_document_entity_links`

### M15 — Workflows (7)

- `tbl_16_m15_workflow_definitions`
- `tbl_16_m15_workflow_versions`
- `tbl_16_m15_workflow_steps`
- `tbl_16_m15_workflow_instances`
- `tbl_16_m15_workflow_instance_steps`
- `tbl_16_m15_workflow_approvals`
- `tbl_16_m15_workflow_events`

### M16 — Facturación electrónica (7)

- `tbl_16_m16_tax_document_types`
- `tbl_16_m16_tax_rates`
- `tbl_16_m16_electronic_invoices`
- `tbl_16_m16_electronic_invoice_lines`
- `tbl_16_m16_electronic_invoice_submissions`
- `tbl_16_m16_electronic_invoice_responses`
- `tbl_16_m16_credit_debit_notes`

### M17 — Reportes y PDF (3)

- `tbl_16_m17_report_definitions`
- `tbl_16_m17_pdf_log`
- `tbl_16_m17_pdf_artifacts`

### M18 — Impresión (4)

- `tbl_16_m18_thermal_printers`
- `tbl_16_m18_print_templates`
- `tbl_16_m18_print_jobs`
- `tbl_16_m18_print_job_attempts`

### M19 — QR y referencias criptográficas (3)

- `tbl_16_m19_cryptographic_key_references`
- `tbl_16_m19_qr_identifiers`
- `tbl_16_m19_qr_validation_events`

### M20 — KPI, dashboards y exportaciones (5)

- `tbl_16_m20_kpi_definitions`
- `tbl_16_m20_kpi_values`
- `tbl_16_m20_dashboard_definitions`
- `tbl_16_m20_dashboard_widgets`
- `tbl_16_m20_analytics_export_jobs`

## Decisiones técnicas y límites

- Las FKs compuestas incluyen empresa para impedir referencias cruzadas entre tenants cuando el padre es empresarial.
- La migración agrega `ux_m1_document_sequences_id_company` como clave candidata para una FK compuesta; las migraciones 0001–0013 permanecen sin cambios.
- Triggers refuerzan el alcance de empresa de catálogos opcionales y asignaciones M13 a ubicaciones M04.
- Los importes se expresan como enteros en unidades menores. Las cantidades de venta/devolución son texto JSON numérico validado con JSON1.
- No se implementan integraciones de proveedores fiscales, gateways de pago, impresoras de red, KMS/HSM ni almacenamiento cloud. La salida de impresión queda simulada en archivo local.
- Las tablas son el esquema de datos inicial; los servicios transaccionales y políticas operativas de cada módulo requieren implementación funcional posterior.

## Verificación y respaldos

La prueba [`../tests/m12_m20_schema.php`](../tests/m12_m20_schema.php) migra una copia temporal y comprueba tabla total, idempotencia, integridad SQLite, claves foráneas, checksums y aislamiento multiempresa.

Estado operativo verificado el 2026-11-30:

- Migración `0014_m12_m20_schema` aplicada; 14 migraciones registradas.
- 120 tablas de negocio (71 existentes + 49 nuevas).
- `PRAGMA integrity_check`: `ok`; `PRAGMA foreign_key_check`: cero filas.
- Checksums de las 14 migraciones coinciden con sus archivos.
- Respaldo anterior: [`system16-pre-m12-m20-apply-20261130-085605.sqlite`](../var/data/backups/system16-pre-m12-m20-apply-20261130-085605.sqlite). SHA-256: `eef596f10b57977359bb6b7a5b6b00607d162baf8b0176189adb09648447112a`.
- Respaldo posterior: [`system16-post-m12-m20-20261130-085648.sqlite`](../var/data/backups/system16-post-m12-m20-20261130-085648.sqlite). SHA-256: `358cae026229d4dfd850a34dd339825171b3df1bf09084b229cc7fa4af225975`.
- Ambos respaldos se comprobaron con `integrity_check=ok` y `foreign_key_check` vacío.
