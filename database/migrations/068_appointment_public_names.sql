-- 068: Explicit per-branch opt-in for visitor names on the public display.
SET @appt068_sql=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='appointment_branch_settings' AND COLUMN_NAME='display_show_person'),'SELECT 1','ALTER TABLE appointment_branch_settings ADD COLUMN display_show_person TINYINT(1) NOT NULL DEFAULT 0');
PREPARE appt068_stmt FROM @appt068_sql;
EXECUTE appt068_stmt;
DEALLOCATE PREPARE appt068_stmt;
