# Office automation parity release — 2026-12-18

This change aligns correspondence entry with the audited Navito workflows: a pre-composition letter wizard, personal letter templates, a separate internal message center, and non-registered internal letters. Existing registered letters remain registered.

## Database rollout

1. Confirm the production host and database are Sodoryar (`taxiranico.ir`), and verify migrations 038–053 are already installed. This change does not alter financial tables or customer records.
2. Take an encrypted full backup and verify that it can be restored in an isolated database.
3. Review and apply `database/releases/20261218_054_correspondence_navito_parity.sql` through the approved database administration path. The migration adds two correspondence columns and three tables. It is additive and rerunnable, but MySQL/MariaDB DDL implicitly commits.
4. Verify the two correspondence columns and the three new tables. Do not send a live message or create test letters in production during migration verification.
5. Deploy the application after the migration. If code arrives first, existing inbox and issued-letter views remain available; the new composer and message center show that migration 054 is pending.
6. Run UI and tenant-boundary smoke checks in a dedicated non-production company. Verify internal letters receive no registry number, outgoing registered letters still receive one, personal templates stay with their owner, and messages stay within their organization.

## Recovery

The new tables may contain messages or personal templates. Do not drop them to roll back application code. Restore a backup only after an impact review. Existing letter records and registered numbering remain intact.

## Boundaries

Internal letters still use the existing approval/issuance workflow but do not consume a registry number. A scanned letter is represented by its metadata and text record; the scan is uploaded as a normal correspondence attachment after saving the draft and is required before sending it for approval. The message center stores plain text, supports one or more recipients in the same organization, and does not provide external delivery or message attachments.

## Follow-up Navito parity — migration 055

The office automation navigation now places the twelve Navito items in the same order, followed by Sodoryar-specific folders and controls. The attachment-template library stores company-scoped files, reuses the existing 5 MiB limit, MIME and OOXML checks, and the configured malware-scanning policy. Users with automation.create can manage templates and add a stored template to their own draft; downloads and list queries are scoped to the current correspondence scope. Login history reads only successful login audit rows inside the selected company (or the global superadmin scope) and requires activity.view.

Apply database/releases/20261218_055_correspondence_attachment_templates.sql after migration 054 and before relying on the attachment-template library. The page reports the missing migration clearly while the rest of correspondence remains available. The runtime deploy does not execute this SQL automatically. The entry and workflow order for the registry import and SMS center are also adjusted without changing their validation, confirmation, tenant, or queue safeguards.
