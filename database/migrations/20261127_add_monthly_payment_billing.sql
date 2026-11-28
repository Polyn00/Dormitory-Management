-- Adds month-level rent snapshots while leaving existing payments unassigned.
ALTER TABLE `payments`
  ADD COLUMN `billing_month` DATE NULL DEFAULT NULL AFTER `payment_date`,
  ADD KEY `idx_payments_student_billing_status`
    (`student_id`, `billing_month`, `payment_status`);

CREATE TABLE `student_monthly_bills` (
  `student_id` INT(11) NOT NULL,
  `billing_month` DATE NOT NULL,
  `monthly_rent` DECIMAL(10,2) NOT NULL,
  PRIMARY KEY (`student_id`, `billing_month`),
  CONSTRAINT `fk_student_monthly_bills_student`
    FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `payments`
  ADD CONSTRAINT `fk_payments_monthly_bill`
    FOREIGN KEY (`student_id`, `billing_month`)
    REFERENCES `student_monthly_bills` (`student_id`, `billing_month`)
    ON DELETE RESTRICT ON UPDATE RESTRICT;
