-- Adds student submission and administrator decision metadata.
-- Existing payments keep their current status and receive NULL audit/source fields.
ALTER TABLE `payments`
  MODIFY COLUMN `payment_status`
    ENUM('Paid', 'Pending', 'Overdue', 'Rejected') DEFAULT 'Pending',
  ADD COLUMN `submitted_at` DATETIME NULL DEFAULT NULL AFTER `payment_date`,
  ADD COLUMN `payment_source`
    ENUM('Student Submission', 'Walk-in') NULL DEFAULT NULL AFTER `payment_method`,
  ADD COLUMN `verified_at` DATETIME NULL DEFAULT NULL,
  ADD COLUMN `verified_by` INT(11) NULL DEFAULT NULL,
  ADD COLUMN `rejected_at` DATETIME NULL DEFAULT NULL,
  ADD COLUMN `rejected_by` INT(11) NULL DEFAULT NULL,
  ADD COLUMN `rejection_reason` VARCHAR(1000) NULL DEFAULT NULL,
  ADD KEY `idx_payments_status_submitted` (`payment_status`, `submitted_at`),
  ADD KEY `idx_payments_verified_by` (`verified_by`),
  ADD KEY `idx_payments_rejected_by` (`rejected_by`),
  ADD CONSTRAINT `fk_payments_verified_by`
    FOREIGN KEY (`verified_by`) REFERENCES `users` (`user_id`)
    ON DELETE SET NULL ON UPDATE RESTRICT,
  ADD CONSTRAINT `fk_payments_rejected_by`
    FOREIGN KEY (`rejected_by`) REFERENCES `users` (`user_id`)
    ON DELETE SET NULL ON UPDATE RESTRICT;
