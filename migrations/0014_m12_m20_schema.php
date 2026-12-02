<?php
declare(strict_types=1);

use App\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE UNIQUE INDEX ux_m1_document_sequences_id_company
    ON tbl_16_m1_document_sequences(id,company_id);

CREATE TABLE tbl_16_m12_customers (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    customer_code TEXT NOT NULL COLLATE NOCASE,
    customer_type TEXT NOT NULL DEFAULT 'PERSON' CHECK(customer_type IN ('PERSON','BUSINESS','OTHER')),
    display_name TEXT NOT NULL,
    legal_name TEXT,
    tax_identifier TEXT,
    email TEXT,
    phone TEXT,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK(status IN ('ACTIVE','INACTIVE','ARCHIVED')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(company_id,customer_code),
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m12_customers_status ON tbl_16_m12_customers(company_id,status);
CREATE INDEX ix_m12_customers_email ON tbl_16_m12_customers(company_id,email);

CREATE TABLE tbl_16_m12_customer_addresses (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    customer_id INTEGER NOT NULL,
    address_type TEXT NOT NULL DEFAULT 'OTHER' CHECK(address_type IN ('BILLING','SHIPPING','HOME','WORK','OTHER')),
    recipient_name TEXT,
    address_line1 TEXT NOT NULL,
    address_line2 TEXT,
    district TEXT,
    city TEXT,
    region TEXT,
    postal_code TEXT,
    country_code TEXT NOT NULL CHECK(length(country_code)=2),
    is_default INTEGER NOT NULL DEFAULT 0 CHECK(is_default IN (0,1)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(customer_id,company_id) REFERENCES tbl_16_m12_customers(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m12_addresses_customer ON tbl_16_m12_customer_addresses(company_id,customer_id);
CREATE UNIQUE INDEX ux_m12_addresses_default
    ON tbl_16_m12_customer_addresses(company_id,customer_id,address_type) WHERE is_default=1;

CREATE TABLE tbl_16_m12_sales_channels (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    channel_code TEXT NOT NULL COLLATE NOCASE,
    channel_name TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK(status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(company_id,channel_code),
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m12_sales_channels_status ON tbl_16_m12_sales_channels(company_id,status);

CREATE TABLE tbl_16_m12_pos_terminals (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    branch_id INTEGER NOT NULL,
    sales_channel_id INTEGER NOT NULL,
    terminal_code TEXT NOT NULL COLLATE NOCASE,
    terminal_name TEXT,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK(status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(id,company_id,branch_id),
    UNIQUE(company_id,branch_id,terminal_code),
    FOREIGN KEY(branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(sales_channel_id,company_id) REFERENCES tbl_16_m12_sales_channels(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m12_pos_terminals_channel ON tbl_16_m12_pos_terminals(company_id,sales_channel_id);
CREATE INDEX ix_m12_pos_terminals_status ON tbl_16_m12_pos_terminals(company_id,status);

CREATE TABLE tbl_16_m12_cash_register_sessions (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    pos_terminal_id INTEGER NOT NULL,
    opened_by_user_id INTEGER NOT NULL,
    closed_by_user_id INTEGER,
    opened_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_at TEXT,
    opening_amount_minor INTEGER NOT NULL DEFAULT 0 CHECK(typeof(opening_amount_minor)='integer' AND opening_amount_minor>=0),
    counted_amount_minor INTEGER CHECK(counted_amount_minor IS NULL OR (typeof(counted_amount_minor)='integer' AND counted_amount_minor>=0)),
    status TEXT NOT NULL DEFAULT 'OPEN' CHECK(status IN ('OPEN','CLOSED','CANCELLED')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(id,pos_terminal_id),
    UNIQUE(id,company_id,pos_terminal_id),
    FOREIGN KEY(pos_terminal_id,company_id) REFERENCES tbl_16_m12_pos_terminals(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(opened_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(closed_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK((status='OPEN' AND closed_at IS NULL) OR (status<>'OPEN' AND closed_at IS NOT NULL)),
    CHECK(closed_by_user_id IS NULL OR closed_at IS NOT NULL)
);
CREATE INDEX ix_m12_cash_sessions_terminal_status ON tbl_16_m12_cash_register_sessions(company_id,pos_terminal_id,status);
CREATE INDEX ix_m12_cash_sessions_opened ON tbl_16_m12_cash_register_sessions(company_id,opened_at);
CREATE UNIQUE INDEX ux_m12_cash_sessions_one_open_terminal
    ON tbl_16_m12_cash_register_sessions(pos_terminal_id) WHERE status='OPEN';

CREATE TABLE tbl_16_m12_cash_register_movements (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    cash_register_session_id INTEGER NOT NULL,
    recorded_by_user_id INTEGER NOT NULL,
    movement_type TEXT NOT NULL CHECK(movement_type IN ('CASH_IN','CASH_OUT','OPENING','CLOSING_ADJUSTMENT')),
    amount_minor INTEGER NOT NULL CHECK(typeof(amount_minor)='integer' AND amount_minor>0),
    occurred_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reference TEXT,
    description TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(cash_register_session_id,company_id) REFERENCES tbl_16_m12_cash_register_sessions(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(recorded_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m12_cash_movements_session_time ON tbl_16_m12_cash_register_movements(company_id,cash_register_session_id,occurred_at);
CREATE INDEX ix_m12_cash_movements_user ON tbl_16_m12_cash_register_movements(company_id,recorded_by_user_id);

CREATE TABLE tbl_16_m12_sales (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    branch_id INTEGER NOT NULL,
    customer_id INTEGER,
    sales_channel_id INTEGER NOT NULL,
    pos_terminal_id INTEGER,
    cash_register_session_id INTEGER,
    cashier_user_id INTEGER,
    sale_number TEXT NOT NULL COLLATE NOCASE,
    occurred_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    currency_code TEXT NOT NULL CHECK(length(currency_code)=3),
    subtotal_minor INTEGER NOT NULL DEFAULT 0 CHECK(typeof(subtotal_minor)='integer' AND subtotal_minor>=0),
    discount_minor INTEGER NOT NULL DEFAULT 0 CHECK(typeof(discount_minor)='integer' AND discount_minor>=0 AND discount_minor<=subtotal_minor),
    tax_minor INTEGER NOT NULL DEFAULT 0 CHECK(typeof(tax_minor)='integer' AND tax_minor>=0),
    total_minor INTEGER NOT NULL DEFAULT 0 CHECK(typeof(total_minor)='integer' AND total_minor>=0),
    status TEXT NOT NULL DEFAULT 'DRAFT' CHECK(status IN ('DRAFT','COMPLETED','VOIDED','PARTIALLY_REFUNDED','REFUNDED')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(company_id,sale_number),
    UNIQUE(id,pos_terminal_id),
    FOREIGN KEY(branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(customer_id,company_id) REFERENCES tbl_16_m12_customers(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(sales_channel_id,company_id) REFERENCES tbl_16_m12_sales_channels(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(pos_terminal_id,company_id,branch_id) REFERENCES tbl_16_m12_pos_terminals(id,company_id,branch_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(cash_register_session_id,pos_terminal_id) REFERENCES tbl_16_m12_cash_register_sessions(id,pos_terminal_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(cashier_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK((pos_terminal_id IS NULL)=(cash_register_session_id IS NULL)),
    CHECK(total_minor=subtotal_minor-discount_minor+tax_minor)
);
CREATE INDEX ix_m12_sales_branch_time ON tbl_16_m12_sales(company_id,branch_id,occurred_at);
CREATE INDEX ix_m12_sales_customer_time ON tbl_16_m12_sales(company_id,customer_id,occurred_at);
CREATE INDEX ix_m12_sales_status_time ON tbl_16_m12_sales(company_id,status,occurred_at);
CREATE INDEX ix_m12_sales_channel ON tbl_16_m12_sales(company_id,sales_channel_id);

CREATE TABLE tbl_16_m12_sale_lines (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    sale_id INTEGER NOT NULL,
    line_number INTEGER NOT NULL CHECK(line_number>0),
    product_id INTEGER NOT NULL,
    unit_id INTEGER NOT NULL,
    description TEXT,
    quantity TEXT NOT NULL CHECK(json_valid(quantity) AND json_type(quantity) IN ('integer','real') AND CAST(quantity AS REAL)>0),
    unit_price_minor INTEGER NOT NULL CHECK(typeof(unit_price_minor)='integer' AND unit_price_minor>=0),
    discount_minor INTEGER NOT NULL DEFAULT 0 CHECK(typeof(discount_minor)='integer' AND discount_minor>=0),
    tax_minor INTEGER NOT NULL DEFAULT 0 CHECK(typeof(tax_minor)='integer' AND tax_minor>=0),
    line_total_minor INTEGER NOT NULL CHECK(typeof(line_total_minor)='integer' AND line_total_minor>=0),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(id,sale_id),
    UNIQUE(id,sale_id,product_id,company_id),
    UNIQUE(sale_id,line_number),
    FOREIGN KEY(sale_id,company_id) REFERENCES tbl_16_m12_sales(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(unit_id) REFERENCES tbl_16_m4_units_of_measure(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m12_sale_lines_product ON tbl_16_m12_sale_lines(company_id,product_id);

CREATE TABLE tbl_16_m12_sale_payments (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    sale_id INTEGER NOT NULL,
    payment_method TEXT NOT NULL CHECK(payment_method IN ('CASH','CARD','TRANSFER','VOUCHER','OTHER')),
    amount_minor INTEGER NOT NULL CHECK(typeof(amount_minor)='integer' AND amount_minor>0),
    currency_code TEXT NOT NULL CHECK(length(currency_code)=3),
    payment_reference TEXT,
    status TEXT NOT NULL DEFAULT 'PENDING' CHECK(status IN ('PENDING','PAID','FAILED','REFUNDED','VOIDED')),
    paid_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(sale_id,company_id) REFERENCES tbl_16_m12_sales(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m12_sale_payments_status ON tbl_16_m12_sale_payments(company_id,sale_id,status);
CREATE INDEX ix_m12_sale_payments_paid ON tbl_16_m12_sale_payments(company_id,paid_at);

CREATE TABLE tbl_16_m12_sales_returns (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    sale_id INTEGER NOT NULL,
    processed_by_user_id INTEGER NOT NULL,
    return_number TEXT NOT NULL COLLATE NOCASE,
    status TEXT NOT NULL DEFAULT 'REQUESTED' CHECK(status IN ('REQUESTED','APPROVED','RECEIVED','REFUNDED','REJECTED','CANCELLED')),
    reason TEXT,
    occurred_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    total_minor INTEGER NOT NULL DEFAULT 0 CHECK(typeof(total_minor)='integer' AND total_minor>=0),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(id,sale_id),
    UNIQUE(id,sale_id,company_id),
    UNIQUE(company_id,return_number),
    FOREIGN KEY(sale_id,company_id) REFERENCES tbl_16_m12_sales(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(processed_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m12_returns_sale_time ON tbl_16_m12_sales_returns(company_id,sale_id,occurred_at);
CREATE INDEX ix_m12_returns_status ON tbl_16_m12_sales_returns(company_id,status);

CREATE TABLE tbl_16_m12_sales_return_lines (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    sales_return_id INTEGER NOT NULL,
    sale_id INTEGER NOT NULL,
    sale_line_id INTEGER NOT NULL,
    product_id INTEGER NOT NULL,
    quantity TEXT NOT NULL CHECK(json_valid(quantity) AND json_type(quantity) IN ('integer','real') AND CAST(quantity AS REAL)>0),
    refund_amount_minor INTEGER NOT NULL CHECK(typeof(refund_amount_minor)='integer' AND refund_amount_minor>=0),
    reason TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(sales_return_id,sale_id,company_id) REFERENCES tbl_16_m12_sales_returns(id,sale_id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(sale_line_id,sale_id,product_id,company_id) REFERENCES tbl_16_m12_sale_lines(id,sale_id,product_id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m12_return_lines_return ON tbl_16_m12_sales_return_lines(company_id,sales_return_id);
CREATE INDEX ix_m12_return_lines_sale ON tbl_16_m12_sales_return_lines(company_id,sale_id,sale_line_id);

CREATE TABLE tbl_16_m12_customer_interactions (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    customer_id INTEGER NOT NULL,
    branch_id INTEGER,
    sale_id INTEGER,
    handled_by_user_id INTEGER,
    interaction_type TEXT NOT NULL CHECK(interaction_type IN ('CALL','EMAIL','VISIT','CHAT','OTHER')),
    occurred_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    summary TEXT NOT NULL,
    details TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(customer_id,company_id) REFERENCES tbl_16_m12_customers(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(sale_id,company_id) REFERENCES tbl_16_m12_sales(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(handled_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m12_interactions_customer_time ON tbl_16_m12_customer_interactions(company_id,customer_id,occurred_at);
CREATE INDEX ix_m12_interactions_sale ON tbl_16_m12_customer_interactions(company_id,sale_id);
CREATE INDEX ix_m12_interactions_user_time ON tbl_16_m12_customer_interactions(company_id,handled_by_user_id,occurred_at);

CREATE TABLE tbl_16_m12_customer_claims (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    customer_id INTEGER NOT NULL,
    branch_id INTEGER NOT NULL,
    sale_id INTEGER,
    assigned_user_id INTEGER,
    claim_number TEXT NOT NULL COLLATE NOCASE,
    subject TEXT NOT NULL,
    description TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'OPEN' CHECK(status IN ('OPEN','IN_PROGRESS','RESOLVED','CLOSED','REJECTED')),
    opened_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(company_id,claim_number),
    FOREIGN KEY(customer_id,company_id) REFERENCES tbl_16_m12_customers(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(sale_id,company_id) REFERENCES tbl_16_m12_sales(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(assigned_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK((status IN ('CLOSED','RESOLVED','REJECTED'))=(closed_at IS NOT NULL))
);
CREATE INDEX ix_m12_claims_status_time ON tbl_16_m12_customer_claims(company_id,status,opened_at);
CREATE INDEX ix_m12_claims_customer ON tbl_16_m12_customer_claims(company_id,customer_id);
CREATE INDEX ix_m12_claims_assignee ON tbl_16_m12_customer_claims(company_id,assigned_user_id);

CREATE TABLE tbl_16_m13_iot_devices (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    branch_id INTEGER,
    asset_id INTEGER,
    device_code TEXT NOT NULL COLLATE NOCASE,
    device_name TEXT,
    device_type TEXT NOT NULL,
    manufacturer TEXT,
    model TEXT,
    serial_number TEXT,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK(status IN ('ACTIVE','INACTIVE','RETIRED')),
    last_seen_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(company_id,device_code),
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(asset_id,company_id) REFERENCES tbl_16_m8_assets(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m13_devices_branch_status ON tbl_16_m13_iot_devices(company_id,branch_id,status);
CREATE INDEX ix_m13_devices_asset ON tbl_16_m13_iot_devices(company_id,asset_id);

CREATE TABLE tbl_16_m13_iot_sensors (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    device_id INTEGER NOT NULL,
    unit_id INTEGER,
    sensor_code TEXT NOT NULL COLLATE NOCASE,
    sensor_type TEXT NOT NULL,
    measurement_code TEXT NOT NULL,
    unit_symbol TEXT,
    precision_scale INTEGER CHECK(precision_scale IS NULL OR precision_scale BETWEEN 0 AND 12),
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK(status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(id,device_id),
    UNIQUE(id,device_id,company_id),
    UNIQUE(company_id,device_id,sensor_code),
    FOREIGN KEY(device_id,company_id) REFERENCES tbl_16_m13_iot_devices(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(unit_id) REFERENCES tbl_16_m4_units_of_measure(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m13_sensors_device_status ON tbl_16_m13_iot_sensors(company_id,device_id,status);
CREATE INDEX ix_m13_sensors_measure ON tbl_16_m13_iot_sensors(company_id,measurement_code);

CREATE TABLE rel_16_m13_device_assignments (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    device_id INTEGER NOT NULL,
    asset_id INTEGER,
    branch_id INTEGER,
    warehouse_location_id INTEGER,
    valid_from TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    valid_to TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(device_id,company_id) REFERENCES tbl_16_m13_iot_devices(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(asset_id,company_id) REFERENCES tbl_16_m8_assets(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(warehouse_location_id) REFERENCES tbl_16_m4_warehouse_locations(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK((asset_id IS NOT NULL)+(branch_id IS NOT NULL)+(warehouse_location_id IS NOT NULL)=1),
    CHECK(valid_to IS NULL OR valid_to>valid_from)
);
CREATE INDEX ix_m13_assignments_device_time ON rel_16_m13_device_assignments(company_id,device_id,valid_from,valid_to);
CREATE INDEX ix_m13_assignments_asset ON rel_16_m13_device_assignments(company_id,asset_id);
CREATE INDEX ix_m13_assignments_branch ON rel_16_m13_device_assignments(company_id,branch_id);
CREATE INDEX ix_m13_assignments_location ON rel_16_m13_device_assignments(warehouse_location_id);

CREATE TABLE tbl_16_m13_iot_readings (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    device_id INTEGER NOT NULL,
    sensor_id INTEGER NOT NULL,
    observed_at TEXT NOT NULL,
    received_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    value_text TEXT NOT NULL CHECK(length(value_text)>0),
    quality_code TEXT,
    raw_payload_hash TEXT CHECK(raw_payload_hash IS NULL OR (length(raw_payload_hash)=64 AND raw_payload_hash NOT GLOB '*[^0-9a-fA-F]*')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(device_id,company_id) REFERENCES tbl_16_m13_iot_devices(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(sensor_id,device_id) REFERENCES tbl_16_m13_iot_sensors(id,device_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m13_readings_sensor_time ON tbl_16_m13_iot_readings(company_id,sensor_id,observed_at);
CREATE INDEX ix_m13_readings_device_time ON tbl_16_m13_iot_readings(company_id,device_id,observed_at);

CREATE TABLE tbl_16_m13_iot_device_events (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    device_id INTEGER NOT NULL,
    event_type TEXT NOT NULL,
    occurred_at TEXT NOT NULL,
    received_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    severity TEXT CHECK(severity IS NULL OR severity IN ('INFO','WARNING','ERROR','CRITICAL')),
    message TEXT,
    payload_json TEXT CHECK(payload_json IS NULL OR json_valid(payload_json)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(device_id,company_id) REFERENCES tbl_16_m13_iot_devices(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m13_events_device_time ON tbl_16_m13_iot_device_events(company_id,device_id,occurred_at);
CREATE INDEX ix_m13_events_type_time ON tbl_16_m13_iot_device_events(company_id,event_type,occurred_at);

CREATE TABLE tbl_16_m14_document_versions (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    document_id INTEGER NOT NULL,
    version_number INTEGER NOT NULL CHECK(version_number>0),
    file_name TEXT,
    mime_type TEXT,
    file_size_bytes INTEGER CHECK(file_size_bytes IS NULL OR file_size_bytes>=0),
    storage_uri TEXT NOT NULL,
    checksum_sha256 TEXT NOT NULL CHECK(length(checksum_sha256)=64 AND checksum_sha256 NOT GLOB '*[^0-9a-fA-F]*'),
    created_by_user_id INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    change_note TEXT,
    UNIQUE(id,company_id),
    UNIQUE(document_id,version_number),
    FOREIGN KEY(document_id,company_id) REFERENCES tbl_16_m14_documents(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(created_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m14_versions_document ON tbl_16_m14_document_versions(company_id,document_id,version_number);
CREATE INDEX ix_m14_versions_created ON tbl_16_m14_document_versions(company_id,created_at);

CREATE TABLE rel_16_m14_document_entity_links (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    document_id INTEGER NOT NULL,
    module_code TEXT NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id INTEGER NOT NULL,
    relationship_code TEXT NOT NULL DEFAULT 'RELATED',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(document_id,module_code,entity_type,entity_id,relationship_code),
    FOREIGN KEY(document_id,company_id) REFERENCES tbl_16_m14_documents(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(module_code) REFERENCES tbl_16_m1_module_registry(module_code) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m14_links_entity ON rel_16_m14_document_entity_links(company_id,module_code,entity_type,entity_id);

CREATE TABLE tbl_16_m15_workflow_definitions (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    workflow_code TEXT NOT NULL COLLATE NOCASE,
    workflow_name TEXT NOT NULL,
    description TEXT,
    status TEXT NOT NULL DEFAULT 'DRAFT' CHECK(status IN ('DRAFT','ACTIVE','INACTIVE')),
    created_by_user_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(company_id,workflow_code),
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(created_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m15_definitions_status ON tbl_16_m15_workflow_definitions(company_id,status);

CREATE TABLE tbl_16_m15_workflow_versions (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    workflow_definition_id INTEGER NOT NULL,
    version_number INTEGER NOT NULL CHECK(version_number>0),
    status TEXT NOT NULL DEFAULT 'DRAFT' CHECK(status IN ('DRAFT','PUBLISHED','RETIRED')),
    definition_json TEXT NOT NULL CHECK(json_valid(definition_json) AND json_type(definition_json)='object'),
    published_at TEXT,
    created_by_user_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(id,workflow_definition_id,company_id),
    UNIQUE(workflow_definition_id,version_number),
    FOREIGN KEY(workflow_definition_id,company_id) REFERENCES tbl_16_m15_workflow_definitions(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(created_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK(status<>'PUBLISHED' OR published_at IS NOT NULL)
);
CREATE INDEX ix_m15_versions_definition_status ON tbl_16_m15_workflow_versions(company_id,workflow_definition_id,status);

CREATE TABLE tbl_16_m15_workflow_steps (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    workflow_version_id INTEGER NOT NULL,
    step_code TEXT NOT NULL COLLATE NOCASE,
    step_name TEXT NOT NULL,
    step_order INTEGER NOT NULL CHECK(step_order>0),
    step_type TEXT NOT NULL CHECK(step_type IN ('TASK','APPROVAL','CONDITION','NOTIFICATION','END')),
    configuration_json TEXT CHECK(configuration_json IS NULL OR json_valid(configuration_json)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(id,workflow_version_id),
    UNIQUE(id,workflow_version_id,company_id),
    UNIQUE(workflow_version_id,step_code),
    UNIQUE(workflow_version_id,step_order),
    FOREIGN KEY(workflow_version_id,company_id) REFERENCES tbl_16_m15_workflow_versions(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m15_steps_version_order ON tbl_16_m15_workflow_steps(company_id,workflow_version_id,step_order);

CREATE TABLE tbl_16_m15_workflow_instances (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    workflow_version_id INTEGER NOT NULL,
    started_by_user_id INTEGER,
    module_code TEXT,
    source_entity_id INTEGER,
    status TEXT NOT NULL DEFAULT 'RUNNING' CHECK(status IN ('RUNNING','COMPLETED','REJECTED','CANCELLED','FAILED')),
    started_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at TEXT,
    context_json TEXT CHECK(context_json IS NULL OR json_valid(context_json)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(id,workflow_version_id),
    UNIQUE(id,workflow_version_id,company_id),
    FOREIGN KEY(workflow_version_id,company_id) REFERENCES tbl_16_m15_workflow_versions(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(started_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(module_code) REFERENCES tbl_16_m1_module_registry(module_code) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK((module_code IS NULL)=(source_entity_id IS NULL)),
    CHECK((status='RUNNING')=(completed_at IS NULL))
);
CREATE INDEX ix_m15_instances_version_status ON tbl_16_m15_workflow_instances(company_id,workflow_version_id,status);
CREATE INDEX ix_m15_instances_source ON tbl_16_m15_workflow_instances(module_code,source_entity_id);
CREATE INDEX ix_m15_instances_started ON tbl_16_m15_workflow_instances(company_id,started_at);

CREATE TABLE tbl_16_m15_workflow_instance_steps (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    workflow_instance_id INTEGER NOT NULL,
    workflow_version_id INTEGER NOT NULL,
    workflow_step_id INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'PENDING' CHECK(status IN ('PENDING','IN_PROGRESS','APPROVED','REJECTED','COMPLETED','SKIPPED','FAILED')),
    entered_at TEXT,
    completed_at TEXT,
    result_json TEXT CHECK(result_json IS NULL OR json_valid(result_json)),
    attempt_count INTEGER NOT NULL DEFAULT 0 CHECK(attempt_count>=0),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(id,workflow_instance_id,company_id),
    UNIQUE(workflow_instance_id,workflow_step_id),
    FOREIGN KEY(workflow_instance_id,workflow_version_id,company_id) REFERENCES tbl_16_m15_workflow_instances(id,workflow_version_id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(workflow_step_id,workflow_version_id,company_id) REFERENCES tbl_16_m15_workflow_steps(id,workflow_version_id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK((status IN ('PENDING','IN_PROGRESS'))=(completed_at IS NULL))
);
CREATE INDEX ix_m15_instance_steps_status ON tbl_16_m15_workflow_instance_steps(company_id,workflow_instance_id,status);

CREATE TABLE tbl_16_m15_workflow_approvals (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    workflow_instance_step_id INTEGER NOT NULL,
    approver_user_id INTEGER NOT NULL,
    decision TEXT NOT NULL DEFAULT 'PENDING' CHECK(decision IN ('PENDING','APPROVED','REJECTED','ABSTAINED')),
    comment TEXT,
    decided_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(workflow_instance_step_id,approver_user_id),
    FOREIGN KEY(workflow_instance_step_id,company_id) REFERENCES tbl_16_m15_workflow_instance_steps(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(approver_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK((decision='PENDING')=(decided_at IS NULL))
);
CREATE INDEX ix_m15_approvals_user_time ON tbl_16_m15_workflow_approvals(company_id,approver_user_id,created_at);

CREATE TABLE tbl_16_m15_workflow_events (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    workflow_instance_id INTEGER NOT NULL,
    workflow_instance_step_id INTEGER,
    actor_user_id INTEGER,
    event_type TEXT NOT NULL,
    event_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    event_payload_json TEXT CHECK(event_payload_json IS NULL OR json_valid(event_payload_json)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(workflow_instance_id,company_id) REFERENCES tbl_16_m15_workflow_instances(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(workflow_instance_step_id,workflow_instance_id,company_id) REFERENCES tbl_16_m15_workflow_instance_steps(id,workflow_instance_id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(actor_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m15_events_instance_time ON tbl_16_m15_workflow_events(company_id,workflow_instance_id,event_at);
CREATE INDEX ix_m15_events_step_time ON tbl_16_m15_workflow_events(company_id,workflow_instance_step_id,event_at);
CREATE INDEX ix_m15_events_actor_time ON tbl_16_m15_workflow_events(company_id,actor_user_id,event_at);

CREATE TABLE tbl_16_m16_tax_document_types (
    id INTEGER PRIMARY KEY,
    country_code TEXT NOT NULL CHECK(length(country_code)=2),
    document_type_code TEXT NOT NULL COLLATE NOCASE,
    document_type_name TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK(status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(country_code,document_type_code)
);
CREATE INDEX ix_m16_tax_document_types_status ON tbl_16_m16_tax_document_types(country_code,status);

CREATE TABLE tbl_16_m16_tax_rates (
    id INTEGER PRIMARY KEY,
    company_id INTEGER,
    country_code TEXT NOT NULL CHECK(length(country_code)=2),
    tax_code TEXT NOT NULL COLLATE NOCASE,
    tax_name TEXT NOT NULL,
    rate_basis_points INTEGER NOT NULL CHECK(typeof(rate_basis_points)='integer' AND rate_basis_points BETWEEN 0 AND 10000),
    valid_from TEXT NOT NULL,
    valid_to TEXT,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK(status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK(valid_to IS NULL OR valid_to>valid_from)
);
CREATE INDEX ix_m16_tax_rates_validity ON tbl_16_m16_tax_rates(company_id,country_code,tax_code,status,valid_from,valid_to);
CREATE INDEX ix_m16_tax_rates_company ON tbl_16_m16_tax_rates(company_id,status);

CREATE TABLE tbl_16_m16_electronic_invoices (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    branch_id INTEGER NOT NULL,
    sale_id INTEGER,
    customer_id INTEGER,
    document_type_id INTEGER NOT NULL,
    document_sequence_id INTEGER,
    issued_by_user_id INTEGER,
    invoice_number TEXT NOT NULL COLLATE NOCASE,
    issued_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    currency_code TEXT NOT NULL CHECK(length(currency_code)=3),
    subtotal_minor INTEGER NOT NULL DEFAULT 0 CHECK(typeof(subtotal_minor)='integer' AND subtotal_minor>=0),
    tax_minor INTEGER NOT NULL DEFAULT 0 CHECK(typeof(tax_minor)='integer' AND tax_minor>=0),
    total_minor INTEGER NOT NULL DEFAULT 0 CHECK(typeof(total_minor)='integer' AND total_minor>=0),
    status TEXT NOT NULL DEFAULT 'DRAFT' CHECK(status IN ('DRAFT','PENDING','SENT','ACCEPTED_SIMULATED','REJECTED_SIMULATED','CANCELLED')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(id,sale_id),
    UNIQUE(company_id,invoice_number),
    FOREIGN KEY(branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(sale_id,company_id) REFERENCES tbl_16_m12_sales(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(customer_id,company_id) REFERENCES tbl_16_m12_customers(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(document_type_id) REFERENCES tbl_16_m16_tax_document_types(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(document_sequence_id,company_id) REFERENCES tbl_16_m1_document_sequences(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(issued_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m16_invoices_sale ON tbl_16_m16_electronic_invoices(company_id,sale_id);
CREATE INDEX ix_m16_invoices_branch_time ON tbl_16_m16_electronic_invoices(company_id,branch_id,issued_at);
CREATE INDEX ix_m16_invoices_status ON tbl_16_m16_electronic_invoices(company_id,status);

CREATE TABLE tbl_16_m16_electronic_invoice_lines (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    invoice_id INTEGER NOT NULL,
    sale_id INTEGER,
    line_number INTEGER NOT NULL CHECK(line_number>0),
    sale_line_id INTEGER,
    product_id INTEGER,
    tax_rate_id INTEGER,
    description TEXT NOT NULL,
    quantity TEXT NOT NULL CHECK(json_valid(quantity) AND json_type(quantity) IN ('integer','real') AND CAST(quantity AS REAL)>0),
    unit_amount_minor INTEGER NOT NULL CHECK(typeof(unit_amount_minor)='integer' AND unit_amount_minor>=0),
    tax_amount_minor INTEGER NOT NULL DEFAULT 0 CHECK(typeof(tax_amount_minor)='integer' AND tax_amount_minor>=0),
    line_total_minor INTEGER NOT NULL CHECK(typeof(line_total_minor)='integer' AND line_total_minor>=0),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(invoice_id,line_number),
    FOREIGN KEY(invoice_id,company_id) REFERENCES tbl_16_m16_electronic_invoices(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(invoice_id,sale_id) REFERENCES tbl_16_m16_electronic_invoices(id,sale_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(sale_line_id,sale_id) REFERENCES tbl_16_m12_sale_lines(id,sale_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(tax_rate_id) REFERENCES tbl_16_m16_tax_rates(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK((sale_id IS NULL)=(sale_line_id IS NULL)),
    CHECK(sale_id IS NOT NULL OR product_id IS NULL)
);
CREATE INDEX ix_m16_invoice_lines_sale ON tbl_16_m16_electronic_invoice_lines(company_id,sale_id,sale_line_id);
CREATE INDEX ix_m16_invoice_lines_product ON tbl_16_m16_electronic_invoice_lines(company_id,product_id);
CREATE INDEX ix_m16_invoice_lines_tax ON tbl_16_m16_electronic_invoice_lines(tax_rate_id);

CREATE TABLE tbl_16_m16_electronic_invoice_submissions (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    invoice_id INTEGER NOT NULL,
    provider_code TEXT NOT NULL DEFAULT 'SIMULATED',
    submission_number INTEGER NOT NULL CHECK(submission_number>0),
    status TEXT NOT NULL DEFAULT 'PENDING' CHECK(status IN ('PENDING','SENT','ACCEPTED_SIMULATED','REJECTED_SIMULATED','FAILED')),
    submitted_at TEXT,
    external_reference TEXT,
    request_hash_sha256 TEXT CHECK(request_hash_sha256 IS NULL OR (length(request_hash_sha256)=64 AND request_hash_sha256 NOT GLOB '*[^0-9a-fA-F]*')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(invoice_id,submission_number),
    FOREIGN KEY(invoice_id,company_id) REFERENCES tbl_16_m16_electronic_invoices(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m16_submissions_status_time ON tbl_16_m16_electronic_invoice_submissions(company_id,status,created_at);

CREATE TABLE tbl_16_m16_electronic_invoice_responses (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    submission_id INTEGER NOT NULL,
    response_code TEXT,
    response_status TEXT NOT NULL CHECK(response_status IN ('ACCEPTED_SIMULATED','REJECTED_SIMULATED','ERROR')),
    received_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    message TEXT,
    response_hash_sha256 TEXT CHECK(response_hash_sha256 IS NULL OR (length(response_hash_sha256)=64 AND response_hash_sha256 NOT GLOB '*[^0-9a-fA-F]*')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(submission_id,company_id) REFERENCES tbl_16_m16_electronic_invoice_submissions(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m16_responses_submission_time ON tbl_16_m16_electronic_invoice_responses(company_id,submission_id,received_at);

CREATE TABLE tbl_16_m16_credit_debit_notes (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    original_invoice_id INTEGER NOT NULL,
    related_invoice_id INTEGER,
    document_type_id INTEGER NOT NULL,
    document_sequence_id INTEGER,
    note_number TEXT NOT NULL COLLATE NOCASE,
    note_kind TEXT NOT NULL CHECK(note_kind IN ('CREDIT','DEBIT')),
    reason_code TEXT NOT NULL,
    reason_text TEXT,
    issued_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    amount_minor INTEGER NOT NULL CHECK(typeof(amount_minor)='integer' AND amount_minor>=0),
    status TEXT NOT NULL DEFAULT 'DRAFT' CHECK(status IN ('DRAFT','PENDING','ACCEPTED_SIMULATED','REJECTED_SIMULATED','CANCELLED')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(company_id,note_number),
    FOREIGN KEY(original_invoice_id,company_id) REFERENCES tbl_16_m16_electronic_invoices(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(related_invoice_id,company_id) REFERENCES tbl_16_m16_electronic_invoices(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(document_type_id) REFERENCES tbl_16_m16_tax_document_types(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(document_sequence_id,company_id) REFERENCES tbl_16_m1_document_sequences(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m16_notes_original_status ON tbl_16_m16_credit_debit_notes(company_id,original_invoice_id,status);

CREATE TABLE tbl_16_m17_report_definitions (
    id INTEGER PRIMARY KEY,
    company_id INTEGER,
    module_code TEXT,
    report_code TEXT NOT NULL COLLATE NOCASE,
    report_name TEXT NOT NULL,
    description TEXT,
    definition_version INTEGER NOT NULL DEFAULT 1 CHECK(definition_version>0),
    definition_json TEXT NOT NULL CHECK(json_valid(definition_json) AND json_type(definition_json)='object'),
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK(status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(module_code) REFERENCES tbl_16_m1_module_registry(module_code) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ux_m17_report_definitions_global ON tbl_16_m17_report_definitions(report_code) WHERE company_id IS NULL;
CREATE UNIQUE INDEX ux_m17_report_definitions_company ON tbl_16_m17_report_definitions(company_id,report_code) WHERE company_id IS NOT NULL;
CREATE INDEX ix_m17_report_definitions_module_status ON tbl_16_m17_report_definitions(module_code,status);

CREATE TABLE tbl_16_m17_pdf_log (
    id INTEGER PRIMARY KEY,
    company_id INTEGER,
    report_definition_id INTEGER NOT NULL,
    branch_id INTEGER,
    requested_by_user_id INTEGER,
    status TEXT NOT NULL DEFAULT 'QUEUED' CHECK(status IN ('QUEUED','RUNNING','COMPLETED','FAILED','CANCELLED')),
    requested_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at TEXT,
    completed_at TEXT,
    error_code TEXT,
    parameters_json TEXT CHECK(parameters_json IS NULL OR json_valid(parameters_json)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(report_definition_id) REFERENCES tbl_16_m17_report_definitions(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(requested_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK((status IN ('QUEUED','RUNNING'))=(completed_at IS NULL)),
    CHECK((branch_id IS NULL) OR company_id IS NOT NULL),
    CHECK((requested_by_user_id IS NULL) OR company_id IS NOT NULL)
);
CREATE INDEX ix_m17_pdf_log_requested ON tbl_16_m17_pdf_log(company_id,requested_at);
CREATE INDEX ix_m17_pdf_log_report_status ON tbl_16_m17_pdf_log(report_definition_id,status);
CREATE INDEX ix_m17_pdf_log_user_time ON tbl_16_m17_pdf_log(company_id,requested_by_user_id,requested_at);

CREATE TABLE tbl_16_m17_pdf_artifacts (
    id INTEGER PRIMARY KEY,
    company_id INTEGER,
    pdf_log_id INTEGER NOT NULL,
    storage_uri TEXT NOT NULL,
    file_name TEXT NOT NULL,
    mime_type TEXT NOT NULL DEFAULT 'application/pdf' CHECK(mime_type='application/pdf'),
    file_size_bytes INTEGER NOT NULL CHECK(file_size_bytes>=0),
    checksum_sha256 TEXT NOT NULL CHECK(length(checksum_sha256)=64 AND checksum_sha256 NOT GLOB '*[^0-9a-fA-F]*'),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at TEXT,
    UNIQUE(id,company_id),
    FOREIGN KEY(pdf_log_id) REFERENCES tbl_16_m17_pdf_log(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m17_artifacts_log ON tbl_16_m17_pdf_artifacts(pdf_log_id);
CREATE INDEX ix_m17_artifacts_company_time ON tbl_16_m17_pdf_artifacts(company_id,created_at);
CREATE INDEX ix_m17_artifacts_expiry ON tbl_16_m17_pdf_artifacts(expires_at);

CREATE TABLE tbl_16_m18_thermal_printers (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    branch_id INTEGER NOT NULL,
    printer_code TEXT NOT NULL COLLATE NOCASE,
    printer_name TEXT NOT NULL,
    connection_type TEXT NOT NULL DEFAULT 'SIMULATED_FILE' CHECK(connection_type='SIMULATED_FILE'),
    connection_uri TEXT NOT NULL CHECK(connection_uri NOT LIKE 'tcp:%' AND connection_uri NOT LIKE 'http:%' AND connection_uri NOT LIKE 'https:%'),
    escpos_profile TEXT,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK(status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(company_id,branch_id,printer_code),
    FOREIGN KEY(branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m18_printers_branch_status ON tbl_16_m18_thermal_printers(company_id,branch_id,status);

CREATE TABLE tbl_16_m18_print_templates (
    id INTEGER PRIMARY KEY,
    company_id INTEGER,
    module_code TEXT,
    template_code TEXT NOT NULL COLLATE NOCASE,
    template_name TEXT NOT NULL,
    template_version INTEGER NOT NULL DEFAULT 1 CHECK(template_version>0),
    content_format TEXT NOT NULL CHECK(content_format IN ('ESC_POS','TEXT')),
    template_body TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK(status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(module_code) REFERENCES tbl_16_m1_module_registry(module_code) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ux_m18_templates_global ON tbl_16_m18_print_templates(template_code,template_version) WHERE company_id IS NULL;
CREATE UNIQUE INDEX ux_m18_templates_company ON tbl_16_m18_print_templates(company_id,template_code,template_version) WHERE company_id IS NOT NULL;
CREATE INDEX ix_m18_templates_module_status ON tbl_16_m18_print_templates(module_code,status);

CREATE TABLE tbl_16_m18_print_jobs (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    printer_id INTEGER NOT NULL,
    template_id INTEGER NOT NULL,
    requested_by_user_id INTEGER,
    source_module_code TEXT,
    source_entity_id INTEGER,
    status TEXT NOT NULL DEFAULT 'QUEUED' CHECK(status IN ('QUEUED','RUNNING','COMPLETED','FAILED','CANCELLED','SIMULATED')),
    copies INTEGER NOT NULL DEFAULT 1 CHECK(copies BETWEEN 1 AND 100),
    payload_hash_sha256 TEXT CHECK(payload_hash_sha256 IS NULL OR (length(payload_hash_sha256)=64 AND payload_hash_sha256 NOT GLOB '*[^0-9a-fA-F]*')),
    requested_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(printer_id,company_id) REFERENCES tbl_16_m18_thermal_printers(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(template_id) REFERENCES tbl_16_m18_print_templates(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(requested_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(source_module_code) REFERENCES tbl_16_m1_module_registry(module_code) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK((source_module_code IS NULL)=(source_entity_id IS NULL)),
    CHECK((status IN ('QUEUED','RUNNING'))=(completed_at IS NULL))
);
CREATE INDEX ix_m18_jobs_printer_status_time ON tbl_16_m18_print_jobs(company_id,printer_id,status,requested_at);
CREATE INDEX ix_m18_jobs_source ON tbl_16_m18_print_jobs(source_module_code,source_entity_id);
CREATE INDEX ix_m18_jobs_requester_time ON tbl_16_m18_print_jobs(company_id,requested_by_user_id,requested_at);

CREATE TABLE tbl_16_m18_print_job_attempts (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    print_job_id INTEGER NOT NULL,
    attempt_number INTEGER NOT NULL CHECK(attempt_number>0),
    started_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at TEXT,
    status TEXT NOT NULL CHECK(status IN ('RUNNING','SUCCEEDED','FAILED')),
    printer_response_code TEXT,
    error_summary TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(print_job_id,attempt_number),
    FOREIGN KEY(print_job_id,company_id) REFERENCES tbl_16_m18_print_jobs(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK((status='RUNNING')=(finished_at IS NULL))
);
CREATE INDEX ix_m18_attempts_job_status ON tbl_16_m18_print_job_attempts(company_id,print_job_id,status);

CREATE TABLE tbl_16_m19_cryptographic_key_references (
    id INTEGER PRIMARY KEY,
    company_id INTEGER,
    key_reference_code TEXT NOT NULL COLLATE NOCASE,
    provider_code TEXT NOT NULL DEFAULT 'LOCAL_DEMO',
    external_key_uri TEXT NOT NULL CHECK(lower(external_key_uri) NOT LIKE '%private%' AND lower(external_key_uri) NOT LIKE '%secret%'),
    algorithm_code TEXT NOT NULL DEFAULT 'HMAC-SHA256',
    key_purpose TEXT NOT NULL DEFAULT 'QR_TOKEN',
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK(status IN ('ACTIVE','INACTIVE','REVOKED')),
    valid_from TEXT,
    valid_to TEXT,
    created_by_user_id INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(created_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK(valid_to IS NULL OR valid_from IS NULL OR valid_to>valid_from),
    CHECK(created_by_user_id IS NULL OR company_id IS NOT NULL)
);
CREATE UNIQUE INDEX ux_m19_key_refs_global ON tbl_16_m19_cryptographic_key_references(key_reference_code) WHERE company_id IS NULL;
CREATE UNIQUE INDEX ux_m19_key_refs_company ON tbl_16_m19_cryptographic_key_references(company_id,key_reference_code) WHERE company_id IS NOT NULL;
CREATE INDEX ix_m19_key_refs_provider_status ON tbl_16_m19_cryptographic_key_references(provider_code,status);

CREATE TABLE tbl_16_m19_qr_identifiers (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    module_code TEXT NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id INTEGER NOT NULL,
    key_reference_id INTEGER,
    qr_token_hash TEXT NOT NULL CHECK(length(qr_token_hash)=64 AND qr_token_hash NOT GLOB '*[^0-9a-fA-F]*'),
    created_by_user_id INTEGER,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK(status IN ('ACTIVE','REVOKED','EXPIRED')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at TEXT,
    revoked_at TEXT,
    UNIQUE(id,company_id),
    UNIQUE(company_id,qr_token_hash),
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(module_code) REFERENCES tbl_16_m1_module_registry(module_code) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(key_reference_id) REFERENCES tbl_16_m19_cryptographic_key_references(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(created_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK(expires_at IS NULL OR expires_at>created_at),
    CHECK((status='REVOKED')=(revoked_at IS NOT NULL))
);
CREATE INDEX ix_m19_qr_entity ON tbl_16_m19_qr_identifiers(company_id,module_code,entity_type,entity_id);
CREATE INDEX ix_m19_qr_status_expiry ON tbl_16_m19_qr_identifiers(company_id,status,expires_at);
CREATE INDEX ix_m19_qr_key ON tbl_16_m19_qr_identifiers(key_reference_id);

CREATE TABLE tbl_16_m19_qr_validation_events (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    qr_identifier_id INTEGER NOT NULL,
    validated_by_user_id INTEGER,
    validation_result TEXT NOT NULL CHECK(validation_result IN ('VALID','INVALID','EXPIRED','REVOKED')),
    reason_code TEXT,
    validated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    source_ip_hash TEXT CHECK(source_ip_hash IS NULL OR (length(source_ip_hash)=64 AND source_ip_hash NOT GLOB '*[^0-9a-fA-F]*')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(qr_identifier_id,company_id) REFERENCES tbl_16_m19_qr_identifiers(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(validated_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m19_validation_qr_time ON tbl_16_m19_qr_validation_events(company_id,qr_identifier_id,validated_at);
CREATE INDEX ix_m19_validation_result_time ON tbl_16_m19_qr_validation_events(company_id,validation_result,validated_at);

CREATE TABLE tbl_16_m20_kpi_definitions (
    id INTEGER PRIMARY KEY,
    company_id INTEGER,
    source_module_code TEXT NOT NULL,
    kpi_code TEXT NOT NULL COLLATE NOCASE,
    kpi_name TEXT NOT NULL,
    description TEXT,
    unit_code TEXT NOT NULL,
    periodicity_code TEXT NOT NULL CHECK(periodicity_code IN ('REALTIME','HOURLY','DAILY','WEEKLY','MONTHLY','QUARTERLY','YEARLY')),
    formula_version INTEGER NOT NULL DEFAULT 1 CHECK(formula_version>0),
    formula_spec TEXT NOT NULL CHECK(json_valid(formula_spec) AND json_type(formula_spec)='object'),
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK(status IN ('ACTIVE','INACTIVE')),
    created_by_user_id INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(source_module_code) REFERENCES tbl_16_m1_module_registry(module_code) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(created_by_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK(created_by_user_id IS NULL OR company_id IS NOT NULL)
);
CREATE UNIQUE INDEX ux_m20_kpi_global ON tbl_16_m20_kpi_definitions(source_module_code,kpi_code,formula_version) WHERE company_id IS NULL;
CREATE UNIQUE INDEX ux_m20_kpi_company ON tbl_16_m20_kpi_definitions(company_id,source_module_code,kpi_code,formula_version) WHERE company_id IS NOT NULL;
CREATE INDEX ix_m20_kpi_module_status ON tbl_16_m20_kpi_definitions(source_module_code,status);
CREATE INDEX ix_m20_kpi_company_code ON tbl_16_m20_kpi_definitions(company_id,kpi_code);

CREATE TABLE tbl_16_m20_kpi_values (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    kpi_definition_id INTEGER NOT NULL,
    definition_version INTEGER NOT NULL CHECK(definition_version>0),
    branch_id INTEGER,
    period_start TEXT NOT NULL,
    period_end TEXT NOT NULL,
    dimension_key TEXT NOT NULL DEFAULT '{}' CHECK(json_valid(dimension_key) AND json_type(dimension_key)='object'),
    value_numeric TEXT CHECK(value_numeric IS NULL OR (json_valid(value_numeric) AND json_type(value_numeric) IN ('integer','real'))),
    value_text TEXT,
    calculated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    source_watermark TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(kpi_definition_id) REFERENCES tbl_16_m20_kpi_definitions(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK(period_end>period_start),
    CHECK((value_numeric IS NULL)!=(value_text IS NULL))
);
CREATE UNIQUE INDEX ux_m20_kpi_values_company_branch
    ON tbl_16_m20_kpi_values(company_id,kpi_definition_id,definition_version,branch_id,period_start,dimension_key)
    WHERE branch_id IS NOT NULL;
CREATE UNIQUE INDEX ux_m20_kpi_values_company_global_branch
    ON tbl_16_m20_kpi_values(company_id,kpi_definition_id,definition_version,period_start,dimension_key)
    WHERE branch_id IS NULL;
CREATE INDEX ix_m20_kpi_values_period ON tbl_16_m20_kpi_values(company_id,kpi_definition_id,period_start,period_end);
CREATE INDEX ix_m20_kpi_values_branch_period ON tbl_16_m20_kpi_values(company_id,branch_id,period_start);

CREATE TABLE tbl_16_m20_dashboard_definitions (
    id INTEGER PRIMARY KEY,
    company_id INTEGER,
    dashboard_code TEXT NOT NULL COLLATE NOCASE,
    dashboard_name TEXT NOT NULL,
    owner_user_id INTEGER,
    visibility TEXT NOT NULL DEFAULT 'PRIVATE' CHECK(visibility IN ('PRIVATE','COMPANY','PUBLIC_DEMO')),
    configuration_json TEXT CHECK(configuration_json IS NULL OR json_valid(configuration_json)),
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK(status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(owner_user_id) REFERENCES tbl_16_m5_users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK(owner_user_id IS NULL OR company_id IS NOT NULL)
);
CREATE UNIQUE INDEX ux_m20_dashboards_global ON tbl_16_m20_dashboard_definitions(dashboard_code) WHERE company_id IS NULL;
CREATE UNIQUE INDEX ux_m20_dashboards_company ON tbl_16_m20_dashboard_definitions(company_id,dashboard_code) WHERE company_id IS NOT NULL;
CREATE INDEX ix_m20_dashboards_owner_status ON tbl_16_m20_dashboard_definitions(company_id,owner_user_id,status);

CREATE TABLE tbl_16_m20_dashboard_widgets (
    id INTEGER PRIMARY KEY,
    company_id INTEGER,
    dashboard_id INTEGER NOT NULL,
    kpi_definition_id INTEGER,
    widget_code TEXT NOT NULL COLLATE NOCASE,
    widget_type TEXT NOT NULL CHECK(widget_type IN ('KPI','TABLE','CHART','TEXT')),
    position_x INTEGER NOT NULL DEFAULT 0 CHECK(position_x>=0),
    position_y INTEGER NOT NULL DEFAULT 0 CHECK(position_y>=0),
    width INTEGER NOT NULL DEFAULT 1 CHECK(width>0),
    height INTEGER NOT NULL DEFAULT 1 CHECK(height>0),
    configuration_json TEXT CHECK(configuration_json IS NULL OR json_valid(configuration_json)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    UNIQUE(dashboard_id,widget_code),
    FOREIGN KEY(dashboard_id) REFERENCES tbl_16_m20_dashboard_definitions(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(kpi_definition_id) REFERENCES tbl_16_m20_kpi_definitions(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m20_widgets_dashboard_position ON tbl_16_m20_dashboard_widgets(dashboard_id,position_y,position_x);
CREATE INDEX ix_m20_widgets_kpi ON tbl_16_m20_dashboard_widgets(kpi_definition_id);

CREATE TABLE tbl_16_m20_analytics_export_jobs (
    id INTEGER PRIMARY KEY,
    company_id INTEGER,
    requested_by_user_id INTEGER,
    dashboard_id INTEGER,
    report_definition_id INTEGER,
    export_format TEXT NOT NULL CHECK(export_format IN ('CSV','JSON','PDF')),
    status TEXT NOT NULL DEFAULT 'QUEUED' CHECK(status IN ('QUEUED','RUNNING','COMPLETED','FAILED','CANCELLED')),
    requested_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at TEXT,
    artifact_uri TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(id,company_id),
    FOREIGN KEY(company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(requested_by_user_id) REFERENCES tbl_16_m5_users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(dashboard_id) REFERENCES tbl_16_m20_dashboard_definitions(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY(report_definition_id) REFERENCES tbl_16_m17_report_definitions(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK(dashboard_id IS NOT NULL OR report_definition_id IS NOT NULL),
    CHECK((status IN ('QUEUED','RUNNING'))=(completed_at IS NULL)),
    CHECK(requested_by_user_id IS NULL OR company_id IS NOT NULL)
);
CREATE INDEX ix_m20_exports_requester_time ON tbl_16_m20_analytics_export_jobs(company_id,requested_by_user_id,requested_at);
CREATE INDEX ix_m20_exports_status_time ON tbl_16_m20_analytics_export_jobs(company_id,status,requested_at);
CREATE INDEX ix_m20_exports_dashboard ON tbl_16_m20_analytics_export_jobs(dashboard_id);
CREATE INDEX ix_m20_exports_report ON tbl_16_m20_analytics_export_jobs(report_definition_id);

CREATE TRIGGER tr_m13_assignment_location_tenant_insert
BEFORE INSERT ON rel_16_m13_device_assignments
WHEN NEW.warehouse_location_id IS NOT NULL
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1
        FROM tbl_16_m4_warehouse_locations l
        JOIN tbl_16_m4_warehouses w ON w.id=l.warehouse_id
        WHERE l.id=NEW.warehouse_location_id AND w.company_id=NEW.company_id
    ) THEN RAISE(ABORT,'warehouse location must belong to the device company') END;
END;
CREATE TRIGGER tr_m13_location_warehouse_tenant_update
BEFORE UPDATE OF warehouse_id ON tbl_16_m4_warehouse_locations
WHEN NEW.warehouse_id<>OLD.warehouse_id
BEGIN
    SELECT CASE WHEN EXISTS (
        SELECT 1
        FROM rel_16_m13_device_assignments a
        JOIN tbl_16_m4_warehouses w ON w.id=NEW.warehouse_id
        WHERE a.warehouse_location_id=OLD.id AND a.company_id<>w.company_id
    ) THEN RAISE(ABORT,'assigned warehouse location must remain in the device company') END;
END;
CREATE TRIGGER tr_m13_warehouse_company_tenant_update
BEFORE UPDATE OF company_id ON tbl_16_m4_warehouses
WHEN NEW.company_id<>OLD.company_id
BEGIN
    SELECT CASE WHEN EXISTS (
        SELECT 1
        FROM rel_16_m13_device_assignments a
        JOIN tbl_16_m4_warehouse_locations l ON l.id=a.warehouse_location_id
        WHERE l.warehouse_id=OLD.id AND a.company_id<>NEW.company_id
    ) THEN RAISE(ABORT,'warehouse company must match assigned device companies') END;
END;
CREATE TRIGGER tr_m13_assignment_location_tenant_update
BEFORE UPDATE OF company_id,warehouse_location_id ON rel_16_m13_device_assignments
WHEN NEW.warehouse_location_id IS NOT NULL
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1
        FROM tbl_16_m4_warehouse_locations l
        JOIN tbl_16_m4_warehouses w ON w.id=l.warehouse_id
        WHERE l.id=NEW.warehouse_location_id AND w.company_id=NEW.company_id
    ) THEN RAISE(ABORT,'warehouse location must belong to the device company') END;
END;

CREATE TRIGGER tr_m16_tax_rate_overlap_insert
BEFORE INSERT ON tbl_16_m16_tax_rates
WHEN NEW.status='ACTIVE'
BEGIN
    SELECT CASE WHEN EXISTS (
        SELECT 1 FROM tbl_16_m16_tax_rates r
        WHERE r.country_code=NEW.country_code AND r.tax_code=NEW.tax_code AND r.status='ACTIVE'
          AND r.company_id IS NEW.company_id
          AND COALESCE(r.valid_to,'9999-12-31T23:59:59Z')>NEW.valid_from
          AND COALESCE(NEW.valid_to,'9999-12-31T23:59:59Z')>r.valid_from
    ) THEN RAISE(ABORT,'active tax-rate periods may not overlap') END;
END;
CREATE TRIGGER tr_m16_tax_rate_overlap_update
BEFORE UPDATE OF company_id,country_code,tax_code,valid_from,valid_to,status ON tbl_16_m16_tax_rates
WHEN NEW.status='ACTIVE'
BEGIN
    SELECT CASE WHEN EXISTS (
        SELECT 1 FROM tbl_16_m16_tax_rates r
        WHERE r.id<>OLD.id AND r.country_code=NEW.country_code AND r.tax_code=NEW.tax_code AND r.status='ACTIVE'
          AND r.company_id IS NEW.company_id
          AND COALESCE(r.valid_to,'9999-12-31T23:59:59Z')>NEW.valid_from
          AND COALESCE(NEW.valid_to,'9999-12-31T23:59:59Z')>r.valid_from
    ) THEN RAISE(ABORT,'active tax-rate periods may not overlap') END;
END;
CREATE TRIGGER tr_m16_tax_rate_tenant_update
BEFORE UPDATE OF company_id ON tbl_16_m16_tax_rates
WHEN NEW.company_id IS NOT OLD.company_id AND NEW.company_id IS NOT NULL
BEGIN
    SELECT CASE WHEN EXISTS (
        SELECT 1
        FROM tbl_16_m16_electronic_invoice_lines l
        JOIN tbl_16_m16_electronic_invoices i ON i.id=l.invoice_id
        WHERE l.tax_rate_id=OLD.id AND i.company_id<>NEW.company_id
    ) THEN RAISE(ABORT,'tax rate scope cannot change while referenced by another company') END;
END;

CREATE TRIGGER tr_m16_invoice_line_tax_scope_insert
BEFORE INSERT ON tbl_16_m16_electronic_invoice_lines
WHEN NEW.tax_rate_id IS NOT NULL
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m16_tax_rates r
        WHERE r.id=NEW.tax_rate_id AND (r.company_id IS NULL OR r.company_id=NEW.company_id)
    ) THEN RAISE(ABORT,'tax rate must be global or belong to the invoice company') END;
END;
CREATE TRIGGER tr_m16_invoice_line_tax_scope_update
BEFORE UPDATE OF tax_rate_id,company_id ON tbl_16_m16_electronic_invoice_lines
WHEN NEW.tax_rate_id IS NOT NULL
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m16_tax_rates r
        WHERE r.id=NEW.tax_rate_id AND (r.company_id IS NULL OR r.company_id=NEW.company_id)
    ) THEN RAISE(ABORT,'tax rate must be global or belong to the invoice company') END;
END;

CREATE TRIGGER tr_m17_pdf_log_definition_scope_insert
BEFORE INSERT ON tbl_16_m17_pdf_log
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m17_report_definitions d
        WHERE d.id=NEW.report_definition_id AND (d.company_id IS NULL OR d.company_id IS NEW.company_id)
    ) THEN RAISE(ABORT,'report definition must be global or belong to the request company') END;
END;
CREATE TRIGGER tr_m17_pdf_log_definition_scope_update
BEFORE UPDATE OF report_definition_id,company_id ON tbl_16_m17_pdf_log
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m17_report_definitions d
        WHERE d.id=NEW.report_definition_id AND (d.company_id IS NULL OR d.company_id IS NEW.company_id)
    ) THEN RAISE(ABORT,'report definition must be global or belong to the request company') END;
END;
CREATE TRIGGER tr_m17_report_definition_scope_update
BEFORE UPDATE OF company_id ON tbl_16_m17_report_definitions
WHEN NEW.company_id IS NOT OLD.company_id AND NEW.company_id IS NOT NULL
BEGIN
    SELECT CASE WHEN EXISTS (
        SELECT 1 FROM tbl_16_m17_pdf_log l
        WHERE l.report_definition_id=OLD.id AND l.company_id IS NOT NULL AND l.company_id<>NEW.company_id
    ) THEN RAISE(ABORT,'report definition scope cannot exclude existing PDF requests') END;
END;
CREATE TRIGGER tr_m17_artifact_tenant_insert
BEFORE INSERT ON tbl_16_m17_pdf_artifacts
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m17_pdf_log l
        WHERE l.id=NEW.pdf_log_id AND l.company_id IS NEW.company_id
    ) THEN RAISE(ABORT,'PDF artifact must retain its generation tenant') END;
END;
CREATE TRIGGER tr_m17_artifact_tenant_update
BEFORE UPDATE OF pdf_log_id,company_id ON tbl_16_m17_pdf_artifacts
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m17_pdf_log l
        WHERE l.id=NEW.pdf_log_id AND l.company_id IS NEW.company_id
    ) THEN RAISE(ABORT,'PDF artifact must retain its generation tenant') END;
END;

CREATE TRIGGER tr_m18_print_job_template_scope_insert
BEFORE INSERT ON tbl_16_m18_print_jobs
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m18_print_templates t
        WHERE t.id=NEW.template_id AND (t.company_id IS NULL OR t.company_id=NEW.company_id)
    ) THEN RAISE(ABORT,'print template must be global or belong to the printer company') END;
END;
CREATE TRIGGER tr_m18_print_job_template_scope_update
BEFORE UPDATE OF template_id,company_id ON tbl_16_m18_print_jobs
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m18_print_templates t
        WHERE t.id=NEW.template_id AND (t.company_id IS NULL OR t.company_id=NEW.company_id)
    ) THEN RAISE(ABORT,'print template must be global or belong to the printer company') END;
END;
CREATE TRIGGER tr_m18_template_scope_update
BEFORE UPDATE OF company_id ON tbl_16_m18_print_templates
WHEN NEW.company_id IS NOT OLD.company_id AND NEW.company_id IS NOT NULL
BEGIN
    SELECT CASE WHEN EXISTS (
        SELECT 1 FROM tbl_16_m18_print_jobs j
        WHERE j.template_id=OLD.id AND j.company_id<>NEW.company_id
    ) THEN RAISE(ABORT,'print template scope cannot exclude existing jobs') END;
END;

CREATE TRIGGER tr_m19_qr_key_scope_insert
BEFORE INSERT ON tbl_16_m19_qr_identifiers
WHEN NEW.key_reference_id IS NOT NULL
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m19_cryptographic_key_references k
        WHERE k.id=NEW.key_reference_id AND (k.company_id IS NULL OR k.company_id=NEW.company_id)
    ) THEN RAISE(ABORT,'cryptographic key reference must be global or belong to the QR company') END;
END;
CREATE TRIGGER tr_m19_qr_key_scope_update
BEFORE UPDATE OF key_reference_id,company_id ON tbl_16_m19_qr_identifiers
WHEN NEW.key_reference_id IS NOT NULL
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m19_cryptographic_key_references k
        WHERE k.id=NEW.key_reference_id AND (k.company_id IS NULL OR k.company_id=NEW.company_id)
    ) THEN RAISE(ABORT,'cryptographic key reference must be global or belong to the QR company') END;
END;
CREATE TRIGGER tr_m19_key_scope_update
BEFORE UPDATE OF company_id ON tbl_16_m19_cryptographic_key_references
WHEN NEW.company_id IS NOT OLD.company_id AND NEW.company_id IS NOT NULL
BEGIN
    SELECT CASE WHEN EXISTS (
        SELECT 1 FROM tbl_16_m19_qr_identifiers q
        WHERE q.key_reference_id=OLD.id AND q.company_id<>NEW.company_id
    ) THEN RAISE(ABORT,'key reference scope cannot exclude existing QR identifiers') END;
END;

CREATE TRIGGER tr_m20_kpi_value_scope_insert
BEFORE INSERT ON tbl_16_m20_kpi_values
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m20_kpi_definitions k
        WHERE k.id=NEW.kpi_definition_id AND (k.company_id IS NULL OR k.company_id=NEW.company_id)
    ) THEN RAISE(ABORT,'KPI definition must be global or belong to the value company') END;
END;
CREATE TRIGGER tr_m20_kpi_value_scope_update
BEFORE UPDATE OF kpi_definition_id,company_id ON tbl_16_m20_kpi_values
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m20_kpi_definitions k
        WHERE k.id=NEW.kpi_definition_id AND (k.company_id IS NULL OR k.company_id=NEW.company_id)
    ) THEN RAISE(ABORT,'KPI definition must be global or belong to the value company') END;
END;
CREATE TRIGGER tr_m20_kpi_scope_update
BEFORE UPDATE OF company_id ON tbl_16_m20_kpi_definitions
WHEN NEW.company_id IS NOT OLD.company_id AND NEW.company_id IS NOT NULL
BEGIN
    SELECT CASE WHEN EXISTS (
        SELECT 1 FROM tbl_16_m20_kpi_values v
        WHERE v.kpi_definition_id=OLD.id
          AND v.company_id<>NEW.company_id
    ) THEN RAISE(ABORT,'KPI scope cannot invalidate stored values') END;
END;
CREATE TRIGGER tr_m20_kpi_widget_scope_update
BEFORE UPDATE OF company_id ON tbl_16_m20_kpi_definitions
WHEN NEW.company_id IS NOT OLD.company_id AND NEW.company_id IS NOT NULL
BEGIN
    SELECT CASE WHEN EXISTS (
        SELECT 1
        FROM tbl_16_m20_dashboard_widgets w
        JOIN tbl_16_m20_dashboard_definitions d ON d.id=w.dashboard_id
        WHERE w.kpi_definition_id=OLD.id AND d.company_id IS NOT NEW.company_id
    ) THEN RAISE(ABORT,'KPI scope cannot invalidate existing dashboard widgets') END;
END;
CREATE TRIGGER tr_m20_dashboard_owner_scope_insert
BEFORE INSERT ON tbl_16_m20_dashboard_definitions
WHEN NEW.owner_user_id IS NOT NULL
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m5_users u
        WHERE u.id=NEW.owner_user_id AND (NEW.company_id IS NULL OR u.company_id=NEW.company_id)
    ) THEN RAISE(ABORT,'dashboard owner must belong to the dashboard company') END;
END;
CREATE TRIGGER tr_m20_dashboard_owner_scope_update
BEFORE UPDATE OF owner_user_id,company_id ON tbl_16_m20_dashboard_definitions
WHEN NEW.owner_user_id IS NOT NULL
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m5_users u
        WHERE u.id=NEW.owner_user_id AND (NEW.company_id IS NULL OR u.company_id=NEW.company_id)
    ) THEN RAISE(ABORT,'dashboard owner must belong to the dashboard company') END;
END;
CREATE TRIGGER tr_m20_widget_scopes_insert
BEFORE INSERT ON tbl_16_m20_dashboard_widgets
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m20_dashboard_definitions d
        WHERE d.id=NEW.dashboard_id AND d.company_id IS NEW.company_id
    ) THEN RAISE(ABORT,'widget must share the dashboard scope') END;
    SELECT CASE WHEN NEW.kpi_definition_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM tbl_16_m20_kpi_definitions k
        WHERE k.id=NEW.kpi_definition_id AND (k.company_id IS NULL OR k.company_id IS NEW.company_id)
    ) THEN RAISE(ABORT,'widget KPI must be global or share the dashboard scope') END;
END;
CREATE TRIGGER tr_m20_widget_scopes_update
BEFORE UPDATE OF company_id,dashboard_id,kpi_definition_id ON tbl_16_m20_dashboard_widgets
BEGIN
    SELECT CASE WHEN NOT EXISTS (
        SELECT 1 FROM tbl_16_m20_dashboard_definitions d
        WHERE d.id=NEW.dashboard_id AND d.company_id IS NEW.company_id
    ) THEN RAISE(ABORT,'widget must share the dashboard scope') END;
    SELECT CASE WHEN NEW.kpi_definition_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM tbl_16_m20_kpi_definitions k
        WHERE k.id=NEW.kpi_definition_id AND (k.company_id IS NULL OR k.company_id IS NEW.company_id)
    ) THEN RAISE(ABORT,'widget KPI must be global or share the dashboard scope') END;
END;
CREATE TRIGGER tr_m20_dashboard_scope_update
BEFORE UPDATE OF company_id ON tbl_16_m20_dashboard_definitions
WHEN NEW.company_id IS NOT OLD.company_id
BEGIN
    SELECT CASE WHEN EXISTS (
        SELECT 1 FROM tbl_16_m20_dashboard_widgets w
        WHERE w.dashboard_id=OLD.id AND w.company_id IS NOT NEW.company_id
    ) THEN RAISE(ABORT,'dashboard scope cannot invalidate existing widgets') END;
    SELECT CASE WHEN EXISTS (
        SELECT 1 FROM tbl_16_m20_analytics_export_jobs j
        WHERE j.dashboard_id=OLD.id AND j.company_id IS NOT NEW.company_id
    ) THEN RAISE(ABORT,'dashboard scope cannot invalidate existing exports') END;
END;
CREATE TRIGGER tr_m20_export_scopes_insert
BEFORE INSERT ON tbl_16_m20_analytics_export_jobs
BEGIN
    SELECT CASE WHEN NEW.requested_by_user_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM tbl_16_m5_users u
        WHERE u.id=NEW.requested_by_user_id AND (u.company_id IS NEW.company_id)
    ) THEN RAISE(ABORT,'export requester must belong to the export company') END;
    SELECT CASE WHEN NEW.dashboard_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM tbl_16_m20_dashboard_definitions d
        WHERE d.id=NEW.dashboard_id AND (d.company_id IS NULL OR d.company_id IS NEW.company_id)
    ) THEN RAISE(ABORT,'export dashboard must be global or belong to the export company') END;
    SELECT CASE WHEN NEW.report_definition_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM tbl_16_m17_report_definitions r
        WHERE r.id=NEW.report_definition_id AND (r.company_id IS NULL OR r.company_id IS NEW.company_id)
    ) THEN RAISE(ABORT,'export report must be global or belong to the export company') END;
END;
CREATE TRIGGER tr_m20_export_scopes_update
BEFORE UPDATE OF company_id,requested_by_user_id,dashboard_id,report_definition_id ON tbl_16_m20_analytics_export_jobs
BEGIN
    SELECT CASE WHEN NEW.requested_by_user_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM tbl_16_m5_users u
        WHERE u.id=NEW.requested_by_user_id AND (u.company_id IS NEW.company_id)
    ) THEN RAISE(ABORT,'export requester must belong to the export company') END;
    SELECT CASE WHEN NEW.dashboard_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM tbl_16_m20_dashboard_definitions d
        WHERE d.id=NEW.dashboard_id AND (d.company_id IS NULL OR d.company_id IS NEW.company_id)
    ) THEN RAISE(ABORT,'export dashboard must be global or belong to the export company') END;
    SELECT CASE WHEN NEW.report_definition_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM tbl_16_m17_report_definitions r
        WHERE r.id=NEW.report_definition_id AND (r.company_id IS NULL OR r.company_id IS NEW.company_id)
    ) THEN RAISE(ABORT,'export report must be global or belong to the export company') END;
END;
SQL);
    }
};
