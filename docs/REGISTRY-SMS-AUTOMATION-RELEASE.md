# Sodoryar — registry, SMS and correspondence rollout

This release introduces additive migrations 038–053. No production secrets are part of the repository.

## Gate and operational prerequisites

1. Verify the current live commit and database name for **taxiranico.ir**; do not use the ServiceYar or Khatyar databases.
2. Create a complete encrypted database backup and verify restoration in an isolated database before applying the bundle. Existing migrations 001–037 must already be applied.
3. Apply database/releases/20261216_038_053.sql via the authorized database administration path (phpMyAdmin or CLI). MySQL/MariaDB DDL implicitly commits. Do not rerun if an earlier draft schema with different columns was deployed; inspect that schema first.
4. Verify the tables and required columns; use a dedicated non-production company for operational smoke tests. Verify old invoice and expense totals are unchanged.
5. Set SMS_ENCRYPTION_KEY to a unique base64-encoded 32-byte key outside Git. Preserve a secure key backup; never rotate without re-encrypting existing credentials.
6. Configure PHP DOM, ZIP, mbstring, PDO MySQL, OpenSSL, SOAP and the locked PDF runtime. Verify TLS for Negin without disabling certificate checks.
7. Leave SMS_WORKER_ENABLED, SMS_REMINDER_WORKER_ENABLED and REGISTRY_IMPORT_WORKER_ENABLED disabled until the actual host scheduler is configured. The synchronous bounded import path remains available without cron; SMS sends stay queued.
8. After authorization, configure supervised non-overlapping CLI jobs for _private/src/registry_worker_cli.php, _private/src/sms_worker_cli.php and _private/src/sms_reminder_cli.php. Use host-specific absolute paths, least-privilege user, private logs and monitoring. Do not expose CLI workers as HTTP endpoints.
9. Verify each company's Negin settings using connection/credit lookup. Only use a single explicitly authorized test number; do not send real bulk messages during release QA.
10. Verify FTP deploy ownership, readback and version manifest via the existing workflow. Then sign in to a test company and check all new menu entries and tenant boundaries. A green PR validation is not a production deploy.

## Recovery

Pause all three workers before maintenance. Keep the application and database backups together. New tables are additive; do not drop them to roll back code, since they may contain letters or queued SMS. Restore a database backup only after an authorized impact review. A queued SMS with ambiguous provider outcome must not be automatically retried. Reconcile with the provider first.

## Current bounded behavior

Import file size is not restricted by the application; the web-server PHP upload limit still applies. Imports default to 50,000 rows, the production hard cap, and can be reduced with REGISTRY_IMPORT_MAX_ROWS after validating host memory and database capacity. XMLReader streams worksheet rows and shared strings. Formula cells use Excel's cached result only; formulas are never executed. The rightmost formula-bearing column is ignored as a calculated export column. Missing cached results in other columns are reported with the cell address. Duplicate or out-of-order worksheet row references and row-count-limit failures produce distinct messages. REGISTRY_IMPORT_BATCH_SIZE is bounded to 10–500 (default 100). Source files and previews live in expiring owner-scoped database staging records instead of PHP sessions; the queue stores only a small session pointer, batches writes inside one transaction, and reports write progress from a separate connection. Integration fixtures may opt into 200,000 parser rows only with SODORYAR_INTEGRATION=1. Mapping preview and queue payloads retain separate 8 MiB bounds. Reference identity uses VIN for vehicle-bound documents and national ID for taxi-license records. Identical duplicate rows are counted separately from invalid rows. Correspondence internal approval is not a cryptographic digital signature. Word and PDF preserve the supported sanitized formatting subset. The authenticity code checks a registered revision and current status within the authorized mailbox; it is not a cryptographic digital signature. External malware scanning and live Negin delivery depend on the host/provider infrastructure.

For mandatory attachment malware screening, provision a local ClamAV daemon and set CORRESPONDENCE_MALWARE_SCAN=required and CORRESPONDENCE_CLAMD_SOCKET. Missing or failed scans reject uploads. The default is off until the daemon has been verified. Organizational folders never grant mailbox access.

Optional SMS budget uses an administrator-confirmed maximum price per billed segment and rial credit units, never an assumed provider tariff. Verify real tariff and balance units before enabling.

SMS manual and automatic reminder reservations share a company-scoped budget check under the settings lock. Insufficient credit does not consume reminder occurrences. Migration 053 records whether provider submission began. Only definitive preflight failures with no send-attempt timestamp can be manually retried; provider-rejected and ambiguous outcomes are never retried by this action. Document campaigns prompt for an explicit driver/document selection when one phone maps to several rows. Verify provider result-code semantics before adding any automatic retry behavior.

## Follow-up release: module reference layout

The later UI release aligns the correspondence menu with Navito, adds a scoped attachment-template library and login-history report, separates SMS history from the send form, and moves the Excel upload hub before operational history. It preserves the existing preview, import confirmation, recipient scope, and queued-send safeguards.

The attachment-template library requires migration 055 after migration 054. Apply database/releases/20261218_055_correspondence_attachment_templates.sql through the authorized database path; the shared-host workflow does not execute migrations. Login history reads existing activity_logs and does not require a new table.
