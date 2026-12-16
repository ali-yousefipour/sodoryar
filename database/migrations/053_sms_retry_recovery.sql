-- Track SMS submissions that are safe to retry and reminder occurrences that remain pending.
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sms_queue' AND COLUMN_NAME = 'failure_stage'), 'SELECT 1', 'ALTER TABLE sms_queue ADD COLUMN failure_stage ENUM(''preflight'',''provider_rejected'') NULL');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sms_queue' AND COLUMN_NAME = 'send_attempted_at'), 'SELECT 1', 'ALTER TABLE sms_queue ADD COLUMN send_attempted_at DATETIME NULL');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;
-- Guard index creation on both MySQL and MariaDB.
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sms_queue' AND INDEX_NAME = 'idx_sms_queue_attempted'), 'SELECT 1', 'CREATE INDEX idx_sms_queue_attempted ON sms_queue(company_id,send_attempted_at,status,segments)');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sms_reminder_occurrences' AND COLUMN_NAME = 'send_state'), 'SELECT 1', 'ALTER TABLE sms_reminder_occurrences ADD COLUMN send_state ENUM(''queued'',''accepted'',''unknown'',''retryable'',''failed'',''cancelled'') NOT NULL DEFAULT ''queued''');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;
