-- 062: Branch-scoped appointments and public display/pager events.
-- Apply after the existing numbered migrations through 061.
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
