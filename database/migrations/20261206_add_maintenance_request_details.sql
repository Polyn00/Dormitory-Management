ALTER TABLE maintenance
    ADD COLUMN IF NOT EXISTS priority ENUM('Low', 'Normal', 'High', 'Urgent') NULL AFTER issue_title,
    ADD COLUMN IF NOT EXISTS photo_filename VARCHAR(53) NULL AFTER issue_description,
    ADD COLUMN IF NOT EXISTS admin_remarks TEXT NULL AFTER maintenance_status;
