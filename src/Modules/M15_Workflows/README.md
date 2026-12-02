# M15 — Workflows

Estado: consulta analítica y motor secuencial TASK/APPROVAL/END.

El panel reúne definiciones, versiones, etapas, instancias, pasos activos/pendientes, aprobadores registrados, eventos y pasos activos de más de 72 horas. El corte por sucursal se deriva de la entidad de origen para M10, M11, M12 y M14; se excluyen orígenes no resolubles para no eludir permisos de sucursal. El umbral de 72 horas es un indicador analítico, no un SLA configurado.

El esquema no asigna responsables a tareas TASK de manera independiente: se muestran como no asignadas cuando no existen aprobaciones asociadas. Las aprobaciones sí conservan usuarios responsables y decisiones. El motor conserva eventos y no ejecuta código dinámico. Condiciones/notificaciones e integraciones automáticas con otros módulos siguen pendientes.
