ALTER TABLE users
    ADD COLUMN IF NOT EXISTS password_change_required TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS student_password_reset_history (
    reset_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_user_id INT NOT NULL,
    administrator_user_id INT NOT NULL,
    reset_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_password_reset_student (student_user_id, reset_at),
    CONSTRAINT fk_password_reset_student FOREIGN KEY (student_user_id) REFERENCES users (user_id),
    CONSTRAINT fk_password_reset_admin FOREIGN KEY (administrator_user_id) REFERENCES users (user_id)
) ENGINE=InnoDB;
