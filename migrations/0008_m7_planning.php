<?php
declare(strict_types=1);

use App\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE TABLE tbl_16_m7_operational_calendars (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL,
    calendar_code TEXT NOT NULL COLLATE NOCASE, calendar_name TEXT NOT NULL,
    timezone TEXT NOT NULL DEFAULT 'UTC', week_start_day INTEGER NOT NULL DEFAULT 1 CHECK (week_start_day BETWEEN 0 AND 6),
    working_days_json TEXT NOT NULL DEFAULT '[1,2,3,4,5]' CHECK (json_valid(working_days_json)),
    exception_dates_json TEXT NOT NULL DEFAULT '[]' CHECK (json_valid(exception_dates_json)),
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (company_id,calendar_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m7_calendars_company_status ON tbl_16_m7_operational_calendars(company_id,status);

CREATE TABLE tbl_16_m7_operational_shifts (
    id INTEGER PRIMARY KEY, calendar_id INTEGER NOT NULL,
    shift_code TEXT NOT NULL COLLATE NOCASE, shift_name TEXT NOT NULL,
    start_local_time TEXT NOT NULL, end_local_time TEXT NOT NULL,
    crosses_midnight INTEGER NOT NULL DEFAULT 0 CHECK (crosses_midnight IN (0,1)),
    break_minutes INTEGER NOT NULL DEFAULT 0 CHECK (break_minutes >= 0),
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id,calendar_id), UNIQUE (calendar_id,shift_code),
    FOREIGN KEY (calendar_id) REFERENCES tbl_16_m7_operational_calendars(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (length(start_local_time)=5 AND start_local_time GLOB '[0-2][0-9]:[0-5][0-9]'),
    CHECK (length(end_local_time)=5 AND end_local_time GLOB '[0-2][0-9]:[0-5][0-9]'),
    CHECK (start_local_time <> end_local_time)
);
CREATE INDEX ix_m7_shifts_calendar_status ON tbl_16_m7_operational_shifts(calendar_id,status);

CREATE TABLE tbl_16_m7_operational_schedules (
    id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, branch_id INTEGER NOT NULL,
    calendar_id INTEGER NOT NULL, shift_id INTEGER,
    schedule_code TEXT NOT NULL COLLATE NOCASE, period_start TEXT NOT NULL, period_end TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'DRAFT' CHECK (status IN ('DRAFT','PUBLISHED','CLOSED','CANCELLED')),
    notes TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (company_id,schedule_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id,company_id) REFERENCES tbl_16_m1_branches(id,company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (calendar_id) REFERENCES tbl_16_m7_operational_calendars(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (shift_id,calendar_id) REFERENCES tbl_16_m7_operational_shifts(id,calendar_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (period_end >= period_start)
);
CREATE INDEX ix_m7_schedules_branch_period ON tbl_16_m7_operational_schedules(company_id,branch_id,period_start,period_end);
CREATE INDEX ix_m7_schedules_calendar_shift ON tbl_16_m7_operational_schedules(calendar_id,shift_id);

CREATE TABLE rel_16_m7_schedule_assignments (
    id INTEGER PRIMARY KEY, schedule_id INTEGER NOT NULL, user_id INTEGER NOT NULL, asset_id INTEGER,
    assignment_start TEXT, assignment_end TEXT, assignment_role TEXT,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','CANCELLED','COMPLETED')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (schedule_id) REFERENCES tbl_16_m7_operational_schedules(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (user_id) REFERENCES tbl_16_m5_users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (asset_id) REFERENCES tbl_16_m8_assets(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (assignment_end IS NULL OR assignment_start IS NULL OR assignment_end > assignment_start)
);
CREATE UNIQUE INDEX uq_m7_assignment_user ON rel_16_m7_schedule_assignments(schedule_id,user_id) WHERE asset_id IS NULL;
CREATE UNIQUE INDEX uq_m7_assignment_asset ON rel_16_m7_schedule_assignments(schedule_id,user_id,asset_id) WHERE asset_id IS NOT NULL;
CREATE INDEX ix_m7_assignments_user ON rel_16_m7_schedule_assignments(user_id,schedule_id);
CREATE INDEX ix_m7_assignments_asset ON rel_16_m7_schedule_assignments(asset_id,schedule_id);
SQL);
    }
};
