---
name: sodoryar-cancellation-refund
description: Change or verify Sodoryar receipt/invoice voiding, optional refunds, tracking-reference reuse and retained credit without losing audit history.
---

# Cancellation and refund

- Trace the handler in `src/modules.php`, then `src/invoice_payments.php`, `src/driver_account.php`, `src/dashboard_finance.php` and `src/reporting.php` only where balances are affected.
- Voiding and refunding are distinct actions. Preserve `invoice_refund_for_void` behavior when no refund is confirmed: no forced refund reference and no invented cash outflow. A real refund requires its existing confirmation, independent reference, amount limits, locks, permissions and idempotency controls.
- Keep void/deletion reasons, actor, timestamps and original receipts traceable. Never hard-delete finalized financial rows. A voided/deleted receipt may release its POS reference for a permitted new receipt; restoring an old receipt must reject a newly active duplicate.
- Money retained after voiding remains customer credit/liability according to the existing ledger; it is not active invoice revenue or automatically a missing mandatory refund. Keep cashbox, driver account and reports consistent.
- Run `php scripts/test-payments`, especially `tests/invoice_void_optional.php`, `tests/bill-deletion-policy.php` and `tests/cashbox-void-physical-ledger.php`. Do not replace behavioral tests with source-text checks when a callable function can be exercised.
