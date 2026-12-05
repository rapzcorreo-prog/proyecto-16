# Escrituras en RETAIL ERP Demo

Este cambio permite crear y modificar registros en la demo de Render solo cuando se cumplen todas estas condiciones:

- APP_ENV=production
- APP_DEMO_PUBLIC_ACCESS=1
- APP_DEMO_PUBLIC_WRITES=1
- La petición llega por HTTPS al mismo host definido en APP_PUBLIC_BASE_URL.

La autenticación, los permisos de módulo, el contexto de empresa y la protección CSRF siguen siendo obligatorios. El alta pública de empresas y la creación del primer administrador permanecen restringidas a administración local/CLI.

Después de aplicar los cambios y desplegar de nuevo, pruebe crear un producto usando una cuenta que tenga el permiso M04:inventory:manage.

ADVERTENCIA: Render Free no proporciona almacenamiento persistente por defecto. Los datos de SQLite pueden perderse al reiniciar o volver a desplegar el contenedor. Utilice solo información ficticia.
