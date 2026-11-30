<?php
require_once __DIR__ . '/database.php';

class MaintenanceRequest
{
    private static function requestSelectSql(): string
    {
        return <<<'SQL'
            SELECT
                m.maintenance_id,
                m.room_id,
                m.issue_description,
                m.issue_category,
                m.issue_title,
                m.student_id,
                m.request_date,
                m.maintenance_status,
                r.room_number,
                s.student_name AS submitted_by_student,
                COALESCE(room_students.student_names, '') AS room_student_names
            FROM maintenance AS m
            LEFT JOIN rooms AS r ON r.room_id = m.room_id
            LEFT JOIN students AS s ON s.student_id = m.student_id
            LEFT JOIN (
                SELECT
                    room_number,
                    GROUP_CONCAT(student_name ORDER BY student_id SEPARATOR ', ') AS student_names
                FROM students
                WHERE room_number IS NOT NULL AND room_number <> ''
                GROUP BY room_number
            ) AS room_students ON room_students.room_number = r.room_number
        SQL;
    }

    public static function statuses(): array
    {
        return ['Pending', 'In Progress', 'Resolved', 'Rejected', 'Completed'];
    }

    public static function getStats(PDO $connection): array
    {
        $statement = $connection->query(
            'SELECT
                COUNT(*) AS total_requests,
                COALESCE(SUM(maintenance_status = \'Pending\'), 0) AS pending_requests,
                COALESCE(SUM(maintenance_status = \'In Progress\'), 0) AS in_progress_requests,
                COALESCE(SUM(maintenance_status IN (\'Completed\', \'Resolved\')), 0) AS completed_requests
             FROM maintenance'
        );

        return $statement->fetch();
    }

    public static function getRequests(PDO $connection, string $search = '', string $status = ''): array
    {
        $sql = self::requestSelectSql();
        $conditions = [];
        $parameters = [];

        if ($search !== '') {
            $conditions[] = '(CAST(m.maintenance_id AS CHAR) LIKE :request_id
                OR room_students.student_names LIKE :student_name
                OR s.student_name LIKE :owner_name)';
            $parameters['request_id'] = '%' . $search . '%';
            $parameters['student_name'] = '%' . $search . '%';
            $parameters['owner_name'] = '%' . $search . '%';
        }

        if ($status !== '') {
            $conditions[] = 'm.maintenance_status = :status';
            $parameters['status'] = $status;
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $sql .= ' ORDER BY m.request_date DESC, m.maintenance_id DESC';
        $statement = $connection->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll();
    }

    public static function find(PDO $connection, int $maintenanceId): ?array
    {
        $statement = $connection->prepare(
            self::requestSelectSql() . ' WHERE m.maintenance_id = :maintenance_id'
        );
        $statement->execute(['maintenance_id' => $maintenanceId]);
        $request = $statement->fetch();

        return $request === false ? null : $request;
    }

    public static function getForStudentUser(PDO $connection, int $userId): array
    {
        $statement = $connection->prepare(self::requestSelectSql() . '
            INNER JOIN users AS owner_user ON owner_user.user_id = s.user_id
            WHERE owner_user.user_id = :user_id AND owner_user.role = \'student\' AND owner_user.is_active = 1
            ORDER BY m.request_date DESC, m.maintenance_id DESC');
        $statement->execute(['user_id' => $userId]);
        return $statement->fetchAll();
    }

    public static function createForStudent(PDO $connection, int $userId, array $data): void
    {
        $category = trim((string) ($data['category'] ?? ''));
        $title = trim((string) ($data['title'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));
        $categories = ['Electrical', 'Plumbing', 'Furniture', 'Internet', 'Door or Lock', 'Other'];
        if (!in_array($category, $categories, true) || strlen($title) < 3 || strlen($title) > 150
            || strlen($description) < 10 || strlen($description) > 5000) {
            throw new DomainException('Enter a valid category, title, and description (10–5000 characters).');
        }
        $connection->beginTransaction();
        try {
            $query = $connection->prepare('SELECT s.student_id, r.room_id,
                EXISTS(SELECT 1 FROM bookings b INNER JOIN rooms booked_room ON booked_room.room_id=b.room_id
                    WHERE b.student_id=s.student_id AND b.booking_status=\'Approved\'
                      AND COALESCE(b.check_in_date,b.booking_date)<=CURDATE()
                      AND (b.check_out_date IS NULL OR b.check_out_date>CURDATE())
                      AND booked_room.room_number<>s.room_number) AS assignment_conflict
                FROM students s
                INNER JOIN users u ON u.user_id=s.user_id AND u.role=\'student\' AND u.is_active=1
                LEFT JOIN rooms r ON r.room_number=s.room_number
                WHERE u.user_id=:user_id ORDER BY s.student_id LIMIT 2 FOR UPDATE');
            $query->execute(['user_id' => $userId]);
            $matches = $query->fetchAll();
            if (count($matches) !== 1 || empty($matches[0]['room_id'])) {
                throw new DomainException('A verified room assignment is required before a maintenance request can be submitted. Contact the administrator to review your room record.');
            }
            if ((int) $matches[0]['assignment_conflict'] === 1) {
                throw new DomainException('Your profile and approved booking list different rooms. An administrator must resolve the assignment before this request can be routed.');
            }
            $insert = $connection->prepare('INSERT INTO maintenance
                (room_id, student_id, issue_category, issue_title, issue_description, request_date, maintenance_status)
                VALUES (:room_id, :student_id, :category, :title, :description, CURDATE(), \'Pending\')');
            $insert->execute(['room_id' => $matches[0]['room_id'], 'student_id' => $matches[0]['student_id'],
                'category' => $category, 'title' => $title, 'description' => $description]);
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $exception;
        }
    }

    public static function updateStatus(PDO $connection, int $maintenanceId, string $status): void
    {
        if (!in_array($status, self::statuses(), true)) {
            throw new DomainException('Select a valid maintenance status.');
        }

        $connection->beginTransaction();

        try {
            $existing = $connection->prepare(
                'SELECT maintenance_id
                 FROM maintenance
                 WHERE maintenance_id = :maintenance_id
                 FOR UPDATE'
            );
            $existing->execute(['maintenance_id' => $maintenanceId]);
            if ($existing->fetchColumn() === false) {
                throw new DomainException('The maintenance request could not be found.');
            }

            $update = $connection->prepare(
                'UPDATE maintenance
                 SET maintenance_status = :status
                 WHERE maintenance_id = :maintenance_id'
            );
            $update->execute([
                'status' => $status,
                'maintenance_id' => $maintenanceId,
            ]);
            $connection->commit();
        } catch (PDOException | DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }
}
