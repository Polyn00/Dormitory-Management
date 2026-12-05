<?php

final class NotificationDestination
{
    public static function forNotification(PDO $connection, string $role, int $userId, int $notificationId): ?string
    {
        $table = match ($role) {
            'admin' => 'admin_portal_notifications',
            'student' => 'student_portal_notifications',
            default => throw new InvalidArgumentException('A portal role is required.'),
        };
        $statement = $connection->prepare(
            "SELECT notification_type, related_id FROM $table
             WHERE user_id = :user_id AND notification_id = :notification_id"
        );
        $statement->execute(['user_id' => $userId, 'notification_id' => $notificationId]);
        $notification = $statement->fetch();
        if ($notification === false) {
            return null;
        }

        $type = $notification['notification_type'];
        $relatedId = (int) $notification['related_id'];

        if ($role === 'admin' && $type === 'Registration') {
            return self::registrationDestination($connection, $relatedId);
        }
        $record = match ($type) {
            'Booking' => ['bookings', 'booking_id', 'bookings.php', 'booking'],
            'Payment' => ['payments', 'payment_id', 'payments.php', 'payment'],
            'Maintenance' => ['maintenance', 'maintenance_id', 'maintenance.php', 'maintenance'],
            default => null,
        };
        if ($record === null) {
            return $role === 'admin' ? 'dashboard.php' : match ($type) {
                'Registration', 'Identity verification' => 'profile.php',
                'Room assignment', 'Move-in' => 'room.php',
                'Monthly billing', 'Payment reminder' => 'payments.php',
                default => 'dashboard.php',
            };
        }

        [$recordTable, $key, $module, $anchor] = $record;
        if ($relatedId < 1) {
            return $module;
        }
        $sql = "SELECT record.$key FROM $recordTable AS record";
        $params = ['record_id' => $relatedId];
        if ($role === 'student') {
            $sql .= " INNER JOIN students AS owner ON owner.student_id = record.student_id
                      WHERE record.$key = :record_id AND owner.user_id = :user_id
                        AND (SELECT COUNT(*) FROM students AS linked WHERE linked.user_id = owner.user_id) = 1";
            $params['user_id'] = $userId;
        } else {
            $sql .= " WHERE record.$key = :record_id";
        }
        $lookup = $connection->prepare($sql);
        $lookup->execute($params);
        if ($lookup->fetchColumn() === false) {
            return $module;
        }

        return $role === 'admin'
            ? $module . '?action=view&id=' . $relatedId
            : $module . ($type === 'Maintenance' ? '?id=' . $relatedId : '') . '#' . $anchor . '-' . $relatedId;
    }

    private static function registrationDestination(PDO $connection, int $relatedId): string
    {
        $statement = $connection->prepare(
            "SELECT u.registration_status,
                    (SELECT CASE WHEN COUNT(*) = 1 THEN MIN(s.student_id) END
                     FROM students AS s WHERE s.user_id = u.user_id) AS student_id
             FROM users AS u WHERE u.user_id = :user_id AND u.role = 'student'"
        );
        $statement->execute(['user_id' => $relatedId]);
        $account = $statement->fetch();
        if ($account && $account['registration_status'] === 'Pending') {
            return 'students.php#registration-' . $relatedId;
        }
        if ($account && $account['student_id'] !== null) {
            return 'students.php?action=view&id=' . (int) $account['student_id'];
        }
        return 'students.php#pending-registrations-title';
    }
}
