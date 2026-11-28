-- 034: independently recorded bank statements and exact partial/multi-receipt reconciliation.
-- Do not backfill historical POS destinations: the current account is not proof of an old destination.
CREATE TABLE IF NOT EXISTS invoice_payment_bank_snapshot (
 company_id BIGINT UNSIGNED NOT NULL,
 payment_id BIGINT UNSIGNED NOT NULL,
 invoice_id BIGINT UNSIGNED NOT NULL,
 account_id BIGINT UNSIGNED NOT NULL,
 terminal_number VARCHAR(64) NOT NULL,
 source ENUM('posting','manual_evidence') NOT NULL,
 evidence VARCHAR(500) NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(company_id,payment_id),
 INDEX idx_payment_bank_account(company_id,account_id),
 FOREIGN KEY(payment_id,company_id,invoice_id) REFERENCES invoice_payments(id,company_id,invoice_id),
 FOREIGN KEY(account_id,company_id) REFERENCES company_bank_accounts(id,company_id),
 FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS bank_statement_entries (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL,
 account_id BIGINT UNSIGNED NOT NULL,
 entry_date DATE NOT NULL,
 direction ENUM('credit','debit') NOT NULL,
 amount DECIMAL(20,0) NOT NULL,
 reference VARCHAR(120) NOT NULL,
 description VARCHAR(500) NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_bank_statement_reference(company_id,account_id,entry_date,direction,reference),
 UNIQUE KEY uq_bank_statement_identity(id,company_id,account_id),
 INDEX idx_bank_statement_date(company_id,account_id,entry_date),
 FOREIGN KEY(account_id,company_id) REFERENCES company_bank_accounts(id,company_id),
 FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(amount>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS bank_reconciliation_links (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 company_id BIGINT UNSIGNED NOT NULL,
 account_id BIGINT UNSIGNED NOT NULL,
 statement_id BIGINT UNSIGNED NOT NULL,
 event_type ENUM('invoice_pos','invoice_refund','expense_payment','expense_settlement','expense_return') NOT NULL,
 event_id BIGINT UNSIGNED NOT NULL,
 amount DECIMAL(20,0) NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 request_key CHAR(64) NOT NULL,
 request_hash CHAR(64) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_bank_match_request(company_id,request_key),
 INDEX idx_bank_match_statement(company_id,statement_id),
 INDEX idx_bank_match_event(company_id,event_type,event_id),
 FOREIGN KEY(statement_id,company_id,account_id) REFERENCES bank_statement_entries(id,company_id,account_id),
 FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(amount>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
