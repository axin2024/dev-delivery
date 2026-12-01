CREATE TABLE IF NOT EXISTS incident_freezes (
    incident_id BIGINT UNSIGNED NOT NULL,
    service_id BIGINT UNSIGNED NOT NULL,
    recovery_owner BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NOT NULL,
    reason VARCHAR(600) NOT NULL,
    frozen_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY(incident_id,service_id),
    KEY frozen_service(service_id,incident_id),
    FOREIGN KEY(incident_id) REFERENCES service_incidents(id),
    FOREIGN KEY(service_id) REFERENCES release_services(id),
    FOREIGN KEY(recovery_owner) REFERENCES accounts(id),
    FOREIGN KEY(approved_by) REFERENCES accounts(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS incident_hotfixes (
    incident_id BIGINT UNSIGNED NOT NULL,
    service_id BIGINT UNSIGNED NOT NULL,
    artifact_id BIGINT UNSIGNED NOT NULL,
    commit_sha VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    proposed_by BIGINT UNSIGNED NOT NULL,
    evidence JSON NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    approved_at DATETIME(6) NULL,
    approval_reason VARCHAR(600) NULL,
    PRIMARY KEY(incident_id,service_id,artifact_id),
    FOREIGN KEY(incident_id,service_id) REFERENCES incident_freezes(incident_id,service_id),
    FOREIGN KEY(artifact_id) REFERENCES build_artifacts(id),
    FOREIGN KEY(proposed_by) REFERENCES accounts(id),
    FOREIGN KEY(approved_by) REFERENCES accounts(id)
) ENGINE=InnoDB;
