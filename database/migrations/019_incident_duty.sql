CREATE TABLE IF NOT EXISTS incident_duty_shifts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    service_id BIGINT UNSIGNED NOT NULL,
    assignee_id BIGINT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    UNIQUE KEY duty_scope(tenant_id,project_id,id),
    UNIQUE KEY duty_start(tenant_id,project_id,service_id,starts_at),
    FOREIGN KEY(tenant_id,project_id,service_id) REFERENCES release_services(tenant_id,project_id,id),
    FOREIGN KEY(tenant_id,assignee_id) REFERENCES accounts(tenant_id,id),
    FOREIGN KEY(tenant_id,created_by) REFERENCES accounts(tenant_id,id),
    CHECK(starts_at<ends_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS incident_duty_delegations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    shift_id BIGINT UNSIGNED NOT NULL,
    delegate_id BIGINT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    UNIQUE KEY delegate_start(tenant_id,project_id,shift_id,starts_at),
    FOREIGN KEY(tenant_id,project_id,shift_id) REFERENCES incident_duty_shifts(tenant_id,project_id,id),
    FOREIGN KEY(tenant_id,delegate_id) REFERENCES accounts(tenant_id,id),
    FOREIGN KEY(tenant_id,created_by) REFERENCES accounts(tenant_id,id),
    CHECK(starts_at<ends_at)
) ENGINE=InnoDB;
