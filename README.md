# Sistema 16 · Retail Omni-Channel ERP

Sistema web modular en **PHP 8.3+ y SQLite 3 (PDO_SQLITE)**. La aplicación utiliza una arquitectura MVC por módulo y servicios compartidos para autenticación, autorización, contexto multiempresa, validación, auditoría, persistencia y presentación. No depende de un framework; Composer instala la biblioteca local usada para generar códigos QR.

El proyecto contiene **20 módulos** y **120 tablas de negocio**. El esquema consolidado se encuentra en `var/data/system16.sqlite`; las migraciones versionadas y sus checksums están en `migrations/`.

## Requisitos

- PHP 8.3 o posterior.
- Composer 2.
- Extensiones PHP: `PDO`, `pdo_sqlite`, `bcmath`, `mbstring`, `openssl` y `fileinfo`. `iconv` es opcional; sin ella los PDF sustituyen caracteres no ASCII.
- SQLite 3 habilitado en PDO.
- Permisos de escritura en `var/data/`, `var/log/` y `var/private/`.
- Para desarrollo local: navegador y puerto TCP local disponible.

Verifique con:

```bash
php -v
php -m
php -r "print_r(PDO::getAvailableDrivers());"
```

Debe aparecer `sqlite` en `PDO::getAvailableDrivers()`.

## Instalación y arranque

Desde la carpeta raíz del proyecto:

```bash
composer install
php bin/diagnose.php
php bin/migrate.php
php -S 127.0.0.1:8000 -t public router.php
```

En Windows, para escanear desde un teléfono conectado a la misma red Wi-Fi, inicie `iniciar-servidor-local.ps1` desde PowerShell. El script detecta la IPv4 de la red, enlaza el servidor a todas las interfaces locales y configura `APP_PUBLIC_BASE_URL` para que el QR del PDF apunte al equipo. Abra la URL que imprime el script. Si Windows solicita permitir PHP en la red privada, permita el acceso para esa red. El comando de arriba con `127.0.0.1` sirve solo para abrir el sitio en la misma computadora.

Abra `http://127.0.0.1:8000/`. En un proyecto recién inicializado, ejecute primero:

```bash
php bin/init.php
php bin/migrate.php
```

`bin/init.php` prepara SQLite y el registro técnico de migraciones; `bin/migrate.php` aplica las migraciones pendientes en transacciones y comprueba SHA-256 de los archivos ya registrados. No edite migraciones que ya se hayan aplicado: agregue una nueva migración numerada.

La base de datos incluida en esta entrega contiene las migraciones `0001` a `0016`. La migración `0016_permissions_and_company_reports` incorpora los permisos de consulta y administración que faltaban en M03 y M08–M15, vuelve a conceder todos los permisos activos a los roles `LOCAL_ADMIN` ya existentes y habilita los módulos correspondientes. También registra la plantilla interna necesaria para guardar los informes integrales. En instalaciones anteriores, aplique las migraciones pendientes con:

```bash
php bin/migrate.php
```

### Primer administrador

El acceso inicial está disponible desde `/access`: el selector muestra solo empresas activas y solicita usuario y contraseña dentro de la empresa elegida. El registro de empresa en M01 solicita los datos fiscales, la primera sucursal y las credenciales de su administrador; la empresa, las sucursales, el rol `LOCAL_ADMIN`, sus permisos y el usuario se crean en una sola transacción. Los identificadores fiscales duplicados se rechazan. El administrador inicial recibe acceso a las sucursales activas de su empresa y no puede repetirse para la misma empresa. El acceso posterior consulta la empresa activa junto con las credenciales; cambiar el identificador de empresa no permite autenticar una cuenta de otro tenant. El encabezado autenticado muestra empresa, usuario y sucursal; el cierre de sesión utiliza POST con CSRF.

Para instalaciones anteriores que ya tienen una empresa activa sin usuarios, `/access` conserva el flujo de creación del primer administrador. También se puede provisionar mediante CLI:

```bash
php bin/provision_admin.php --company=1 --branch=1 --username=admin --email=admin@example.test --name="Administrador local"
```

Cambie los identificadores por los existentes en su base de datos. El comando solicita la contraseña sin guardarla en el repositorio. El administrador local recibe los permisos habilitados para su empresa. El autorregistro inicial de empresas se permite por HTTPS público configurado; el primer administrador de una empresa existente vacía sigue siendo local.

