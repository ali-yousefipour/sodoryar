---
name: sodoryar-multibranch-access
description: Change or verify Sodoryar branch assignments, tenant/document permissions and shared-driver lookup within authorized branch scopes.
---

# Multibranch access

- Start at `src/branches.php`: `branch_choices`, `branch_require` and document scope helpers. Locate the handler and central-driver lookup in `src/modules.php`; resolve permissions through `src/bootstrap.php`.
- Preserve tenant constraints in queries and joins. Validate requested branches on the server before reading or writing documents; hiding a selector is not authorization.
- An operator assigned to multiple branches may work in each assigned branch. Require explicit selection where existing policy requires it; do not silently use the first branch or treat the operator as single-branch. Reject unassigned/inactive branches and cross-company IDs.
- The shared driver registry is intentionally reusable across companies under existing lookup rules. Keep allowed discovery separate from company-specific invoice/account disclosure; do not remove legitimate shared-registry access or broaden financial data access.
- Run `php scripts/test-branch-permissions`. Narrow tests: `tests/branch_multi_access.php`, `tests/shared_driver_registry.php`, `tests/branch-report-scope.php` and `tests/security-document-scopes.php`. Exercise both granted branches plus one denied branch and a foreign tenant.
