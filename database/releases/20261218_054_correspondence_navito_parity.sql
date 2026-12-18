-- Sodoryar office automation parity migration 054. Additive and rerunnable.
-- Apply only after confirming the target is Sodoryar and migrations 038–053 are installed.

-- Navito-inspired correspondence composition, personal templates and scoped messages.
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'correspondences' AND COLUMN_NAME = 'letter_kind'), 'SELECT 1', 'ALTER TABLE correspondences ADD COLUMN letter_kind ENUM(''internal'',''outgoing'') NOT NULL DEFAULT ''outgoing'' AFTER body');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'correspondences' AND COLUMN_NAME = 'composition_mode'), 'SELECT 1', 'ALTER TABLE correspondences ADD COLUMN composition_mode ENUM(''typed'',''scanned'') NOT NULL DEFAULT ''typed'' AFTER letter_kind');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;

CREATE TABLE IF NOT EXISTS correspondence_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(120) NOT NULL,
 description VARCHAR(500) NOT NULL DEFAULT '',
 subject VARCHAR(250) NOT NULL,
 body MEDIUMTEXT NOT NULL,
 body_html MEDIUMTEXT NOT NULL,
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