El inicio de sesión y las escrituras autenticadas pueden habilitarse detrás de un origen HTTPS público configurando `APP_PUBLIC_BASE_URL` con el origen exacto (esquema, dominio y puerto). La aplicación acepta esas solicitudes remotas solo cuando llegan por HTTPS y su host/puerto coinciden con ese valor. Las rutas siguen exigiendo sesión, permisos, CSRF, validación de tenant y sucursal; el identificador de empresa continúa derivándose de la sesión cuando corresponde. Si el TLS termina en un proxy inverso, configure el servidor web/PHP para marcar la conexión interna como HTTPS (`HTTPS=on`); la aplicación no confía directamente en `X-Forwarded-Proto` ni en cabeceras enviadas por el cliente. En desarrollo también se permiten escrituras desde loopback.

El aprovisionamiento de empresas nuevas también puede hacerse desde ese origen HTTPS en `/modules/m1/register?mode=company`: la empresa, sus sucursales y su administrador inicial se crean juntos en una transacción. No requiere un secreto adicional, por lo que funciona como autorregistro público de empresas nuevas. No permite agregar sucursales a empresas existentes ni administrar la configuración global; esas operaciones requieren sesión, permisos y CSRF. El flujo separado de primer administrador para una empresa existente vacía continúa siendo local. El restablecimiento de contraseña con token de un solo uso puede completarse por HTTPS; la configuración del primer administrador de una empresa vacía existente permanece local.

Ejemplo de configuración en el entorno del servidor:

```text
APP_ENV=production
APP_PUBLIC_BASE_URL=https://erp.su-dominio.com
```

Reemplace el dominio de ejemplo por el dominio propio con certificado TLS válido. Esta configuración habilita la validación del inicio de sesión público, pero no publica ni despliega el sistema por sí sola.

### Variables de entorno

| Variable | Valor predeterminado | Uso |
|---|---|---|
| `APP_ENV` | `development` | `development`, `testing` o `production` |
| `APP_DB_PATH` | `var/data/system16.sqlite` | Ruta de SQLite; una ruta relativa debe permanecer dentro del proyecto |
| `APP_BUSY_TIMEOUT_MS` | `5000` | Espera de bloqueo SQLite, máximo 60000 ms |
| `APP_QR_HMAC_KEY` | no definida | Clave de firma QR; en local se crea una clave aleatoria privada si falta |
| `APP_PUBLIC_BASE_URL` | localhost en desarrollo | Origen HTTPS exacto autorizado para escrituras remotas y usado por los QR; obligatorio en producción |

En producción configure `APP_QR_HMAC_KEY` con un secreto robusto gestionado por el entorno (mínimo 32 caracteres) y `APP_PUBLIC_BASE_URL` con el origen HTTPS externo del portal. Mantenga persistentes las claves activas y planifique su rotación junto con la reemisión de QR: sustituir la clave actual sin conservar la anterior invalida los tokens emitidos con ella. La clave local de demostración se almacena fuera del directorio público en `var/private/keys/qr-hmac.key` con permisos restrictivos; no la incluya en backups públicos ni en el repositorio.

Para escanear un QR local con un celular, configure `APP_PUBLIC_BASE_URL` con una dirección o nombre de host accesible desde el teléfono (no `localhost` ni `127.0.0.1`) y asegúrese de que el servidor acepte conexiones desde esa red. El portal QR empresarial muestra los datos generales de la empresa y sus sucursales.

## Mapa de módulos

