-- Sistema 16 - Migracion inicial del Modulo 1 (Core y Configuracion Central)
-- Motor: SQLite 3 | Conector: PDO_SQLITE | WAL y foreign_keys se configuran en DatabaseManager.
-- Esta migracion NO crea las tablas comerciales de los otros 19 modulos.
-- El MigrationRunner debe ejecutar este archivo dentro de una transaccion y registrar
-- su version/checksum en schema_migrations despues de completar correctamente.

CREATE TABLE tbl_16_m1_companies (
    id INTEGER PRIMARY KEY,
    company_code TEXT NOT NULL COLLATE NOCASE UNIQUE,
    legal_name TEXT NOT NULL,
    trade_name TEXT,
    tax_identifier TEXT,
    country_code TEXT CHECK (country_code IS NULL OR length(country_code) = 2),
    default_currency_code TEXT CHECK (default_currency_code IS NULL OR length(default_currency_code) = 3),
    default_timezone TEXT NOT NULL DEFAULT 'UTC',
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE', 'INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE tbl_16_m1_branches (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    branch_code TEXT NOT NULL COLLATE NOCASE,
    branch_name TEXT NOT NULL,
    branch_type TEXT NOT NULL DEFAULT 'STORE'
        CHECK (branch_type IN ('HEAD_OFFICE', 'STORE', 'WAREHOUSE', 'DISTRIBUTION_CENTER', 'OTHER')),
    address_line TEXT,
    district TEXT,
    city TEXT,
    region TEXT,
    postal_code TEXT,
    country_code TEXT CHECK (country_code IS NULL OR length(country_code) = 2),
    phone TEXT,
    email TEXT,
    timezone TEXT NOT NULL DEFAULT 'UTC',
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE', 'INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_m1_branch_company FOREIGN KEY (company_id)
        REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT uq_m1_branch_company_code UNIQUE (company_id, branch_code),
    CONSTRAINT uq_m1_branch_id_company UNIQUE (id, company_id)
);

CREATE TABLE tbl_16_m1_settings (
    id INTEGER PRIMARY KEY,
    company_id INTEGER,
    branch_id INTEGER,
    parameter_key TEXT NOT NULL COLLATE NOCASE,
    value_type TEXT NOT NULL DEFAULT 'STRING'
        CHECK (value_type IN ('STRING', 'INTEGER', 'DECIMAL', 'BOOLEAN', 'JSON')),
    value_text TEXT NOT NULL,
    description TEXT,
    is_secret INTEGER NOT NULL DEFAULT 0 CHECK (is_secret IN (0, 1)),
    version INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1),
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_m1_settings_branch_scope CHECK (branch_id IS NULL OR company_id IS NOT NULL),
    CONSTRAINT fk_m1_settings_company FOREIGN KEY (company_id)
        REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_m1_settings_branch_company FOREIGN KEY (branch_id, company_id)
        REFERENCES tbl_16_m1_branches(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);

CREATE UNIQUE INDEX ux_m1_settings_global_key
    ON tbl_16_m1_settings(parameter_key)
    WHERE company_id IS NULL AND branch_id IS NULL;
CREATE UNIQUE INDEX ux_m1_settings_company_key
    ON tbl_16_m1_settings(company_id, parameter_key)
    WHERE company_id IS NOT NULL AND branch_id IS NULL;
CREATE UNIQUE INDEX ux_m1_settings_branch_key
    ON tbl_16_m1_settings(branch_id, parameter_key)
    WHERE branch_id IS NOT NULL;

CREATE TABLE tbl_16_m1_document_sequences (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    branch_id INTEGER,
    document_type TEXT NOT NULL,
    series TEXT NOT NULL,
    next_number INTEGER NOT NULL DEFAULT 1 CHECK (next_number >= 1),
    number_width INTEGER NOT NULL DEFAULT 8 CHECK (number_width BETWEEN 1 AND 12),
    reset_period TEXT NOT NULL DEFAULT 'NEVER'
        CHECK (reset_period IN ('NEVER', 'YEARLY', 'MONTHLY')),
    last_reset_key TEXT,
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_m1_sequence_branch_scope CHECK (branch_id IS NULL OR company_id IS NOT NULL),
    CONSTRAINT fk_m1_sequence_company FOREIGN KEY (company_id)
        REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_m1_sequence_branch_company FOREIGN KEY (branch_id, company_id)
        REFERENCES tbl_16_m1_branches(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ux_m1_sequence_company_scope
    ON tbl_16_m1_document_sequences(company_id, document_type, series)
    WHERE branch_id IS NULL;
CREATE UNIQUE INDEX ux_m1_sequence_branch_scope
    ON tbl_16_m1_document_sequences(branch_id, document_type, series)
    WHERE branch_id IS NOT NULL;

CREATE TABLE tbl_16_m1_module_registry (
    module_code TEXT PRIMARY KEY,
    module_name TEXT NOT NULL,
    description TEXT,
    implementation_status TEXT NOT NULL DEFAULT 'PLANNED'
        CHECK (implementation_status IN ('PLANNED', 'IN_PROGRESS', 'AVAILABLE', 'BLOCKED', 'DISABLED')),
    is_enabled INTEGER NOT NULL DEFAULT 0 CHECK (is_enabled IN (0, 1)),
    module_version TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_m1_module_code CHECK (module_code GLOB 'M[0-9][0-9]')
);

INSERT INTO tbl_16_m1_module_registry
(module_code, module_name, description, implementation_status, is_enabled)
VALUES
('M01', 'Core y Configuracion Central', 'Configuracion general, empresas, sucursales y parametros.', 'IN_PROGRESS', 0),
('M02', 'Operaciones y Procesos de Negocio', 'Procesos, tareas y ejecuciones operativas.', 'PLANNED', 0),
('M03', 'Telemetria y Monitoreo en Tiempo Real', 'Reglas, alertas y eventos de monitoreo.', 'PLANNED', 0),
('M04', 'Logistica, Kardex e Inventarios', 'Productos, almacenes, existencias y movimientos.', 'PLANNED', 0),
('M05', 'Gestion de Usuarios y Control de Accesos', 'Usuarios, roles, permisos y sesiones.', 'PLANNED', 0),
('M06', 'Auditoria y Trazabilidad Transaccional', 'Bitacora de eventos y cambios auditables.', 'PLANNED', 0),
('M07', 'Planificacion y Programacion Operativa', 'Calendarios, turnos y asignaciones.', 'PLANNED', 0),
('M08', 'Mantenimiento Preventivo y Correctivo', 'Activos, planes y ordenes de trabajo.', 'PLANNED', 0),
('M09', 'Calidad, Inocuidad y Seguridad HSEQ', 'Inspecciones, incidentes y acciones correctivas.', 'PLANNED', 0),
('M10', 'Finanzas Operativas y Costeo Analitico', 'Documentos financieros y asignacion de costos.', 'PLANNED', 0),
('M11', 'Gestion de Proveedores y Compras', 'Proveedores, solicitudes, ordenes y recepciones.', 'PLANNED', 0),
('M12', 'CRM, Venta y Atencion a Clientes', 'Clientes, canales, POS, ventas y reclamos.', 'PLANNED', 0),
('M13', 'Integracion de Sensores IoT y Dispositivos', 'Dispositivos, sensores, lecturas y eventos.', 'PLANNED', 0),
('M14', 'Gestion Documental y Expedientes Digitales', 'Documentos, versiones y relaciones documentales.', 'PLANNED', 0),
('M15', 'Automatizacion de Flujos de Trabajo', 'Definiciones, ejecuciones y aprobaciones.', 'PLANNED', 0),
('M16', 'Facturacion Electronica e Impuestos', 'Comprobantes, tasas, envios y respuestas.', 'PLANNED', 0),
('M17', 'Generacion de Reportes PDF Administrativos', 'Definiciones, logs y archivos PDF.', 'PLANNED', 0),
('M18', 'Impresion Termica ESC/POS y Vouchers', 'Impresoras, plantillas y trabajos de impresion.', 'PLANNED', 0),
('M19', 'Trazabilidad QR y Validacion Criptografica', 'Identificadores QR, validaciones y referencias de claves.', 'PLANNED', 0),
('M20', 'Analytics, Dashboards y Exportacion', 'KPIs, dashboards y exportaciones.', 'PLANNED', 0)
ON CONFLICT (module_code) DO UPDATE SET
    module_name = excluded.module_name,
    description = excluded.description,
    implementation_status = excluded.implementation_status,
    is_enabled = excluded.is_enabled,
    updated_at = CURRENT_TIMESTAMP;
