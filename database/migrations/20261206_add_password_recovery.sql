CREATE TABLE IF NOT EXISTS password_reset_challenges (
    challenge_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    user_id INT NULL,
    email_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    otp_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    account_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    expires_at DATETIME NOT NULL,
    failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    resend_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    accepted_at DATETIME NULL,
    verified_at DATETIME NULL,
    consumed_at DATETIME NULL,
    invalidated_at DATETIME NULL,
    KEY idx_reset_email (email_key, invalidated_at),
    KEY idx_reset_expires (expires_at),
    CONSTRAINT fk_reset_student FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS password_reset_rate_limits (
    bucket_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    window_started_at INT UNSIGNED NOT NULL,
    last_requested_at INT UNSIGNED NOT NULL DEFAULT 0,
    request_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    KEY idx_reset_rate_window (window_started_at)
) ENGINE=InnoDB;
