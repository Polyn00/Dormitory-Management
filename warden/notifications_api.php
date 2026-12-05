<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/admin_notification.php';
require_once __DIR__ . '/../models/notification_destination.php';

require_login('admin');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

$connection = Database::connect();
$userId = (int) $_SESSION['user_id'];
$respond = static function (array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
};

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $notifications = AdminNotification::getForUser($connection, $userId);
        $respond([
            'notifications' => $notifications,
            'unread_count' => AdminNotification::getUnreadCount($connection, $userId),
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        $respond(['error' => 'Method not allowed.'], 405);
    }

    try {
        $request = json_decode((string) file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        $respond(['error' => 'The notification request is invalid.'], 400);
    }
    if (!is_array($request)) {
        $respond(['error' => 'The notification request is invalid.'], 400);
    }

    $expectedToken = $_SESSION['admin_portal_csrf'] ?? '';
    $submittedToken = $request['csrf_token'] ?? '';
    if (!is_string($expectedToken) || $expectedToken === ''
        || !is_string($submittedToken) || !hash_equals($expectedToken, $submittedToken)) {
        $respond(['error' => 'Your session token expired. Refresh the page and try again.'], 403);
    }

    $action = $request['action'] ?? '';
    $destination = null;
    if ($action === 'mark-all-read') {
        AdminNotification::markAllRead($connection, $userId);
    } elseif ($action === 'mark-read' || $action === 'open') {
        $notificationId = filter_var($request['notification_id'] ?? null, FILTER_VALIDATE_INT);
        if ($notificationId === false || $notificationId < 1) {
            $respond(['error' => 'Select a valid notification.'], 400);
        }
        if ($action === 'open') {
            $destination = NotificationDestination::forNotification($connection, 'admin', $userId, $notificationId);
            if ($destination === null) {
                $respond(['error' => 'This notification is unavailable.'], 404);
            }
        }
        AdminNotification::markRead($connection, $userId, $notificationId);
    } else {
        $respond(['error' => 'The requested notification action is invalid.'], 400);
    }

    $respond([
        'notifications' => AdminNotification::getForUser($connection, $userId),
        'unread_count' => AdminNotification::getUnreadCount($connection, $userId),
        'destination' => $destination,
    ]);
} catch (Throwable $exception) {
    error_log('Administrator portal notification request failed: ' . $exception->getMessage());
    $respond(['error' => 'Notifications could not be loaded or updated. Please try again.'], 500);
}
