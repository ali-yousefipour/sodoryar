-- Typed letter metadata, guarded forwards, template metadata, and author-private notes.
ALTER TABLE correspondences
 MODIFY COLUMN priority ENUM('normal','urgent','immediate') NOT NULL DEFAULT 'normal',
 MODIFY COLUMN confidentiality ENUM('normal','confidential','secret') NOT NULL DEFAULT 'normal';

SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'correspondences' AND COLUMN_NAME = 'abstract'), 'SELECT 1', 'ALTER TABLE correspondences ADD COLUMN abstract VARCHAR(2000) NOT NULL DEFAULT '''' AFTER body');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'correspondences' AND COLUMN_NAME = 'forwarded_from_id'), 'SELECT 1', 'ALTER TABLE correspondences ADD COLUMN forwarded_from_id BIGINT UNSIGNED NULL AFTER related_id');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'correspondences' AND COLUMN_NAME = 'forwarded_from_id' AND REFERENCED_TABLE_NAME = 'correspondences'), 'SELECT 1', 'ALTER TABLE correspondences ADD CONSTRAINT fk_correspondence_forwarded_from FOREIGN KEY(forwarded_from_id) REFERENCES correspondences(id)');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'correspondences' AND COLUMN_NAME = 'paper_circulation'), 'SELECT 1', 'ALTER TABLE correspondences ADD COLUMN paper_circulation TINYINT(1) NOT NULL DEFAULT 0 AFTER confidentiality');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'correspondence_templates' AND COLUMN_NAME = 'abstract'), 'SELECT 1', 'ALTER TABLE correspondence_templates ADD COLUMN abstract VARCHAR(2000) NOT NULL DEFAULT '''' AFTER body_html');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'correspondence_templates' AND COLUMN_NAME = 'priority'), 'SELECT 1', 'ALTER TABLE correspondence_templates ADD COLUMN priority ENUM(''normal'',''urgent'',''immediate'') NOT NULL DEFAULT ''normal'' AFTER abstract');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'correspondence_templates' AND COLUMN_NAME = 'confidentiality'), 'SELECT 1', 'ALTER TABLE correspondence_templates ADD COLUMN confidentiality ENUM(''normal'',''confidential'',''secret'') NOT NULL DEFAULT ''normal'' AFTER priority');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'correspondence_templates' AND COLUMN_NAME = 'paper_circulation'), 'SELECT 1', 'ALTER TABLE correspondence_templates ADD COLUMN paper_circulation TINYINT(1) NOT NULL DEFAULT 0 AFTER confidentiality');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;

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
