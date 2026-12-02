<?php
declare(strict_types=1);

use App\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE TABLE tbl_16_m6_audit_events (
    id INTEGER PRIMARY KEY,
    company_id INTEGER,
    branch_id INTEGER,
    actor_user_id INTEGER,
    module_code TEXT,
    action_code TEXT NOT NULL,
    entity_type TEXT,
    entity_id TEXT,
    outcome TEXT NOT NULL DEFAULT 'SUCCESS' CHECK (outcome IN ('SUCCESS','FAILURE','DENIED')),
    occurred_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    request_id TEXT,
    correlation_id TEXT,
    source TEXT NOT NULL DEFAULT 'WEB',
    summary TEXT,
    context_json TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(context_json)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (actor_user_id) REFERENCES tbl_16_m5_users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (module_code) REFERENCES tbl_16_m1_module_registry(module_code) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (branch_id IS NULL OR company_id IS NOT NULL)
);
CREATE INDEX ix_m6_events_occurred ON tbl_16_m6_audit_events(occurred_at DESC,id DESC);
CREATE INDEX ix_m6_events_company_occurred ON tbl_16_m6_audit_events(company_id,occurred_at DESC);
CREATE INDEX ix_m6_events_actor_occurred ON tbl_16_m6_audit_events(actor_user_id,occurred_at DESC);
CREATE INDEX ix_m6_events_module_occurred ON tbl_16_m6_audit_events(module_code,occurred_at DESC);
CREATE INDEX ix_m6_events_entity ON tbl_16_m6_audit_events(entity_type,entity_id);

CREATE TABLE tbl_16_m6_audit_event_changes (
    id INTEGER PRIMARY KEY,
    audit_event_id INTEGER NOT NULL,
    field_name TEXT NOT NULL,
    change_sequence INTEGER NOT NULL DEFAULT 1 CHECK (change_sequence > 0),
    old_value_json TEXT CHECK (old_value_json IS NULL OR json_valid(old_value_json)),
    new_value_json TEXT CHECK (new_value_json IS NULL OR json_valid(new_value_json)),
    is_redacted INTEGER NOT NULL DEFAULT 0 CHECK (is_redacted IN (0,1)),
    redaction_reason TEXT,
    UNIQUE (audit_event_id,field_name,change_sequence),
    FOREIGN KEY (audit_event_id) REFERENCES tbl_16_m6_audit_events(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m6_changes_event ON tbl_16_m6_audit_event_changes(audit_event_id);
CREATE TRIGGER tr_m6_events_no_update BEFORE UPDATE ON tbl_16_m6_audit_events BEGIN SELECT RAISE(ABORT,'audit events are immutable'); END;
CREATE TRIGGER tr_m6_events_no_delete BEFORE DELETE ON tbl_16_m6_audit_events BEGIN SELECT RAISE(ABORT,'audit events are immutable'); END;
CREATE TRIGGER tr_m6_changes_no_update BEFORE UPDATE ON tbl_16_m6_audit_event_changes BEGIN SELECT RAISE(ABORT,'audit changes are immutable'); END;
CREATE TRIGGER tr_m6_changes_no_delete BEFORE DELETE ON tbl_16_m6_audit_event_changes BEGIN SELECT RAISE(ABORT,'audit changes are immutable'); END;
SQL);
    }
};
