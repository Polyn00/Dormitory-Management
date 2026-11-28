-- Adds a distinct Rejected value without changing existing booking rows or statuses.
-- Rejected is appended so the existing ENUM values retain their ordinal positions.
ALTER TABLE `bookings`
    MODIFY COLUMN `booking_status`
        ENUM('Pending', 'Approved', 'Cancelled', 'Rejected')
        NULL DEFAULT 'Pending';
