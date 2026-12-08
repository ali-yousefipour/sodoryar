-- 037: only explicit operator consent can turn an overpayment into customer credit.
-- Existing excess payments are intentionally NOT backfilled as approved.
CREATE TABLE IF NOT EXISTS invoice_credit_approvals (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL,
 invoice_id BIGINT UNSIGNED NOT NULL,
 approved_amount DECIMAL(20,0) NOT NULL,
 approved_by BIGINT UNSIGNED NOT NULL,
 approved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 reason VARCHAR(500) NOT NULL,
 UNIQUE KEY uq_invoice_credit_approval (company_id,invoice_id),
 KEY idx_invoice_credit_actor (company_id,approved_by),
 CONSTRAINT fk_invoice_credit_invoice FOREIGN KEY (invoice_id,company_id) REFERENCES invoices(id,company_id),
 CONSTRAINT fk_invoice_credit_actor FOREIGN KEY (approved_by,company_id) REFERENCES users(id,company_id),
 CHECK (approved_amount>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
