<?php
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/room_photo.php';

$photoIdInput = $_GET['photo_id'] ?? null;
$photoId = is_string($photoIdInput) || is_int($photoIdInput)
    ? filter_var($photoIdInput, FILTER_VALIDATE_INT)
    : false;
if ($photoId === false || $photoId < 1) {
    http_response_code(404);
    exit;
}

$photo = RoomPhoto::findPublic(Database::connect(), (int) $photoId);
$extensionsByMime = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
];
if ($photo === null
    || !StudentProfileImage::isSafeFilename($photo['stored_filename'] ?? null)
    || !isset($extensionsByMime[$photo['mime_type'] ?? ''])) {
    http_response_code(404);
    exit;
}

$directory = realpath(__DIR__ . '/../storage/private/room-photos');
$path = $directory === false
    ? false
    : realpath($directory . DIRECTORY_SEPARATOR . $photo['stored_filename']);
$directoryPrefix = $directory === false ? '' : rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
if ($path === false
    || $directoryPrefix === ''
    || strncmp(strtolower($path), strtolower($directoryPrefix), strlen($directoryPrefix)) !== 0
    || !is_file($path)) {
    error_log('Room photo file is missing or outside private photo storage for photo ID ' . (int) $photoId . '.');
    http_response_code(404);
    exit;
}

$actualMime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
if ($actualMime !== $photo['mime_type']) {
    error_log('Room photo content type does not match stored metadata for photo ID ' . (int) $photoId . '.');
    http_response_code(404);
    exit;
}

try {
    StudentProfileImage::validate($path, (int) filesize($path));
} catch (DomainException $exception) {
    error_log('Stored room photo failed image validation for photo ID ' . (int) $photoId . '.');
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $photo['mime_type']);
header('Content-Length: ' . (string) filesize($path));
header('Content-Disposition: inline; filename="room-photo-' . (int) $photoId . '.' . $extensionsByMime[$photo['mime_type']] . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=86400');
readfile($path);
