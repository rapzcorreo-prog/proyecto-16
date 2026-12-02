-- Sistema 16 Retail Omni-Channel ERP
-- Migracion 003: Modulo 3 - Telemetria y Monitoreo en Tiempo Real
-- Requiere: 001_m1_core.sql y 002_m2_operaciones.sql aplicadas.
-- La integracion con dispositivos/sensores reales depende del Modulo 13, aun no creado.
-- No crea ni modifica schema_migrations; el MigrationRunner registra version/checksum.
-- Los campos *_actor_reference no tienen FK hasta implementar el Modulo 5 (Usuarios).

CREATE TABLE tbl_16_m3_monitoring_rules (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    branch_id INTEGER,
    process_definition_id INTEGER,
    rule_code TEXT NOT NULL COLLATE NOCASE,
    rule_name TEXT NOT NULL,
    description TEXT,
    source_type TEXT NOT NULL DEFAULT 'SYSTEM'
        CHECK (source_type IN ('SYSTEM', 'PROCESS', 'DEVICE', 'SENSOR', 'MANUAL')),
    source_reference TEXT,
    metric_key TEXT NOT NULL,
    comparison_operator TEXT NOT NULL
        CHECK (comparison_operator IN ('GT', 'GTE', 'LT', 'LTE', 'EQ', 'NEQ', 'BETWEEN', 'OUTSIDE')),
    threshold_value REAL,
    secondary_threshold_value REAL,
    severity TEXT NOT NULL DEFAULT 'WARNING'
        CHECK (severity IN ('INFO', 'WARNING', 'ERROR', 'CRITICAL')),
    evaluation_window_seconds INTEGER NOT NULL DEFAULT 0 CHECK (evaluation_window_seconds >= 0),
    cooldown_seconds INTEGER NOT NULL DEFAULT 300 CHECK (cooldown_seconds >= 0),
    is_enabled INTEGER NOT NULL DEFAULT 1 CHECK (is_enabled IN (0, 1)),
    configuration_json TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_m3_rule_company FOREIGN KEY (company_id)
        REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_m3_rule_branch_company FOREIGN KEY (branch_id, company_id)
        REFERENCES tbl_16_m1_branches(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_m3_rule_process_company FOREIGN KEY (process_definition_id, company_id)
        REFERENCES tbl_16_m2_process_definitions(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT ck_m3_rule_thresholds CHECK (
        comparison_operator NOT IN ('BETWEEN', 'OUTSIDE')
        OR (threshold_value IS NOT NULL AND secondary_threshold_value IS NOT NULL)
    ),
    CONSTRAINT uq_m3_rule_company_code UNIQUE (company_id, rule_code),
    CONSTRAINT uq_m3_rule_id_company UNIQUE (id, company_id)
);
CREATE INDEX ix_m3_rules_enabled_severity
    ON tbl_16_m3_monitoring_rules(is_enabled, severity);
CREATE INDEX ix_m3_rules_branch_metric
    ON tbl_16_m3_monitoring_rules(branch_id, metric_key);
CREATE INDEX ix_m3_rules_process
    ON tbl_16_m3_monitoring_rules(process_definition_id);

CREATE TABLE tbl_16_m3_monitoring_alerts (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    branch_id INTEGER,
    rule_id INTEGER NOT NULL,
    process_instance_id INTEGER,
    alert_code TEXT NOT NULL COLLATE NOCASE,
    source_type TEXT NOT NULL
        CHECK (source_type IN ('SYSTEM', 'PROCESS', 'DEVICE', 'SENSOR', 'MANUAL')),
    source_reference TEXT,
    severity TEXT NOT NULL CHECK (severity IN ('INFO', 'WARNING', 'ERROR', 'CRITICAL')),
    title TEXT NOT NULL,
    message TEXT,
    observed_value REAL,
    threshold_value REAL,
    status TEXT NOT NULL DEFAULT 'OPEN'
        CHECK (status IN ('OPEN', 'ACKNOWLEDGED', 'RESOLVED', 'CLOSED')),
    deduplication_key TEXT,
    triggered_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    acknowledged_at TEXT,
    acknowledged_actor_reference TEXT,
    resolved_at TEXT,
    resolved_actor_reference TEXT,
    closed_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_m3_alert_company FOREIGN KEY (company_id)
        REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_m3_alert_branch_company FOREIGN KEY (branch_id, company_id)
        REFERENCES tbl_16_m1_branches(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_m3_alert_rule_company FOREIGN KEY (rule_id, company_id)
        REFERENCES tbl_16_m3_monitoring_rules(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_m3_alert_process_instance_company FOREIGN KEY (process_instance_id, company_id)
        REFERENCES tbl_16_m2_process_instances(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT uq_m3_alert_company_code UNIQUE (company_id, alert_code)
);
CREATE INDEX ix_m3_alerts_status_severity_date
    ON tbl_16_m3_monitoring_alerts(status, severity, triggered_at DESC);
CREATE INDEX ix_m3_alerts_branch_status
    ON tbl_16_m3_monitoring_alerts(branch_id, status);
CREATE INDEX ix_m3_alerts_rule_date
    ON tbl_16_m3_monitoring_alerts(rule_id, triggered_at DESC);
CREATE UNIQUE INDEX ux_m3_alert_active_deduplication
    ON tbl_16_m3_monitoring_alerts(company_id, deduplication_key)
    WHERE deduplication_key IS NOT NULL AND status IN ('OPEN', 'ACKNOWLEDGED');

CREATE TABLE tbl_16_m3_monitoring_alert_events (
    id INTEGER PRIMARY KEY,
    alert_id INTEGER NOT NULL,
    event_type TEXT NOT NULL
        CHECK (event_type IN ('TRIGGERED', 'ACKNOWLEDGED', 'ESCALATED', 'COMMENTED', 'RESOLVED', 'CLOSED', 'REOPENED')),
    previous_status TEXT,
    new_status TEXT,
    actor_reference TEXT,
    event_message TEXT,
    event_data_json TEXT,
    occurred_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_m3_alert_event_alert FOREIGN KEY (alert_id)
        REFERENCES tbl_16_m3_monitoring_alerts(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m3_alert_events_alert_date
    ON tbl_16_m3_monitoring_alert_events(alert_id, occurred_at DESC);

-- Estado del registro central de módulos tras incorporar M03.
UPDATE tbl_16_m1_module_registry
SET implementation_status = 'IN_PROGRESS', is_enabled = 0, updated_at = CURRENT_TIMESTAMP
WHERE module_code = 'M03';
