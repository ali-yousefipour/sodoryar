---
name: sodoryar-invoice-engine
description: Change or verify Sodoryar invoice creation, totals, numbering, authorized revisions and printing while preserving financial behavior.
---

# Invoice engine

- Locate the route in `public/index.php` and handler in `src/modules.php`. Trace `src/invoice_numbers.php`, `src/localization.php`, `src/service_rates.php`, `src/invoice_revisions.php` and the relevant browser script; read only affected functions and callers.
- Preserve integer toman arithmetic, checked totals/overflow limits, Persian digit normalization and server-side service prices. Client totals are not authoritative. Keep numbering and create-request idempotency within the existing tenant transaction and locks; migrations 017 and 023 define request tracking.
- Revisions require the existing permissions, branch/document ownership, reason, request hash, optimistic version and accounting-date checks. Preserve before/after history; do not directly overwrite a finalized document or silently edit a closed period. Use the authorized revision path in `src/invoice_revisions.php`.
- Preserve historical service snapshots, printed references and A4/A5/80mm layouts. Find print renderers by route rather than rewriting the front controller or print stylesheet.
- Run `php scripts/test-invoice-flow` and `php scripts/check-php`. For calculation changes also run `tests/commission-money-precision.php` and `tests/money-large-aggregate.php`. Browser/database gates in `docs/DEVELOPMENT.md` are separate from offline contracts.
