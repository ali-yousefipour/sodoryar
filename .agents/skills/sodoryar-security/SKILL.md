---
name: sodoryar-security
description: Review or change Sodoryar sessions, CSRF, tenant/branch authorization, input validation, SQL binding, escaping and CSP.
---

# Security

- Inspect the relevant request route in `public/index.php`, shared helpers in `src/bootstrap.php` and handler in `src/modules.php`. Validate before data access or mutation, including exports, asynchronous requests and print endpoints.
- Preserve session regeneration, session-version revocation, secure cookie settings, login throttling, CAPTCHA and CSRF rotation. Do not exempt a financial endpoint from CSRF because it is called by JavaScript.
- Bind SQL values through `query($sql, $params)`; identifiers/sort directions require explicit allowlists. Preserve company, branch, owner and permission checks independently. Do not expose SQL exceptions or credentials to clients.
- Escape untrusted HTML through the existing helper and use safe DOM APIs. Keep strict CSP intact; no inline script/event-handler workaround. Validate Persian digits, amounts, dates and identifiers on the server using existing normalizers.
- Run `php scripts/test-branch-permissions`, `php scripts/check-quality`, dependency audits and the local Semgrep rules in CI. Inspect the matching CSP/error-disclosure tests for touched renderers. Semgrep's local taint rules cover common request-to-SQL/execution flows, not a complete security proof.
- Never store secrets, customer records, authenticated screenshots or cookies in tracked files. Production smoke is read-only and has no login credentials: `python scripts/smoke-production.py`.
