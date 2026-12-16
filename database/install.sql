-- Sodoryar MySQL installation / migrations 001 + 002
-- Select database h301194_sodor in phpMyAdmin before importing this file.
-- No credentials or operational data are included.

-- Sodoryar migration 001: initial multi-tenant schema
-- Import into the selected h301194_sodor database using phpMyAdmin.
-- Safe for repeated execution: CREATE IF NOT EXISTS does not modify existing tables.

CREATE TABLE IF NOT EXISTS companies (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(180) NOT NULL, slug VARCHAR(80) NOT NULL UNIQUE,
 is_active TINYINT(1) NOT NULL DEFAULT 1, archived_at TIMESTAMP NULL DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 company_id BIGINT UNSIGNED NULL, username VARCHAR(100) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL, full_name VARCHAR(180) NOT NULL,
 role ENUM('superadmin','company_admin','operator') NOT NULL DEFAULT 'operator',
 is_active TINYINT(1) NOT NULL DEFAULT 1, auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1, archived_at TIMESTAMP NULL DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_users_id_company (id,company_id),
 CONSTRAINT fk_user_company FOREIGN KEY(company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS customers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL,
 national_code VARCHAR(12) NOT NULL, first_name VARCHAR(100) NOT NULL,
 last_name VARCHAR(100) NOT NULL, mobile VARCHAR(20), address TEXT,
 line_area VARCHAR(180), line_code VARCHAR(40), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_customer_tenant(company_id,national_code),
 UNIQUE KEY uq_customer_id_company(id,company_id),
 CONSTRAINT fk_customer_company FOREIGN KEY(company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS services (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(200) NOT NULL, price BIGINT UNSIGNED NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_service_id_company(id,company_id),
 CONSTRAINT fk_service_company FOREIGN KEY(company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS invoices (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL,
 invoice_number VARCHAR(60) NOT NULL, customer_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL, total_amount BIGINT UNSIGNED NOT NULL,
 payment_type ENUM('cash','pos') NOT NULL, pos_ref VARCHAR(120),
 invoice_date DATE NULL DEFAULT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_invoice_number(company_id,invoice_number),
 UNIQUE KEY uq_invoice_id_company(id,company_id), INDEX idx_invoices_tenant_user_date(company_id,user_id,invoice_date,id), INDEX idx_invoice_date(company_id,created_at), INDEX idx_invoice_service_date(company_id,invoice_date),
 CONSTRAINT fk_invoice_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_invoice_customer FOREIGN KEY(customer_id,company_id) REFERENCES customers(id,company_id),
 CONSTRAINT fk_invoice_user FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS invoice_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL,
 invoice_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NULL,
 service_title VARCHAR(200) NOT NULL, price BIGINT UNSIGNED NOT NULL,
 CONSTRAINT fk_item_invoice FOREIGN KEY(invoice_id,company_id) REFERENCES invoices(id,company_id) ON DELETE CASCADE,
 CONSTRAINT fk_item_service FOREIGN KEY(service_id,company_id) REFERENCES services(id,company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS activity_logs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NULL,
 user_id BIGINT UNSIGNED NULL, action VARCHAR(100) NOT NULL,
 details TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_log_tenant(company_id,created_at),
 INDEX idx_activity_tenant_user_date(company_id,user_id,created_at,id),
 CONSTRAINT fk_log_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_log_user FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS pos_settings (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL,
 brand VARCHAR(100) NOT NULL, ip_address VARCHAR(45), port SMALLINT UNSIGNED,
 is_active TINYINT(1) NOT NULL DEFAULT 0,
 CONSTRAINT fk_pos_company FOREIGN KEY(company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS print_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(160) NOT NULL, paper_type ENUM('thermal80','a5','a4') NOT NULL,
 header_text TEXT, footer_text TEXT, logo_path VARCHAR(255), layout_json JSON,
 is_default TINYINT(1) NOT NULL DEFAULT 0,
 CONSTRAINT fk_template_company FOREIGN KEY(company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS bill_payments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL, bill_type VARCHAR(40) NOT NULL,
 bill_id VARCHAR(100) NOT NULL, payment_id VARCHAR(100) NOT NULL,
 amount BIGINT UNSIGNED NOT NULL, ref_code VARCHAR(120), response_code VARCHAR(30),
 national_code VARCHAR(12), driver_name VARCHAR(200),
 paid_method ENUM('manual','pos') NOT NULL, deleted_at TIMESTAMP NULL DEFAULT NULL, deleted_by BIGINT UNSIGNED NULL DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_bill_date(company_id,created_at),
 INDEX idx_bill_trash(company_id,deleted_at,id),
 INDEX idx_bills_tenant_user_date(company_id,user_id,created_at,id),
 CONSTRAINT fk_bill_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_bill_user FOREIGN KEY(user_id) REFERENCES users(id),
 CONSTRAINT fk_bill_deleted_by FOREIGN KEY(deleted_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS app_settings (
 company_id BIGINT UNSIGNED NOT NULL, setting_key VARCHAR(120) NOT NULL,
 setting_value TEXT, PRIMARY KEY(company_id,setting_key),
 CONSTRAINT fk_settings_company FOREIGN KEY(company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS commissions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL, period_type ENUM('daily','monthly') NOT NULL,
 period_key VARCHAR(10) NOT NULL, sales_total BIGINT UNSIGNED NOT NULL,
 rate DECIMAL(6,3) NOT NULL, amount BIGINT UNSIGNED NOT NULL,
 INDEX idx_comm_tenant_user_period(company_id,user_id,period_type,period_key),
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_comm_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_comm_user FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Import after 001_initial.sql. Re-running is safe.
CREATE TABLE IF NOT EXISTS login_attempts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 attempt_key CHAR(64) NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_login_attempt_window (attempt_key, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Operator-specific access rights. New installation includes this table.
CREATE TABLE IF NOT EXISTS user_permissions (
 user_id BIGINT UNSIGNED NOT NULL,
 permission_key VARCHAR(80) NOT NULL,
 PRIMARY KEY(user_id,permission_key),
 CONSTRAINT fk_permission_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Central driver lookup directory (migration 004).
CREATE TABLE IF NOT EXISTS global_drivers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 national_code CHAR(10) NOT NULL UNIQUE,
 first_name VARCHAR(100) NOT NULL,
 last_name VARCHAR(100) NOT NULL,
 mobile VARCHAR(30) NULL,
 line_area VARCHAR(180) NULL,
 line_code VARCHAR(60) NULL,
 vehicle_plate VARCHAR(80) NULL,
 national_code_valid TINYINT(1) NOT NULL DEFAULT 1,
 details_json JSON NULL,
 source_name VARCHAR(160) NULL,
 imported_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 INDEX idx_driver_name (last_name,first_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_photos (
 user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
 storage_key CHAR(36) NOT NULL UNIQUE,
 mime_type VARCHAR(40) NOT NULL DEFAULT 'image/jpeg',
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_user_photo_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration 006: optional user details and reversible financial audit trail.
CREATE TABLE IF NOT EXISTS user_profiles (
 user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
 national_code CHAR(10) NULL, mobile VARCHAR(20) NULL, address TEXT NULL,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_profile_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invoice_voids (
 invoice_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL,
 voided_by BIGINT UNSIGNED NOT NULL, reason VARCHAR(500) NOT NULL,
 voided_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_void_invoice FOREIGN KEY(invoice_id,company_id) REFERENCES invoices(id,company_id),
 CONSTRAINT fk_void_user FOREIGN KEY(voided_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Optional operator role templates and per-document read scopes.
CREATE TABLE IF NOT EXISTS company_roles (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL,
 name VARCHAR(120) NOT NULL,
 description VARCHAR(500) NOT NULL DEFAULT '',
 is_active TINYINT(1) NOT NULL DEFAULT 1,
 is_default TINYINT(1) NOT NULL DEFAULT 0,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_company_role_name(company_id,name),
 UNIQUE KEY uq_company_role_id(id,company_id),
 CONSTRAINT fk_company_roles_company FOREIGN KEY(company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS company_role_permissions (
 role_id BIGINT UNSIGNED NOT NULL,
 company_id BIGINT UNSIGNED NOT NULL,
 permission_key VARCHAR(80) NOT NULL,
 PRIMARY KEY(role_id,permission_key),
 CONSTRAINT fk_role_permission_tenant FOREIGN KEY(role_id,company_id) REFERENCES company_roles(id,company_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_role_assignments (
 user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL,
 role_id BIGINT UNSIGNED NOT NULL,
 assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_assignment_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
 CONSTRAINT fk_assignment_user_tenant FOREIGN KEY(user_id,company_id) REFERENCES users(id,company_id) ON DELETE CASCADE,
 CONSTRAINT fk_assignment_tenant FOREIGN KEY(role_id,company_id) REFERENCES company_roles(id,company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_document_scopes (
 user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL,
 scope ENUM('own','company') NOT NULL DEFAULT 'company',
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_doc_scope_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
 CONSTRAINT fk_scope_user_tenant FOREIGN KEY(user_id,company_id) REFERENCES users(id,company_id) ON DELETE CASCADE,
 CONSTRAINT fk_doc_scope_company FOREIGN KEY(company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Durable request-to-invoice mapping, scoped to the issuing user and company.
CREATE TABLE IF NOT EXISTS invoice_create_requests (
 company_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 invoice_id BIGINT UNSIGNED NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(company_id,user_id,request_key),
 UNIQUE KEY uq_invoice_create_result(company_id,invoice_id),
 CONSTRAINT fk_invoice_create_result FOREIGN KEY(invoice_id,company_id) REFERENCES invoices(id,company_id),
 CONSTRAINT fk_invoice_create_actor FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Shared reference import history. Does not alter tenant customers or financial records.
CREATE TABLE IF NOT EXISTS registry_import_state (
 dataset VARCHAR(32) PRIMARY KEY,
 reference_date DATE NULL,
 last_job_id BIGINT UNSIGNED NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO registry_import_state(dataset) VALUES ('drivers');
CREATE TABLE IF NOT EXISTS registry_import_jobs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 dataset VARCHAR(32) NOT NULL,
 company_id BIGINT UNSIGNED NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 reference_date DATE NOT NULL,
 file_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 content_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 processed INT UNSIGNED NOT NULL,
 inserted_count INT UNSIGNED NOT NULL,
 updated_count INT UNSIGNED NOT NULL,
 unchanged_count INT UNSIGNED NOT NULL,
 invalid_count INT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_registry_content(dataset,content_hash),
 KEY idx_registry_file(dataset,file_hash),
 KEY idx_registry_time(dataset,created_at),
 CONSTRAINT fk_registry_import_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_registry_import_actor FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS registry_import_changes (
 job_id BIGINT UNSIGNED NOT NULL,
 national_code CHAR(10) NOT NULL,
 before_data JSON NULL,
 after_data JSON NOT NULL,
 PRIMARY KEY(job_id,national_code),
 CONSTRAINT fk_registry_import_change_job FOREIGN KEY(job_id) REFERENCES registry_import_jobs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Tenant-bound SMS credentials. No credentials or operational data in this migration.
CREATE TABLE IF NOT EXISTS company_sms_settings (
 company_id BIGINT UNSIGNED PRIMARY KEY,
 provider VARCHAR(32) NOT NULL DEFAULT 'negin',
 enabled TINYINT(1) NOT NULL DEFAULT 0,
 secret_envelope TEXT NOT NULL,
 expected_line VARCHAR(64) NULL,
 revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
 connection_status ENUM('unchecked','checking','verified','failed') NOT NULL DEFAULT 'unchecked',
 provider_line VARCHAR(160) NULL,
 credit_rial BIGINT UNSIGNED NULL,
 last_check_at DATETIME NULL,
 last_attempt_at DATETIME NULL,
 updated_by BIGINT UNSIGNED NOT NULL,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_company_sms_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_company_sms_actor FOREIGN KEY(updated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Durable, tenant-scoped SMS campaigns and queue.
CREATE TABLE IF NOT EXISTS sms_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(160) NOT NULL,
 body TEXT NOT NULL,
 archived_at DATETIME NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_sms_template_company(company_id,archived_at),
 CONSTRAINT fk_sms_template_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_sms_template_actor FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS sms_campaigns (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 settings_revision BIGINT UNSIGNED NOT NULL,
 request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 kind ENUM('normal','excel','test','taxi_license','operation_license','insurance','inspection') NOT NULL,
 audience_mode VARCHAR(24) NOT NULL,
 requires_schedule TINYINT(1) NOT NULL DEFAULT 0,
 title VARCHAR(160) NOT NULL,
 template_body TEXT NOT NULL,
 recipient_count INT UNSIGNED NOT NULL,
 segment_count INT UNSIGNED NOT NULL,
 scheduled_at DATETIME NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_sms_campaign_request(company_id,request_key),
 UNIQUE KEY uq_sms_campaign_tenant_id(id,company_id),
 KEY idx_sms_campaign_company_time(company_id,scheduled_at),
 CONSTRAINT fk_sms_campaign_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_sms_campaign_actor FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS sms_queue (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL,
 campaign_id BIGINT UNSIGNED NOT NULL,
 mobile CHAR(11) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 message TEXT NOT NULL,
 segments SMALLINT UNSIGNED NOT NULL,
 status ENUM('queued','processing','accepted','delivered','delivery_failed','failed','unknown','cancelled') NOT NULL DEFAULT 'queued',
 scheduled_at DATETIME NOT NULL,
 started_at DATETIME NULL,
 finished_at DATETIME NULL,
 provider_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 provider_code INT NULL,
 last_delivery_check DATETIME NULL,
 UNIQUE KEY uq_sms_campaign_mobile(campaign_id,mobile),
 KEY idx_sms_queue_due(status,scheduled_at,company_id),
 KEY idx_sms_company_status(company_id,status,scheduled_at),
 KEY idx_sms_company_started(company_id,started_at),
 KEY idx_sms_delivery(status,last_delivery_check),
 CONSTRAINT fk_sms_queue_campaign FOREIGN KEY(campaign_id,company_id) REFERENCES sms_campaigns(id,company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS sms_delivery_logs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 queue_id BIGINT UNSIGNED NOT NULL,
 status VARCHAR(24) NOT NULL,
 provider_code INT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 KEY idx_sms_delivery_queue(queue_id,created_at),
 CONSTRAINT fk_sms_delivery_queue FOREIGN KEY(queue_id) REFERENCES sms_queue(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
