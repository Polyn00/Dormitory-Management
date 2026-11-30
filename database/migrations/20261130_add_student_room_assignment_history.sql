-- Audit explicit administrator decisions that resolve legacy room conflicts.
CREATE TABLE student_room_assignment_history (
    assignment_history_id BIGINT(20) NOT NULL AUTO_INCREMENT,
    student_id INT(11) NOT NULL,
    old_room_number VARCHAR(20) NULL,
    new_room_number VARCHAR(20) NOT NULL,
    old_occupancy_type ENUM('Private Room', 'Shared Room') NULL,
    new_occupancy_type ENUM('Private Room', 'Shared Room') NOT NULL,
    old_room_monthly_rent DECIMAL(10,2) NULL,
    new_room_monthly_rent DECIMAL(10,2) NOT NULL,
    old_student_monthly_rent DECIMAL(10,2) NULL,
    new_student_monthly_rent DECIMAL(10,2) NOT NULL,
    old_move_in_date DATE NULL,
    old_move_out_date DATE NULL,
    new_move_in_date DATE NOT NULL,
    new_move_out_date DATE NULL,
    retained_booking_id INT(11) NULL,
    cancelled_booking_ids TEXT NOT NULL,
    decision_note VARCHAR(500) NOT NULL,
    changed_by INT(11) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (assignment_history_id),
    KEY idx_student_room_assignment_history (student_id, created_at),
    CONSTRAINT fk_student_room_assignment_history_student FOREIGN KEY (student_id)
        REFERENCES students (student_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_student_room_assignment_history_admin FOREIGN KEY (changed_by)
        REFERENCES users (user_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_student_room_assignment_history_booking FOREIGN KEY (retained_booking_id)
        REFERENCES bookings (booking_id) ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
