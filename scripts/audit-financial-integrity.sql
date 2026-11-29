-- Sodoryar financial integrity audit (MySQL 8.0+). READ ONLY.
-- Run with a read-only account against the intended company-scoped production database.
-- No INSERT, UPDATE, DELETE, DDL or transaction state changes.
-- A row is an exception requiring verification; never infer that money was refunded.

-- A. Invalid cash receipt provenance (orphan shift, missing branch, cross-branch shift).
SELECT 'cash_provenance' AS issue_type,p.company_id,p.invoice_id,p.id AS payment_id,
       p.amount AS affected_amount,
       CASE WHEN p.branch_id IS NULL THEN 'missing_receipt_branch'
            WHEN p.cash_shift_id IS NULL THEN 'missing_shift_id'
            WHEN s.id IS NULL THEN 'orphan_shift'
            WHEN r.id IS NULL THEN 'missing_cash_register'
            WHEN r.branch_id IS NULL THEN 'missing_register_branch'
            WHEN r.branch_id<>p.branch_id THEN 'branch_mismatch'
            ELSE 'unknown' END AS reason
FROM invoice_payments p
LEFT JOIN invoice_voids v ON v.company_id=p.company_id AND v.invoice_id=p.invoice_id
LEFT JOIN cash_shifts s ON s.company_id=p.company_id AND s.id=p.cash_shift_id
LEFT JOIN cash_registers r ON r.company_id=s.company_id AND r.id=s.register_id
WHERE p.payment_method='cash' AND p.voided_at IS NULL AND v.invoice_id IS NULL
  AND (p.branch_id IS NULL OR p.cash_shift_id IS NULL OR s.id IS NULL
       OR r.id IS NULL OR r.branch_id IS NULL OR r.branch_id<>p.branch_id)
ORDER BY p.company_id,p.invoice_id,p.id;

-- B. Voided invoices retaining non-refunded receipts: exception, NOT proof of a missing bank refund.
SELECT 'void_with_unrefunded_receipt' AS issue_type,p.company_id,p.invoice_id,
       p.id AS payment_id,p.payment_method,p.amount AS gross_amount,
       COALESCE(SUM(rf.amount),0) AS documented_refunds,
       p.amount-COALESCE(SUM(rf.amount),0) AS unrefunded_amount
FROM invoice_payments p
JOIN invoice_voids v ON v.company_id=p.company_id AND v.invoice_id=p.invoice_id
LEFT JOIN invoice_void_refunds rf ON rf.company_id=p.company_id
    AND rf.invoice_id=p.invoice_id AND rf.payment_id=p.id
WHERE p.voided_at IS NULL
GROUP BY p.company_id,p.invoice_id,p.id,p.payment_method,p.amount
HAVING unrefunded_amount<>0
ORDER BY p.company_id,p.invoice_id,p.id;

-- C. Invoices whose detail lines do not equal their stored original total.
SELECT 'item_total_mismatch' AS issue_type,i.company_id,i.id AS invoice_id,
       i.invoice_number,i.total_amount AS document_amount,
       COALESCE(SUM(it.price),0) AS item_amount
FROM invoices i
LEFT JOIN invoice_items it ON it.company_id=i.company_id AND it.invoice_id=i.id
GROUP BY i.company_id,i.id,i.invoice_number,i.total_amount
HAVING document_amount<>item_amount
ORDER BY i.company_id,i.id;

-- D. Duplicate active POS references by company + terminal + day.
-- NULL terminal is deliberately excluded: no provable identity exists.
SELECT 'duplicate_pos_reference' AS issue_type,p.company_id,p.terminal_id,
       DATE(p.paid_at) AS payment_day,p.tracking_number,COUNT(*) AS occurrence_count
FROM invoice_payments p
WHERE p.payment_method='pos' AND p.voided_at IS NULL
  AND p.terminal_id IS NOT NULL AND p.tracking_number IS NOT NULL
  AND TRIM(p.tracking_number)<>''
GROUP BY p.company_id,p.terminal_id,DATE(p.paid_at),p.tracking_number
HAVING COUNT(*)>1
ORDER BY p.company_id,payment_day DESC;

-- E. Historical settlement drift: original shift cash must not change upon invoice cancellation.
-- Compare the recorded expected cash at closing against the current physical ledger.
SELECT 'closed_shift_balance_drift' AS issue_type,s.company_id,s.id AS shift_id,
       s.status,s.expected_cash AS closing_expected,
       (s.opening_cash
        +COALESCE((SELECT SUM(p.amount) FROM invoice_payments p
                   WHERE p.company_id=s.company_id AND p.cash_shift_id=s.id
                     AND p.voided_at IS NULL AND p.payment_method='cash'),0)
        +COALESCE((SELECT SUM(CASE WHEN a.direction='in' THEN a.amount ELSE -a.amount END)
                   FROM cash_shift_adjustments a
                   WHERE a.company_id=s.company_id AND a.shift_id=s.id),0)
       ) AS recomputed_expected
FROM cash_shifts s
WHERE s.expected_cash IS NOT NULL AND s.status<>'open'
HAVING closing_expected<>recomputed_expected
ORDER BY s.company_id,s.id;

-- F. Confirmed cash refund must have a matching outgoing physical cash adjustment.
SELECT 'cash_refund_adjustment_mismatch' AS issue_type,rf.company_id,
       rf.invoice_id,rf.id AS refund_id,rf.payment_id,
       rf.amount AS refund_amount,a.amount AS adjustment_amount,
       rf.cash_shift_id,rf.cash_adjustment_id
FROM invoice_void_refunds rf
LEFT JOIN cash_shift_adjustments a ON a.company_id=rf.company_id
    AND a.id=rf.cash_adjustment_id AND a.shift_id=rf.cash_shift_id
    AND a.direction='out'
WHERE rf.method='cash' AND
    (rf.cash_shift_id IS NULL OR rf.cash_adjustment_id IS NULL
     OR a.id IS NULL OR a.amount<>rf.amount)
ORDER BY rf.company_id,rf.invoice_id,rf.id;
