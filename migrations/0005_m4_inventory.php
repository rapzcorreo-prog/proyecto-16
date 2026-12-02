<?php
declare(strict_types=1);

use App\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE TABLE tbl_16_m4_product_categories (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL,
    parent_category_id INTEGER, category_code TEXT NOT NULL COLLATE NOCASE,
    category_name TEXT NOT NULL, description TEXT,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id, company_id), UNIQUE (company_id, category_code),
    FOREIGN KEY (parent_category_id) REFERENCES tbl_16_m4_product_categories(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (parent_category_id IS NULL OR parent_category_id <> id)
);
CREATE INDEX ix_m4_categories_company_parent ON tbl_16_m4_product_categories(company_id,parent_category_id);

CREATE TABLE tbl_16_m4_units_of_measure (
    id INTEGER PRIMARY KEY, unit_code TEXT NOT NULL COLLATE NOCASE UNIQUE,
    unit_name TEXT NOT NULL, symbol TEXT NOT NULL, dimension_code TEXT NOT NULL,
    decimal_places INTEGER NOT NULL DEFAULT 0 CHECK (decimal_places BETWEEN 0 AND 9),
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0,1)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE tbl_16_m4_products (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, category_id INTEGER,
    sku TEXT NOT NULL COLLATE NOCASE, product_name TEXT NOT NULL, description TEXT,
    base_unit_id INTEGER NOT NULL, tracks_lot INTEGER NOT NULL DEFAULT 0 CHECK (tracks_lot IN (0,1)),
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id), UNIQUE (company_id,sku),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (category_id,company_id) REFERENCES tbl_16_m4_product_categories(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (base_unit_id) REFERENCES tbl_16_m4_units_of_measure(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m4_products_category ON tbl_16_m4_products(company_id,category_id);
CREATE INDEX ix_m4_products_status ON tbl_16_m4_products(company_id,status);

CREATE TABLE tbl_16_m4_product_barcodes (
    id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    barcode TEXT NOT NULL COLLATE NOCASE, barcode_type TEXT NOT NULL DEFAULT 'EAN13',
    presentation_label TEXT, quantity_in_base_unit TEXT NOT NULL DEFAULT '1',
    is_primary INTEGER NOT NULL DEFAULT 0 CHECK (is_primary IN (0,1)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (company_id,barcode),
    FOREIGN KEY (product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m4_barcodes_product ON tbl_16_m4_product_barcodes(product_id,company_id);

CREATE TABLE tbl_16_m4_warehouses (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, branch_id INTEGER NOT NULL,
    warehouse_code TEXT NOT NULL COLLATE NOCASE, warehouse_name TEXT NOT NULL,
    warehouse_type TEXT NOT NULL DEFAULT 'STORE' CHECK (warehouse_type IN ('STORE','DISTRIBUTION','TRANSIT','OTHER')),
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id), UNIQUE (company_id,warehouse_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m4_warehouses_branch_status ON tbl_16_m4_warehouses(company_id,branch_id,status);

CREATE TABLE tbl_16_m4_warehouse_locations (
    id INTEGER PRIMARY KEY, warehouse_id INTEGER NOT NULL, parent_location_id INTEGER,
    location_code TEXT NOT NULL COLLATE NOCASE, location_name TEXT,
    location_type TEXT NOT NULL DEFAULT 'BIN', is_pickable INTEGER NOT NULL DEFAULT 1 CHECK (is_pickable IN (0,1)),
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,warehouse_id), UNIQUE (warehouse_id,location_code),
    FOREIGN KEY (warehouse_id) REFERENCES tbl_16_m4_warehouses(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (parent_location_id,warehouse_id) REFERENCES tbl_16_m4_warehouse_locations(id,warehouse_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (parent_location_id IS NULL OR parent_location_id <> id)
);
CREATE INDEX ix_m4_locations_parent ON tbl_16_m4_warehouse_locations(warehouse_id,parent_location_id);

CREATE TABLE tbl_16_m4_price_lists (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL,
    price_list_code TEXT NOT NULL COLLATE NOCASE, price_list_name TEXT NOT NULL,
    channel_code TEXT, currency_code TEXT NOT NULL, valid_from TEXT NOT NULL, valid_to TEXT,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id), UNIQUE (company_id,price_list_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (valid_to IS NULL OR valid_to >= valid_from)
);
CREATE INDEX ix_m4_price_lists_state ON tbl_16_m4_price_lists(company_id,status,valid_from);

CREATE TABLE tbl_16_m4_product_prices (
    id INTEGER PRIMARY KEY, price_list_id INTEGER NOT NULL, product_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    amount_minor INTEGER NOT NULL CHECK (amount_minor >= 0), valid_from TEXT NOT NULL, valid_to TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id),
    FOREIGN KEY (price_list_id,company_id) REFERENCES tbl_16_m4_price_lists(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (valid_to IS NULL OR valid_to >= valid_from)
);
CREATE INDEX ix_m4_product_prices_lookup ON tbl_16_m4_product_prices(company_id,price_list_id,product_id,valid_from);

CREATE TABLE tbl_16_m4_inventory_lots (
    id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL, company_id INTEGER NOT NULL, warehouse_id INTEGER,
    lot_code TEXT NOT NULL COLLATE NOCASE, manufactured_at TEXT, expires_at TEXT,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','EXPIRED','BLOCKED')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,product_id), UNIQUE (product_id,lot_code),
    FOREIGN KEY (product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (warehouse_id,company_id) REFERENCES tbl_16_m4_warehouses(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (expires_at IS NULL OR manufactured_at IS NULL OR expires_at >= manufactured_at)
);
CREATE INDEX ix_m4_lots_expiration ON tbl_16_m4_inventory_lots(company_id,expires_at,status);

CREATE TABLE tbl_16_m4_inventory_documents (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, branch_id INTEGER NOT NULL,
    document_type TEXT NOT NULL CHECK (document_type IN ('RECEIPT','ISSUE','TRANSFER','ADJUSTMENT_IN','ADJUSTMENT_OUT','COUNT_GAIN','COUNT_LOSS')),
    document_number TEXT NOT NULL COLLATE NOCASE, document_date TEXT NOT NULL,
    source_warehouse_id INTEGER, destination_warehouse_id INTEGER,
    status TEXT NOT NULL DEFAULT 'DRAFT' CHECK (status IN ('DRAFT','POSTED','CANCELLED')),
    created_by_user_id INTEGER, external_reference TEXT, notes TEXT, posted_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id),
    UNIQUE (company_id,document_type,document_number),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (source_warehouse_id,company_id) REFERENCES tbl_16_m4_warehouses(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (destination_warehouse_id,company_id) REFERENCES tbl_16_m4_warehouses(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES tbl_16_m5_users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK ((source_warehouse_id IS NULL AND destination_warehouse_id IS NULL) OR company_id IS NOT NULL),
    CHECK (source_warehouse_id IS NULL OR destination_warehouse_id IS NULL OR source_warehouse_id <> destination_warehouse_id),
    CHECK (document_type <> 'TRANSFER' OR (source_warehouse_id IS NOT NULL AND destination_warehouse_id IS NOT NULL)),
    CHECK (status <> 'POSTED' OR posted_at IS NOT NULL)
);
CREATE INDEX ix_m4_documents_branch_date ON tbl_16_m4_inventory_documents(company_id,branch_id,document_date);
CREATE INDEX ix_m4_documents_status ON tbl_16_m4_inventory_documents(company_id,status);

CREATE TABLE tbl_16_m4_inventory_document_lines (
    id INTEGER PRIMARY KEY, document_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    line_number INTEGER NOT NULL CHECK (line_number > 0), product_id INTEGER NOT NULL,
    unit_id INTEGER NOT NULL, quantity TEXT NOT NULL, unit_cost_minor INTEGER CHECK (unit_cost_minor IS NULL OR unit_cost_minor >= 0),
    lot_id INTEGER, notes TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,document_id), UNIQUE (document_id,line_number),
    FOREIGN KEY (document_id,company_id) REFERENCES tbl_16_m4_inventory_documents(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (unit_id) REFERENCES tbl_16_m4_units_of_measure(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (lot_id,product_id) REFERENCES tbl_16_m4_inventory_lots(id,product_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m4_document_lines_company_doc ON tbl_16_m4_inventory_document_lines(company_id,document_id);
CREATE INDEX ix_m4_document_lines_product ON tbl_16_m4_inventory_document_lines(product_id,company_id);

CREATE TABLE tbl_16_m4_inventory_movements (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, document_id INTEGER NOT NULL, document_line_id INTEGER NOT NULL,
    product_id INTEGER NOT NULL, warehouse_id INTEGER NOT NULL, warehouse_location_id INTEGER, lot_id INTEGER,
    movement_type TEXT NOT NULL CHECK (movement_type IN ('IN','OUT','TRANSFER_IN','TRANSFER_OUT')),
    quantity_delta TEXT NOT NULL, unit_cost_minor INTEGER CHECK (unit_cost_minor IS NULL OR unit_cost_minor >= 0),
    occurred_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, performed_by_user_id INTEGER,
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (document_id,company_id) REFERENCES tbl_16_m4_inventory_documents(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (document_line_id,document_id) REFERENCES tbl_16_m4_inventory_document_lines(id,document_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (warehouse_id,company_id) REFERENCES tbl_16_m4_warehouses(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (warehouse_location_id,warehouse_id) REFERENCES tbl_16_m4_warehouse_locations(id,warehouse_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (lot_id,product_id) REFERENCES tbl_16_m4_inventory_lots(id,product_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (performed_by_user_id) REFERENCES tbl_16_m5_users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK ((warehouse_location_id IS NULL) OR warehouse_id IS NOT NULL),
    CHECK ((lot_id IS NULL) OR product_id IS NOT NULL)
);
CREATE INDEX ix_m4_movements_product_time ON tbl_16_m4_inventory_movements(company_id,product_id,occurred_at);
CREATE INDEX ix_m4_movements_document ON tbl_16_m4_inventory_movements(document_id,company_id);
CREATE INDEX ix_m4_movements_line ON tbl_16_m4_inventory_movements(document_line_id,document_id);
CREATE INDEX ix_m4_movements_warehouse ON tbl_16_m4_inventory_movements(warehouse_id,company_id);
CREATE INDEX ix_m4_movements_location ON tbl_16_m4_inventory_movements(warehouse_location_id,warehouse_id);
CREATE INDEX ix_m4_movements_lot ON tbl_16_m4_inventory_movements(lot_id,product_id);
CREATE TRIGGER tr_m4_movements_no_update BEFORE UPDATE ON tbl_16_m4_inventory_movements BEGIN SELECT RAISE(ABORT,'inventory movements are immutable'); END;
CREATE TRIGGER tr_m4_movements_no_delete BEFORE DELETE ON tbl_16_m4_inventory_movements BEGIN SELECT RAISE(ABORT,'inventory movements are immutable'); END;

CREATE TABLE tbl_16_m4_inventory_balances (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, product_id INTEGER NOT NULL,
    warehouse_id INTEGER NOT NULL, warehouse_location_id INTEGER, lot_id INTEGER,
    quantity_on_hand TEXT NOT NULL DEFAULT '0', updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (warehouse_id,company_id) REFERENCES tbl_16_m4_warehouses(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (warehouse_location_id,warehouse_id) REFERENCES tbl_16_m4_warehouse_locations(id,warehouse_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (lot_id,product_id) REFERENCES tbl_16_m4_inventory_lots(id,product_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE UNIQUE INDEX uq_m4_balance_grain ON tbl_16_m4_inventory_balances(company_id,product_id,warehouse_id,COALESCE(warehouse_location_id,-1),COALESCE(lot_id,-1));
CREATE INDEX ix_m4_balances_product ON tbl_16_m4_inventory_balances(company_id,product_id,warehouse_id);

CREATE TABLE tbl_16_m4_inventory_count_sessions (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, warehouse_id INTEGER NOT NULL,
    session_code TEXT NOT NULL COLLATE NOCASE, status TEXT NOT NULL DEFAULT 'PLANNED' CHECK (status IN ('PLANNED','IN_PROGRESS','RECONCILED','CANCELLED')),
    started_at TEXT, completed_at TEXT, created_by_user_id INTEGER, notes TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (company_id,session_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (warehouse_id,company_id) REFERENCES tbl_16_m4_warehouses(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id) REFERENCES tbl_16_m5_users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (completed_at IS NULL OR started_at IS NULL OR completed_at >= started_at)
);
CREATE INDEX ix_m4_counts_warehouse_status ON tbl_16_m4_inventory_count_sessions(company_id,warehouse_id,status);

CREATE TABLE tbl_16_m4_inventory_count_lines (
    id INTEGER PRIMARY KEY, count_session_id INTEGER NOT NULL, product_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    warehouse_location_id INTEGER, lot_id INTEGER, expected_quantity TEXT NOT NULL DEFAULT '0',
    counted_quantity TEXT, counted_at TEXT, notes TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (count_session_id) REFERENCES tbl_16_m4_inventory_count_sessions(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (warehouse_location_id) REFERENCES tbl_16_m4_warehouse_locations(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (lot_id,product_id) REFERENCES tbl_16_m4_inventory_lots(id,product_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m4_count_lines_session ON tbl_16_m4_inventory_count_lines(count_session_id);
CREATE INDEX ix_m4_count_lines_product ON tbl_16_m4_inventory_count_lines(company_id,product_id);
CREATE UNIQUE INDEX uq_m4_count_line_grain ON tbl_16_m4_inventory_count_lines(count_session_id,product_id,COALESCE(warehouse_location_id,-1),COALESCE(lot_id,-1));
CREATE TRIGGER tr_m4_posted_line_update BEFORE UPDATE ON tbl_16_m4_inventory_document_lines
WHEN (SELECT status FROM tbl_16_m4_inventory_documents WHERE id=OLD.document_id)='POSTED'
BEGIN SELECT RAISE(ABORT,'posted document lines are immutable'); END;
CREATE TRIGGER tr_m4_posted_line_delete BEFORE DELETE ON tbl_16_m4_inventory_document_lines
WHEN (SELECT status FROM tbl_16_m4_inventory_documents WHERE id=OLD.document_id)='POSTED'
BEGIN SELECT RAISE(ABORT,'posted document lines are immutable'); END;
SQL);
    }
};
