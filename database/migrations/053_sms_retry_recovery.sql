-- Track SMS submissions that are safe to retry and reminder occurrences that remain pending.
ALTER TABLE sms_queue ADD COLUMN IF NOT EXISTS failure_stage ENUM('preflight','provider_rejected') NULL;
ALTER TABLE sms_queue ADD COLUMN IF NOT EXISTS send_attempted_at DATETIME NULL;
CREATE INDEX IF NOT EXISTS idx_sms_queue_attempted ON sms_queue(company_id,send_attempted_at,status,segments);
ALTER TABLE sms_reminder_occurrences ADD COLUMN IF NOT EXISTS send_state ENUM('queued','accepted','unknown','retryable','failed','cancelled') NOT NULL DEFAULT 'queued';
