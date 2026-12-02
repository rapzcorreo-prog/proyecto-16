<?php
declare(strict_types=1);

use App\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $connection): void
    {
        $resources = [
            ['M03:telemetry:read', 'M03', 'telemetry', 'read', 'Consultar telemetría y monitoreo'],
            ['M03:telemetry:manage', 'M03', 'telemetry', 'manage', 'Administrar telemetría y monitoreo'],
            ['M08:maintenance:read', 'M08', 'maintenance', 'read', 'Consultar mantenimiento y activos'],
            ['M08:maintenance:manage', 'M08', 'maintenance', 'manage', 'Administrar mantenimiento y activos'],
            ['M09:hseq:read', 'M09', 'hseq', 'read', 'Consultar seguridad, salud, ambiente y calidad'],
            ['M09:hseq:manage', 'M09', 'hseq', 'manage', 'Administrar seguridad, salud, ambiente y calidad'],
            ['M10:finance:read', 'M10', 'finance', 'read', 'Consultar finanzas y movimientos financieros'],
            ['M10:finance:manage', 'M10', 'finance', 'manage', 'Administrar finanzas y movimientos financieros'],
            ['M11:purchasing:read', 'M11', 'purchasing', 'read', 'Consultar proveedores y compras'],
            ['M11:purchasing:manage', 'M11', 'purchasing', 'manage', 'Administrar proveedores y compras'],
            ['M12:crm_sales:read', 'M12', 'crm_sales', 'read', 'Consultar clientes y ventas'],
            ['M12:crm_sales:manage', 'M12', 'crm_sales', 'manage', 'Administrar clientes y ventas'],
            ['M13:iot:read', 'M13', 'iot', 'read', 'Consultar dispositivos y telemetría'],
            ['M13:iot:manage', 'M13', 'iot', 'manage', 'Administrar dispositivos y telemetría'],
            ['M14:documents:read', 'M14', 'documents', 'read', 'Consultar documentos y archivos'],
            ['M14:documents:manage', 'M14', 'documents', 'manage', 'Administrar documentos y archivos'],
            ['M15:workflows:read', 'M15', 'workflows', 'read', 'Consultar flujos de trabajo'],
            ['M15:workflows:manage', 'M15', 'workflows', 'manage', 'Administrar flujos de trabajo'],
        ];

        $insert = $connection->prepare(
            'INSERT OR IGNORE INTO tbl_16_m5_permissions
                (permission_code, module_code, resource_code, action_code, description, is_active)
             VALUES (:code, :module, :resource, :action, :description, 1)'
        );
        foreach ($resources as [$code, $module, $resource, $action, $description]) {
            $insert->execute([
                ':code' => $code,
                ':module' => $module,
                ':resource' => $resource,
                ':action' => $action,
                ':description' => $description,
            ]);
        }

        // Repara también los roles administradores creados antes de que existieran estos permisos.
        $connection->exec(
            "INSERT OR IGNORE INTO rel_16_m5_role_permissions(role_id, permission_id)
             SELECT r.id, p.id
             FROM tbl_16_m5_roles r
             CROSS JOIN tbl_16_m5_permissions p
             WHERE r.role_code = 'LOCAL_ADMIN'
               AND r.status = 'ACTIVE'
               AND p.is_active = 1"
        );

        // La bitácora exige una definición de informe. Esta plantilla compartida no contiene datos empresariales.
        $definition = json_encode([
            'source' => 'sales',
            'columns' => ['id', 'sale_number', 'occurred_at', 'currency_code', 'total_minor', 'status'],
            'title' => 'Informe integral de empresa',
            'limit' => 500,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $statement = $connection->prepare(
            "INSERT OR IGNORE INTO tbl_16_m17_report_definitions
                (company_id, module_code, report_code, report_name, description, definition_version, definition_json, status)
             VALUES (NULL, 'M17', 'COMPANY_COMPREHENSIVE', 'Informe integral de empresa',
                'Plantilla interna para registrar informes seleccionados por empresa.', 1, :definition, 'ACTIVE')"
        );
        $statement->execute([':definition' => $definition]);

        $connection->exec(
            "UPDATE tbl_16_m1_module_registry
             SET is_enabled = 1, updated_at = CURRENT_TIMESTAMP
             WHERE module_code IN ('M03','M08','M09','M10','M11','M12','M13','M14','M15','M17')"
        );
    }
};