| Módulo | Función principal | Estado funcional / límites |
|---|---|---|
| M01 | Núcleo y configuración | Empresas, sucursales, parámetros y registro modular |
| M02 | Operaciones | Procesos y configuración operativa |
| M03 | Telemetría | Lecturas, eventos y alertas |
| M04 | Inventario | Productos, almacenes, documentos, movimientos y conteos; genera automáticamente un QR de producto |
| M05 | Usuarios y acceso | Usuarios, roles, permisos, sesiones, autenticación y recuperación |
| M06 | Auditoría | Publicación y consulta de eventos de auditoría |
| M07 | Planificación | Planes, calendarios y asignaciones |
| M08 | Mantenimiento | Activos, planes, órdenes, tareas y consumo de repuestos vía M04 |
| M09 | Seguridad, salud, ambiente y calidad | Inspecciones, incidentes, listas y acciones correctivas |
| M10 | Finanzas | Documentos financieros, líneas, pagos y asignación de costos |
| M11 | Compras | Solicitudes, órdenes, recepciones y contabilización de inventario vía M04 |
| M12 | Clientes y ventas | Clientes, POS/cajas, ventas, devoluciones y reembolsos |
| M13 | Internet de las cosas | Dispositivos, sensores, lecturas manuales y trazabilidad de lecturas |
| M14 | Documentos | Carga privada, versionado, descarga y verificación SHA-256 |
| M15 | Flujos de trabajo | Definiciones versionadas, instancias, tareas y aprobaciones secuenciales |
| M16 | Facturación electrónica | Tipos tributarios, tasas, facturas, líneas y notas; proveedor `SIMULATED` mientras no se configure un proveedor tributario real |
| M17 | Informes PDF | Informes con QR empresarial firmado, portal público y archivos privados aislados por empresa |
| M18 | Impresión térmica | Plantillas y cola de impresión local `SIMULATED_FILE`; no envía bytes a una impresora física |
| M19 | Trazabilidad QR | QR automático para productos, consulta/descarga/impresión y portal público de producto |
| M20 | Analítica | Fórmulas KPI permitidas, valores periódicos, paneles y exportación CSV |

En M03, los formularios priorizan los datos operativos; la empresa se toma de la sesión, los códigos se generan automáticamente y los parámetros de contexto o uso avanzado quedan plegados.

Las cinco últimas capas MVC están implementadas y conectadas al punto de entrada HTTP. Los módulos conservan catálogos de entidades basados en las tablas reales. La capa compartida aplica contexto de empresa, validación de relaciones, CSRF, permisos y registro de auditoría. La interfaz visible, incluidos títulos, campos, estados, opciones de catálogo y mensajes, se presenta en español; se mantienen únicamente los acrónimos y códigos técnicos necesarios (por ejemplo, PDF, QR, PHP y códigos internos de permisos).

## Panel principal y consulta transversal

El panel principal ya no se limita a un saludo: consulta indicadores reales de la empresa autenticada, muestra pendientes en las áreas autorizadas, resume ventas separadas por moneda, presenta documentos financieros contabilizados y la actividad de auditoría disponible. Los filtros admiten sucursal autorizada y fechas inicial/final; las métricas permanentes de ventas del día y del mes conservan su significado y el resto de los totales periódicos aplica el rango elegido.

El buscador transversal consulta productos, clientes, ventas, proveedores, órdenes de compra, sucursales, mantenimiento, documentos, dispositivos, comprobantes electrónicos, trabajos de impresión, identificadores QR, indicadores, auditoría, operaciones, tareas, alertas de supervisión, usuarios, programaciones, incidentes, inspecciones, flujos de trabajo, ejecuciones de flujos y definiciones/historial de informes PDF. Cada grupo de resultados aparece únicamente cuando la cuenta tiene permiso de lectura para el módulo correspondiente. Las búsquedas se limitan a la empresa de la sesión y, para entidades operativas con sucursal, a las sucursales vigentes asignadas al usuario.

Los enlaces de búsqueda abren la ficha o consulta del registro correspondiente; el servidor vuelve a comprobar permisos, empresa y sucursal al abrirla. El buscador no sustituye la autorización de las rutas ni entrega identificadores como autorización.

## Flujos de los módulos M16–M20

- **M16:** cree tipos de documento y tasas vigentes; registre cabecera y líneas de factura; recalcule importes; ejecute el envío simulado para registrar solicitud/respuesta y hash. El estado `ACCEPTED_SIMULATED` **no equivale a autorización tributaria ni a envío SUNAT**.
- **M17:** abra **Informes PDF** y marque las casillas de los apartados que desea incluir. Cada PDF incluye un QR empresarial firmado que abre el portal público con información general, sucursales, productos y resumen. Las existencias solo se muestran a usuarios autenticados de la misma empresa con permiso M04, limitadas además a sus sucursales autorizadas. El identificador de empresa procede de la sesión, y los archivos PDF continúan privados y aislados por empresa.
- **M18:** configure una impresora de tipo `SIMULATED_FILE`, cree una plantilla `TEXT` o `ESC_POS`, registre un trabajo y ejecútelo en la cola privada `var/private/print/`. La salida es un archivo local descargable desde el trabajo procesado; para imprimir físicamente se requiere un adaptador/controlador y pruebas con el dispositivo.
- **M19:** no requiere registros manuales. Al crear un producto en M04 se emite un QR vinculado a su empresa. Consulte, descargue en SVG o imprima los códigos desde M19; escanearlos abre la ficha pública del producto. Los QR firmados no autorizan acceso a datos privados ni permiten cambiar de empresa.
- **M20:** cree KPI con fórmulas JSON `count` o `sum` sobre conjuntos de datos permitidos, calcule el período definido y agregue widgets a un panel para exportarlo a CSV.

