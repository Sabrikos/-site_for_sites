-- Approved additive schema: technical audit tables only, no client data changes.
CREATE TABLE IF NOT EXISTS destruction_runs (
    run_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    started_at DATETIME NOT NULL,
    finished_at DATETIME NULL,
    status VARCHAR(16) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS destruction_events (
    event_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    run_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subject_ref VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    instance_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    category_code VARCHAR(32) NOT NULL,
    system_code VARCHAR(16) NOT NULL,
    method_code VARCHAR(16) NOT NULL,
    reason_code VARCHAR(24) NOT NULL,
    destroyed_at DATETIME NOT NULL,
    UNIQUE KEY uq_destruction_operation (subject_ref, instance_id, category_code, method_code),
    INDEX idx_destruction_run (run_id, destroyed_at, event_id),
    CONSTRAINT fk_destruction_run FOREIGN KEY (run_id) REFERENCES destruction_runs(run_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS destruction_instances (
    subject_ref VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    instance_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS destruction_restorations (
    restoration_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subject_ref VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    previous_instance_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    instance_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    registered_at DATETIME NOT NULL,
    PRIMARY KEY (restoration_id, subject_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
