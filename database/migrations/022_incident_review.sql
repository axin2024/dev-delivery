CREATE TABLE IF NOT EXISTS incident_public_pages (
    incident_id BIGINT UNSIGNED PRIMARY KEY,
    public_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    FOREIGN KEY(incident_id) REFERENCES service_incidents(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS incident_notices (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    incident_id BIGINT UNSIGNED NOT NULL,
    reference VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    audience ENUM('internal','public') NOT NULL,
    phase ENUM('investigating','mitigated','restored') NOT NULL,
    impact_type ENUM('errors','slow','unavailable','normal') NOT NULL,
    next_update DATETIME NULL,
    internal_note VARCHAR(2000) NULL,
    attachment_ref VARCHAR(240) NULL,
    published_by BIGINT UNSIGNED NOT NULL,
    published_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY notice_reference(incident_id,reference),
    FOREIGN KEY(incident_id) REFERENCES service_incidents(id),
    FOREIGN KEY(published_by) REFERENCES accounts(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS incident_recoveries (
    incident_id BIGINT UNSIGNED PRIMARY KEY,
    verified_by BIGINT UNSIGNED NOT NULL,
    verified_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    evidence JSON NOT NULL,
    reason VARCHAR(600) NOT NULL,
    FOREIGN KEY(incident_id) REFERENCES service_incidents(id),
    FOREIGN KEY(verified_by) REFERENCES accounts(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS incident_followups (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    incident_id BIGINT UNSIGNED NOT NULL,
    reference VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    title VARCHAR(200) NOT NULL,
    owner_id BIGINT UNSIGNED NOT NULL,
    due_at DATETIME NOT NULL,
    verified_build BIGINT UNSIGNED NULL,
    verified_by BIGINT UNSIGNED NULL,
    verified_at DATETIME(6) NULL,
    UNIQUE KEY followup_reference(incident_id,reference),
    FOREIGN KEY(incident_id) REFERENCES service_incidents(id),
    FOREIGN KEY(owner_id) REFERENCES accounts(id),
    FOREIGN KEY(verified_build) REFERENCES build_runs(id),
    FOREIGN KEY(verified_by) REFERENCES accounts(id)
) ENGINE=InnoDB;
