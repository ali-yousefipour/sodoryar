-- Versioned rich content separate from searchable plain text.
CREATE TABLE IF NOT EXISTS correspondence_rich_content (
 correspondence_id BIGINT UNSIGNED PRIMARY KEY,
 html MEDIUMTEXT NOT NULL,
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_notifications (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 correspondence_id BIGINT UNSIGNED NOT NULL,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 event_kind VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 event_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 read_at DATETIME NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_correspondence_notice(scope_key,user_id,event_key),
 KEY idx_correspondence_notice_user(scope_key,user_id,read_at,id),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
