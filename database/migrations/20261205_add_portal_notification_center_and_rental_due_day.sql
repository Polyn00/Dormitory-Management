ALTER TABLE `student_portal_notifications`
  ADD COLUMN `title` varchar(150) DEFAULT NULL AFTER `notification_type`,
  ADD COLUMN `read_at` timestamp NULL DEFAULT NULL AFTER `created_at`,
  ADD COLUMN `deduplication_key` varchar(190) DEFAULT NULL AFTER `related_id`;

UPDATE `student_portal_notifications`
SET `title` = CASE `notification_type`
  WHEN 'Identity verification' THEN 'Identity Verification Update'
  WHEN 'Booking' THEN 'Booking Update'
  WHEN 'Room assignment' THEN 'Room Assignment Update'
  WHEN 'Move-in' THEN 'Move-in Confirmed'
  ELSE `notification_type`
END
WHERE `title` IS NULL;

ALTER TABLE `student_portal_notifications`
  MODIFY COLUMN `title` varchar(150) NOT NULL,
  ADD UNIQUE KEY `uq_student_notifications_deduplication` (`user_id`, `deduplication_key`),
  ADD KEY `idx_student_notifications_user_read_created` (`user_id`, `read_at`, `created_at`);

ALTER TABLE `dormitory_settings`
  ADD COLUMN `rental_due_day` tinyint(3) unsigned DEFAULT NULL AFTER `confirm_settings_save`;
