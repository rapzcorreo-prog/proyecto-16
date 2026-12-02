<?php
declare(strict_types=1);

use App\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $connection): void
    {
        $resources = [
            ['M16:einvoicing:read','M16','einvoicing','read','Consultar facturación electrónica'],
            ['M16:einvoicing:manage','M16','einvoicing','manage','Administrar facturación electrónica'],
            ['M17:pdf_reports:read','M17','pdf_reports','read','Consultar y descargar reportes PDF'],
            ['M17:pdf_reports:manage','M17','pdf_reports','manage','Administrar definiciones y generar reportes PDF'],
            ['M18:printing:read','M18','printing','read','Consultar impresoras y trabajos de impresión'],
            ['M18:printing:manage','M18','printing','manage','Administrar plantillas y trabajos de impresión'],
            ['M19:qr_traceability:read','M19','qr_traceability','read','Consultar y validar identificadores QR'],
            ['M19:qr_traceability:manage','M19','qr_traceability','manage','Emitir y revocar identificadores QR'],
            ['M20:analytics:read','M20','analytics','read','Consultar indicadores y tableros'],
            ['M20:analytics:manage','M20','analytics','manage','Administrar indicadores y exportar tableros'],
        ];
        $insert = $connection->prepare('INSERT OR IGNORE INTO tbl_16_m5_permissions(permission_code,module_code,resource_code,action_code,description,is_active) VALUES(:code,:module,:resource,:action,:description,1)');
        foreach ($resources as [$code,$module,$resource,$action,$description]) {
            $insert->execute([':code'=>$code,':module'=>$module,':resource'=>$resource,':action'=>$action,':description'=>$description]);
        }
        $connection->exec("UPDATE tbl_16_m1_module_registry SET is_enabled=1, implementation_status=CASE module_code WHEN 'M17' THEN 'AVAILABLE' WHEN 'M20' THEN 'AVAILABLE' ELSE 'IN_PROGRESS' END, updated_at=CURRENT_TIMESTAMP WHERE module_code IN ('M16','M17','M18','M19','M20')");
        $connection->exec("INSERT OR IGNORE INTO rel_16_m5_role_permissions(role_id,permission_id) SELECT r.id,p.id FROM tbl_16_m5_roles r CROSS JOIN tbl_16_m5_permissions p WHERE r.role_code='LOCAL_ADMIN' AND p.module_code IN ('M16','M17','M18','M19','M20') AND p.is_active=1");
    }
};
