-- Correspondence core: explicit per-user mailbox grants, independent of financial access.
CREATE TABLE IF NOT EXISTS correspondence_registries (
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 desk_user_id BIGINT UNSIGNED NOT NULL,
 prefix VARCHAR(24) NOT NULL,
 FOREIGN KEY(desk_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_sequences (
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 registry_year SMALLINT UNSIGNED NOT NULL,
 last_number BIGINT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY(scope_key,registry_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondences (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 sender_scope VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 subject VARCHAR(250) NOT NULL,
 body MEDIUMTEXT NOT NULL,
 priority ENUM('normal','urgent') NOT NULL DEFAULT 'normal',
 confidentiality ENUM('normal','confidential') NOT NULL DEFAULT 'normal',
 status ENUM('draft','pending','approved','issued','voided') NOT NULL DEFAULT 'draft',
 number VARCHAR(100) NULL,
 revision INT UNSIGNED NOT NULL DEFAULT 1,
 due_at DATE NULL,
 related_id BIGINT UNSIGNED NULL,
 issued_at DATETIME NULL,
 issued_by BIGINT UNSIGNED NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_correspondence_number(sender_scope,number),
 KEY idx_correspondence_sender(sender_scope,created_by,status,updated_at),
 FOREIGN KEY(created_by) REFERENCES users(id),
 FOREIGN KEY(issued_by) REFERENCES users(id),
 FOREIGN KEY(related_id) REFERENCES correspondences(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_recipients (
 correspondence_id BIGINT UNSIGNED NOT NULL,
 recipient_scope VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 recipient_user_id BIGINT UNSIGNED NOT NULL,
 recipient_kind ENUM('to','cc') NOT NULL,
 PRIMARY KEY(correspondence_id,recipient_scope,recipient_user_id),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(recipient_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_mailbox (
 correspondence_id BIGINT UNSIGNED NOT NULL,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 access_kind ENUM('sender','recipient','approver','referral') NOT NULL,
 read_at DATETIME NULL,
 archived_at DATETIME NULL,
 deleted_at DATETIME NULL,
 starred TINYINT(1) NOT NULL DEFAULT 0,
 PRIMARY KEY(correspondence_id,scope_key,user_id),
 KEY idx_correspondence_mailbox(scope_key,user_id,deleted_at,archived_at,read_at),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_approvals (
 correspondence_id BIGINT UNSIGNED NOT NULL,
 revision INT UNSIGNED NOT NULL,
 step_number SMALLINT UNSIGNED NOT NULL,
 approver_id BIGINT UNSIGNED NOT NULL,
 decision ENUM('waiting','approved','rejected') NOT NULL DEFAULT 'waiting',
 decided_at DATETIME NULL,
 reason VARCHAR(1000) NULL,
 PRIMARY KEY(correspondence_id,revision,step_number),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(approver_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 correspondence_id BIGINT UNSIGNED NOT NULL,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 event_type VARCHAR(32) NOT NULL,
 visibility ENUM('shared','internal','personal') NOT NULL,
 detail TEXT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_correspondence_events(correspondence_id,id),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_referrals (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 correspondence_id BIGINT UNSIGNED NOT NULL,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 from_user BIGINT UNSIGNED NOT NULL,
 to_user BIGINT UNSIGNED NOT NULL,
 instruction VARCHAR(1000) NOT NULL,
 due_at DATE NULL,
 completed_at DATETIME NULL,
 result_text VARCHAR(1000) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_correspondence_referral(scope_key,to_user,completed_at,due_at),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(from_user) REFERENCES users(id),
 FOREIGN KEY(to_user) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_versions (
 correspondence_id BIGINT UNSIGNED NOT NULL,
 revision INT UNSIGNED NOT NULL,
 snapshot_json MEDIUMTEXT NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(correspondence_id,revision),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
