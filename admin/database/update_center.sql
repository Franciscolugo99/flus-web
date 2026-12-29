-- FLUS Update Center schema (idempotente, MariaDB 10.4 / 10.11 / 11.4)

CREATE TABLE IF NOT EXISTS uc_signing_keys (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kid VARCHAR(64) NOT NULL,
    public_pem TEXT NOT NULL,
    key_bits INT UNSIGNED NOT NULL DEFAULT 3072,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    notes VARCHAR(255) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at DATETIME DEFAULT NULL,
    UNIQUE KEY uq_uc_signing_keys_kid (kid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS uc_releases (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    release_id VARCHAR(120) NOT NULL,
    version VARCHAR(60) NOT NULL,
    engine_version VARCHAR(40) NOT NULL,
    package_type VARCHAR(20) NOT NULL DEFAULT 'incremental',
    update_strategy VARCHAR(30) NOT NULL DEFAULT 'A_FILES_ONLY',
    initial_channel VARCHAR(20) NOT NULL DEFAULT 'lab',
    active_channels_json VARCHAR(255) NOT NULL DEFAULT '["lab"]',
    modalities_json VARCHAR(120) NOT NULL DEFAULT '["web","server"]',
    source_sha VARCHAR(64) NOT NULL,
    base_ref VARCHAR(64) DEFAULT NULL,
    min_from_version VARCHAR(60) DEFAULT NULL,
    php_min VARCHAR(20) NOT NULL DEFAULT '8.2.0',
    mariadb_min VARCHAR(20) NOT NULL DEFAULT '10.4.0',
    allow_open_cash TINYINT(1) NOT NULL DEFAULT 1,
    release_notes TEXT DEFAULT NULL,
    kid VARCHAR(64) NOT NULL,
    zip_filename VARCHAR(190) NOT NULL,
    zip_sha256 CHAR(64) NOT NULL,
    zip_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    files_count INT UNSIGNED NOT NULL DEFAULT 0,
    migrations_count INT UNSIGNED NOT NULL DEFAULT 0,
    manifest_envelope_json LONGTEXT NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'published',
    revoked_reason VARCHAR(255) DEFAULT NULL,
    published_by VARCHAR(120) DEFAULT NULL,
    published_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at DATETIME DEFAULT NULL,
    UNIQUE KEY uq_uc_releases_release_id (release_id),
    KEY idx_uc_releases_status (status),
    KEY idx_uc_releases_version (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS uc_channel_promotions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    release_id VARCHAR(120) NOT NULL,
    from_channel VARCHAR(20) NOT NULL,
    to_channel VARCHAR(20) NOT NULL,
    zip_sha256 CHAR(64) NOT NULL,
    source_sha VARCHAR(64) NOT NULL,
    promoted_by VARCHAR(120) DEFAULT NULL,
    notes VARCHAR(255) DEFAULT NULL,
    promotion_envelope_json LONGTEXT DEFAULT NULL,
    promoted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_uc_promotions_release (release_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS uc_installation_updates (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    installation_uid VARCHAR(120) NOT NULL,
    client_id INT UNSIGNED DEFAULT NULL,
    business_label VARCHAR(190) NOT NULL,
    modality VARCHAR(20) NOT NULL DEFAULT 'web',
    channel VARCHAR(20) NOT NULL DEFAULT 'lab',
    install_secret VARCHAR(128) NOT NULL,
    install_secret_encrypted TINYINT(1) NOT NULL DEFAULT 0,
    commercial_version VARCHAR(60) DEFAULT NULL,
    engine_version VARCHAR(40) DEFAULT NULL,
    engine_build VARCHAR(60) DEFAULT NULL,
    client_version VARCHAR(60) DEFAULT NULL,
    sw_cache_version VARCHAR(120) DEFAULT NULL,
    agent_version VARCHAR(40) DEFAULT NULL,
    schema_provenance VARCHAR(60) DEFAULT NULL,
    schema_version VARCHAR(120) DEFAULT NULL,
    table_count INT UNSIGNED NOT NULL DEFAULT 0,
    trigger_count INT UNSIGNED NOT NULL DEFAULT 0,
    php_version VARCHAR(40) DEFAULT NULL,
    mariadb_version VARCHAR(80) DEFAULT NULL,
    open_cash_sessions INT UNSIGNED NOT NULL DEFAULT 0,
    disk_free_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_backup_at DATETIME DEFAULT NULL,
    last_backup_status VARCHAR(30) DEFAULT 'unknown',
    last_update_at DATETIME DEFAULT NULL,
    last_checkin_at DATETIME DEFAULT NULL,
    compatibility_status VARCHAR(30) NOT NULL DEFAULT 'unknown',
    compatibility_note VARCHAR(255) DEFAULT NULL,
    is_pilot TINYINT(1) NOT NULL DEFAULT 0,
    updates_paused TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_uc_inst_uid (installation_uid),
    KEY idx_uc_inst_channel (channel),
    KEY idx_uc_inst_modality (modality)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS uc_rollouts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    rollout_uid VARCHAR(64) NOT NULL,
    name VARCHAR(190) NOT NULL,
    release_id VARCHAR(120) NOT NULL,
    channel VARCHAR(20) NOT NULL,
    max_concurrency INT UNSIGNED NOT NULL DEFAULT 1,
    pilot_first TINYINT(1) NOT NULL DEFAULT 1,
    auto_pause_on_error TINYINT(1) NOT NULL DEFAULT 1,
    schedule_mode VARCHAR(30) NOT NULL DEFAULT 'now',
    scheduled_for DATETIME DEFAULT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'active',
    paused_reason VARCHAR(255) DEFAULT NULL,
    created_by VARCHAR(120) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_uc_rollout_uid (rollout_uid),
    KEY idx_uc_rollout_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS uc_jobs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    job_uid VARCHAR(64) NOT NULL,
    rollout_id BIGINT UNSIGNED DEFAULT NULL,
    installation_uid VARCHAR(120) NOT NULL,
    release_id VARCHAR(120) NOT NULL,
    target_version VARCHAR(60) NOT NULL,
    from_version VARCHAR(60) DEFAULT NULL,
    package_sha256 CHAR(64) NOT NULL,
    schedule_mode VARCHAR(30) NOT NULL DEFAULT 'now',
    scheduled_for DATETIME DEFAULT NULL,
    state VARCHAR(32) NOT NULL DEFAULT 'pending',
    mutation_phase VARCHAR(32) NOT NULL DEFAULT 'pre_db',
    backup_id VARCHAR(120) DEFAULT NULL,
    error_code VARCHAR(80) DEFAULT NULL,
    error_message VARCHAR(255) DEFAULT NULL,
    is_pilot_step TINYINT(1) NOT NULL DEFAULT 0,
    authorized_by VARCHAR(120) DEFAULT NULL,
    started_at DATETIME DEFAULT NULL,
    completed_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_uc_job_uid (job_uid),
    KEY idx_uc_job_inst_state (installation_uid, state),
    KEY idx_uc_job_rollout (rollout_id, state),
    KEY idx_uc_job_release (release_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS uc_job_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    job_uid VARCHAR(64) NOT NULL,
    installation_uid VARCHAR(120) NOT NULL,
    state VARCHAR(32) NOT NULL,
    detail VARCHAR(255) DEFAULT NULL,
    error_code VARCHAR(80) DEFAULT NULL,
    meta_json LONGTEXT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_uc_job_events_uid (job_uid, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS uc_api_nonces (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    installation_uid VARCHAR(120) NOT NULL,
    nonce VARCHAR(64) NOT NULL,
    request_ts INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_uc_nonce_inst (installation_uid, nonce),
    KEY idx_uc_nonce_ts (request_ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
