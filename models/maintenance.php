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
                m.request_date,
                m.maintenance_status,
                r.room_number,
                COALESCE(room_students.student_names, '') AS room_student_names
            FROM maintenance AS m
            LEFT JOIN rooms AS r ON r.room_id = m.room_id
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
        return ['Pending', 'In Progress', 'Completed'];
    }

    public static function getStats(PDO $connection): array
    {
        $statement = $connection->query(
            'SELECT
                COUNT(*) AS total_requests,
                COALESCE(SUM(maintenance_status = \'Pending\'), 0) AS pending_requests,
                COALESCE(SUM(maintenance_status = \'In Progress\'), 0) AS in_progress_requests,
                COALESCE(SUM(maintenance_status = \'Completed\'), 0) AS completed_requests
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
                OR room_students.student_names LIKE :student_name)';
            $parameters['request_id'] = '%' . $search . '%';
            $parameters['student_name'] = '%' . $search . '%';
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
