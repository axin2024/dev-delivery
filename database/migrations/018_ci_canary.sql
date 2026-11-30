CREATE TABLE IF NOT EXISTS ci_build_evidence (
    build_id BIGINT UNSIGNED PRIMARY KEY,
    event_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    checks JSON NOT NULL,
    artifact_digests JSON NOT NULL,
    FOREIGN KEY (build_id) REFERENCES build_runs(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS release_service_connections (
    service_id BIGINT UNSIGNED PRIMARY KEY,
    revision INT UNSIGNED NOT NULL,
    ci_source VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    deployment_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    metric_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    required_checks JSON NOT NULL,
    configured_by BIGINT UNSIGNED NOT NULL,
    configured_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    FOREIGN KEY (service_id) REFERENCES release_services(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS train_canary_policies (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    train_id BIGINT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    policy_revision INT UNSIGNED NOT NULL,
    production_rev INT UNSIGNED NOT NULL,
    manifest_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    policy JSON NOT NULL,
    policy_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    state ENUM('draft','approved','superseded','running','blocked','recovering','recovered','completed') NOT NULL DEFAULT 'draft',
    reason VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    current_wave SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    gate ENUM('waiting','allowed','blocked') NOT NULL DEFAULT 'waiting',
    opened_at DATETIME(6) NULL,
    approved_by BIGINT UNSIGNED NULL,
    approved_at DATETIME(6) NULL,
    UNIQUE KEY train_canary_revision (tenant_id,project_id,train_id,revision,policy_revision),
    KEY train_canary_worker (state,id),
    FOREIGN KEY (tenant_id,project_id,train_id,revision) REFERENCES release_train_revisions(tenant_id,project_id,train_id,revision)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS train_canary_actions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    policy_id BIGINT UNSIGNED NOT NULL,
    service_id BIGINT UNSIGNED NOT NULL,
    wave SMALLINT UNSIGNED NOT NULL,
    kind ENUM('deploy','restore') NOT NULL,
    operation_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    state ENUM('waiting','working','unknown','verified','conflict') NOT NULL DEFAULT 'waiting',
    lease_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    lease_until DATETIME(6) NULL,
    requested_by BIGINT UNSIGNED NOT NULL,
    expected JSON NOT NULL,
    receipt JSON NULL,
    verified_at DATETIME(6) NULL,
    UNIQUE KEY canary_action (policy_id,wave,kind,service_id),
    KEY canary_action_claim (policy_id,state,id),
    FOREIGN KEY (policy_id) REFERENCES train_canary_policies(id),
    FOREIGN KEY (service_id) REFERENCES release_services(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS train_canary_metrics (
    policy_id BIGINT UNSIGNED NOT NULL,
    service_id BIGINT UNSIGNED NOT NULL,
    wave SMALLINT UNSIGNED NOT NULL,
    window_start DATETIME(6) NOT NULL,
    window_end DATETIME(6) NOT NULL,
    samples JSON NOT NULL,
    receipt_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (policy_id,service_id,wave,window_start),
    FOREIGN KEY (policy_id) REFERENCES train_canary_policies(id),
    FOREIGN KEY (service_id) REFERENCES release_services(id)
) ENGINE=InnoDB;
