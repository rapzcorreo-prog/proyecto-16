<?php
declare(strict_types=1);

use App\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE TABLE tbl_16_m10_cost_centers (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, branch_id INTEGER,
    parent_cost_center_id INTEGER,
    cost_center_code TEXT NOT NULL COLLATE NOCASE, cost_center_name TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id), UNIQUE (company_id,cost_center_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (parent_cost_center_id,company_id) REFERENCES tbl_16_m10_cost_centers(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (parent_cost_center_id IS NULL OR parent_cost_center_id <> id)
);
CREATE INDEX ix_m10_cost_centers_company_status ON tbl_16_m10_cost_centers(company_id,status);
CREATE INDEX ix_m10_cost_centers_parent ON tbl_16_m10_cost_centers(company_id,parent_cost_center_id);

CREATE TABLE tbl_16_m10_expense_categories (
    id INTEGER PRIMARY KEY, company_id INTEGER,
    category_code TEXT NOT NULL COLLATE NOCASE, category_name TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (company_id,category_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m10_expense_categories_company_status ON tbl_16_m10_expense_categories(company_id,status);

CREATE TABLE tbl_16_m10_financial_documents (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, branch_id INTEGER NOT NULL,
    expense_category_id INTEGER, cost_center_id INTEGER,
    created_by_user_id INTEGER,
    document_type TEXT NOT NULL CHECK (document_type IN ('EXPENSE','INCOME','PAYABLE','RECEIVABLE','ADJUSTMENT')),
    document_number TEXT NOT NULL COLLATE NOCASE, document_date TEXT NOT NULL,
    currency_code TEXT NOT NULL,
    total_minor INTEGER NOT NULL DEFAULT 0 CHECK (total_minor >= 0),
    status TEXT NOT NULL DEFAULT 'DRAFT' CHECK (status IN ('DRAFT','POSTED','CANCELLED')),
    description TEXT, posted_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id), UNIQUE (company_id,document_type,document_number),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (expense_category_id) REFERENCES tbl_16_m10_expense_categories(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (cost_center_id,company_id) REFERENCES tbl_16_m10_cost_centers(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (status <> 'POSTED' OR posted_at IS NOT NULL)
);
CREATE INDEX ix_m10_financial_documents_branch_status ON tbl_16_m10_financial_documents(company_id,branch_id,status);
CREATE INDEX ix_m10_financial_documents_category ON tbl_16_m10_financial_documents(company_id,expense_category_id);
CREATE INDEX ix_m10_financial_documents_cost_center ON tbl_16_m10_financial_documents(company_id,cost_center_id);

CREATE TABLE tbl_16_m10_financial_document_lines (
    id INTEGER PRIMARY KEY, financial_document_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    expense_category_id INTEGER NOT NULL, cost_center_id INTEGER,
    line_number INTEGER NOT NULL CHECK (line_number > 0),
    description TEXT, quantity TEXT NOT NULL DEFAULT '1', unit_amount_minor INTEGER NOT NULL CHECK (unit_amount_minor >= 0),
    amount_minor INTEGER NOT NULL CHECK (amount_minor >= 0),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id), UNIQUE (id,financial_document_id), UNIQUE (financial_document_id,line_number),
    FOREIGN KEY (financial_document_id,company_id) REFERENCES tbl_16_m10_financial_documents(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (expense_category_id) REFERENCES tbl_16_m10_expense_categories(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (cost_center_id,company_id) REFERENCES tbl_16_m10_cost_centers(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (CAST(quantity AS REAL) >= 0)
);
CREATE INDEX ix_m10_document_lines_document ON tbl_16_m10_financial_document_lines(company_id,financial_document_id);
CREATE INDEX ix_m10_document_lines_category ON tbl_16_m10_financial_document_lines(expense_category_id);
CREATE INDEX ix_m10_document_lines_cost_center ON tbl_16_m10_financial_document_lines(company_id,cost_center_id);

CREATE TABLE tbl_16_m10_cost_allocations (
    id INTEGER PRIMARY KEY, financial_document_line_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    cost_center_id INTEGER NOT NULL, allocation_percent INTEGER CHECK (allocation_percent IS NULL OR allocation_percent BETWEEN 0 AND 100),
    amount_minor INTEGER NOT NULL CHECK (amount_minor >= 0),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (financial_document_line_id,cost_center_id),
    FOREIGN KEY (financial_document_line_id,company_id) REFERENCES tbl_16_m10_financial_document_lines(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (cost_center_id,company_id) REFERENCES tbl_16_m10_cost_centers(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m10_allocations_line ON tbl_16_m10_cost_allocations(company_id,financial_document_line_id);
CREATE INDEX ix_m10_allocations_center ON tbl_16_m10_cost_allocations(company_id,cost_center_id);

CREATE TABLE tbl_16_m10_financial_payment_records (
    id INTEGER PRIMARY KEY, financial_document_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    recorded_by_user_id INTEGER,
    payment_method TEXT NOT NULL CHECK (payment_method IN ('CASH','CARD','TRANSFER','CHECK','OTHER')),
    amount_minor INTEGER NOT NULL CHECK (amount_minor >= 0),
    payment_date TEXT NOT NULL, reference TEXT, status TEXT NOT NULL DEFAULT 'RECORDED' CHECK (status IN ('RECORDED','VOID')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (financial_document_id,company_id) REFERENCES tbl_16_m10_financial_documents(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (recorded_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m10_payment_records_document_status ON tbl_16_m10_financial_payment_records(company_id,financial_document_id,status);
CREATE INDEX ix_m10_payment_records_recorder ON tbl_16_m10_financial_payment_records(company_id,recorded_by_user_id);
SQL);
    }
};
