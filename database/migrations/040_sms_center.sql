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
 UNIQUE KEY uq_sms_campaign_mobile(campaign_id,mobile),
 KEY idx_sms_queue_due(status,scheduled_at,company_id),
 KEY idx_sms_company_status(company_id,status,scheduled_at),
 KEY idx_sms_company_started(company_id,started_at),
 KEY idx_sms_company_mobile(company_id,mobile,status,campaign_id),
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
