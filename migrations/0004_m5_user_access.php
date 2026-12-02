<?php
declare(strict_types=1);

use App\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $connection): void
    {
        $connection->exec(<<<'SQL'
CREATE TABLE tbl_16_m5_users (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    default_branch_id INTEGER,
    username TEXT NOT NULL COLLATE NOCASE,
    email TEXT NOT NULL COLLATE NOCASE,
    display_name TEXT NOT NULL,
    password_hash TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE','LOCKED')),
    failed_login_count INTEGER NOT NULL DEFAULT 0 CHECK (failed_login_count >= 0),
    locked_until TEXT,
    must_change_password INTEGER NOT NULL DEFAULT 0 CHECK (must_change_password IN (0,1)),
    password_changed_at TEXT,
    last_login_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id, company_id), UNIQUE (company_id, username), UNIQUE (company_id, email),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (default_branch_id, company_id) REFERENCES tbl_16_m1_branches(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (default_branch_id IS NULL OR company_id IS NOT NULL)
);
CREATE INDEX ix_m5_users_company_status ON tbl_16_m5_users(company_id, status);

CREATE TABLE tbl_16_m5_roles (
    id INTEGER PRIMARY KEY,
    company_id INTEGER NOT NULL,
    role_code TEXT NOT NULL COLLATE NOCASE,
    role_name TEXT NOT NULL,
    description TEXT,
    is_system INTEGER NOT NULL DEFAULT 0 CHECK (is_system IN (0,1)),
    status TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','INACTIVE')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id, company_id), UNIQUE (company_id, role_code),
    FOREIGN KEY (company_id) REFERENCES tbl_16_m1_companies(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m5_roles_company_status ON tbl_16_m5_roles(company_id, status);

CREATE TABLE tbl_16_m5_permissions (
    id INTEGER PRIMARY KEY,
    permission_code TEXT NOT NULL COLLATE NOCASE UNIQUE,
    module_code TEXT NOT NULL,
    resource_code TEXT NOT NULL,
    action_code TEXT NOT NULL,
    description TEXT,
    is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0,1)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (module_code, resource_code, action_code)
);
CREATE INDEX ix_m5_permissions_module_resource ON tbl_16_m5_permissions(module_code, resource_code);

CREATE TABLE rel_16_m5_user_roles (
    id INTEGER PRIMARY KEY,
    user_id INTEGER NOT NULL,
    role_id INTEGER NOT NULL,
    company_id INTEGER NOT NULL,
    assigned_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    assigned_until TEXT,
    UNIQUE (user_id, role_id),
    FOREIGN KEY (user_id, company_id) REFERENCES tbl_16_m5_users(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (role_id, company_id) REFERENCES tbl_16_m5_roles(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (assigned_until IS NULL OR assigned_until > assigned_at)
);
CREATE INDEX ix_m5_user_roles_role ON rel_16_m5_user_roles(role_id, company_id);

CREATE TABLE rel_16_m5_role_permissions (
    id INTEGER PRIMARY KEY,
    role_id INTEGER NOT NULL,
    permission_id INTEGER NOT NULL,
    granted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (role_id, permission_id),
    FOREIGN KEY (role_id) REFERENCES tbl_16_m5_roles(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (permission_id) REFERENCES tbl_16_m5_permissions(id) ON UPDATE RESTRICT ON DELETE RESTRICT
);
CREATE INDEX ix_m5_role_permissions_permission ON rel_16_m5_role_permissions(permission_id);

CREATE TABLE rel_16_m5_user_branch_access (
    id INTEGER PRIMARY KEY,
    user_id INTEGER NOT NULL,
    branch_id INTEGER NOT NULL,
    company_id INTEGER NOT NULL,
    granted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    valid_until TEXT,
    UNIQUE (user_id, branch_id),
    FOREIGN KEY (user_id, company_id) REFERENCES tbl_16_m5_users(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    FOREIGN KEY (branch_id, company_id) REFERENCES tbl_16_m1_branches(id, company_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (valid_until IS NULL OR valid_until > granted_at)
);
CREATE INDEX ix_m5_branch_access_branch ON rel_16_m5_user_branch_access(branch_id, company_id);

CREATE TABLE tbl_16_m5_user_sessions (
    id INTEGER PRIMARY KEY,
    user_id INTEGER NOT NULL,
    token_hash TEXT NOT NULL UNIQUE,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at TEXT NOT NULL,
    revoked_at TEXT,
    revocation_reason TEXT,
    FOREIGN KEY (user_id) REFERENCES tbl_16_m5_users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (expires_at > created_at)
);
CREATE INDEX ix_m5_sessions_user_expiry ON tbl_16_m5_user_sessions(user_id, expires_at);
CREATE INDEX ix_m5_sessions_expiry_revoked ON tbl_16_m5_user_sessions(expires_at, revoked_at);

CREATE TABLE tbl_16_m5_password_reset_tokens (
    id INTEGER PRIMARY KEY,
    user_id INTEGER NOT NULL,
    token_hash TEXT NOT NULL UNIQUE,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at TEXT NOT NULL,
    used_at TEXT,
    revoked_at TEXT,
    FOREIGN KEY (user_id) REFERENCES tbl_16_m5_users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CHECK (expires_at > created_at)
);
CREATE INDEX ix_m5_reset_user_expiry ON tbl_16_m5_password_reset_tokens(user_id, expires_at);
SQL);
        $connection->exec("INSERT INTO tbl_16_m5_permissions (permission_code,module_code,resource_code,action_code,description) VALUES
            ('M05:users:read','M05','users','read','Consultar usuarios'),
            ('M05:users:manage','M05','users','manage','Administrar usuarios'),
            ('M05:roles:manage','M05','roles','manage','Administrar roles y permisos'),
            ('M04:inventory:read','M04','inventory','read','Consultar inventario'),
            ('M04:inventory:manage','M04','inventory','manage','Administrar inventario'),
            ('M06:audit:read','M06','audit','read','Consultar auditoría'),
            ('M07:planning:manage','M07','planning','manage','Administrar planificación')");
    }
};
