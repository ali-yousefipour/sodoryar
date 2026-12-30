-- Freight records, tariffs and invoices are separated from taxi workflows.
ALTER TABLE customers ADD COLUMN driver_type ENUM('taxi','freight') NOT NULL DEFAULT 'taxi' AFTER national_code,
 ADD INDEX idx_customer_type(company_id,driver_type,id);
ALTER TABLE services ADD COLUMN driver_type ENUM('taxi','freight') NOT NULL DEFAULT 'taxi' AFTER company_id,
 ADD INDEX idx_service_type(company_id,branch_id,driver_type,is_active,id);
ALTER TABLE invoices ADD COLUMN driver_type ENUM('taxi','freight') NOT NULL DEFAULT 'taxi' AFTER customer_id,
 ADD INDEX idx_invoice_type_date(company_id,driver_type,invoice_date,id);
ALTER TABLE commissions ADD COLUMN driver_type ENUM('taxi','freight') NOT NULL DEFAULT 'taxi' AFTER user_id,
 ADD INDEX idx_comm_type_period(company_id,driver_type,user_id,period_type,period_key);

CREATE TABLE freight_registry_import_jobs (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 dataset ENUM('activity_license','occupation_license','company_license','time_location') NOT NULL,
 file_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 processed_count INT UNSIGNED NOT NULL,
 duplicate_count INT UNSIGNED NOT NULL DEFAULT 0,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_freight_import_file(company_id,dataset,file_hash),
 UNIQUE KEY uq_freight_import_tenant_id(company_id,id),
 KEY idx_freight_import_history(company_id,dataset,id),
 CONSTRAINT fk_freight_import_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_freight_import_actor FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE freight_registry_records (
 company_id BIGINT UNSIGNED NOT NULL,
 dataset ENUM('activity_license','occupation_license','company_license','time_location') NOT NULL,
 source_record_id VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 record_json JSON NOT NULL,
 reference_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 import_job_id BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY(company_id,dataset,source_record_id),
 KEY idx_freight_registry_dataset(company_id,dataset,import_job_id),
 CONSTRAINT fk_freight_registry_company FOREIGN KEY(company_id) REFERENCES companies(id),
 CONSTRAINT fk_freight_registry_job FOREIGN KEY(company_id,import_job_id) REFERENCES freight_registry_import_jobs(company_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
