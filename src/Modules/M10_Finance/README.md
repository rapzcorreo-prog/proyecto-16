# M10 — Finanzas operativas

Estado: consulta analítica y CRUD operativo sobre el esquema existente.

El panel ofrece filtros por período, sucursal autorizada, tipo, estado, moneda y texto; desglosa documentos por período/moneda y suma pagos realmente registrados. El saldo mostrado para documentos contabilizados se deriva del total menos esos pagos, no es un submayor contable. Cuando el usuario también tiene permiso M11/M12, se presentan compras y ventas del mismo ámbito por sucursal, período y moneda, sin afirmar conciliación o vínculo documental inexistente.

El esquema no contiene libro contable, bancos, conciliaciones ni costos operativos; PAYABLE y RECEIVABLE existen como tipos de documento, pero no constituyen submayores de cuentas por pagar/cobrar. No es contabilidad certificada ni integración bancaria.
