---
name: sodoryar-payment-integrity
description: Change or verify Sodoryar cash, POS, mixed and partial payments, transaction posting and idempotent retries.
---

# Payment integrity

- Start with `src/invoice_payments.php` and the relevant handler in `src/modules.php`; use `public/assets/invoice-payments.js` only for matching client behavior. Trace `src/cashbox.php` when actual cash is affected.
- Keep `invoice_payment_rows` and checked integer sums authoritative. Preserve full versus explicitly allowed partial payments, valid terminal assignments and required POS tracking values. Never infer a terminal from a missing device.
- Preserve the existing company/invoice/branch lock order, atomic transaction/rollback and request-key plus payload-hash checks. The same retry must not post twice; a changed payload must not reuse a key. Test create and follow-up retries separately.
- POS uniqueness is scoped to the existing company, terminal and date window and active records. Voided/deleted receipts must not block a permitted new receipt; active duplicates must still fail. Do not remove locking to solve duplicate references.
- Editing payment metadata must preserve historical branch, shift and terminal ownership at the payment date, audit history and reconciliation rules.
- Run `php scripts/test-payments`; use `tests/invoice-payment-integrity.php`, `tests/invoice-edit-void-serialization.php` and `tests/invoice_void_optional.php` for narrow reproduction. Real database concurrency and posting require the isolated CI integration gates in `docs/DEVELOPMENT.md`.
