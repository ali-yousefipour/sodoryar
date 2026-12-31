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
