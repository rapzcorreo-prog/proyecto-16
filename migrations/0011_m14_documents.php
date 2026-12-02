<?php
declare(strict_types=1);

use App\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE TABLE tbl_16_m14_documents (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, branch_id INTEGER,
    owner_user_id INTEGER,
    document_code TEXT NOT NULL COLLATE NOCASE,
    title TEXT NOT NULL, description TEXT,
    mime_type TEXT, file_name TEXT, file_size_bytes INTEGER CHECK (file_size_bytes IS NULL OR file_size_bytes >= 0),
    storage_uri TEXT, checksum_sha256 TEXT,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','ARCHIVED','DELETED')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id), UNIQUE (company_id,document_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (owner_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK ((branch_id IS NULL) OR company_id IS NOT NULL),
    CHECK (checksum_sha256 IS NULL OR length(checksum_sha256)=64)
);
CREATE INDEX ix_m14_documents_company_status ON tbl_16_m14_documents(company_id,status);
CREATE INDEX ix_m14_documents_branch_status ON tbl_16_m14_documents(company_id,branch_id,status);
CREATE INDEX ix_m14_documents_owner ON tbl_16_m14_documents(company_id,owner_user_id);
SQL);
    }
};
