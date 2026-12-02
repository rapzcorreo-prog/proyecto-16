<?php
declare(strict_types=1);

use App\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE TABLE tbl_16_m9_hseq_checklist_templates (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL,
    template_code TEXT NOT NULL COLLATE NOCASE, template_name TEXT NOT NULL,
    description TEXT, status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE','ARCHIVED')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id), UNIQUE (company_id,template_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m9_templates_company_status ON tbl_16_m9_hseq_checklist_templates(company_id,status);

CREATE TABLE tbl_16_m9_hseq_checklist_items (
    id INTEGER PRIMARY KEY, template_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    item_code TEXT NOT NULL COLLATE NOCASE, item_text TEXT NOT NULL,
    response_type TEXT NOT NULL DEFAULT 'BOOLEAN' CHECK (response_type IN ('BOOLEAN','TEXT','NUMBER','SELECT')),
    required INTEGER NOT NULL DEFAULT 1 CHECK (required IN (0,1)),
    sequence_number INTEGER NOT NULL CHECK (sequence_number > 0),
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,template_id), UNIQUE (template_id,item_code), UNIQUE (template_id,sequence_number),
    FOREIGN KEY (template_id,company_id) REFERENCES tbl_16_m9_hseq_checklist_templates(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m9_items_template_status ON tbl_16_m9_hseq_checklist_items(template_id,status);

CREATE TABLE tbl_16_m9_hseq_inspections (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, branch_id INTEGER NOT NULL,
    template_id INTEGER NOT NULL, inspector_user_id INTEGER,
    inspection_code TEXT NOT NULL COLLATE NOCASE, inspection_date TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'PLANNED' CHECK (status IN ('PLANNED','IN_PROGRESS','COMPLETED','CANCELLED')),
    findings TEXT, started_at TEXT, completed_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,template_id), UNIQUE (company_id,inspection_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (template_id,company_id) REFERENCES tbl_16_m9_hseq_checklist_templates(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (inspector_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (completed_at IS NULL OR started_at IS NULL OR completed_at >= started_at)
);
CREATE INDEX ix_m9_inspections_branch_status ON tbl_16_m9_hseq_inspections(company_id,branch_id,status);
CREATE INDEX ix_m9_inspections_template ON tbl_16_m9_hseq_inspections(company_id,template_id,status);

CREATE TABLE tbl_16_m9_hseq_inspection_results (
    id INTEGER PRIMARY KEY, inspection_id INTEGER NOT NULL, template_id INTEGER NOT NULL,
    checklist_item_id INTEGER NOT NULL,
    response_value TEXT, numeric_value TEXT, passed INTEGER CHECK (passed IS NULL OR passed IN (0,1)),
    finding TEXT, severity TEXT CHECK (severity IS NULL OR severity IN ('LOW','MEDIUM','HIGH','CRITICAL')),
    recorded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (inspection_id,checklist_item_id),
    FOREIGN KEY (inspection_id,template_id) REFERENCES tbl_16_m9_hseq_inspections(id,template_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (checklist_item_id,template_id) REFERENCES tbl_16_m9_hseq_checklist_items(id,template_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m9_results_inspection ON tbl_16_m9_hseq_inspection_results(inspection_id,template_id);
CREATE INDEX ix_m9_results_item ON tbl_16_m9_hseq_inspection_results(checklist_item_id,template_id);

CREATE TABLE tbl_16_m9_hseq_incidents (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, branch_id INTEGER NOT NULL,
    asset_id INTEGER, reported_by_user_id INTEGER,
    incident_code TEXT NOT NULL COLLATE NOCASE, incident_type TEXT NOT NULL,
    severity TEXT NOT NULL DEFAULT 'LOW' CHECK (severity IN ('LOW','MEDIUM','HIGH','CRITICAL')),
    status TEXT NOT NULL DEFAULT 'REPORTED' CHECK (status IN ('REPORTED','UNDER_INVESTIGATION','ACTION_PENDING','CLOSED','CANCELLED')),
    occurred_at TEXT NOT NULL, description TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (company_id,incident_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (reported_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (asset_id,company_id) REFERENCES tbl_16_m8_assets(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m9_incidents_branch_status ON tbl_16_m9_hseq_incidents(company_id,branch_id,status);
CREATE INDEX ix_m9_incidents_asset_status ON tbl_16_m9_hseq_incidents(company_id,asset_id,status);

CREATE TABLE tbl_16_m9_hseq_corrective_actions (
    id INTEGER PRIMARY KEY, incident_id INTEGER NOT NULL, assigned_user_id INTEGER,
    action_code TEXT NOT NULL COLLATE NOCASE, description TEXT NOT NULL,
    due_date TEXT, status TEXT NOT NULL DEFAULT 'OPEN' CHECK (status IN ('OPEN','IN_PROGRESS','VERIFICATION','CLOSED','CANCELLED')),
    completion_notes TEXT, completed_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (incident_id,action_code),
    FOREIGN KEY (incident_id) REFERENCES tbl_16_m9_hseq_incidents(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (assigned_user_id) REFERENCES tbl_16_m5_users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (completed_at IS NULL OR status='CLOSED')
);
CREATE INDEX ix_m9_actions_incident_status ON tbl_16_m9_hseq_corrective_actions(incident_id,status);
CREATE INDEX ix_m9_actions_assigned ON tbl_16_m9_hseq_corrective_actions(assigned_user_id,status);

CREATE TABLE tbl_16_m9_hseq_evidence (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL,
    inspection_id INTEGER, inspection_result_id INTEGER, incident_id INTEGER, document_id INTEGER,
    evidence_type TEXT NOT NULL DEFAULT 'DOCUMENT' CHECK (evidence_type IN ('DOCUMENT','PHOTO','VIDEO','NOTE','LINK')),
    title TEXT, notes TEXT, recorded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (inspection_id) REFERENCES tbl_16_m9_hseq_inspections(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (inspection_result_id) REFERENCES tbl_16_m9_hseq_inspection_results(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (incident_id) REFERENCES tbl_16_m9_hseq_incidents(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (document_id,company_id) REFERENCES tbl_16_m14_documents(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (inspection_id IS NOT NULL OR inspection_result_id IS NOT NULL OR incident_id IS NOT NULL)
);
CREATE INDEX ix_m9_evidence_inspection ON tbl_16_m9_hseq_evidence(inspection_id);
CREATE INDEX ix_m9_evidence_result ON tbl_16_m9_hseq_evidence(inspection_result_id);
CREATE INDEX ix_m9_evidence_incident ON tbl_16_m9_hseq_evidence(incident_id);
CREATE INDEX ix_m9_evidence_document ON tbl_16_m9_hseq_evidence(company_id,document_id);
SQL);
    }
};
