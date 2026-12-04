<?php
require_once __DIR__ . '/database.php';

class AdminNotification
{
    public static function recordForAdministrators(
        PDO $connection,
        string $type,
        string $title,
        string $message,
        ?int $relatedId,
        string $deduplicationKey
    ): void {
        if ($type === '' || strlen($type) > 40
            || $title === '' || strlen($title) > 150
            || $message === '' || strlen($message) > 1000
            || $deduplicationKey === '' || strlen($deduplicationKey) > 190) {
            throw new InvalidArgumentException('Administrator notification content is invalid.');
        }

        $administrators = $connection->query(
            'SELECT user_id FROM users WHERE role = \'admin\' AND is_active = 1 ORDER BY user_id'
        )->fetchAll(PDO::FETCH_COLUMN);
        if ($administrators === []) {
            return;
        }

        $insert = $connection->prepare(
            'INSERT INTO admin_portal_notifications
                (user_id, notification_type, title, message, related_id, deduplication_key)
             VALUES
                (:user_id, :notification_type, :title, :message, :related_id, :deduplication_key)
             ON DUPLICATE KEY UPDATE notification_id = notification_id'
        );
        foreach ($administrators as $userId) {
            $insert->execute([
                'user_id' => (int) $userId,
                'notification_type' => $type,
                'title' => $title,
                'message' => $message,
                'related_id' => $relatedId,
                'deduplication_key' => $deduplicationKey,
            ]);
        }
    }

    public static function getForUser(PDO $connection, int $userId, int $limit = 25): array
    {
        $limit = max(1, min(100, $limit));
        $statement = $connection->prepare(
            'SELECT notification_id, notification_type, title, message, related_id, created_at, read_at
             FROM admin_portal_notifications
             WHERE user_id = :user_id
             ORDER BY created_at DESC, notification_id DESC
             LIMIT ' . $limit
        );
        $statement->execute(['user_id' => $userId]);
        return $statement->fetchAll();
    }

    public static function getUnreadCount(PDO $connection, int $userId): int
    {
        $statement = $connection->prepare(
            'SELECT COUNT(*) FROM admin_portal_notifications
             WHERE user_id = :user_id AND read_at IS NULL'
        );
        $statement->execute(['user_id' => $userId]);
        return (int) $statement->fetchColumn();
    }

    public static function markRead(PDO $connection, int $userId, int $notificationId): void
    {
        $statement = $connection->prepare(
            'UPDATE admin_portal_notifications
             SET read_at = COALESCE(read_at, CURRENT_TIMESTAMP)
             WHERE notification_id = :notification_id AND user_id = :user_id'
        );
        $statement->execute([
            'notification_id' => $notificationId,
            'user_id' => $userId,
        ]);
    }

    public static function markAllRead(PDO $connection, int $userId): void
    {
        $statement = $connection->prepare(
            'UPDATE admin_portal_notifications
             SET read_at = CURRENT_TIMESTAMP
             WHERE user_id = :user_id AND read_at IS NULL'
        );
        $statement->execute(['user_id' => $userId]);
    }
}
