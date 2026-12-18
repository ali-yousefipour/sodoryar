-- database/migrations/055_correspondence_attachment_templates.sql
-- Company-scoped reusable correspondence attachments.
CREATE TABLE IF NOT EXISTS correspondence_attachment_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 template_title VARCHAR(120) NOT NULL,
 original_name VARCHAR(255) NOT NULL,
 mime_type VARCHAR(120) NOT NULL,
 byte_size INT UNSIGNED NOT NULL,
 sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 file_data MEDIUMBLOB NOT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_correspondence_attachment_template_name(scope_key,template_title),
 UNIQUE KEY uq_correspondence_attachment_template_hash(scope_key,sha256),
 KEY idx_correspondence_attachment_template_list(scope_key,created_at,id),
 FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
