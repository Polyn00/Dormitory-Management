-- Add public contact-person and separate official Facebook/Messenger destinations after the base public-room migration.
ALTER TABLE `dormitory_settings`
  ADD COLUMN `contact_person` VARCHAR(150) NULL DEFAULT NULL AFTER `dormitory_name`,
  ADD COLUMN `facebook_page_url` VARCHAR(500) NULL DEFAULT NULL AFTER `facebook_messenger_url`,
  ADD COLUMN `messenger_url` VARCHAR(500) NULL DEFAULT NULL AFTER `facebook_page_url`;
