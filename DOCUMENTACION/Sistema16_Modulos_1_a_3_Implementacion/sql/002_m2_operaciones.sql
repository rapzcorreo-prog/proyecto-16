-- Sistema 16 Retail Omni-Channel ERP
-- Migracion 002: Modulo 2 - Operaciones y Procesos de Negocio
-- Requiere: 001_m1_core.sql aplicada.
-- No crea ni modifica schema_migrations; el MigrationRunner registra version/checksum.
-- Los campos *_user_id se omiten deliberadamente hasta implementar el Modulo 5 (Usuarios).

CREATE TABLE tbl_16_m2_process_definitions (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    branch_id INTEGER,
    process_code TEXT NOT NULL COLLATE NOCASE,
    process_name TEXT NOT NULL,
    description TEXT,
    process_category TEXT NOT NULL DEFAULT 'GENERAL',
    version INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1),
    status TEXT NOT NULL DEFAULT 'DRAFT'
        CHECK (status IN ('DRAFT', 'ACTIVE', 'INACTIVE', 'ARCHIVED')),
    configuration_json TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_m2_definition_company FOREIGN KEY (company_id)
        REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_m2_definition_branch_company FOREIGN KEY (branch_id, company_id)
        REFERENCES tbl_16_m1_branches(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT uq_m2_definition_company_code UNIQUE (company_id, process_code),
    CONSTRAINT uq_m2_definition_id_company UNIQUE (id, company_id)
);
CREATE INDEX ix_m2_definitions_branch_status
    ON tbl_16_m2_process_definitions(branch_id, status);

CREATE TABLE tbl_16_m2_process_steps (
    id INTEGER PRIMARY KEY,
    process_definition_id INTEGER NOT NULL,
    step_code TEXT NOT NULL COLLATE NOCASE,
    step_name TEXT NOT NULL,
    sequence_number INTEGER NOT NULL CHECK (sequence_number >= 1),
    step_type TEXT NOT NULL DEFAULT 'TASK'
        CHECK (step_type IN ('TASK', 'APPROVAL', 'CONDITION', 'NOTIFICATION', 'AUTOMATIC')),
    is_required INTEGER NOT NULL DEFAULT 1 CHECK (is_required IN (0, 1)),
    instructions TEXT,
    configuration_json TEXT,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE', 'INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_m2_step_definition FOREIGN KEY (process_definition_id)
        REFERENCES tbl_16_m2_process_definitions(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT uq_m2_step_code UNIQUE (process_definition_id, step_code),
    CONSTRAINT uq_m2_step_sequence UNIQUE (process_definition_id, sequence_number),
    CONSTRAINT uq_m2_step_id_definition UNIQUE (id, process_definition_id)
);
CREATE INDEX ix_m2_steps_definition_status
    ON tbl_16_m2_process_steps(process_definition_id, status, sequence_number);

CREATE TABLE tbl_16_m2_process_instances (
    id INTEGER PRIMARY KEY,
    process_definition_id INTEGER NOT NULL,
    company_id INTEGER NOT NULL,
    branch_id INTEGER,
    instance_code TEXT NOT NULL COLLATE NOCASE,
    instance_name TEXT,
    status TEXT NOT NULL DEFAULT 'PENDING'
        CHECK (status IN ('PENDING', 'IN_PROGRESS', 'PAUSED', 'COMPLETED', 'CANCELLED', 'FAILED')),
    priority TEXT NOT NULL DEFAULT 'NORMAL'
        CHECK (priority IN ('LOW', 'NORMAL', 'HIGH', 'CRITICAL')),
    context_json TEXT,
    started_at TEXT,
    completed_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_m2_instance_definition_company FOREIGN KEY (process_definition_id, company_id)
        REFERENCES tbl_16_m2_process_definitions(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_m2_instance_company FOREIGN KEY (company_id)
        REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_m2_instance_branch_company FOREIGN KEY (branch_id, company_id)
        REFERENCES tbl_16_m1_branches(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT ck_m2_instance_dates CHECK (completed_at IS NULL OR started_at IS NULL OR completed_at >= started_at),
    CONSTRAINT uq_m2_instance_company_code UNIQUE (company_id, instance_code),
    CONSTRAINT uq_m2_instance_id_definition_company UNIQUE (id, process_definition_id, company_id),
    CONSTRAINT uq_m2_instance_id_company UNIQUE (id, company_id)
);
CREATE INDEX ix_m2_instances_status_created
    ON tbl_16_m2_process_instances(status, created_at DESC);
CREATE INDEX ix_m2_instances_branch_status
    ON tbl_16_m2_process_instances(branch_id, status);

CREATE TABLE tbl_16_m2_process_tasks (
    id INTEGER PRIMARY KEY,
    instance_id INTEGER NOT NULL,
    process_definition_id INTEGER NOT NULL,
    process_step_id INTEGER NOT NULL,
    company_id INTEGER NOT NULL,
    task_code TEXT NOT NULL COLLATE NOCASE,
    title TEXT NOT NULL,
    description TEXT,
    status TEXT NOT NULL DEFAULT 'PENDING'
        CHECK (status IN ('PENDING', 'ASSIGNED', 'IN_PROGRESS', 'BLOCKED', 'COMPLETED', 'CANCELLED')),
    priority TEXT NOT NULL DEFAULT 'NORMAL'
        CHECK (priority IN ('LOW', 'NORMAL', 'HIGH', 'CRITICAL')),
    assigned_to_reference TEXT,
    due_at TEXT,
    started_at TEXT,
    completed_at TEXT,
    result_json TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_m2_task_instance FOREIGN KEY (instance_id, process_definition_id, company_id)
        REFERENCES tbl_16_m2_process_instances(id, process_definition_id, company_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_m2_task_step FOREIGN KEY (process_step_id, process_definition_id)
        REFERENCES tbl_16_m2_process_steps(id, process_definition_id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT ck_m2_task_dates CHECK (completed_at IS NULL OR started_at IS NULL OR completed_at >= started_at),
    CONSTRAINT uq_m2_task_instance_code UNIQUE (instance_id, task_code)
);
CREATE INDEX ix_m2_tasks_status_due
    ON tbl_16_m2_process_tasks(status, due_at);
CREATE INDEX ix_m2_tasks_instance_status
    ON tbl_16_m2_process_tasks(instance_id, status);

CREATE TABLE tbl_16_m2_process_task_history (
    id INTEGER PRIMARY KEY,
    task_id INTEGER NOT NULL,
    event_type TEXT NOT NULL
        CHECK (event_type IN ('CREATED', 'ASSIGNED', 'STATUS_CHANGED', 'COMMENTED', 'STARTED', 'COMPLETED', 'BLOCKED', 'REOPENED')),
    previous_status TEXT,
    new_status TEXT,
    actor_reference TEXT,
    notes TEXT,
    event_data_json TEXT,
    occurred_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_m2_history_task FOREIGN KEY (task_id)
        REFERENCES tbl_16_m2_process_tasks(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m2_task_history_task_date
    ON tbl_16_m2_process_task_history(task_id, occurred_at DESC);

-- Estado del registro central de módulos tras incorporar M02.
UPDATE tbl_16_m1_module_registry
SET implementation_status = 'IN_PROGRESS', is_enabled = 0, updated_at = CURRENT_TIMESTAMP
WHERE module_code = 'M02';
