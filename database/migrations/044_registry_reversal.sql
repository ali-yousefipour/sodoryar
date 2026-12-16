-- Audited reversal of the most recent import; never reduce the source-date watermark.
CREATE TABLE IF NOT EXISTS registry_import_reversals (
 job_id BIGINT UNSIGNED PRIMARY KEY,
 actor_id BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(1000) NOT NULL,
 reversed_count INT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(job_id) REFERENCES registry_import_jobs(id),
 FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
