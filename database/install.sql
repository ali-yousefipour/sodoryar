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
CREATE TABLE IF NOT EXISTS branches (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, company_id BIGINT UNSIGNED NOT NULL,
 branch_number INT UNSIGNED NOT NULL, branch_code VARCHAR(24) NOT NULL, name VARCHAR(180) NOT NULL,
 manager_name VARCHAR(180) NULL, phone VARCHAR(30) NULL, mobile VARCHAR(30) NULL,
 province VARCHAR(100) NULL, city VARCHAR(100) NULL, address TEXT NULL, postal_code VARCHAR(20) NULL, notes TEXT NULL,
 is_active TINYINT(1) NOT NULL DEFAULT 1, is_default TINYINT(1) NOT NULL DEFAULT 0,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id), UNIQUE KEY uq_branches_company_number(company_id,branch_number),
 UNIQUE KEY uq_branches_company_code(company_id,branch_code), UNIQUE KEY uq_branches_id_company(id,company_id),
 CONSTRAINT fk_branches_company FOREIGN KEY(company_id) REFERENCES companies(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS user_branch_assignments (
 company_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, branch_id BIGINT UNSIGNED NOT NULL,
 is_default TINYINT(1) NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(company_id,user_id,branch_id), INDEX idx_uba_branch(company_id,branch_id,user_id),
 CONSTRAINT fk_uba_user FOREIGN KEY(user_id,company_id) REFERENCES users(id,company_id),
 CONSTRAINT fk_uba_branch FOREIGN KEY(branch_id,company_id) REFERENCES branches(id,company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO branches(company_id,branch_number,branch_code,name,is_default,is_active)
SELECT c.id,1,'001','شعبه مرکزی',1,1 FROM companies c WHERE NOT EXISTS(SELECT 1 FROM branches b WHERE b.company_id=c.id AND b.branch_number=1);
INSERT INTO user_branch_assignments(company_id,user_id,branch_id,is_default,is_active)
SELECT u.company_id,u.id,b.id,1,1 FROM users u JOIN branches b ON b.company_id=u.company_id AND b.branch_number=1
WHERE u.company_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM user_branch_assignments a WHERE a.company_id=u.company_id AND a.user_id=u.id AND a.branch_id=b.id);
CREATE TABLE IF NOT EXISTS customers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL,
 national_code VARCHAR(12) NOT NULL, driver_type ENUM('taxi','freight') NOT NULL DEFAULT 'taxi', first_name VARCHAR(100) NOT NULL,
 last_name VARCHAR(100) NOT NULL, mobile VARCHAR(20), address TEXT,
 line_area VARCHAR(180), line_code VARCHAR(40), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_customer_tenant(company_id,national_code), INDEX idx_customer_type(company_id,driver_type,id),
 UNIQUE KEY uq_customer_id_company(id,company_id),
 CONSTRAINT fk_customer_company FOREIGN KEY(company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS services (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL,
 driver_type ENUM('taxi','freight') NOT NULL DEFAULT 'taxi', title VARCHAR(200) NOT NULL, price BIGINT UNSIGNED NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_service_id_company(id,company_id), INDEX idx_service_type(company_id,driver_type,is_active,id),
 CONSTRAINT fk_service_company FOREIGN KEY(company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS invoices (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL,
 invoice_number VARCHAR(60) NOT NULL, customer_id BIGINT UNSIGNED NOT NULL, driver_type ENUM('taxi','freight') NOT NULL DEFAULT 'taxi',
 user_id BIGINT UNSIGNED NOT NULL, total_amount BIGINT UNSIGNED NOT NULL,
 payment_type ENUM('cash','pos') NOT NULL, pos_ref VARCHAR(120),
 invoice_date DATE NULL DEFAULT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_invoice_number(company_id,invoice_number), INDEX idx_invoice_type_date(company_id,driver_type,invoice_date,id),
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
 INDEX idx_activity_tenant_user_date(company_id,user_id,created_at,id), INDEX idx_activity_retention(created_at,id),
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
 user_id BIGINT UNSIGNED NOT NULL, driver_type ENUM('taxi','freight') NOT NULL DEFAULT 'taxi', period_type ENUM('daily','monthly') NOT NULL,
 period_key VARCHAR(10) NOT NULL, sales_total BIGINT UNSIGNED NOT NULL,
 rate DECIMAL(6,3) NOT NULL, amount BIGINT UNSIGNED NOT NULL,
 INDEX idx_comm_tenant_user_period(company_id,user_id,period_type,period_key), INDEX idx_comm_type_period(company_id,driver_type,user_id,period_type,period_key),
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_comm_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_comm_user FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS freight_registry_import_jobs (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 dataset ENUM('activity_license','occupation_license','company_license','time_location') NOT NULL,
 file_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, processed_count INT UNSIGNED NOT NULL, duplicate_count INT UNSIGNED NOT NULL DEFAULT 0,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_freight_import_file(company_id,dataset,file_hash), UNIQUE KEY uq_freight_import_tenant_id(company_id,id), KEY idx_freight_import_history(company_id,dataset,id),
 CONSTRAINT fk_freight_import_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_freight_import_actor FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS freight_registry_records (
 company_id BIGINT UNSIGNED NOT NULL, dataset ENUM('activity_license','occupation_license','company_license','time_location') NOT NULL,
 source_record_id VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, record_json JSON NOT NULL,
 reference_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, import_job_id BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY(company_id,dataset,source_record_id), KEY idx_freight_registry_dataset(company_id,dataset,import_job_id),
 CONSTRAINT fk_freight_registry_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_freight_registry_job FOREIGN KEY(company_id,import_job_id) REFERENCES freight_registry_import_jobs(company_id,id)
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
 duplicate_count INT UNSIGNED NOT NULL DEFAULT 0,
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
 document_guard JSON NULL,
 segments SMALLINT UNSIGNED NOT NULL,
 status ENUM('queued','processing','accepted','delivered','delivery_failed','failed','unknown','cancelled') NOT NULL DEFAULT 'queued',
 scheduled_at DATETIME NOT NULL,
 started_at DATETIME NULL,
 finished_at DATETIME NULL,
 provider_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 provider_code INT NULL,
 last_delivery_check DATETIME NULL,
 failure_stage ENUM('preflight','provider_rejected') NULL,
 send_attempted_at DATETIME NULL,
 UNIQUE KEY uq_sms_campaign_mobile(campaign_id,mobile),
 KEY idx_sms_queue_due(status,scheduled_at,company_id),
 KEY idx_sms_company_status(company_id,status,scheduled_at),
 KEY idx_sms_company_started(company_id,started_at),
 KEY idx_sms_company_mobile(company_id,mobile,status,campaign_id),
 KEY idx_sms_delivery(status,last_delivery_check),
 KEY idx_sms_queue_attempted(company_id,send_attempted_at,status,segments),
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

-- Correspondence core: explicit per-user mailbox grants, independent of financial access.
CREATE TABLE IF NOT EXISTS correspondence_registries (
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 desk_user_id BIGINT UNSIGNED NOT NULL,
 prefix VARCHAR(24) NOT NULL,
 FOREIGN KEY(desk_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_sequences (
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 registry_year SMALLINT UNSIGNED NOT NULL,
 last_number BIGINT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY(scope_key,registry_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondences (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 sender_scope VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 subject VARCHAR(250) NOT NULL,
 body MEDIUMTEXT NOT NULL,
 letter_kind ENUM('internal','outgoing') NOT NULL DEFAULT 'outgoing',
 composition_mode ENUM('typed','scanned') NOT NULL DEFAULT 'typed',
 priority ENUM('normal','urgent','immediate') NOT NULL DEFAULT 'normal',
 confidentiality ENUM('normal','confidential','secret') NOT NULL DEFAULT 'normal',
 abstract VARCHAR(2000) NOT NULL DEFAULT '',
 paper_circulation TINYINT(1) NOT NULL DEFAULT 0,
 status ENUM('draft','pending','approved','issued','voided') NOT NULL DEFAULT 'draft',
 number VARCHAR(100) NULL,
 revision INT UNSIGNED NOT NULL DEFAULT 1,
 due_at DATE NULL,
 related_id BIGINT UNSIGNED NULL,
 forwarded_from_id BIGINT UNSIGNED NULL,
 issued_at DATETIME NULL,
 issued_by BIGINT UNSIGNED NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_correspondence_number(sender_scope,number),
 KEY idx_correspondence_sender(sender_scope,created_by,status,updated_at),
 FOREIGN KEY(created_by) REFERENCES users(id),
 FOREIGN KEY(issued_by) REFERENCES users(id),
 FOREIGN KEY(related_id) REFERENCES correspondences(id),
 FOREIGN KEY(forwarded_from_id) REFERENCES correspondences(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_recipients (
 correspondence_id BIGINT UNSIGNED NOT NULL,
 recipient_scope VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 recipient_user_id BIGINT UNSIGNED NOT NULL,
 recipient_kind ENUM('to','cc') NOT NULL,
 PRIMARY KEY(correspondence_id,recipient_scope,recipient_user_id),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(recipient_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_mailbox (
 correspondence_id BIGINT UNSIGNED NOT NULL,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 access_kind ENUM('sender','recipient','approver','referral') NOT NULL,
 read_at DATETIME NULL,
 archived_at DATETIME NULL,
 deleted_at DATETIME NULL,
 starred TINYINT(1) NOT NULL DEFAULT 0,
 PRIMARY KEY(correspondence_id,scope_key,user_id),
 KEY idx_correspondence_mailbox(scope_key,user_id,deleted_at,archived_at,read_at),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_approvals (
 correspondence_id BIGINT UNSIGNED NOT NULL,
 revision INT UNSIGNED NOT NULL,
 step_number SMALLINT UNSIGNED NOT NULL,
 approver_id BIGINT UNSIGNED NOT NULL,
 decision ENUM('waiting','approved','rejected') NOT NULL DEFAULT 'waiting',
 decided_at DATETIME NULL,
 reason VARCHAR(1000) NULL,
 PRIMARY KEY(correspondence_id,revision,step_number),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(approver_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 correspondence_id BIGINT UNSIGNED NOT NULL,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 event_type VARCHAR(32) NOT NULL,
 visibility ENUM('shared','internal','personal') NOT NULL,
 detail TEXT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_correspondence_events(correspondence_id,id),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_referrals (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 correspondence_id BIGINT UNSIGNED NOT NULL,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 from_user BIGINT UNSIGNED NOT NULL,
 to_user BIGINT UNSIGNED NOT NULL,
 instruction VARCHAR(1000) NOT NULL,
 due_at DATE NULL,
 completed_at DATETIME NULL,
 result_text VARCHAR(1000) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_correspondence_referral(scope_key,to_user,completed_at,due_at),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(from_user) REFERENCES users(id),
 FOREIGN KEY(to_user) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_versions (
 correspondence_id BIGINT UNSIGNED NOT NULL,
 revision INT UNSIGNED NOT NULL,
 snapshot_json MEDIUMTEXT NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(correspondence_id,revision),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Central reference records, independent of tenant ownership and financial data.
INSERT IGNORE INTO registry_import_state(dataset) VALUES ('vehicles'),('taxi_license'),('operation_license'),('insurance'),('inspection');
CREATE TABLE IF NOT EXISTS registry_reference_records (
 dataset VARCHAR(32) NOT NULL,
 identity_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 national_code CHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 vin VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 chassis VARCHAR(60) CHARACTER SET ascii COLLATE ascii_bin NULL,
 plate VARCHAR(80) NULL,
 vehicle_model VARCHAR(120) NULL,
 document_number VARCHAR(100) NULL,
 issue_date DATE NULL,
 expiry_date DATE NULL,
 expiry_quality ENUM('valid','missing','invalid') NOT NULL DEFAULT 'missing',
 expiry_raw VARCHAR(80) NULL,
 reference_date DATE NOT NULL,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(dataset,identity_key),
 KEY idx_registry_ref_owner(dataset,national_code),
 KEY idx_registry_ref_expiry(dataset,expiry_quality,expiry_date),
 UNIQUE KEY uq_registry_ref_chassis(dataset,chassis),
 UNIQUE KEY uq_registry_ref_vin(dataset,vin)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS registry_reference_changes (
 job_id BIGINT UNSIGNED NOT NULL,
 identity_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 before_data JSON NULL,
 after_data JSON NOT NULL,
 PRIMARY KEY(job_id,identity_key),
 FOREIGN KEY(job_id) REFERENCES registry_import_jobs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Private attachments, bounded size, explicit letter authorization for downloads.
CREATE TABLE IF NOT EXISTS correspondence_attachments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 correspondence_id BIGINT UNSIGNED NOT NULL,
 original_name VARCHAR(255) NOT NULL,
 mime_type VARCHAR(120) NOT NULL,
 byte_size INT UNSIGNED NOT NULL,
 sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 file_data MEDIUMBLOB NOT NULL,
 uploaded_by BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_correspondence_attachment(correspondence_id,sha256),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(uploaded_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS correspondence_attachment_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 template_title VARCHAR(120) NOT NULL,
 original_name VARCHAR(255) NOT NULL,
 mime_type VARCHAR(120) NOT NULL,
 byte_size INT UNSIGNED NOT NULL,
 sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 file_data MEDIUMBLOB NOT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_correspondence_attachment_template_name(scope_key,template_title),
 UNIQUE KEY uq_correspondence_attachment_template_hash(scope_key,sha256),
 KEY idx_correspondence_attachment_template_list(scope_key,created_at,id),
 FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Audited reversal of the most recent import; never reduce the source-date watermark.
CREATE TABLE IF NOT EXISTS registry_import_reversals (
 job_id BIGINT UNSIGNED PRIMARY KEY,
 actor_id BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(1000) NOT NULL,
 reversed_count INT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(job_id) REFERENCES registry_import_jobs(id),
 FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Explicit opt-in reminder rules and one idempotent occurrence per rule/document/expiry.
CREATE TABLE IF NOT EXISTS sms_reminder_rules (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 template_id BIGINT UNSIGNED NOT NULL,
 kind ENUM('taxi_license','operation_license','insurance','inspection') NOT NULL,
 days_before SMALLINT NOT NULL,
 send_time TIME NOT NULL,
 line_filter JSON NOT NULL,
 daily_limit SMALLINT UNSIGNED NOT NULL DEFAULT 100,
 enabled TINYINT(1) NOT NULL DEFAULT 0,
 revision INT UNSIGNED NOT NULL DEFAULT 1,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_sms_reminder_enabled(enabled,company_id,id),
 FOREIGN KEY(company_id) REFERENCES companies(id),
 FOREIGN KEY(actor_id) REFERENCES users(id),
 FOREIGN KEY(template_id) REFERENCES sms_templates(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS sms_reminder_occurrences (
 rule_id BIGINT UNSIGNED NOT NULL,
 identity_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 expiry_date DATE NOT NULL,
 campaign_id BIGINT UNSIGNED NOT NULL,
 send_state ENUM('queued','accepted','unknown','retryable','failed','cancelled') NOT NULL DEFAULT 'queued',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(rule_id,identity_key,expiry_date),
 FOREIGN KEY(rule_id) REFERENCES sms_reminder_rules(id),
 FOREIGN KEY(campaign_id) REFERENCES sms_campaigns(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Organizational metadata and explicit issuance assignment.
CREATE TABLE IF NOT EXISTS organization_units (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 name VARCHAR(150) NOT NULL,
 parent_id BIGINT UNSIGNED NULL,
 manager_id BIGINT UNSIGNED NULL,
 deputy_id BIGINT UNSIGNED NULL,
 UNIQUE KEY uq_org_unit_name(scope_key,name),
 UNIQUE KEY uq_org_unit_scope(id,scope_key),
 FOREIGN KEY(parent_id,scope_key) REFERENCES organization_units(id,scope_key),
 FOREIGN KEY(manager_id) REFERENCES users(id),
 FOREIGN KEY(deputy_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS organization_positions (
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 unit_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(150) NOT NULL,
 PRIMARY KEY(scope_key,user_id),
 KEY idx_org_position_unit(unit_id,scope_key),
 FOREIGN KEY(unit_id,scope_key) REFERENCES organization_units(id,scope_key),
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_issuers (
 correspondence_id BIGINT UNSIGNED NOT NULL,
 revision INT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY(correspondence_id,revision),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS registry_import_queue (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 dataset VARCHAR(32) NOT NULL,
 company_id BIGINT UNSIGNED NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 actor_auth_version BIGINT UNSIGNED NOT NULL,
 request_key CHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 payload LONGTEXT NULL,
 status ENUM('queued','processing','completed','failed','cancelled') NOT NULL DEFAULT 'queued',
 processed_count INT UNSIGNED NOT NULL DEFAULT 0,
 total_count INT UNSIGNED NOT NULL DEFAULT 0,
 job_id BIGINT UNSIGNED NULL,
 error_message VARCHAR(500) NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 started_at DATETIME NULL,
 finished_at DATETIME NULL,
 KEY idx_registry_queue_due(status,id),
 KEY idx_registry_queue_dataset(dataset,status),
 KEY idx_registry_queue_actor(company_id,actor_id,id),
 FOREIGN KEY(company_id) REFERENCES companies(id),
 FOREIGN KEY(actor_id) REFERENCES users(id),
 FOREIGN KEY(job_id) REFERENCES registry_import_jobs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS registry_import_staging (
 stage_token CHAR(48) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 dataset VARCHAR(32) NOT NULL,
 company_id BIGINT UNSIGNED NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 actor_auth_version BIGINT UNSIGNED NOT NULL,
 reference_date DATE NOT NULL,
 file_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 file_extension ENUM('csv','xlsx') NOT NULL,
 header_line INT UNSIGNED NOT NULL,
 source_rows INT UNSIGNED NOT NULL DEFAULT 0,
 header_json MEDIUMTEXT NOT NULL,
 source_file LONGBLOB NULL,
 preview_data LONGTEXT NULL,
 status ENUM('mapping','preview','queued') NOT NULL DEFAULT 'mapping',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 expires_at DATETIME NOT NULL,
 KEY idx_registry_staging_owner(company_id,actor_id,status,expires_at),
 KEY idx_registry_staging_cleanup(status,expires_at),
 FOREIGN KEY(company_id) REFERENCES companies(id),
 FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Versioned rich content separate from searchable plain text.
CREATE TABLE IF NOT EXISTS correspondence_rich_content (
 correspondence_id BIGINT UNSIGNED PRIMARY KEY,
 html MEDIUMTEXT NOT NULL,
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS correspondence_personal_notes (
 correspondence_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 note VARCHAR(2000) NOT NULL DEFAULT '',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(correspondence_id,user_id),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_notifications (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 correspondence_id BIGINT UNSIGNED NOT NULL,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 event_kind VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 event_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 read_at DATETIME NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_correspondence_notice(scope_key,user_id,event_key),
 KEY idx_correspondence_notice_user(scope_key,user_id,read_at,id),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sms_reminder_policy (
 rule_id BIGINT UNSIGNED PRIMARY KEY,
 minimum_gap_days SMALLINT UNSIGNED NOT NULL DEFAULT 1,
 FOREIGN KEY(rule_id) REFERENCES sms_reminder_rules(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Scoped organizational archive, independent of personal mailbox archive/trash.
CREATE TABLE IF NOT EXISTS correspondence_archive_folders (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 name VARCHAR(150) NOT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_archive_folder(scope_key,name),
 UNIQUE KEY uq_archive_folder_scope(id,scope_key),
 FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_archive_entries (
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 correspondence_id BIGINT UNSIGNED NOT NULL,
 folder_id BIGINT UNSIGNED NOT NULL,
 archived_by BIGINT UNSIGNED NOT NULL,
 archived_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(scope_key,correspondence_id),
 KEY idx_correspondence_archive_folder(folder_id,scope_key),
 FOREIGN KEY(folder_id,scope_key) REFERENCES correspondence_archive_folders(id,scope_key),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(archived_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS correspondence_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(120) NOT NULL,
 description VARCHAR(500) NOT NULL DEFAULT '',
 subject VARCHAR(250) NOT NULL,
 body MEDIUMTEXT NOT NULL,
 body_html MEDIUMTEXT NOT NULL,
 abstract VARCHAR(2000) NOT NULL DEFAULT '',
 priority ENUM('normal','urgent','immediate') NOT NULL DEFAULT 'normal',
 confidentiality ENUM('normal','confidential','secret') NOT NULL DEFAULT 'normal',
 paper_circulation TINYINT(1) NOT NULL DEFAULT 0,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_correspondence_template(scope_key,user_id,title),
 KEY idx_correspondence_template_owner(scope_key,user_id,updated_at),
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS correspondence_messages (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 sender_id BIGINT UNSIGNED NOT NULL,
 subject VARCHAR(250) NOT NULL,
 body MEDIUMTEXT NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_correspondence_message_scope(id,scope_key),
 KEY idx_correspondence_message_sender(scope_key,sender_id,created_at),
 FOREIGN KEY(sender_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS correspondence_message_recipients (
 message_id BIGINT UNSIGNED NOT NULL,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 recipient_id BIGINT UNSIGNED NOT NULL,
 read_at DATETIME NULL,
 PRIMARY KEY(message_id,scope_key,recipient_id),
 KEY idx_correspondence_message_inbox(scope_key,recipient_id,read_at,message_id),
 FOREIGN KEY(message_id,scope_key) REFERENCES correspondence_messages(id,scope_key),
 FOREIGN KEY(recipient_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Optional company-approved maximum SMS expenditure; amounts in rial.
CREATE TABLE IF NOT EXISTS company_sms_budget (
 company_id BIGINT UNSIGNED PRIMARY KEY,
 enabled TINYINT(1) NOT NULL DEFAULT 0,
 segment_ceiling_rial INT UNSIGNED NOT NULL,
 daily_ceiling_rial BIGINT UNSIGNED NOT NULL,
 updated_by BIGINT UNSIGNED NOT NULL,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY(company_id) REFERENCES companies(id),
 FOREIGN KEY(updated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS extension_login_challenges (
 challenge_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 difficulty TINYINT UNSIGNED NOT NULL DEFAULT 18,
 ip_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 expires_at DATETIME NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_extension_challenge_expiry (expires_at),
 KEY idx_extension_challenge_ip_created (ip_key,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS extension_access_tokens (
 token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 company_id BIGINT UNSIGNED NOT NULL,
 auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 expires_at DATETIME NOT NULL,
 revoked_at DATETIME NULL,
 last_used_at DATETIME NULL,
 lookup_window_at DATETIME NULL,
 lookup_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 KEY idx_extension_token_actor (company_id,user_id,expires_at),
 CONSTRAINT fk_extension_token_user FOREIGN KEY (user_id) REFERENCES users(id),
 CONSTRAINT fk_extension_token_company FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Apply before deploying the security/auth release. Does not read or modify password hashes.
CREATE TABLE IF NOT EXISTS auth_web_sessions (
 session_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 auth_version BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 last_seen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 expires_at DATETIME NOT NULL,
 revoked_at DATETIME NULL,
 KEY idx_auth_web_user (user_id,auth_version,expires_at),
 KEY idx_auth_web_expiry (expires_at),
 CONSTRAINT fk_auth_web_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Queue schema for fresh installs (migration 062).
-- 062: Branch-scoped appointments and public display/pager events.
-- Apply after the existing migrations through 061.
CREATE TABLE IF NOT EXISTS appointment_branch_settings (
 company_id BIGINT UNSIGNED NOT NULL,
 branch_id BIGINT UNSIGNED NOT NULL,
 public_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 pager_device_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 pager_seen_at TIMESTAMP NULL DEFAULT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(company_id,branch_id), UNIQUE KEY uq_appointment_public_token(public_token),
 CONSTRAINT fk_appt_settings_branch FOREIGN KEY(branch_id,company_id) REFERENCES branches(id,company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS appointment_services (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 company_id BIGINT UNSIGNED NOT NULL, branch_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(120) NOT NULL, queue_code VARCHAR(6) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 is_active TINYINT(1) NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id), UNIQUE KEY uq_appt_service_id_scope(id,company_id,branch_id),
 UNIQUE KEY uq_appt_service_code(company_id,branch_id,queue_code),
 CONSTRAINT fk_appt_service_branch FOREIGN KEY(branch_id,company_id) REFERENCES branches(id,company_id),
 CONSTRAINT fk_appt_service_actor FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS appointment_counters (
 company_id BIGINT UNSIGNED NOT NULL, branch_id BIGINT UNSIGNED NOT NULL,
 service_id BIGINT UNSIGNED NOT NULL, queue_date DATE NOT NULL, last_number INT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY(company_id,branch_id,service_id,queue_date),
 CONSTRAINT fk_appt_counter_service FOREIGN KEY(service_id,company_id,branch_id) REFERENCES appointment_services(id,company_id,branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS appointment_issue_limits (
 company_id BIGINT UNSIGNED NOT NULL, branch_id BIGINT UNSIGNED NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 window_started_at DATETIME NOT NULL, request_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY(company_id,branch_id,actor_id),
 CONSTRAINT fk_appt_limit_branch FOREIGN KEY(branch_id,company_id) REFERENCES branches(id,company_id),
 CONSTRAINT fk_appt_limit_actor FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS appointments (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, company_id BIGINT UNSIGNED NOT NULL,
 branch_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NOT NULL,
 queue_date DATE NOT NULL, queue_number VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 status ENUM('waiting','called','serving','completed','no_show','cancelled') NOT NULL DEFAULT 'waiting',
 booth VARCHAR(40) NULL, created_by BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, called_at TIMESTAMP NULL,
 serving_at TIMESTAMP NULL, completed_at TIMESTAMP NULL,
 PRIMARY KEY(id), UNIQUE KEY uq_appointment_number(company_id,branch_id,service_id,queue_date,queue_number),
 UNIQUE KEY uq_appointment_id_scope(id,company_id,branch_id),
 KEY idx_appointment_queue(company_id,branch_id,queue_date,status,id),
 CONSTRAINT fk_appt_service FOREIGN KEY(service_id,company_id,branch_id) REFERENCES appointment_services(id,company_id,branch_id),
 CONSTRAINT fk_appt_creator FOREIGN KEY(created_by) REFERENCES users(id),
 CONSTRAINT fk_appt_branch FOREIGN KEY(branch_id,company_id) REFERENCES branches(id,company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS appointment_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, company_id BIGINT UNSIGNED NOT NULL,
 branch_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL, from_status VARCHAR(16) NULL, to_status VARCHAR(16) NOT NULL,
 booth VARCHAR(40) NULL, reason VARCHAR(300) NOT NULL DEFAULT '',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id), KEY idx_appt_event_history(company_id,branch_id,appointment_id,id),
 CONSTRAINT fk_appt_event_record FOREIGN KEY(appointment_id,company_id,branch_id) REFERENCES appointments(id,company_id,branch_id),
 CONSTRAINT fk_appt_event_actor FOREIGN KEY(actor_id) REFERENCES users(id),
 CONSTRAINT fk_appt_event_branch FOREIGN KEY(branch_id,company_id) REFERENCES branches(id,company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS appointment_call_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, company_id BIGINT UNSIGNED NOT NULL,
 branch_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NOT NULL,
 queue_number VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, booth VARCHAR(40) NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id), KEY idx_appt_calls_public(company_id,branch_id,id),
 CONSTRAINT fk_appt_call_record FOREIGN KEY(appointment_id,company_id,branch_id) REFERENCES appointments(id,company_id,branch_id),
 CONSTRAINT fk_appt_call_branch FOREIGN KEY(branch_id,company_id) REFERENCES branches(id,company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Appointment display upgrade 065
-- 065: Branch-scoped public queue display and pager layout preferences.
ALTER TABLE appointment_branch_settings
 ADD COLUMN display_title VARCHAR(120) NOT NULL DEFAULT '' AFTER pager_seen_at,
 ADD COLUMN display_theme VARCHAR(8) NOT NULL DEFAULT 'dark' AFTER display_title,
 ADD COLUMN display_columns TINYINT UNSIGNED NOT NULL DEFAULT 3 AFTER display_theme,
 ADD COLUMN display_show_service TINYINT(1) NOT NULL DEFAULT 1 AFTER display_columns,
 ADD COLUMN display_show_booth TINYINT(1) NOT NULL DEFAULT 1 AFTER display_show_service;

-- 066: Negin inbound SMS booking, idempotent provider cursors and response audit.
ALTER TABLE appointment_services
 ADD COLUMN sms_code VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER queue_code,
 ADD COLUMN sms_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER sms_code,
 ADD COLUMN slot_minutes TINYINT UNSIGNED NOT NULL DEFAULT 10 AFTER sms_enabled,
 ADD UNIQUE KEY uq_appointment_sms_code(company_id,sms_code);

CREATE TABLE IF NOT EXISTS appointment_sms_cursors (
 company_id BIGINT UNSIGNED NOT NULL,
 provider_account_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 line_number VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 last_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 last_polled_at DATETIME NULL,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(company_id),
 UNIQUE KEY uq_appointment_sms_cursor_account_line(provider_account_hash,line_number),
 CONSTRAINT fk_appointment_sms_cursor_company FOREIGN KEY(company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS appointment_sms_inbox (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 provider_account_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 provider_message_id BIGINT UNSIGNED NOT NULL,
 company_id BIGINT UNSIGNED NOT NULL,
 branch_id BIGINT UNSIGNED NULL,
 appointment_id BIGINT UNSIGNED NULL,
 sender_mobile VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 line_number VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 message_text VARCHAR(2000) NOT NULL,
 received_at DATETIME NOT NULL,
 processing_status ENUM('received','booked','invalid_code','rejected','error') NOT NULL DEFAULT 'received',
 response_text VARCHAR(500) NULL,
 response_status ENUM('pending','sent','failed','unknown') NULL,
 response_provider_id VARCHAR(40) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 processed_at DATETIME NULL,
 PRIMARY KEY(id),
 UNIQUE KEY uq_appointment_sms_provider_message(provider_account_hash,provider_message_id),
 KEY idx_appointment_sms_company_status(company_id,response_status,created_at),
 KEY idx_appointment_sms_appointment(company_id,branch_id,appointment_id),
 CONSTRAINT fk_appointment_sms_company FOREIGN KEY(company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Apply once after 066. No customer financial record or historical amount changes.
CREATE TABLE IF NOT EXISTS appointment_visitors (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL, branch_id BIGINT UNSIGNED NOT NULL,
 driver_type ENUM('visitor','taxi','freight') NOT NULL DEFAULT 'visitor',
 national_code VARCHAR(10) NULL, first_name VARCHAR(100) NOT NULL, last_name VARCHAR(100) NOT NULL DEFAULT '',
 mobile VARCHAR(11) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_appt_visitor_scope(id,company_id,branch_id),
 UNIQUE KEY uq_appt_visitor_code(company_id,branch_id,driver_type,national_code),
 KEY idx_appt_visitor_phone(company_id,branch_id,mobile),
 CONSTRAINT fk_appt_visitor_branch FOREIGN KEY(branch_id,company_id) REFERENCES branches(id,company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @appt065_sql=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='appointments' AND COLUMN_NAME='serving_by'),'SELECT 1','ALTER TABLE appointments
 ADD COLUMN queue_sequence INT UNSIGNED NULL,
 ADD COLUMN visitor_id BIGINT UNSIGNED NULL,
 ADD COLUMN source ENUM(''manual'',''sms'') NOT NULL DEFAULT ''manual'',
 ADD COLUMN serving_by BIGINT UNSIGNED NULL,
 ADD CONSTRAINT fk_appt_visitor FOREIGN KEY(visitor_id,company_id,branch_id) REFERENCES appointment_visitors(id,company_id,branch_id),
 ADD CONSTRAINT fk_appt_serving_user FOREIGN KEY(serving_by) REFERENCES users(id),
 ADD KEY idx_appt_serving_report(company_id,branch_id,serving_by,queue_date),
 ADD UNIQUE KEY uq_appt_branch_sequence(company_id,branch_id,queue_date,queue_sequence)');
PREPARE appt065_stmt FROM @appt065_sql;
EXECUTE appt065_stmt;
DEALLOCATE PREPARE appt065_stmt;
SET @appt065_sql=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='appointment_branch_settings' AND COLUMN_NAME='audio_mode'),'SELECT 1','ALTER TABLE appointment_branch_settings
 ADD COLUMN display_message VARCHAR(240) NOT NULL DEFAULT ''لطفاً پس از فراخوان به باجه مراجعه کنید.'',
 ADD COLUMN display_count TINYINT UNSIGNED NOT NULL DEFAULT 6,
 ADD COLUMN audio_mode ENUM(''recorded'',''speech'') NOT NULL DEFAULT ''recorded''');
PREPARE appt065_stmt FROM @appt065_sql;
EXECUTE appt065_stmt;
DEALLOCATE PREPARE appt065_stmt;
SET @appt065_sql=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_branch_assignments' AND COLUMN_NAME='appointment_booth'),'SELECT 1','ALTER TABLE user_branch_assignments ADD COLUMN appointment_booth VARCHAR(40) NULL');
PREPARE appt065_stmt FROM @appt065_sql;
EXECUTE appt065_stmt;
DEALLOCATE PREPARE appt065_stmt;
CREATE TABLE IF NOT EXISTS appointment_action_requests (
 company_id BIGINT UNSIGNED NOT NULL, branch_id BIGINT UNSIGNED NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(company_id,branch_id,actor_id,request_key),
 CONSTRAINT fk_appt_request_branch FOREIGN KEY(branch_id,company_id) REFERENCES branches(id,company_id),
 CONSTRAINT fk_appt_request_actor FOREIGN KEY(actor_id) REFERENCES users(id),
 CONSTRAINT fk_appt_request_record FOREIGN KEY(appointment_id,company_id,branch_id) REFERENCES appointments(id,company_id,branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS sms_inbox_messages (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL,
 provider VARCHAR(20) CHARACTER SET ascii NOT NULL DEFAULT 'negin',
 provider_message_id VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 sender VARCHAR(11) NOT NULL, recipient VARCHAR(24) NOT NULL, message_text VARCHAR(1600) NOT NULL,
 received_at VARCHAR(50) NOT NULL DEFAULT '', imported_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 branch_id BIGINT UNSIGNED NULL, appointment_id BIGINT UNSIGNED NULL,
 status ENUM('pending','issued','invalid','unmatched','review') NOT NULL DEFAULT 'pending',
 status_reason VARCHAR(240) NOT NULL DEFAULT '', processed_at TIMESTAMP NULL,
 UNIQUE KEY uq_sms_inbox_provider(company_id,provider,provider_message_id),
 KEY idx_sms_inbox_status(company_id,status,id),
 CONSTRAINT fk_sms_inbox_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_sms_inbox_branch FOREIGN KEY(branch_id,company_id) REFERENCES branches(id,company_id),
 CONSTRAINT fk_sms_inbox_appointment FOREIGN KEY(appointment_id,company_id,branch_id) REFERENCES appointments(id,company_id,branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS appointment_sms_routes (
 company_id BIGINT UNSIGNED NOT NULL, branch_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NOT NULL,
 sms_code VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1,
 PRIMARY KEY(company_id,sms_code), UNIQUE KEY uq_appt_sms_service(company_id,branch_id,service_id),
 CONSTRAINT fk_appt_sms_service FOREIGN KEY(service_id,company_id,branch_id) REFERENCES appointment_services(id,company_id,branch_id),
 CONSTRAINT fk_appt_sms_actor FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE appointment_branch_settings MODIFY COLUMN display_theme ENUM('dark','blue','light','teal','navy') NOT NULL DEFAULT 'dark';
INSERT IGNORE INTO appointment_sms_routes(company_id,branch_id,service_id,sms_code,actor_id,is_active) SELECT company_id,branch_id,id,sms_code,created_by,is_active FROM appointment_services WHERE sms_enabled=1 AND sms_code IS NOT NULL;
INSERT IGNORE INTO sms_inbox_messages(company_id,provider_message_id,sender,recipient,message_text,received_at,branch_id,appointment_id,status,status_reason,processed_at) SELECT company_id,CAST(provider_message_id AS CHAR),LEFT(sender_mobile,11),LEFT(line_number,24),LEFT(message_text,1600),CAST(received_at AS CHAR),branch_id,appointment_id,IF(processing_status='booked','issued','review'),'انتقال از صندوق قبلی؛ بازبینی بدون ارسال مجدد',processed_at FROM appointment_sms_inbox;

-- 068: Explicit per-branch opt-in for visitor names on the public display.
SET @appt068_sql=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='appointment_branch_settings' AND COLUMN_NAME='display_show_person'),'SELECT 1','ALTER TABLE appointment_branch_settings ADD COLUMN display_show_person TINYINT(1) NOT NULL DEFAULT 0');
PREPARE appt068_stmt FROM @appt068_sql;
EXECUTE appt068_stmt;
DEALLOCATE PREPARE appt068_stmt;
