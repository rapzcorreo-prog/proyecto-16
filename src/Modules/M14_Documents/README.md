# M14 — Documentos

Estado: consulta e historial sobre documentos y versiones existentes.

El panel muestra fecha, actor, versiones, SHA-256 y relaciones polimórficas existentes. El filtro por sucursal usa las sucursales autorizadas del usuario; los documentos de toda la empresa se mantienen visibles para usuarios autenticados de esa empresa. Los vínculos se muestran como módulo, entidad e identificador, no se resuelven ni se presentan como datos de otra empresa.

La carga conserva límite de tamaño/MIME y almacenamiento privado fuera de `public/`, con nombre interno opaco. La descarga actual o histórica requiere pertenencia documento-versión-empresa, autorización de sucursal, ruta privada válida y verificación SHA-256; nunca devuelve la URI de almacenamiento. La restauración de versiones o el alta de relaciones polimórficas todavía no están implementadas.
