<?php
declare(strict_types=1);

use App\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE TABLE tbl_16_m11_suppliers (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL,
    supplier_code TEXT NOT NULL COLLATE NOCASE, supplier_name TEXT NOT NULL,
    tax_id TEXT, email TEXT, phone TEXT, status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE','BLOCKED')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id), UNIQUE (company_id,supplier_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m11_suppliers_company_status ON tbl_16_m11_suppliers(company_id,status);

CREATE TABLE tbl_16_m11_supplier_contacts (
    id INTEGER PRIMARY KEY, supplier_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    contact_name TEXT NOT NULL, position_title TEXT, email TEXT, phone TEXT,
    is_primary INTEGER NOT NULL DEFAULT 0 CHECK (is_primary IN (0,1)),
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (supplier_id,email) ,
    FOREIGN KEY (supplier_id,company_id) REFERENCES tbl_16_m11_suppliers(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m11_supplier_contacts_supplier ON tbl_16_m11_supplier_contacts(company_id,supplier_id);

CREATE TABLE rel_16_m11_supplier_products (
    id INTEGER PRIMARY KEY, supplier_id INTEGER NOT NULL, product_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    supplier_sku TEXT, lead_time_days INTEGER CHECK (lead_time_days IS NULL OR lead_time_days >= 0),
    min_order_quantity TEXT NOT NULL DEFAULT '0', status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (supplier_id,product_id),
    FOREIGN KEY (supplier_id,company_id) REFERENCES tbl_16_m11_suppliers(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m11_supplier_products_product ON rel_16_m11_supplier_products(company_id,product_id);

CREATE TABLE tbl_16_m11_purchase_requests (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, branch_id INTEGER NOT NULL,
    request_number TEXT NOT NULL COLLATE NOCASE, requested_by_user_id INTEGER,
    status TEXT NOT NULL DEFAULT 'DRAFT' CHECK (status IN ('DRAFT','SUBMITTED','APPROVED','REJECTED','CANCELLED','CLOSED')),
    needed_by_date TEXT, notes TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id), UNIQUE (company_id,request_number),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (requested_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m11_purchase_requests_branch_status ON tbl_16_m11_purchase_requests(company_id,branch_id,status);

CREATE TABLE tbl_16_m11_purchase_request_lines (
    id INTEGER PRIMARY KEY, purchase_request_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    line_number INTEGER NOT NULL CHECK (line_number > 0), product_id INTEGER NOT NULL, unit_id INTEGER NOT NULL,
    quantity TEXT NOT NULL, requested_unit_price_minor INTEGER CHECK (requested_unit_price_minor IS NULL OR requested_unit_price_minor >= 0),
    notes TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,purchase_request_id), UNIQUE (purchase_request_id,line_number),
    FOREIGN KEY (purchase_request_id,company_id) REFERENCES tbl_16_m11_purchase_requests(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (unit_id) REFERENCES tbl_16_m4_units_of_measure(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (CAST(quantity AS REAL) >= 0)
);
CREATE INDEX ix_m11_purchase_request_lines_request ON tbl_16_m11_purchase_request_lines(company_id,purchase_request_id);
CREATE INDEX ix_m11_purchase_request_lines_product ON tbl_16_m11_purchase_request_lines(company_id,product_id);

CREATE TABLE tbl_16_m11_purchase_orders (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, branch_id INTEGER NOT NULL, supplier_id INTEGER NOT NULL,
    purchase_request_id INTEGER, order_number TEXT NOT NULL COLLATE NOCASE, order_date TEXT NOT NULL,
    currency_code TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'DRAFT' CHECK (status IN ('DRAFT','ISSUED','PARTIALLY_RECEIVED','CLOSED','CANCELLED')),
    created_by_user_id INTEGER, notes TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id), UNIQUE (company_id,order_number),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (supplier_id,company_id) REFERENCES tbl_16_m11_suppliers(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (purchase_request_id,company_id) REFERENCES tbl_16_m11_purchase_requests(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (created_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m11_purchase_orders_supplier_status ON tbl_16_m11_purchase_orders(company_id,supplier_id,status);
CREATE INDEX ix_m11_purchase_orders_request ON tbl_16_m11_purchase_orders(company_id,purchase_request_id);

CREATE TABLE tbl_16_m11_purchase_order_lines (
    id INTEGER PRIMARY KEY, purchase_order_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    line_number INTEGER NOT NULL CHECK (line_number > 0), product_id INTEGER NOT NULL, unit_id INTEGER NOT NULL,
    quantity TEXT NOT NULL, unit_price_minor INTEGER NOT NULL CHECK (unit_price_minor >= 0),
    notes TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,purchase_order_id), UNIQUE (purchase_order_id,line_number),
    FOREIGN KEY (purchase_order_id,company_id) REFERENCES tbl_16_m11_purchase_orders(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (unit_id) REFERENCES tbl_16_m4_units_of_measure(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (CAST(quantity AS REAL) >= 0)
);
CREATE INDEX ix_m11_purchase_order_lines_order ON tbl_16_m11_purchase_order_lines(company_id,purchase_order_id);
CREATE INDEX ix_m11_purchase_order_lines_product ON tbl_16_m11_purchase_order_lines(company_id,product_id);

CREATE TABLE tbl_16_m11_goods_receipts (
    id INTEGER PRIMARY KEY, purchase_order_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    branch_id INTEGER NOT NULL, warehouse_id INTEGER NOT NULL, received_by_user_id INTEGER,
    inventory_document_id INTEGER, receipt_number TEXT NOT NULL COLLATE NOCASE, receipt_date TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'DRAFT' CHECK (status IN ('DRAFT','POSTED','CANCELLED')),
    notes TEXT, posted_at TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id), UNIQUE (id,purchase_order_id), UNIQUE (company_id,receipt_number),
    FOREIGN KEY (purchase_order_id,company_id) REFERENCES tbl_16_m11_purchase_orders(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (warehouse_id,company_id) REFERENCES tbl_16_m4_warehouses(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (received_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (inventory_document_id,company_id) REFERENCES tbl_16_m4_inventory_documents(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (status <> 'POSTED' OR posted_at IS NOT NULL)
);
CREATE INDEX ix_m11_goods_receipts_order_status ON tbl_16_m11_goods_receipts(company_id,purchase_order_id,status);
CREATE INDEX ix_m11_goods_receipts_inventory_document ON tbl_16_m11_goods_receipts(company_id,inventory_document_id);

CREATE TABLE tbl_16_m11_goods_receipt_lines (
    id INTEGER PRIMARY KEY, goods_receipt_id INTEGER NOT NULL, purchase_order_id INTEGER NOT NULL,
    purchase_order_line_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    product_id INTEGER NOT NULL, lot_id INTEGER,
    inventory_document_id INTEGER, inventory_document_line_id INTEGER,
    line_number INTEGER NOT NULL CHECK (line_number > 0),
    received_quantity TEXT NOT NULL, accepted_quantity TEXT NOT NULL DEFAULT '0', rejected_quantity TEXT NOT NULL DEFAULT '0',
    unit_cost_minor INTEGER CHECK (unit_cost_minor IS NULL OR unit_cost_minor >= 0),
    notes TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (goods_receipt_id, line_number),
    FOREIGN KEY (goods_receipt_id,purchase_order_id) REFERENCES tbl_16_m11_goods_receipts(id,purchase_order_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (purchase_order_line_id,purchase_order_id) REFERENCES tbl_16_m11_purchase_order_lines(id,purchase_order_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (lot_id,product_id) REFERENCES tbl_16_m4_inventory_lots(id,product_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (inventory_document_line_id,inventory_document_id) REFERENCES tbl_16_m4_inventory_document_lines(id,document_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK ((inventory_document_id IS NULL AND inventory_document_line_id IS NULL) OR (inventory_document_id IS NOT NULL AND inventory_document_line_id IS NOT NULL)),
    CHECK (CAST(received_quantity AS REAL) >= 0),
    CHECK (CAST(accepted_quantity AS REAL) >= 0),
    CHECK (CAST(rejected_quantity AS REAL) >= 0)
);
CREATE INDEX ix_m11_goods_receipt_lines_receipt ON tbl_16_m11_goods_receipt_lines(goods_receipt_id,purchase_order_id);
CREATE INDEX ix_m11_goods_receipt_lines_order_line ON tbl_16_m11_goods_receipt_lines(purchase_order_line_id,purchase_order_id);
CREATE INDEX ix_m11_goods_receipt_lines_product ON tbl_16_m11_goods_receipt_lines(company_id,product_id);
CREATE INDEX ix_m11_goods_receipt_lines_lot ON tbl_16_m11_goods_receipt_lines(lot_id,product_id);
CREATE INDEX ix_m11_goods_receipt_lines_inventory_line ON tbl_16_m11_goods_receipt_lines(inventory_document_id,inventory_document_line_id);
SQL);
    }
};
