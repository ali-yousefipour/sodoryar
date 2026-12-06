-- 036: immutable supporting evidence for audited invoice corrections.
-- Binary evidence is kept inside the tenant-scoped database, outside HTTP document roots.
CREATE TABLE IF NOT EXISTS invoice_revision_evidence (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL,
 invoice_id BIGINT UNSIGNED NOT NULL,
 revision_id BIGINT UNSIGNED NOT NULL,
 uploaded_by BIGINT UNSIGNED NOT NULL,
 file_name VARCHAR(180) NOT NULL,
 mime_type VARCHAR(60) NOT NULL,
 content_sha256 CHAR(64) NOT NULL,
 file_size INT UNSIGNED NOT NULL,
 file_bytes MEDIUMBLOB NOT NULL,
 uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_invoice_revision_evidence (company_id,revision_id),
 INDEX idx_invoice_revision_evidence_invoice(company_id,invoice_id),
 CONSTRAINT fk_invoice_revision_evidence_revision FOREIGN KEY (revision_id) REFERENCES invoice_revisions(id),
 CONSTRAINT fk_invoice_revision_evidence_invoice FOREIGN KEY (invoice_id,company_id) REFERENCES invoices(id,company_id),
 CONSTRAINT fk_invoice_revision_evidence_user FOREIGN KEY (uploaded_by,company_id) REFERENCES users(id,company_id),
 CHECK (file_size>0 AND file_size<=5242880),
 CHECK (mime_type IN ('application/pdf','image/jpeg','image/png'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
