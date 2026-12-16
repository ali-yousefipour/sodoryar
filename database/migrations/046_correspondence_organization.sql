-- Organizational metadata and explicit issuance assignment.
CREATE TABLE IF NOT EXISTS organization_units (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 name VARCHAR(150) NOT NULL,
 parent_id BIGINT UNSIGNED NULL,
 manager_id BIGINT UNSIGNED NULL,
 deputy_id BIGINT UNSIGNED NULL,
 UNIQUE KEY uq_org_unit_name(scope_key,name),
 UNIQUE KEY uq_org_unit_scope(id,scope_key),
 FOREIGN KEY(parent_id,scope_key) REFERENCES organization_units(id,scope_key),
 FOREIGN KEY(manager_id) REFERENCES users(id),
 FOREIGN KEY(deputy_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS organization_positions (
 scope_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 unit_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(150) NOT NULL,
 PRIMARY KEY(scope_key,user_id),
 KEY idx_org_position_unit(unit_id,scope_key),
 FOREIGN KEY(unit_id,scope_key) REFERENCES organization_units(id,scope_key),
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS correspondence_issuers (
 correspondence_id BIGINT UNSIGNED NOT NULL,
 revision INT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY(correspondence_id,revision),
 FOREIGN KEY(correspondence_id) REFERENCES correspondences(id),
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
