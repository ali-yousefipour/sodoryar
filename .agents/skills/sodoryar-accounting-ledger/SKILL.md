---
name: sodoryar-accounting-ledger
description: Change or reconcile Sodoryar cash shifts, expenses, receivables, settlements, refunds and closed accounting periods.
---

# Accounting ledger

- Locate the relevant ledger in `src/cashbox.php`, `src/expenses.php`, `src/expense_workflow.php`, `src/expense_settlement.php`, `src/expense_returns.php`, `src/bank_reconciliation.php` or `src/accounting_periods.php`; inspect only affected paths and their reports.
- Keep integer toman amounts, original document snapshots, tenant/branch/shift scope and atomic posting. Separate approval, posting, reversal and actual refund events; a status change must not fabricate a money movement.
- Preserve `accounting_assert_write_open` and existing date-lock policy for all affected dates. A closed-period change must follow the authorized correction policy, never bypass it or rewrite final rows without history.
- Reconcile actual cash, POS/bank, expense payments, returns, receivables and retained void credit independently. Repeated approval/settlement/return requests must not post twice; totals must agree with the source ledger and reports.
- Run `php scripts/test-payments` and relevant expense/report tests, then `php scripts/check-quality`. `integration/expense-ledger-smoke.php` tests actual posting and reconciliation only in the guarded disposable local database described in `docs/DEVELOPMENT.md`; never point it at production.
