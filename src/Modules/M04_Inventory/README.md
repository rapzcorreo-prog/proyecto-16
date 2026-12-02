# M04 · Inventario

M04 administra productos y códigos de barras, existencias, almacenes, movimientos, lotes, documentos y conteos. Al registrar un producto se crea automáticamente su identificador QR M19 dentro de la misma transacción; si la emisión falla, también se revierte el alta del producto.

Los QR quedan vinculados a la empresa y abren su ficha pública. La consulta, descarga e impresión se gestionan desde M19. El inventario privado sigue sujeto a la sesión, permiso de lectura y acceso a sucursales del usuario.

Los formularios de alta priorizan las relaciones y datos operativos esenciales; campos opcionales, estados y ajustes técnicos quedan en “Configuración avanzada”. La empresa, códigos internos, números de línea, unidades derivadas y cantidades esperadas se asignan o calculan automáticamente. Los selectores de ubicaciones y lotes se acotan al almacén de la sesión y al producto seleccionado.
