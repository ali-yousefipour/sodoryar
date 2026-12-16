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
