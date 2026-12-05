<?php
require_once __DIR__ . '/payment_image.php';

final class PaymentConfiguration
{
    public const FIELDS = ['gcash_account_name', 'gcash_account_number', 'cash_instructions', 'gcash_instructions'];

    public static function get(PDO $connection): array
    {
        $row = $connection->query(
            'SELECT gcash_account_name, gcash_account_number, cash_instructions, gcash_instructions,
                    qr_filename IS NOT NULL AS has_qr FROM payment_configuration WHERE configuration_id = 1'
        )->fetch();
        return $row ?: array_fill_keys(self::FIELDS, '') + ['has_qr' => false];
    }

    public static function hasGCash(array $configuration): bool
    {
        return $configuration['gcash_account_name'] !== '' && $configuration['gcash_account_number'] !== '';
    }

    public static function save(PDO $connection, array $configuration, array $file, bool $removeQr): void
    {
        $name = $configuration['gcash_account_name'];
        $number = $configuration['gcash_account_number'];
        if (mb_strlen($name, 'UTF-8') > 150 || ($number !== '' && preg_match('/\A(?:09[0-9]{9}|\+639[0-9]{9})\z/D', $number) !== 1)) {
            throw new DomainException('Enter an account name up to 150 characters and a valid GCash mobile number (09… or +639…).');
        }
        if (($name === '') !== ($number === '')) {
            throw new DomainException('Enter both the official GCash account name and number, or clear both to disable GCash submissions.');
        }
        foreach (['cash_instructions', 'gcash_instructions'] as $field) {
            if (mb_strlen($configuration[$field], 'UTF-8') > 1000) {
                throw new DomainException('Keep each set of payment instructions within 1,000 characters.');
            }
        }
        $hasUpload = ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if ($hasUpload && ($removeQr || !self::hasGCash($configuration))) {
            throw new DomainException('Enter the official GCash account details and choose either to upload or remove the QR code.');
        }
        $upload = null;
        $connection->beginTransaction();
        try {
            $connection->exec(
                'INSERT INTO payment_configuration (configuration_id) VALUES (1)
                 ON DUPLICATE KEY UPDATE configuration_id = VALUES(configuration_id)'
            );
            $previous = $connection->query(
                'SELECT gcash_account_number, qr_filename FROM payment_configuration WHERE configuration_id = 1 FOR UPDATE'
            )->fetch();
            $upload = $hasUpload ? PaymentImage::storeUpload($file) : null;
            $preserveQr = !$removeQr && $number !== '' && $number === $previous['gcash_account_number'];
            $filename = $upload ?? ($preserveQr ? $previous['qr_filename'] : null);
            $statement = $connection->prepare(
                'UPDATE payment_configuration
                 SET gcash_account_name = :gcash_account_name, gcash_account_number = :gcash_account_number,
                     cash_instructions = :cash_instructions, gcash_instructions = :gcash_instructions,
                     qr_filename = :qr_filename
                 WHERE configuration_id = 1'
            );
            $statement->execute($configuration + ['qr_filename' => $filename]);
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            PaymentImage::delete($upload);
            throw $exception;
        }
        if ($previous['qr_filename'] !== $filename) {
            PaymentImage::delete($previous['qr_filename']);
        }
    }
}
