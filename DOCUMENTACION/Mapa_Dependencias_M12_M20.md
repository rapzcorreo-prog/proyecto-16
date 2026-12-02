# Mapa de dependencias M12–M20

Estado: esquema implementado en la migración 0014 y aplicado. El inventario físico y la verificación final están en [Inventario_Esquema_M12_M20.md](Inventario_Esquema_M12_M20.md).

## Orden lógico de dependencias

El orden refleja dependencias internas; todas las tablas se crean atómicamente dentro de la versión 0014.

| Orden | MÃ³dulo | Tablas | Dependencias |
|---:|---|---:|---|
| 1 | M12 | 13 | M01, M04, M05; las ventas/pagos/devoluciones requieren crear primero customers/channels/POS/sessions/sales/lines. |
| 2 | M13 | 5 | M01, M04, M08 y padres device/sensor dentro de M13. |
| 3 | M14 | 2 | `tbl_16_m14_documents` existente, M01 module registry, M05. |
| 4 | M15 | 7 | M01 module registry, M05 y jerarquÃ­a definitionâ†’versionâ†’stepâ†’instanceâ†’instance-step/approval/event. |
| 5 | M16 | 7 | M01, M05, M12 y catÃ¡logos fiscales M16; facturas antes de submissions/responses/notes. |
| 6 | M17 | 3 | M01/M05; report definitionâ†’logâ†’artifact. |
| 7 | M18 | 4 | M01/M05; printer/templateâ†’jobâ†’attempt. |
| 8 | M19 | 3 | M01/M05; key reference antes QR identifier y validation events. |
| 9 | M20 | 5 | M01/M05/M17; KPI definitionâ†’values y dashboardâ†’widgets; export job al final. |

