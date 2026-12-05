CREATE TABLE IF NOT EXISTS booking_schedule_history (
    schedule_change_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    previous_check_in_date DATE NULL,
    revised_check_in_date DATE NOT NULL,
    reason VARCHAR(500) NOT NULL,
    changed_by INT NOT NULL,
    changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX booking_schedule_changes (booking_id, schedule_change_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS booking_actual_date_reviews (
    date_review_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    recorded_actual_date DATE NULL,
    proposed_actual_date DATE NOT NULL,
    review_note VARCHAR(500) NOT NULL,
    reviewed_by INT NOT NULL,
    reviewed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX booking_date_reviews (booking_id, date_review_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
