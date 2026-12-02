# Auditoría previa de M12–M20 y matriz de discrepancias

> Este documento conserva el diagnóstico previo a la implementación. Su estado de base y las discrepancias pendientes están superados por la migración 0014. Consultar el [inventario y verificación final](Inventario_Esquema_M12_M20.md) para el estado vigente.

Fecha de auditoría: 2026-11-30

## Estado de la base operativa

- Archivo: `var/data/system16.sqlite`.
- Tablas de negocio existentes: 71; registro técnico `schema_migrations`: 1.
- Migraciones registradas: 13 (`0001`–`0013`); los 13 checksums registrados coinciden con los archivos versionados.
- `PRAGMA integrity_check`: `ok`.
- `PRAGMA foreign_key_check`: cero filas.
- Las nueve tablas reportadas de M11 existen. `tbl_16_m14_documents` existe.
- Ninguna de las 49 tablas enumeradas abajo existe todavía.
- Copia previa consistente: `var/data/backups/system16-pre-m12-m20-20261130.sqlite`.
- SHA-256 de la copia: `eef596f10b57977359bb6b7a5b6b00607d162baf8b0176189adb09648447112a`.

El estado observado cuadra aritméticamente con el objetivo de 120 tablas de negocio (71 + 49), antes de crear las tablas pendientes. No se cambió la base operativa.

## Matriz de discrepancias

La auditoría de relaciones especifica entidades y vínculos, pero no constituye por sí sola el diccionario de columnas. Se elaboró [`Diccionario_Datos_M12_M20_PROPUESTO.md`](Diccionario_Datos_M12_M20_PROPUESTO.md) con una propuesta por tabla, matriz de trazabilidad, decisiones pendientes, dependencias y riesgos. Es una propuesta revisable, no un contrato aprobado ni DDL canónico. El cotejo independiente de las páginas 8–18 del PDF queda pendiente porque no fue posible extraer su contenido de forma fiable en el entorno.

