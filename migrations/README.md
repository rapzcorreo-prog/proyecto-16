# Migraciones de Sistema 16

Las migraciones se ejecutan en orden por el nombre `NNNN_descripcion.php`. Cada archivo devuelve una instancia de `App\Core\Database\Migration`. El runner registra versión, SHA-256, fecha y duración; aplica cada migración en una transacción; rechaza cambios a migraciones ya aplicadas y nunca repite una versión completada.

La base final incluida en la entrega tiene las migraciones `0001` a `0016` registradas. La migración `0016_permissions_and_company_reports.php` incorpora los permisos faltantes de M03 y M08–M15, repara los permisos de los roles `LOCAL_ADMIN` existentes, habilita los módulos y registra la plantilla compartida necesaria para los informes por empresa. Las migraciones anteriores se mantienen sin cambios para conservar sus comprobaciones SHA-256.

Ejecute desde la raíz del proyecto:

```bash
php bin/migrate.php
```

Antes de cambiar el esquema en una instalación activa, respalde SQLite con el mecanismo de backup en línea o con una copia consistente. No edite migraciones que ya figuren en `schema_migrations`; cree una versión posterior. El runner es el único mecanismo soportado para aplicar migraciones.
