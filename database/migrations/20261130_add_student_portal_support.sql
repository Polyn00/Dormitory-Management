-- Backward-compatible additions for student portal ownership and payment references.
ALTER TABLE maintenance
    ADD COLUMN student_id INT NULL AFTER room_id,
    ADD COLUMN issue_category VARCHAR(40) NULL AFTER student_id,
    ADD COLUMN issue_title VARCHAR(150) NULL AFTER issue_category,
    MODIFY maintenance_status ENUM('Pending','In Progress','Completed','Resolved','Rejected') DEFAULT 'Pending',
    ADD KEY idx_maintenance_student (student_id),
    ADD CONSTRAINT fk_maintenance_student FOREIGN KEY (student_id)
        REFERENCES students (student_id) ON DELETE SET NULL;

ALTER TABLE payments
    ADD COLUMN reference_number VARCHAR(100) NULL AFTER payment_method;
