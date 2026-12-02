# M17 · Informes PDF

En `/modules/m17`, las cuentas con permiso de generación pueden elegir una o varias secciones y un período opcional para crear un único informe integral; al enviarlo, el navegador descarga el PDF directamente. M17 también genera los informes definidos. Cada PDF incluye en la primera página un QR empresarial firmado, ampliado para facilitar el escaneo con teléfono, que abre el portal `/qr/company`.

El portal público ofrece un menú breve con los datos generales de la empresa y sus sucursales; no expone el catálogo ni existencias. El `company_id` siempre procede del contexto autenticado durante la generación; nunca se acepta del formulario.

Los PDF generados se guardan en `var/private/reports/<company_id>/`, se verifican por SHA-256 al descargarlos y no son accesibles desde el portal público. Configure `APP_PUBLIC_BASE_URL` con el origen público HTTPS; para escanear los QR desde un teléfono en desarrollo local, use un host o IP accesible desde el teléfono en lugar de `localhost`. Mantenga estable la clave de firma QR para que los códigos de los archivos emitidos sigan siendo verificables.
