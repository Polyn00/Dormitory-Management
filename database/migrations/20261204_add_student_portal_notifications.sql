CREATE TABLE IF NOT EXISTS `student_portal_notifications` (
  `notification_id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `student_id` int(11) NOT NULL,
  `notification_type` varchar(40) NOT NULL,
  `message` varchar(1000) NOT NULL,
  `related_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`notification_id`),
  KEY `idx_student_notifications_user_created` (`user_id`, `created_at`, `notification_id`),
  KEY `idx_student_notifications_student` (`student_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
