ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS actual_check_in_date DATE NULL AFTER check_in_date,
    ADD COLUMN IF NOT EXISTS actual_check_out_date DATE NULL AFTER check_out_date;

ALTER TABLE maintenance
    ADD COLUMN IF NOT EXISTS scheduled_date DATE NULL AFTER request_date,
    ADD COLUMN IF NOT EXISTS completed_date DATE NULL AFTER scheduled_date;
