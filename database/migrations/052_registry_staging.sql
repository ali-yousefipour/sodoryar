-- Durable, bounded registry upload staging and truthful import progress.
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'registry_import_jobs' AND COLUMN_NAME = 'duplicate_count'), 'SELECT 1', 'ALTER TABLE registry_import_jobs ADD COLUMN duplicate_count INT UNSIGNED NOT NULL DEFAULT 0');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;
SET @sodoryar_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'registry_import_queue' AND COLUMN_NAME = 'total_count'), 'SELECT 1', 'ALTER TABLE registry_import_queue ADD COLUMN total_count INT UNSIGNED NOT NULL DEFAULT 0');
PREPARE sodoryar_migration FROM @sodoryar_ddl;
EXECUTE sodoryar_migration;
DEALLOCATE PREPARE sodoryar_migration;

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
 source_file MEDIUMBLOB NULL,
 preview_data MEDIUMTEXT NULL,
 status ENUM('mapping','preview','queued') NOT NULL DEFAULT 'mapping',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 expires_at DATETIME NOT NULL,
 KEY idx_registry_staging_owner(company_id,actor_id,status,expires_at),
 KEY idx_registry_staging_cleanup(status,expires_at),
 FOREIGN KEY(company_id) REFERENCES companies(id),
 FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
