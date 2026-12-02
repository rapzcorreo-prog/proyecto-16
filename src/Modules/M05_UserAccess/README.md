# M05 · Usuarios y acceso

M05 conserva las pantallas administrativas existentes y ofrece un panel de consulta para usuarios, sucursales accesibles, roles, permisos efectivos y sesiones.

- Las consultas de usuarios, roles y sesiones se limitan a la empresa activa. Las sesiones se relacionan con el usuario propietario porque la tabla de sesiones no guarda `company_id`.
- El catálogo de permisos es global y `rel_16_m5_role_permissions` no contiene `company_id`; sus consultas se acotan mediante el rol de la empresa y las asignaciones de rol se validan antes de guardar.
- Las sucursales y sus asignaciones se muestran solo si están vigentes y son accesibles para el usuario autenticado.
- Los roles y permisos efectivos solo se muestran a usuarios con `M05:roles:manage`; el resto de consultas requiere `M05:users:read`.
- Las acciones administrativas siguen usando el controlador compartido, autorización por entidad, CSRF y los controles de escritura existentes.
- En desarrollo, el inicio de sesión admite localhost y clientes con dirección privada cuando el host y puerto coinciden con `APP_PUBLIC_BASE_URL`; el registro inicial y las escrituras locales conservan sus restricciones de loopback.
- Las pantallas de selección de empresa e inicio de sesión usan Tabler Core local (basado en Bootstrap 5) y estilos RETAIL ERP propios; la empresa se valida como activa y queda vinculada a la sesión antes de autenticar al usuario.
- No se agregó una migración: se reutilizan `last_login_at`, las relaciones de roles/permisos, acceso por sucursal y sesiones ya presentes en el esquema.
