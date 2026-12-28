CREATE TABLE IF NOT EXISTS residents (
    id INT(11) NOT NULL AUTO_INCREMENT,
    full_name VARCHAR(100) NOT NULL,
    address VARCHAR(50) NOT NULL,
    contact_number VARCHAR(30) NOT NULL,
    email VARCHAR(100) NOT NULL,
    purok VARCHAR(80) NULL,
    household_number VARCHAR(80) NULL,
    account_status VARCHAR(20) NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS collection_schedule (
    id INT(11) NOT NULL AUTO_INCREMENT,
    zone VARCHAR(50) NOT NULL,
    waste_type VARCHAR(100) NOT NULL,
    collection_date DATE NOT NULL,
    status VARCHAR(50) NOT NULL DEFAULT 'Upcoming',
    start_time TIME NULL,
    end_time TIME NULL,
    notes TEXT NULL,
    created_by INT(11) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_collection_schedule_date (collection_date),
    KEY idx_collection_schedule_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_accounts (
    id INT(11) NOT NULL AUTO_INCREMENT,
    resident_id INT(11) NULL,
    full_name VARCHAR(150) NOT NULL,
    username VARCHAR(60) NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    phone VARCHAR(40) NULL,
    address VARCHAR(255) NULL,
    office_code VARCHAR(40) NULL,
    role ENUM('resident', 'admin') NOT NULL DEFAULT 'resident',
    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    last_login_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_accounts_username (username),
    UNIQUE KEY uq_user_accounts_email (email),
    UNIQUE KEY uq_user_accounts_resident (resident_id),
    KEY idx_user_accounts_resident (resident_id),
    KEY idx_user_accounts_role_status (role, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS account_remember_tokens (
    id INT(11) NOT NULL AUTO_INCREMENT,
    user_account_id INT(11) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_account_remember_tokens_hash (token_hash),
    KEY idx_account_remember_tokens_account (user_account_id),
    KEY idx_account_remember_tokens_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS waste_reports (
    id INT(11) NOT NULL AUTO_INCREMENT,
    user_account_id INT(11) NOT NULL,
    report_type VARCHAR(80) NOT NULL,
    description TEXT NOT NULL,
    address VARCHAR(255) NOT NULL,
    status ENUM('pending', 'in_progress', 'resolved', 'rejected') NOT NULL DEFAULT 'pending',
    admin_notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_waste_reports_status_created (status, created_at),
    KEY idx_waste_reports_account_created (user_account_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS waste_records (
    id INT(11) NOT NULL AUTO_INCREMENT,
    resident_id INT(11) NULL,
    user_account_id INT(11) NULL,
    collection_date DATE NOT NULL,
    purok VARCHAR(80) NOT NULL,
    waste_type VARCHAR(80) NOT NULL,
    weight_kg DECIMAL(10, 2) NOT NULL,
    status ENUM('pending', 'collected', 'cancelled') NOT NULL DEFAULT 'collected',
    notes TEXT NULL,
    recorded_by INT(11) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_waste_records_date_type (collection_date, waste_type),
    KEY idx_waste_records_resident (resident_id),
    KEY idx_waste_records_account (user_account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activity_logs (
    id INT(11) NOT NULL AUTO_INCREMENT,
    actor_account_id INT(11) NULL,
    actor_role VARCHAR(20) NOT NULL,
    action VARCHAR(80) NOT NULL,
    entity_type VARCHAR(80) NOT NULL,
    entity_id INT(11) NULL,
    details TEXT NULL,
    ip_address VARCHAR(45) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_activity_created (created_at),
    KEY idx_activity_actor (actor_account_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS resident_documents (
    id INT(11) NOT NULL AUTO_INCREMENT,
    resident_id INT(11) NOT NULL,
    uploaded_by INT(11) NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_name VARCHAR(80) NOT NULL,
    mime_type VARCHAR(80) NOT NULL,
    file_size INT(11) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_resident_documents_stored_name (stored_name),
    KEY idx_resident_documents_resident (resident_id, created_at),
    KEY idx_resident_documents_uploader (uploaded_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
