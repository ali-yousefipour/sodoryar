-- 035: multiple actual refunds per receipt and idempotent credit refunds.
-- Apply after 032, 033 and 034. Existing refunds remain unchanged.
SET @ddl=IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='invoice_void_refunds' AND INDEX_NAME='idx_invoice_refund_payment')=0,'ALTER TABLE invoice_void_refunds ADD KEY idx_invoice_refund_payment(company_id,payment_id)','SELECT 1');
PREPARE credit_stmt FROM @ddl; EXECUTE credit_stmt; DEALLOCATE PREPARE credit_stmt;
SET @ddl=IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='invoice_void_refunds' AND INDEX_NAME='uq_invoice_refund_payment')>0,'ALTER TABLE invoice_void_refunds DROP INDEX uq_invoice_refund_payment','SELECT 1');
PREPARE credit_stmt FROM @ddl; EXECUTE credit_stmt; DEALLOCATE PREPARE credit_stmt;
SET @ddl=IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='invoice_void_refunds' AND COLUMN_NAME='request_key')=0,'ALTER TABLE invoice_void_refunds ADD COLUMN request_key CHAR(64) NULL, ADD COLUMN request_hash CHAR(64) NULL, ADD COLUMN reason VARCHAR(500) NULL, ADD UNIQUE KEY uq_invoice_refund_request(company_id,request_key)','SELECT 1');
PREPARE credit_stmt FROM @ddl; EXECUTE credit_stmt; DEALLOCATE PREPARE credit_stmt;
