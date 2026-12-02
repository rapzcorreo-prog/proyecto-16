<?php
declare(strict_types=1);

use App\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE TABLE tbl_16_m8_maintenance_plans (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, asset_id INTEGER NOT NULL,
    plan_code TEXT NOT NULL COLLATE NOCASE, plan_name TEXT NOT NULL,
    trigger_type TEXT NOT NULL CHECK (trigger_type IN ('CALENDAR','METER','EVENT','MANUAL')),
    frequency_value INTEGER CHECK (frequency_value IS NULL OR frequency_value > 0),
    frequency_unit TEXT CHECK (frequency_unit IS NULL OR frequency_unit IN ('DAY','WEEK','MONTH','YEAR','HOUR','CYCLE')),
    next_due_at TEXT, status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE','CLOSED')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,asset_id), UNIQUE (company_id,plan_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (asset_id,company_id) REFERENCES tbl_16_m8_assets(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK ((trigger_type='MANUAL') OR (frequency_value IS NOT NULL AND frequency_unit IS NOT NULL)),
    CHECK ((frequency_value IS NULL AND frequency_unit IS NULL) OR (frequency_value IS NOT NULL AND frequency_unit IS NOT NULL))
);
CREATE INDEX ix_m8_plans_asset_status ON tbl_16_m8_maintenance_plans(company_id,asset_id,status);

CREATE TABLE tbl_16_m8_maintenance_plan_tasks (
    id INTEGER PRIMARY KEY, maintenance_plan_id INTEGER NOT NULL,
    task_sequence INTEGER NOT NULL CHECK (task_sequence > 0),
    task_name TEXT NOT NULL, instructions TEXT,
    estimated_minutes INTEGER CHECK (estimated_minutes IS NULL OR estimated_minutes >= 0),
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (maintenance_plan_id,task_sequence),
    FOREIGN KEY (maintenance_plan_id) REFERENCES tbl_16_m8_maintenance_plans(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m8_plan_tasks_plan ON tbl_16_m8_maintenance_plan_tasks(maintenance_plan_id,task_sequence);

CREATE TABLE tbl_16_m8_work_orders (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, branch_id INTEGER NOT NULL,
    asset_id INTEGER NOT NULL, maintenance_plan_id INTEGER,
    work_order_number TEXT NOT NULL COLLATE NOCASE, work_type TEXT NOT NULL CHECK (work_type IN ('PREVENTIVE','CORRECTIVE','INSPECTION','OTHER')),
    priority TEXT NOT NULL DEFAULT 'MEDIUM' CHECK (priority IN ('LOW','MEDIUM','HIGH','CRITICAL')),
    status TEXT NOT NULL DEFAULT 'DRAFT' CHECK (status IN ('DRAFT','PLANNED','IN_PROGRESS','ON_HOLD','COMPLETED','CANCELLED')),
    assigned_user_id INTEGER, scheduled_at TEXT, started_at TEXT, completed_at TEXT,
    description TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,company_id), UNIQUE (company_id,work_order_number),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (asset_id,company_id) REFERENCES tbl_16_m8_assets(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (maintenance_plan_id,asset_id) REFERENCES tbl_16_m8_maintenance_plans(id,asset_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (assigned_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (completed_at IS NULL OR started_at IS NULL OR completed_at >= started_at),
    CHECK (started_at IS NULL OR scheduled_at IS NULL OR started_at >= scheduled_at)
);
CREATE INDEX ix_m8_work_orders_asset_status ON tbl_16_m8_work_orders(company_id,asset_id,status);
CREATE INDEX ix_m8_work_orders_branch_status ON tbl_16_m8_work_orders(company_id,branch_id,status);
CREATE INDEX ix_m8_work_orders_assigned ON tbl_16_m8_work_orders(company_id,assigned_user_id,status);
CREATE INDEX ix_m8_work_orders_plan ON tbl_16_m8_work_orders(company_id,maintenance_plan_id,asset_id);

CREATE TABLE tbl_16_m8_work_order_tasks (
    id INTEGER PRIMARY KEY, work_order_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    assigned_user_id INTEGER, task_sequence INTEGER NOT NULL CHECK (task_sequence > 0),
    task_name TEXT NOT NULL, instructions TEXT,
    status TEXT NOT NULL DEFAULT 'PENDING' CHECK (status IN ('PENDING','IN_PROGRESS','DONE','SKIPPED','CANCELLED')),
    estimated_minutes INTEGER CHECK (estimated_minutes IS NULL OR estimated_minutes >= 0),
    started_at TEXT, completed_at TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (work_order_id,task_sequence),
    FOREIGN KEY (work_order_id,company_id) REFERENCES tbl_16_m8_work_orders(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (assigned_user_id,company_id) REFERENCES tbl_16_m5_users(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (completed_at IS NULL OR started_at IS NULL OR completed_at >= started_at)
);
CREATE INDEX ix_m8_work_order_tasks_order_status ON tbl_16_m8_work_order_tasks(work_order_id,status);
CREATE INDEX ix_m8_work_order_tasks_assigned ON tbl_16_m8_work_order_tasks(company_id,assigned_user_id,status);

CREATE TABLE rel_16_m8_work_order_parts (
    id INTEGER PRIMARY KEY, work_order_id INTEGER NOT NULL, company_id INTEGER NOT NULL,
    product_id INTEGER NOT NULL, inventory_movement_id INTEGER,
    quantity TEXT NOT NULL, unit_cost_minor INTEGER CHECK (unit_cost_minor IS NULL OR unit_cost_minor >= 0),
    notes TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (work_order_id,product_id,inventory_movement_id),
    FOREIGN KEY (work_order_id,company_id) REFERENCES tbl_16_m8_work_orders(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (product_id,company_id) REFERENCES tbl_16_m4_products(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (inventory_movement_id) REFERENCES tbl_16_m4_inventory_movements(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (CAST(quantity AS REAL) >= 0)
);
CREATE INDEX ix_m8_work_order_parts_order ON rel_16_m8_work_order_parts(company_id,work_order_id);
CREATE INDEX ix_m8_work_order_parts_product ON rel_16_m8_work_order_parts(company_id,product_id);
CREATE INDEX ix_m8_work_order_parts_movement ON rel_16_m8_work_order_parts(inventory_movement_id,company_id);
SQL);
    }
};
