<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/student_profile_image.php';

$notFound = static function (): never {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    exit('Not found');
};
if (empty($_SESSION['user_id'])) $notFound();
$studentId = filter_input(INPUT_GET, 'student_id', FILTER_VALIDATE_INT);
if (!$studentId || $studentId < 1) $notFound();
$connection = Database::connect();
$userId = (int) $_SESSION['user_id'];
$account = $connection->prepare('SELECT role,is_active FROM users WHERE user_id=:uid LIMIT 1');
$account->execute(['uid' => $userId]);
$user = $account->fetch();
if (!$user || (int) $user['is_active'] !== 1 || !in_array($user['role'], ['admin', 'student'], true)) $notFound();
if ($user['role'] === 'admin') {
    $query = $connection->prepare('SELECT profile_picture_path FROM students WHERE student_id=:sid');
    $query->execute(['sid' => $studentId]);
} else {
    $query = $connection->prepare('SELECT s.profile_picture_path FROM students s
        INNER JOIN users u ON u.user_id=s.user_id AND u.role=\'student\' AND u.is_active=1
        WHERE s.student_id=:sid AND s.user_id=:uid
        AND (SELECT COUNT(*) FROM students own_link WHERE own_link.user_id=s.user_id)=1');
    $query->execute(['sid' => $studentId, 'uid' => $userId]);
}
$filename = $query->fetchColumn();
if (!StudentProfileImage::isSafeFilename(is_string($filename) ? $filename : null)) $notFound();
$path = __DIR__ . '/../storage/private/student_profiles/' . $filename;
if (!is_file($path) || filesize($path) > StudentProfileImage::MAX_BYTES) $notFound();
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($path);
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || @getimagesize($path) === false) $notFound();
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Cache-Control: private, no-store, max-age=0');
readfile($path);
