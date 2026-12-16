-- Private attachments, bounded size, explicit letter authorization for downloads.
CREATE TABLE IF NOT EXISTS correspondence_attachments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 correspondence_id BIGINT UNSIGNED NOT NULL,
 original_name VARCHAR(255) NOT NULL,
 mime_type VARCHAR(120) NOT NULL,
 byte_size INT UNSIGNED NOT NULL,
 sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 file_data MEDIUMBLOB NOT NULL,
 uploaded_by BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_correspondence_attachment(correspondence_id,sha256),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(uploaded_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
