-- Adds prospective student/residency and rental agreement data.
-- Existing student statuses, occupancy types, and rent agreements remain NULL
-- for administrator review; historical bills and payments are not rewritten.
ALTER TABLE `students`
  ADD COLUMN `first_name` VARCHAR(100) NULL DEFAULT NULL AFTER `student_name`,
  ADD COLUMN `middle_name` VARCHAR(100) NULL DEFAULT NULL AFTER `first_name`,
  ADD COLUMN `last_name` VARCHAR(100) NULL DEFAULT NULL AFTER `middle_name`,
  ADD COLUMN `gender` ENUM('Female', 'Male', 'Non-binary', 'Prefer not to say') NULL DEFAULT NULL,
  ADD COLUMN `date_of_birth` DATE NULL DEFAULT NULL,
  ADD COLUMN `email_address` VARCHAR(254) NULL DEFAULT NULL,
  ADD COLUMN `home_address` VARCHAR(500) NULL DEFAULT NULL,
  ADD COLUMN `school_name` VARCHAR(200) NULL DEFAULT NULL,
  ADD COLUMN `course_program` VARCHAR(200) NULL DEFAULT NULL,
  ADD COLUMN `year_level` VARCHAR(50) NULL DEFAULT NULL,
  ADD COLUMN `emergency_contact_person` VARCHAR(150) NULL DEFAULT NULL,
  ADD COLUMN `emergency_contact_relationship` VARCHAR(100) NULL DEFAULT NULL,
  ADD COLUMN `emergency_contact_number` VARCHAR(30) NULL DEFAULT NULL,
  ADD COLUMN `residency_status` ENUM('Active', 'Pending', 'Inactive') NULL DEFAULT NULL,
  ADD COLUMN `occupancy_type` ENUM('Private Room', 'Shared Room') NULL DEFAULT NULL,
  ADD COLUMN `move_in_date` DATE NULL DEFAULT NULL,
  ADD COLUMN `move_out_date` DATE NULL DEFAULT NULL,
  ADD COLUMN `agreed_room_rent` DECIMAL(10,2) NULL DEFAULT NULL,
  ADD COLUMN `agreed_monthly_rent` DECIMAL(10,2) NULL DEFAULT NULL,
  ADD KEY `idx_students_room_residency_dates` (`room_number`, `residency_status`, `move_in_date`, `move_out_date`),
  ADD KEY `idx_students_residency_status` (`residency_status`);

-- All rooms have exactly one double-deck bed. Preserve over-capacity occupant
-- records if any exist; the application reports them for administrator review.
ALTER TABLE `rooms`
  MODIFY COLUMN `capacity` INT(11) NOT NULL DEFAULT 2;
UPDATE `rooms` SET `capacity` = 2 WHERE `capacity` > 2;
ALTER TABLE `rooms`
  ADD CONSTRAINT `chk_rooms_physical_capacity` CHECK (`capacity` BETWEEN 1 AND 2);

-- New booking snapshots are nullable so existing reservations retain their
-- original dates and status without inferred occupancy/rent terms.
ALTER TABLE `bookings`
  ADD COLUMN `occupancy_type` ENUM('Private Room', 'Shared Room') NULL DEFAULT NULL,
  ADD COLUMN `room_monthly_rent` DECIMAL(10,2) NULL DEFAULT NULL,
  ADD COLUMN `student_monthly_rent` DECIMAL(10,2) NULL DEFAULT NULL;

-- Existing monthly bills stay byte-for-byte unchanged; newly generated bills
-- record both the agreed student amount and the full room rate at bill time.
ALTER TABLE `student_monthly_bills`
  ADD COLUMN `occupancy_type` ENUM('Private Room', 'Shared Room') NULL DEFAULT NULL AFTER `monthly_rent`,
  ADD COLUMN `room_monthly_rent` DECIMAL(10,2) NULL DEFAULT NULL AFTER `occupancy_type`;

CREATE TABLE `student_residency_history` (
  `history_id` BIGINT(20) NOT NULL AUTO_INCREMENT,
  `student_id` INT(11) NOT NULL,
  `old_status` ENUM('Active', 'Pending', 'Inactive') NULL DEFAULT NULL,
  `new_status` ENUM('Active', 'Pending', 'Inactive') NOT NULL,
  `effective_date` DATE NOT NULL,
  `changed_by` INT(11) NOT NULL,
  `changed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`history_id`),
  KEY `idx_student_residency_history_student` (`student_id`, `changed_at`),
  CONSTRAINT `fk_student_residency_history_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_student_residency_history_admin` FOREIGN KEY (`changed_by`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `student_rental_agreement_history` (
  `agreement_id` BIGINT(20) NOT NULL AUTO_INCREMENT,
  `student_id` INT(11) NOT NULL,
  `occupancy_type` ENUM('Private Room', 'Shared Room') NOT NULL,
  `room_monthly_rent` DECIMAL(10,2) NOT NULL,
  `student_monthly_rent` DECIMAL(10,2) NOT NULL,
  `effective_date` DATE NOT NULL,
  `changed_by` INT(11) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`agreement_id`),
  KEY `idx_student_rental_history_student` (`student_id`, `effective_date`),
  CONSTRAINT `fk_student_rental_history_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_student_rental_history_admin` FOREIGN KEY (`changed_by`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
