<?php
declare(strict_types=1);

use App\Core\Database\Migration;

/** Minimal M08 parent table required by M07; no M08 maintenance workflows are included. */
return new class implements Migration {
    public function up(PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE TABLE tbl_16_m8_assets (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    branch_id INTEGER NOT NULL,
    warehouse_location_id INTEGER,
    asset_code TEXT NOT NULL COLLATE NOCASE,
    asset_name TEXT NOT NULL,
    asset_type TEXT NOT NULL DEFAULT 'GENERAL',
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE','RETIRED')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id), UNIQUE (company_id,asset_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (warehouse_location_id) REFERENCES tbl_16_m4_warehouse_locations(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m8_assets_branch_status ON tbl_16_m8_assets(company_id,branch_id,status);
CREATE INDEX ix_m8_assets_location ON tbl_16_m8_assets(warehouse_location_id);
SQL);
    }
};