| Módulo | Tabla pendiente | Información que falta para emitir DDL canónico |
|---|---|---|
| M12 | `tbl_16_m12_customers` | Propuesta en diccionario; aprobar columnas, tipos, nulabilidad, defaults y restricciones. |
| M12 | `tbl_16_m12_customer_addresses` | Propuesta en diccionario; aprobar columnas, tipos, nulabilidad, defaults y restricciones. |
| M12 | `tbl_16_m12_sales_channels` | Propuesta en diccionario; aprobar columnas, tipos, nulabilidad, defaults y restricciones. |
| M12 | `tbl_16_m12_pos_terminals` | Propuesta en diccionario; aprobar columnas, tipos, nulabilidad, defaults y restricciones. |
| M12 | `tbl_16_m12_cash_register_sessions` | Propuesta en diccionario; aprobar columnas, tipos, nulabilidad, defaults y restricciones. |
| M12 | `tbl_16_m12_cash_register_movements` | Propuesta en diccionario; aprobar columnas, tipos, nulabilidad, defaults y restricciones. |
| M12 | `tbl_16_m12_sales` | Propuesta en diccionario; decidir estados, nulabilidades, secuencia y cálculo monetario. |
| M12 | `tbl_16_m12_sale_lines` | Propuesta en diccionario; decidir precisión, unidades, descuentos e impuestos. |
| M12 | `tbl_16_m12_sale_payments` | Propuesta en diccionario; aprobar métodos, estados, reembolsos y protección de datos. |
| M12 | `tbl_16_m12_sales_returns` | Propuesta en diccionario; decidir autorización, lifecycle y reembolso. |
| M12 | `tbl_16_m12_sales_return_lines` | Propuesta en diccionario; resolver FK que garantice que línea pertenece a venta original. |
| M12 | `tbl_16_m12_customer_interactions` | Propuesta en diccionario; decidir privacidad y retención. |
| M12 | `tbl_16_m12_customer_claims` | Propuesta en diccionario; decidir estados, SLA y retención. |
| M13 | `tbl_16_m13_iot_devices` | Propuesta en diccionario; aprobar lifecycle y protocolo, mantener secretos externos. |
| M13 | `tbl_16_m13_iot_sensors` | Propuesta en diccionario; decidir catálogo de magnitudes, unidades y calibración. |
| M13 | `rel_16_m13_device_assignments` | XOR propuesto; resolver aislamiento multiempresa de `warehouse_locations` sin `company_id`. |
| M13 | `tbl_16_m13_iot_readings` | Propuesta en diccionario; decidir formato/precisión de medida, UTC y retención. |
| M13 | `tbl_16_m13_iot_device_events` | Propuesta en diccionario; decidir catálogo, tamaño de payload y retención. |
| M14 | `tbl_16_m14_document_versions` | Propuesta en diccionario; decidir almacenamiento, retención e inmutabilidad. |
| M14 | `rel_16_m14_document_entity_links` | Propuesta polimórfica; aprobar catálogo de entity_type y validación de aplicación. |
| M15 | `tbl_16_m15_workflow_definitions` | Propuesta en diccionario; decidir estados y formato de definición. |
| M15 | `tbl_16_m15_workflow_versions` | Propuesta en diccionario; aprobar inmutabilidad y publicación. |
| M15 | `tbl_16_m15_workflow_steps` | Propuesta en diccionario; aprobar tipos y configuración. |
| M15 | `tbl_16_m15_workflow_instances` | Propuesta polimórfica en diccionario; decidir lifecycle y allowlist. |
| M15 | `tbl_16_m15_workflow_instance_steps` | Propuesta en diccionario; validar FK que asegura misma versión. |
| M15 | `tbl_16_m15_workflow_approvals` | Propuesta en diccionario; decidir quorum, delegación y estados. |
| M15 | `tbl_16_m15_workflow_events` | Propuesta en diccionario; decidir tipos de evento y retención. |
| M16 | `tbl_16_m16_tax_document_types` | Propuesta; decidir país, catálogo y alcance global/empresarial. |
| M16 | `tbl_16_m16_tax_rates` | Propuesta; decidir jurisdicción, vigencia y regla de no-solapamiento. |
| M16 | `tbl_16_m16_electronic_invoices` | Propuesta; decidir país/norma, proveedor, estados y campos obligatorios. |
| M16 | `tbl_16_m16_electronic_invoice_lines` | Propuesta; resolver alcance fiscal y correspondencia de líneas. |
| M16 | `tbl_16_m16_electronic_invoice_submissions` | Propuesta; decidir proveedor, estados, reintentos y payload retenido. |
| M16 | `tbl_16_m16_electronic_invoice_responses` | Propuesta; decidir cardinalidad, firma y retención. |
| M16 | `tbl_16_m16_credit_debit_notes` | Propuesta; decidir referencia externa y si requiere líneas propias. |
| M17 | `tbl_16_m17_report_definitions` | Propuesta; resolver clave scope global/empresa y formato seguro. |
| M17 | `tbl_16_m17_pdf_log` | Propuesta; decidir estados, visibilidad de errores y retención. |
| M17 | `tbl_16_m17_pdf_artifacts` | Propuesta; decidir almacenamiento externo, acceso y expiración. |
| M18 | `tbl_16_m18_thermal_printers` | Propuesta; decidir transporte, URI permitidas y gestión externa de secretos. |
| M18 | `tbl_16_m18_print_templates` | Propuesta; resolver scope y formatos seguros de plantilla. |
| M18 | `tbl_16_m18_print_jobs` | Propuesta polimórfica; decidir status, reintentos y protección del payload. |
| M18 | `tbl_16_m18_print_job_attempts` | Propuesta; decidir códigos de respuesta y retención de errores. |
| M19 | `tbl_16_m19_qr_identifiers` | Propuesta polimórfica; decidir token, algoritmo, expiración y revocación. |
| M19 | `tbl_16_m19_qr_validation_events` | Propuesta; decidir resultados, retención y política para IP. |
| M19 | `tbl_16_m19_cryptographic_key_references` | Propuesta; decidir KMS, algoritmos, rotación y alcance del owner. |
| M20 | `tbl_16_m20_kpi_definitions` | Propuesta; decidir fórmula/versionado, fuente, unidad y periodicidad. |
| M20 | `tbl_16_m20_kpi_values` | Propuesta; decidir precisión, dimensión, periodo, unicidad y recálculo. |
| M20 | `tbl_16_m20_dashboard_definitions` | Propuesta; decidir visibilidad, compartición y acceso. |
| M20 | `tbl_16_m20_dashboard_widgets` | Propuesta; decidir tipos/configuración de widget y KPI scope. |
| M20 | `tbl_16_m20_analytics_export_jobs` | Propuesta; decidir formato, parent obligatorio y retención de artefacto. |

## Estado actual

Las 49 tablas se implementaron en `0014_m12_m20_schema.php`, se aplicaron a la base operativa y se verificaron con pruebas sobre copia y contra la base real. La matriz anterior documenta los riesgos y decisiones que se revisaron durante el diseño; ya no representa tablas faltantes ni un bloqueo para la migración.
