<?php

final class StudentProfileImage
{
    public const MAX_BYTES = 2097152;

    /** Validate image contents and return the canonical, safe file extension. */
    public static function validate(string $temporaryPath, int $reportedSize): string
    {
        $actualSize = is_file($temporaryPath) ? filesize($temporaryPath) : false;
        if ($reportedSize < 1 || $reportedSize > self::MAX_BYTES || $actualSize === false
            || $actualSize < 1 || $actualSize > self::MAX_BYTES || $actualSize !== $reportedSize) {
            throw new DomainException('Choose an image smaller than 2 MB.');
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($temporaryPath);
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($extensions[$mime])) throw new DomainException('Use a JPG, PNG, or WebP image.');
        $image = @getimagesize($temporaryPath);
        if ($image === false || ($image['mime'] ?? null) !== $mime) throw new DomainException('The uploaded file is not a valid image.');
        $width = (int) $image[0]; $height = (int) $image[1];
        if ($width < 1 || $height < 1 || $width > 6000 || $height > 6000 || $width * $height > 25000000) {
            throw new DomainException('The image dimensions are too large.');
        }
        return $extensions[$mime];
    }

    public static function storeUploaded(array $file, string $directory): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !isset($file['tmp_name'], $file['size']) || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new DomainException('The profile image could not be uploaded. Please try again.');
        }
        $extension = self::validate((string) $file['tmp_name'], (int) $file['size']);
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('The private image directory could not be created.');
        }
        $filename = bin2hex(random_bytes(24)) . '.' . $extension;
        if (!move_uploaded_file((string) $file['tmp_name'], rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename)) {
            throw new RuntimeException('The profile image could not be stored.');
        }
        return $filename;
    }

    public static function isSafeFilename(?string $filename): bool
    {
        return is_string($filename) && preg_match('/\A[a-f0-9]{48}\.(?:jpg|png|webp)\z/D', $filename) === 1;
    }

    public static function delete(?string $filename, string $directory): void
    {
        if (!self::isSafeFilename($filename)) return;
        $path = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;
        if (is_file($path)) @unlink($path);
    }
}
