-- Scoped organizational archive, independent of personal mailbox archive/trash.
CREATE TABLE IF NOT EXISTS correspondence_archive_folders (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 name VARCHAR(150) NOT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_archive_folder(scope_key,name),
 UNIQUE KEY uq_archive_folder_scope(id,scope_key),
 FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_archive_entries (
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 correspondence_id BIGINT UNSIGNED NOT NULL,
 folder_id BIGINT UNSIGNED NOT NULL,
 archived_by BIGINT UNSIGNED NOT NULL,
 archived_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(scope_key,correspondence_id),
 KEY idx_correspondence_archive_folder(folder_id,scope_key),
 FOREIGN KEY(folder_id,scope_key) REFERENCES correspondence_archive_folders(id,scope_key),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(archived_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
