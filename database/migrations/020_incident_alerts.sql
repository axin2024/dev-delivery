CREATE TABLE IF NOT EXISTS incident_alert_sources (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    service_id BIGINT UNSIGNED NOT NULL,
    environment_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    revision INT UNSIGNED NOT NULL,
    UNIQUE KEY source_target(tenant_id,project_id,service_id,environment_id),
    FOREIGN KEY(tenant_id,project_id,service_id) REFERENCES release_services(tenant_id,project_id,id),
    FOREIGN KEY(tenant_id,project_id,environment_id) REFERENCES environments(tenant_id,project_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS service_incidents (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    service_id BIGINT UNSIGNED NOT NULL,
    environment_id BIGINT UNSIGNED NOT NULL,
    fingerprint VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    first_seen DATETIME NOT NULL,
    last_seen DATETIME NOT NULL,
    recovered_at DATETIME NULL,
    active_slot TINYINT GENERATED ALWAYS AS (IF(recovered_at IS NULL,1,NULL)) STORED,
    impact_snapshot JSON NOT NULL,
    impact_statement VARCHAR(600) NULL,
    impact_confirmed_by BIGINT UNSIGNED NULL,
    assigned_to BIGINT UNSIGNED NULL,
    acknowledged_by BIGINT UNSIGNED NULL,
    acknowledged_at DATETIME(6) NULL,
    UNIQUE KEY incident_scope(tenant_id,project_id,id),
    UNIQUE KEY open_fingerprint(tenant_id,project_id,service_id,environment_id,fingerprint,active_slot),
    FOREIGN KEY(tenant_id,project_id,service_id) REFERENCES release_services(tenant_id,project_id,id),
    FOREIGN KEY(tenant_id,project_id,environment_id) REFERENCES environments(tenant_id,project_id,id),
    FOREIGN KEY(tenant_id,assigned_to) REFERENCES accounts(tenant_id,id),
    FOREIGN KEY(tenant_id,acknowledged_by) REFERENCES accounts(tenant_id,id),
    FOREIGN KEY(tenant_id,impact_confirmed_by) REFERENCES accounts(tenant_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS incident_alert_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_id BIGINT UNSIGNED NOT NULL,
    incident_id BIGINT UNSIGNED NOT NULL,
    event_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    occurred_at DATETIME NOT NULL,
    received_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    payload_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    raw_event MEDIUMBLOB NOT NULL,
    UNIQUE KEY source_event(source_id,event_key),
    KEY incident_timeline(incident_id,occurred_at,id),
    FOREIGN KEY(source_id) REFERENCES incident_alert_sources(id),
    FOREIGN KEY(incident_id) REFERENCES service_incidents(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS incident_notifications (
    incident_id BIGINT UNSIGNED NOT NULL,
    shift_id BIGINT UNSIGNED NOT NULL,
    recipient_id BIGINT UNSIGNED NOT NULL,
    notified_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY(incident_id,shift_id,recipient_id),
    KEY officer_inbox(recipient_id,incident_id),
    FOREIGN KEY(incident_id) REFERENCES service_incidents(id),
    FOREIGN KEY(shift_id) REFERENCES incident_duty_shifts(id),
    FOREIGN KEY(recipient_id) REFERENCES accounts(id)
) ENGINE=InnoDB;
