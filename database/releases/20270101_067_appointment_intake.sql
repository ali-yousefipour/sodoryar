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
