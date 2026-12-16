-- Shared reference import history. Does not alter tenant customers or financial records.
CREATE TABLE IF NOT EXISTS registry_import_state (
 dataset VARCHAR(32) PRIMARY KEY,
 reference_date DATE NULL,
 last_job_id BIGINT UNSIGNED NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO registry_import_state(dataset) VALUES ('drivers');
CREATE TABLE IF NOT EXISTS registry_import_jobs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 dataset VARCHAR(32) NOT NULL,
 company_id BIGINT UNSIGNED NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 reference_date DATE NOT NULL,
 file_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 content_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 processed INT UNSIGNED NOT NULL,
 inserted_count INT UNSIGNED NOT NULL,
 updated_count INT UNSIGNED NOT NULL,
 unchanged_count INT UNSIGNED NOT NULL,
 invalid_count INT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_registry_content(dataset,content_hash),
 KEY idx_registry_file(dataset,file_hash),
 KEY idx_registry_time(dataset,created_at),
 CONSTRAINT fk_registry_import_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_registry_import_actor FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS registry_import_changes (
 job_id BIGINT UNSIGNED NOT NULL,
 national_code CHAR(10) NOT NULL,
 before_data JSON NULL,
 after_data JSON NOT NULL,
 PRIMARY KEY(job_id,national_code),
 CONSTRAINT fk_registry_import_change_job FOREIGN KEY(job_id) REFERENCES registry_import_jobs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
