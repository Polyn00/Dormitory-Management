ALTER TABLE `users`
  ADD COLUMN `registration_room_id` int(11) DEFAULT NULL AFTER `registration_reviewed_at`,
  ADD KEY `idx_users_registration_room` (`registration_room_id`),
  ADD CONSTRAINT `fk_users_registration_room`
    FOREIGN KEY (`registration_room_id`) REFERENCES `rooms` (`room_id`)
    ON DELETE SET NULL ON UPDATE RESTRICT;
