ALTER TABLE `users`
  ADD COLUMN `registration_status` enum('Pending','Approved','Rejected') DEFAULT NULL AFTER `is_active`,
  ADD COLUMN `registration_reviewed_by` int(11) DEFAULT NULL AFTER `registration_status`,
  ADD COLUMN `registration_reviewed_at` datetime DEFAULT NULL AFTER `registration_reviewed_by`,
  ADD KEY `idx_users_registration_status` (`role`, `registration_status`, `is_active`),
  ADD KEY `idx_users_registration_reviewer` (`registration_reviewed_by`),
  ADD CONSTRAINT `fk_users_registration_reviewer`
    FOREIGN KEY (`registration_reviewed_by`) REFERENCES `users` (`user_id`)
    ON DELETE SET NULL ON UPDATE RESTRICT;
