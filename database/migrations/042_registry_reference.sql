-- Central reference records, independent of tenant ownership and financial data.
INSERT IGNORE INTO registry_import_state(dataset) VALUES ('vehicles'),('taxi_license'),('operation_license'),('insurance'),('inspection');
CREATE TABLE IF NOT EXISTS registry_reference_records (
 dataset VARCHAR(32) NOT NULL,
 identity_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 national_code CHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 vin VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 chassis VARCHAR(60) CHARACTER SET ascii COLLATE ascii_bin NULL,
 plate VARCHAR(80) NULL,
 vehicle_model VARCHAR(120) NULL,
 document_number VARCHAR(100) NULL,
 issue_date DATE NULL,
 expiry_date DATE NULL,
 expiry_quality ENUM('valid','missing','invalid') NOT NULL DEFAULT 'missing',
 expiry_raw VARCHAR(80) NULL,
 reference_date DATE NOT NULL,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(dataset,identity_key),
 KEY idx_registry_ref_owner(dataset,national_code),
 KEY idx_registry_ref_expiry(dataset,expiry_quality,expiry_date),
 UNIQUE KEY uq_registry_ref_chassis(dataset,chassis),
 UNIQUE KEY uq_registry_ref_vin(dataset,vin)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS registry_reference_changes (
 job_id BIGINT UNSIGNED NOT NULL,
 identity_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 before_data JSON NULL,
 after_data JSON NOT NULL,
 PRIMARY KEY(job_id,identity_key),
 FOREIGN KEY(job_id) REFERENCES registry_import_jobs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
