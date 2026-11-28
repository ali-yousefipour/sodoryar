-- 033: preserve both financial document snapshots when an open-period invoice is corrected.
CREATE TABLE IF NOT EXISTS invoice_revisions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL,
 invoice_id BIGINT UNSIGNED NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 request_key CHAR(64) NOT NULL,
 request_hash CHAR(64) NOT NULL,
 before_total DECIMAL(20,0) NOT NULL,
 after_total DECIMAL(20,0) NOT NULL,
 before_date DATE NOT NULL,
 after_date DATE NOT NULL,
 before_items JSON NOT NULL,
 after_items JSON NOT NULL,
 reason VARCHAR(500) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_invoice_revision_request(company_id,request_key),
 INDEX idx_invoice_revision_document(company_id,invoice_id,id),
 FOREIGN KEY(invoice_id,company_id) REFERENCES invoices(id,company_id),
 FOREIGN KEY(actor_id,company_id) REFERENCES users(id,company_id),
 CHECK(before_total>=0 AND after_total>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
