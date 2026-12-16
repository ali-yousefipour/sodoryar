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
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(rule_id,identity_key,expiry_date),
 FOREIGN KEY(rule_id) REFERENCES sms_reminder_rules(id),
 FOREIGN KEY(campaign_id) REFERENCES sms_campaigns(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
