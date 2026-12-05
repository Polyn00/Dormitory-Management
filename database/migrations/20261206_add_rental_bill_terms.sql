-- Existing bills retain their original amounts and have no proration marker.
ALTER TABLE student_monthly_bills
    ADD COLUMN IF NOT EXISTS due_date DATE NULL,
    ADD COLUMN IF NOT EXISTS is_prorated TINYINT(1) NOT NULL DEFAULT 0;
