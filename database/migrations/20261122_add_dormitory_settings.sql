ALTER TABLE `users`
  ADD COLUMN `full_name` varchar(100) DEFAULT NULL AFTER `username`,
  ADD COLUMN `email_address` varchar(254) DEFAULT NULL AFTER `full_name`;

CREATE TABLE `dormitory_settings` (
  `settings_id` tinyint(3) unsigned NOT NULL,
  `dormitory_name` varchar(150) NOT NULL,
  `address` varchar(255) NOT NULL,
  `contact_number` varchar(30) DEFAULT NULL,
  `email_address` varchar(254) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `confirm_settings_save` tinyint(1) NOT NULL DEFAULT 1,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`settings_id`),
  CONSTRAINT `chk_dormitory_settings_singleton` CHECK (`settings_id` = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
