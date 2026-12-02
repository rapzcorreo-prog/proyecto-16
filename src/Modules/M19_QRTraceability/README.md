# M19 · Trazabilidad QR

M19 ofrece códigos de producto creados automáticamente al registrar un producto en M04. No hay un formulario de alta manual para identificadores.

La vista `/modules/m19` permite consultar los códigos activos, descargar SVG o abrir una página de impresión. Cada enlace lleva a `/qr/product` mediante un token firmado, asociado al identificador, producto y empresa. La ficha pública contiene los datos descriptivos del producto. Existencias solo aparecen con una sesión vigente de la empresa propietaria, permiso `M04:inventory:read` y respetando el acceso de sucursal del usuario.

Las rutas de consulta pública verifican firma, hash persistido, estado, vencimiento y pertenencia del producto a la misma empresa. Los endpoints de listado, descarga e impresión requieren sesión, permiso `M19:qr_traceability:read` y contexto empresarial. Los identificadores y hashes existentes se almacenan en las tablas M19; las claves de firma no se guardan en SQLite.

Configure `APP_PUBLIC_BASE_URL` con el origen público HTTPS en producción y mantenga estable `APP_QR_HMAC_KEY` (o el archivo local privado `var/private/keys/qr-hmac.key`). Cambiar la clave exige reemitir los QR firmados con la anterior. La biblioteca local de generación se instala mediante `composer install`.
