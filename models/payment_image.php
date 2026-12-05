<?php
require_once __DIR__ . '/student_profile_image.php';

final class PaymentImage
{
    private const MEDIA_TYPES = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    private const DIRECTORY = __DIR__ . '/../storage/private/payment_images';

    public static function storeUpload(array $file): string
    {
        if (in_array($file['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new DomainException('Choose an image up to 2 MB.');
        }
        $path = $file['tmp_name'] ?? null;
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
            throw new DomainException('Upload a JPG, PNG, or WebP image as proof of payment or as the GCash QR code.');
        }
        try {
            return StudentProfileImage::storeUploaded($file, self::DIRECTORY);
        } catch (RuntimeException $exception) {
            error_log('Payment image storage failed: ' . $exception->getMessage());
            throw new DomainException('The image could not be stored. Please try again.');
        }
    }

    public static function delete(?string $filename): void
    {
        StudentProfileImage::delete($filename, self::DIRECTORY);
    }

    public static function send(?string $filename): void
    {
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        if (!StudentProfileImage::isSafeFilename($filename)) {
            http_response_code(404);
            return;
        }
        $path = self::DIRECTORY . '/' . $filename;
        $stream = is_file($path) ? @fopen($path, 'rb') : false;
        if ($stream === false) {
            http_response_code(404);
            return;
        }
        $stat = fstat($stream);
        header('Content-Type: ' . self::MEDIA_TYPES[pathinfo($filename, PATHINFO_EXTENSION)]);
        header('Content-Length: ' . $stat['size']);
        fpassthru($stream);
        fclose($stream);
    }
}
