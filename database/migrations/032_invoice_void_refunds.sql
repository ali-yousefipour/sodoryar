-- 032: independent, confirmed refunds linked to original invoice receipts.
-- Requires 016, 018, 024. Never infer a refund for an existing voided invoice.
SET @ddl=IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='invoice_payments' AND INDEX_NAME='uq_invoice_receipt_identity')=0,'ALTER TABLE invoice_payments ADD UNIQUE KEY uq_invoice_receipt_identity(id,company_id,invoice_id)','SELECT 1');
PREPARE refund_stmt FROM @ddl; EXECUTE refund_stmt; DEALLOCATE PREPARE refund_stmt;
CREATE TABLE IF NOT EXISTS invoice_void_refunds (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL,
 invoice_id BIGINT UNSIGNED NOT NULL,
 payment_id BIGINT UNSIGNED NOT NULL,
 branch_id BIGINT UNSIGNED NOT NULL,
 amount DECIMAL(20,0) NOT NULL,
 method ENUM('cash','pos') NOT NULL,
 terminal_id BIGINT UNSIGNED NULL,
 cash_shift_id BIGINT UNSIGNED NULL,
 cash_adjustment_id BIGINT UNSIGNED NULL,
 reference VARCHAR(120) NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 refunded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_invoice_refund_payment(company_id,payment_id),
 UNIQUE KEY uq_invoice_refund_adjustment(cash_adjustment_id),
 UNIQUE KEY uq_invoice_refund_pos_reference(company_id,terminal_id,reference),
 INDEX idx_invoice_refund_invoice(company_id,invoice_id),
 INDEX idx_invoice_refund_date(company_id,refunded_at),
 FOREIGN KEY(payment_id,company_id,invoice_id) REFERENCES invoice_payments(id,company_id,invoice_id),
 FOREIGN KEY(invoice_id,company_id) REFERENCES invoices(id,company_id),
 FOREIGN KEY(cash_shift_id,company_id) REFERENCES cash_shifts(id,company_id),
 FOREIGN KEY(cash_adjustment_id) REFERENCES cash_shift_adjustments(id),
 FOREIGN KEY(terminal_id) REFERENCES pos_settings(id),
 FOREIGN KEY(branch_id) REFERENCES branches(id),
 FOREIGN KEY(actor_id,company_id) REFERENCES users(id,company_id),
 CHECK(amount>0),
 CHECK((method='cash' AND cash_shift_id IS NOT NULL AND cash_adjustment_id IS NOT NULL AND terminal_id IS NULL)
    OR (method='pos' AND terminal_id IS NOT NULL AND cash_shift_id IS NULL AND cash_adjustment_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
