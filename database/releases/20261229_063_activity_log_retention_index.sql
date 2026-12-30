-- Apply after migration 062. Supports bounded deletion of activity older than 30 days.
ALTER TABLE activity_logs ADD INDEX idx_activity_retention(created_at,id);
