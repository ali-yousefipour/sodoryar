-- 065: Branch-scoped public queue display and pager layout preferences.
ALTER TABLE appointment_branch_settings
 ADD COLUMN display_title VARCHAR(120) NOT NULL DEFAULT '' AFTER pager_seen_at,
 ADD COLUMN display_theme VARCHAR(8) NOT NULL DEFAULT 'dark' AFTER display_title,
 ADD COLUMN display_columns TINYINT UNSIGNED NOT NULL DEFAULT 3 AFTER display_theme,
 ADD COLUMN display_show_service TINYINT(1) NOT NULL DEFAULT 1 AFTER display_columns,
 ADD COLUMN display_show_booth TINYINT(1) NOT NULL DEFAULT 1 AFTER display_show_service;
