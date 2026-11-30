-- Record which administrator explicitly reconciled a legacy payment month.
ALTER TABLE payments
    ADD COLUMN billing_month_reconciled_at DATETIME NULL AFTER billing_month,
    ADD COLUMN billing_month_reconciled_by INT NULL AFTER billing_month_reconciled_at,
    ADD KEY idx_payments_billing_month_reconciled_by (billing_month_reconciled_by),
    ADD CONSTRAINT fk_payments_billing_month_reconciled_by FOREIGN KEY (billing_month_reconciled_by)
        REFERENCES users (user_id) ON DELETE SET NULL;
