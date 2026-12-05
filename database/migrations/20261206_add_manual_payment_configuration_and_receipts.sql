-- Existing payment rows keep their references and statuses.
-- Only new GCash submissions write the unique canonical key.
ALTER TABLE payments
    ADD COLUMN IF NOT EXISTS gcash_reference_key VARBINARY(100) NULL,
    ADD UNIQUE INDEX IF NOT EXISTS uq_payments_gcash_reference_key (gcash_reference_key);

CREATE TABLE IF NOT EXISTS payment_configuration (
    configuration_id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    gcash_account_name VARCHAR(150) NOT NULL DEFAULT '',
    gcash_account_number VARCHAR(15) NOT NULL DEFAULT '',
    cash_instructions VARCHAR(1000) NOT NULL DEFAULT '',
    gcash_instructions VARCHAR(1000) NOT NULL DEFAULT '',
    qr_filename VARCHAR(64) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS payment_receipts (
    payment_id INT NOT NULL PRIMARY KEY,
    filename VARCHAR(64) NOT NULL,
    CONSTRAINT fk_payment_receipts_payment FOREIGN KEY (payment_id)
        REFERENCES payments (payment_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