## Seguridad y límites de integración

Las escrituras autenticadas se habilitan en desarrollo desde loopback y, en cualquier entorno, desde el origen HTTPS exacto de `APP_PUBLIC_BASE_URL`. El autorregistro inicial de empresa también está disponible desde ese origen configurado; las acciones de administración requieren sus controles normales de autenticación y autorización. El flujo separado para el primer administrador de una empresa existente vacía sigue siendo local. Configure HTTPS, las variables de entorno anteriores, copias de seguridad, permisos del sistema de archivos, políticas de retención y controles de despliegue antes de publicar. El portal QR solo publica los datos generales definidos; toda consulta privada vuelve a validar sesión, permiso, empresa y sucursal. `var/private/` no debe exponerse como raíz web.

El esquema no contiene credenciales ni contratos de integración de terceros. Por eso la facturación externa se deja simulada; no se puede afirmar conexión con SUNAT u otro proveedor sin certificados, credenciales, endpoints y pruebas de homologación. La impresión física, la custodia KMS/HSM y los conectores cloud tampoco se simulan como integraciones reales. M13 admite captura manual de lecturas; no implica que exista hardware conectado. Los cálculos KPI y reportes usan consultas internas controladas.

## Comprobaciones

```bash
composer validate --no-check-publish
php bin/diagnose.php
php tests/module_visual_identity.php
php tests/m19_qr_traceability.php
php tests/run.php
php tests/modules.php
php tests/modules_m08_m15.php
php tests/m12_m20_schema.php
php tests/m16_m20_module_catalogs.php
php tests/architecture.php
php tests/m05_security.php
php tests/multitenant_m05.php
php tests/company_onboarding_m05.php
php tests/public_access_flow.php
php tests/migrations_m04_m07.php
```

Las pruebas PHP requieren `pdo_sqlite`; las operaciones de cantidades decimales de inventario, compras y ventas requieren también `bcmath`. Las bases temporales de las suites no deberían modificar `var/data/system16.sqlite`. La comprobación de integridad de la base suministrada se realiza con `PRAGMA integrity_check` y `PRAGMA foreign_key_check`. La generación del informe M17 debe probarse con cuentas pertenecientes a empresas distintas para confirmar el aislamiento; el repositorio de consultas recibe exclusivamente el identificador de empresa derivado de la sesión y no del formulario.

## Estructura

- `src/Core/`: configuración, conexión, HTTP, seguridad, logging y servicios compartidos.
- `src/Modules/M01_...` a `src/Modules/M20_...`: MVC por módulo (`Models`, `Repositories`, `Services`, `Controllers`, `Routes` y vistas/catálogos cuando aplica).
- `src/Presentation/`: dashboard, layout y componentes reutilizables.
- `src/Presentation/Shared/Components/ModuleIdentity.php`: identidad visual y descripciones especializadas para los 20 módulos.
- `src/Presentation/Shared/Views/ModuleLandingView.php`: accesos de consulta a las secciones visibles para la cuenta, adaptados al módulo.
- `src/Presentation/Shared/Views/OperationalInsightsView.php`: distribuciones de consulta por módulo para métricas y registros entregados por sus servicios.
- `public/`: entrada HTTP y recursos estáticos.
- `bin/`: inicialización, migraciones, diagnóstico y alta de administrador.
- `migrations/`: migraciones PHP versionadas e inmutables una vez aplicadas.
- `tests/`: pruebas unitarias, de arquitectura, esquema y flujos.
- `DOCUMENTACION/`: diccionario, relaciones, inventarios, dependencias y decisiones de arquitectura.
#   p r o y e c t o - 1 6  
 #   p r o y e c t o - 1 6  
 