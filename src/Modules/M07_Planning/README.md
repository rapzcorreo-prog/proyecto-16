# M07 · Planificación

El panel consulta calendarios y turnos de la empresa, programaciones por sucursal y asignaciones por responsable/activo. Los filtros de sucursal usan las sucursales autorizadas del usuario; el período se aplica a los rangos de las programaciones. El CRUD y las transiciones de publicación/cierre continúan disponibles.

Al registrar un calendario, los días laborables se eligen con casillas y las fechas especiales se marcan directamente en un calendario mensual; ambos selectores conservan el formato JSON usado por el esquema.

El esquema actual no registra tareas operativas ni resultados por tarea. El avance mostrado solo usa los estados `ACTIVE` y `COMPLETED` de las asignaciones; un período publicado ya vencido se señala como programación atrasada, no como incumplimiento de una tarea.

