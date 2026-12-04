-- Add public room details and contact channels without changing existing room records.
ALTER TABLE `rooms`
  ADD COLUMN `description` TEXT NULL DEFAULT NULL AFTER `status`,
  ADD COLUMN `amenities` TEXT NULL DEFAULT NULL AFTER `description`;

CREATE TABLE `room_photos` (
  `photo_id` INT(11) NOT NULL AUTO_INCREMENT,
  `room_id` INT(11) NOT NULL,
  `stored_filename` VARCHAR(53) NOT NULL,
  `mime_type` VARCHAR(30) NOT NULL,
  `is_primary` TINYINT(1) NOT NULL DEFAULT 0,
  `sort_order` INT(10) UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`photo_id`),
  UNIQUE KEY `uq_room_photos_stored_filename` (`stored_filename`),
  KEY `idx_room_photos_room_primary_order` (`room_id`, `is_primary`, `sort_order`, `photo_id`),
  CONSTRAINT `fk_room_photos_room`
    FOREIGN KEY (`room_id`) REFERENCES `rooms` (`room_id`)
    ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `dormitory_settings`
  MODIFY COLUMN `address` VARCHAR(500) NULL DEFAULT NULL,
  ADD COLUMN `facebook_messenger_url` VARCHAR(500) NULL DEFAULT NULL AFTER `email_address`,
  ADD COLUMN `visiting_hours` VARCHAR(255) NULL DEFAULT NULL AFTER `facebook_messenger_url`;
