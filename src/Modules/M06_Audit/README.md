# M06 · Auditoría

Panel de solo lectura para explorar la bitácora real de eventos: actor, momento, módulo, acción, entidad, resultado, contexto y diferencias de valores cuando fueron registradas.

- Historial, indicadores, listas de filtros y detalle quedan limitados por `company_id` y por las sucursales activas accesibles al usuario.
- Las identidades de actor se enlazan únicamente con usuarios de la misma empresa.
- Se puede filtrar por usuario, módulo, acción, sucursal, fechas, resultado y texto.
- Los enlaces a registros se generan únicamente para tipos conocidos, registros existentes de la empresa y permisos de lectura presentes en la sesión.
- No se agregó una migración. El esquema permite guardar cambios previos/posteriores en `tbl_16_m6_audit_event_changes`; eventos sin esa relación no disponen de valores de campo que se puedan reconstruir.
- `tbl_16_m6_audit_event_changes` no incluye `company_id`; sus cambios solo se consultan después de validar el evento padre con la empresa y las sucursales permitidas.
