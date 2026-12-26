-- Short-lived extension authentication and one-time login challenges.
CREATE TABLE IF NOT EXISTS extension_login_challenges (
 challenge_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 answer_hash VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 ip_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 expires_at DATETIME NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_extension_challenge_expiry (expires_at),
 KEY idx_extension_challenge_ip_created (ip_key,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS extension_access_tokens (
 token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 company_id BIGINT UNSIGNED NOT NULL,
 auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 expires_at DATETIME NOT NULL,
 revoked_at DATETIME NULL,
 last_used_at DATETIME NULL,
 lookup_window_at DATETIME NULL,
 lookup_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 KEY idx_extension_token_actor (company_id,user_id,expires_at),
 CONSTRAINT fk_extension_token_user FOREIGN KEY (user_id) REFERENCES users(id),
 CONSTRAINT fk_extension_token_company FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
