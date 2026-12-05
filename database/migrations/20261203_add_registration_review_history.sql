ALTER TABLE `users`
  ADD COLUMN `registration_rejection_reason` text DEFAULT NULL AFTER `registration_reviewed_at`;

CREATE TABLE `public_registration_review_history` (
  `registration_review_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `username` varchar(50) NOT NULL,
  `full_name` varchar(100) NOT NULL,
  `email_address` varchar(254) NOT NULL,
  `selected_room_number` varchar(20) DEFAULT NULL,
  `registration_status` enum('Approved','Rejected') NOT NULL,
  `rejection_reason` text DEFAULT NULL,
  `reviewer_id` int(11) NOT NULL,
  `reviewer_name` varchar(100) NOT NULL,
  `reviewed_at` datetime NOT NULL,
  PRIMARY KEY (`registration_review_id`),
  KEY `idx_public_registration_history_user` (`user_id`),
  KEY `idx_public_registration_history_status_date` (`registration_status`, `reviewed_at`),
  KEY `idx_public_registration_history_reviewer` (`reviewer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
