-- Apply before deploying the security/auth release. Does not read or modify password hashes.
CREATE TABLE IF NOT EXISTS auth_web_sessions (
 session_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 auth_version BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 last_seen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 expires_at DATETIME NOT NULL,
 revoked_at DATETIME NULL,
 KEY idx_auth_web_user (user_id,auth_version,expires_at),
 KEY idx_auth_web_expiry (expires_at),
 CONSTRAINT fk_auth_web_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
