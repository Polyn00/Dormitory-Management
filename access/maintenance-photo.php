<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../models/maintenance.php';

$role = $_SESSION['role'] ?? null;
if (!in_array($role, ['admin', 'student'], true)) {
    http_response_code(404);
    exit;
}
require_login($role);
$id = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$connection = Database::connect();
$request = !$id ? null : ($role === 'admin'
    ? MaintenanceRequest::find($connection, $id)
    : MaintenanceRequest::findForStudentUser($connection, (int) $_SESSION['user_id'], $id));
$filename = $request['photo_filename'] ?? null;
if (!StudentProfileImage::isSafeFilename($filename)) {
    http_response_code(404);
    exit;
}
$path = MaintenanceRequest::PHOTO_DIRECTORY . '/' . $filename;
$stream = is_file($path) ? @fopen($path, 'rb') : false;
if ($stream === false) {
    http_response_code(404);
    exit;
}
$mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
header('Content-Type: ' . $mime[pathinfo($filename, PATHINFO_EXTENSION)]);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
fpassthru($stream);
fclose($stream);
