# Matriz de decisiones pendientes M12–M20

Estado: decisiones abiertas; las propuestas no son aprobaciones. Fuente canónica: [Diccionario_Datos_M12_M20_PROPUESTO.md](Diccionario_Datos_M12_M20_PROPUESTO.md), sección 6.

## 6. Matriz de decisiones pendientes

| Tema | MÃ³dulo/tablas | Riesgo si no se decide | DecisiÃ³n necesaria antes del DDL |
|---|---|---|---|
| Sales/customer lifecycle and estados | M12 customers, sessions, sales, payments, returns, claims | CHECKs incompatibles con operaciones y registros cerrados | Enumerar estados/transiciones, cancelaciÃ³n y reapertura permitida. |
| Totals, units and precision | M12 sale/return lines, sales | Errores de redondeo o importes no conciliables | Moneda menor, precisiÃ³n quantity, fÃ³rmula de impuestos/descuento, precio inclusivo/exclusivo. |
| Optional POS/customer/sale roles | M12 sales/interactions/claims | Nulabilidad contradictoria con canales de venta | Matriz canal Ã— sucursal Ã— cliente Ã— terminal Ã— caja Ã— cajero. |
| Tenant of M04 warehouse location | M13 assignments | FK existente por id puede enlazar ubicaciÃ³n de otra empresa | Incorporar warehouse_id y validaciÃ³n/triggers o modificar modelo padre en migraciÃ³n aparte. |
| Sensor value/time/retention | M13 readings/events | almacenamiento incorrecto y crecimiento ilimitado | Tipos medibles/escala/unidad, UTC, dedupe, retenciÃ³n y agregaciÃ³n. |
| Document version/storage | M14 versions/links | integridad/retenciÃ³n huÃ©rfana o URI insegura | Backend, versionado, hash, tamaÃ±o, retention, tipos polimÃ³rficos permitidos. |
| Workflow definition format/lifecycle | M15 todas | especificaciÃ³n ejecutable ambigua o inconsistente | DSL, inmutabilidad de publicaciÃ³n, estados, reintentos, timeouts, aprobaciÃ³n. |
| Tax jurisdiction and provider | M16 todas | falsa conformidad o campos fiscales incorrectos | PaÃ­s, ley/versiÃ³n/autoridad, proveedor, catÃ¡logo, firma, estados y secuencia. |
| Global vs tenant catalog key | M16 tax catalogs, M17 reports, M18 templates, M19 keys, M20 KPIs | NULL en clave compuesta permite omitir validaciÃ³n de tenant | Clave scope no nula o clave fÃ­sica alternativa; escoger un patrÃ³n uniforme. |
| Rate validity overlap | M16 tax_rates | tasas ambiguas simultÃ¡neas | Si solapamiento prohibido, trigger/servicio transaccional y zona/fecha efectiva. |
| PDF storage/integrity | M17 artifacts | URI no confiable, hash sin bytes verificables, archivo perdido | Almacenamiento, acceso, expiraciÃ³n, MIME, generaciÃ³n y plan de integridad. |
| Printer transport and secret | M18 printers | credenciales o acceso arbitrario expuesto | Tipos de conexiÃ³n permitidos y gestor externo de credenciales. |
| Cryptographic policy | M19 all | QR falsificable, clave sin ciclo de vida seguro | KMS/HSM, algoritmos, expiraciÃ³n, firma, revocaciÃ³n, rotation y logging. |
| KPI formula/period/dimensions | M20 all | resultados no repetibles ni comparables | FÃ³rmula DSL, versiÃ³n, periodo UTC, unidad, dimensiones, watermark y recÃ¡lculo. |
| Shared dashboard/report access | M17/M20 | exposiciÃ³n entre tenant/usuarios | Modelo de propietario, visibilidad, ACL y export access. |
| SQLite feature floor | JSON CHECK/indexes/triggers | migraciones no portables en builds viejas | VersiÃ³n mÃ­nima SQLite real de distribuciÃ³n y JSON1 habilitado. |
| Soft vs physical delete | todos | huÃ©rfanos o pÃ©rdida de evidencia | Confirmar RESTRICT/RESTRICT y lifecycle lÃ³gico por entidad. |

