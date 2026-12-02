# M08 · Mantenimiento

El panel consulta activos, planes y vencimientos, historial de órdenes, tareas registradas y consumos de repuestos vinculados a los movimientos M04 existentes. Los filtros de sucursal se limitan al acceso vigente del usuario y los períodos usan la fecha de vencimiento, programación de la orden o movimiento de inventario según la consulta.

Se conservan el CRUD, las transiciones validadas de órdenes/tareas y el consumo transaccional de repuestos mediante M04. El esquema no tiene fecha de vencimiento para tareas ni una entidad independiente de averías/indisponibilidad; las órdenes `CORRECTIVE` se reportan como trabajo correctivo existente, no como una tasa de fallas ni proyección.
