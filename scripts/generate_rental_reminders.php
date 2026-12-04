<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

date_default_timezone_set('Asia/Manila');
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/payment.php';

$connection = Database::connect();
$connection->exec("SET time_zone = '+08:00'");
$users = $connection->query(
    'SELECT user_id
     FROM users
     WHERE role = \'student\' AND is_active = 1
     ORDER BY user_id'
)->fetchAll(PDO::FETCH_COLUMN);

try {
    foreach ($users as $userId) {
        Payment::generatePortalRentalReminderNotifications($connection, (int) $userId);
    }
    echo 'Processed rental reminders for ' . count($users) . ' active student account(s).' . PHP_EOL;
} catch (Throwable $exception) {
    error_log('DormEase rental reminder job failed: ' . $exception->getMessage());
    fwrite(STDERR, 'Rental reminders could not be processed.' . PHP_EOL);
    exit(1);
}
