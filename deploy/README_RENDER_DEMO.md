# Publicar RETAIL ERP como demostración gratuita en Render

Este paquete está preparado para una **demo académica** con datos ficticios. El despliegue usa Docker, PHP 8.3, Apache y SQLite local.

## Qué hace al arrancar

1. Configura Apache para escuchar en el puerto indicado por Render.
2. Detecta la URL pública de Render y la usa para los enlaces y códigos QR.
3. Genera una clave de firma QR aleatoria para esta instancia.
4. Inicializa SQLite y aplica las migraciones.
5. Crea dos empresas ficticias, sus sucursales y administradores.
6. Carga un producto, proveedor, cliente, inventario y venta de ejemplo por empresa.
7. Habilita el inicio de sesión público únicamente cuando `APP_DEMO_PUBLIC_ACCESS=1` y la petición llega por HTTPS al dominio configurado.

El registro público de empresas y administradores no se habilita. Las cuentas de ejemplo se crean desde el contenedor al arrancar.

## Cuentas de demostración

| Empresa | Usuario | Contraseña |
|---|---|---|
| Comercial Andina | `demo_admin` | `Demo2026!Retail` |
| Distribuidora Costa | `demo_admin` | `Demo2026!Retail` |

Son credenciales deliberadamente públicas y solo sirven para datos ficticios. Cualquier visitante podrá acceder y modificar los datos de la demo mientras la instancia esté activa.

## Publicación

1. Sube el contenido de esta carpeta a un repositorio Git público o privado al que tengas acceso.
2. En Render, selecciona **New → Web Service** y conecta el repositorio.
3. Render detectará el `Dockerfile`. Selecciona el plan **Free**.
4. Como comprobación de salud usa `/access`.
5. Las variables principales ya se encuentran en `render.yaml`. Si Render pide confirmar una variable, mantén `APP_ENV=production`, `APP_DEMO_PUBLIC_ACCESS=1`, `APP_DB_PATH=/var/data/system16.sqlite` y `PORT=10000`.
6. Pulsa **Deploy Web Service**. Tras finalizar el despliegue, Render asignará una URL `*.onrender.com`.

También puede usarse **New → Blueprint** para que Render lea el archivo `render.yaml`.

## Limitación de almacenamiento gratuito

Render Free usa un sistema de archivos efímero: los archivos locales, incluida la base SQLite, se pierden cuando el servicio se suspende, reinicia o vuelve a desplegarse. El servicio se suspende después de 15 minutos sin tráfico y el primer acceso posterior suele tardar alrededor de un minuto. Por eso el script vuelve a crear las dos empresas y los datos de muestra en cada arranque. Los cambios que hagan los visitantes no son permanentes.

No se debe usar este despliegue para información real, producción, credenciales personales ni documentos tributarios auténticos. M16 continúa en modo simulado; no envía comprobantes a SUNAT.

## Variables de entorno

- `APP_ENV=production`
- `APP_DEMO_PUBLIC_ACCESS=1`
- `APP_DB_PATH=/var/data/system16.sqlite`
- `APP_BUSY_TIMEOUT_MS=5000`
- `DEMO_ADMIN_PASSWORD=Demo2026!Retail` (cambiar si se desea otra clave pública de demostración)
- `APP_PUBLIC_BASE_URL` es detectada automáticamente desde `RENDER_EXTERNAL_URL` cuando no se proporciona.
- `APP_QR_HMAC_KEY` se genera aleatoriamente al arrancar si no está definida.
