<?php
require_once __DIR__ . '/database.php';

class Room
{
    private static function roomSelectSql(): string
    {
        return <<<'SQL'
            SELECT
                r.room_id,
                r.room_number,
                r.capacity,
                r.monthly_rent,
                r.status AS stored_status,
                COALESCE(occupancy.occupied_beds, 0) AS occupied_beds,
                COALESCE(reservations.reserved_beds, 0) AS reserved_beds,
                GREATEST(
                    r.capacity - COALESCE(occupancy.occupied_beds, 0)
                    - COALESCE(reservations.reserved_beds, 0), 0
                ) AS available_beds,
                CASE
                    WHEN r.status = 'Maintenance' OR EXISTS (
                        SELECT 1 FROM maintenance AS m
                        WHERE m.room_id = r.room_id AND m.maintenance_status = 'In Progress'
                    ) THEN 'Maintenance'
                    WHEN COALESCE(occupancy.occupied_beds, 0)
                            + COALESCE(reservations.reserved_beds, 0) >= r.capacity THEN 'Full'
                    ELSE 'Available'
                END AS effective_status
            FROM rooms AS r
            LEFT JOIN (
                SELECT room_number, COUNT(*) AS occupied_beds
                FROM students
                WHERE room_number IS NOT NULL AND room_number <> ''
                GROUP BY room_number
            ) AS occupancy ON occupancy.room_number = r.room_number
            LEFT JOIN (
                SELECT b.room_id, COUNT(DISTINCT b.student_id) AS reserved_beds
                FROM bookings AS b
                INNER JOIN rooms AS booked_room ON booked_room.room_id = b.room_id
                INNER JOIN students AS booked_student ON booked_student.student_id = b.student_id
                WHERE b.booking_status = 'Approved'
                  AND COALESCE(b.check_in_date, b.booking_date) <= CURDATE()
                  AND (b.check_out_date IS NULL OR b.check_out_date > CURDATE())
                  AND (
                      booked_student.room_number IS NULL
                      OR booked_student.room_number <> booked_room.room_number
                  )
                GROUP BY b.room_id
            ) AS reservations ON reservations.room_id = r.room_id
        SQL;
    }

    public static function statuses(): array
    {
        return ['Available', 'Full', 'Maintenance'];
    }

    public static function getNextRoomNumber(PDO $connection): string
    {
        $statement = $connection->query(<<<'SQL'
            SELECT CAST(GREATEST(100, COALESCE(MAX(CAST(room_number AS DECIMAL(20, 0))), 100)) + 1 AS CHAR)
            FROM (
                SELECT room_number FROM rooms
                UNION ALL
                SELECT room_number FROM students
            ) AS room_numbers
            WHERE room_number REGEXP '^[0-9]+$'
        SQL);
        $roomNumber = (string) $statement->fetchColumn();

        self::validateGeneratedRoomNumber($roomNumber);

        return $roomNumber;
    }

    public static function createWithNextRoomNumber(PDO $connection, array $room): string
    {
        $lockName = 'dormitory_rooms_room_number_generator';
        $lock = $connection->prepare('SELECT GET_LOCK(:lock_name, 10)');
        $lock->execute(['lock_name' => $lockName]);

        if ((int) $lock->fetchColumn() !== 1) {
            throw new DomainException('Room number generation is busy. Please try again.');
        }

        try {
            $connection->beginTransaction();
            $roomNumber = self::getNextRoomNumber($connection);

            if ($roomNumber !== $room['room_number']) {
                throw new DomainException('The suggested room number changed. Review the new number and submit again.');
            }

            $statement = $connection->prepare(
                'INSERT INTO rooms (room_number, capacity, monthly_rent, status)
                 VALUES (:room_number, :capacity, :monthly_rent, :status)'
            );
            $statement->execute([
                'room_number' => $roomNumber,
                'capacity' => $room['capacity'],
                'monthly_rent' => $room['monthly_rent'],
                'status' => $room['status'],
            ]);
            $connection->commit();

            return $roomNumber;
        } catch (PDOException | DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        } finally {
            $release = $connection->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => $lockName]);
        }
    }

    private static function validateGeneratedRoomNumber(string $roomNumber): void
    {
        $length = preg_match_all('/./u', $roomNumber);
        if ($roomNumber === ''
            || $length === false
            || $length > 20
            || preg_match('/^\d+$/D', $roomNumber) !== 1) {
            throw new DomainException('A valid room number could not be generated. Please contact the administrator.');
        }
    }

    public static function getStats(PDO $connection): array
    {
        $statement = $connection->query(
            'SELECT
                COUNT(*) AS total_rooms,
                COALESCE(SUM(capacity), 0) AS total_beds,
                COALESCE(SUM(occupied_beds), 0) AS occupied_beds,
                COALESCE(SUM(CASE WHEN effective_status = \'Maintenance\' THEN 0 ELSE available_beds END), 0) AS vacant_beds
             FROM (' . self::roomSelectSql() . ') AS room_rows'
        );

        return $statement->fetch();
    }

    public static function getRooms(PDO $connection, string $search = '', string $status = ''): array
    {
        $sql = 'SELECT * FROM (' . self::roomSelectSql() . ') AS room_rows';
        $conditions = [];
        $parameters = [];

        if ($search !== '') {
            $conditions[] = 'room_number LIKE :search';
            $parameters['search'] = '%' . $search . '%';
        }

        if ($status !== '') {
            $conditions[] = 'effective_status = :status';
            $parameters['status'] = $status;
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $sql .= ' ORDER BY room_number';
        $statement = $connection->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll();
    }

    public static function find(PDO $connection, int $roomId): ?array
    {
        $statement = $connection->prepare(
            'SELECT * FROM (' . self::roomSelectSql() . ') AS room_rows WHERE room_id = :room_id'
        );
        $statement->execute(['room_id' => $roomId]);
        $room = $statement->fetch();

        return $room === false ? null : $room;
    }

    public static function getOccupants(PDO $connection, string $roomNumber): array
    {
        $statement = $connection->prepare(
            'SELECT student_id, student_name, contact_number
             FROM students
             WHERE room_number = :room_number
             ORDER BY student_name, student_id'
        );
        $statement->execute(['room_number' => $roomNumber]);

        return $statement->fetchAll();
    }

    public static function countOccupants(PDO $connection, string $roomNumber): int
    {
        $statement = $connection->prepare(
            'SELECT COUNT(*) FROM students WHERE room_number = :room_number'
        );
        $statement->execute(['room_number' => $roomNumber]);

        return (int) $statement->fetchColumn();
    }

    public static function refreshStatus(PDO $connection, int $roomId): void
    {
        $room = self::find($connection, $roomId);
        if ($room === null || $room['stored_status'] === 'Maintenance') {
            return;
        }

        $status = (int) $room['occupied_beds'] + (int) $room['reserved_beds'] >= (int) $room['capacity']
            ? 'Full'
            : 'Available';

        if ($status !== $room['stored_status']) {
            $statement = $connection->prepare(
                'UPDATE rooms SET status = :status WHERE room_id = :room_id'
            );
            $statement->execute([
                'status' => $status,
                'room_id' => $roomId,
            ]);
        }
    }

    public static function getReferenceCounts(PDO $connection, int $roomId): array
    {
        $references = [];
        foreach (['bookings', 'maintenance'] as $table) {
            $statement = $connection->prepare(
                'SELECT COUNT(*) FROM ' . $table . ' WHERE room_id = :room_id'
            );
            $statement->execute(['room_id' => $roomId]);
            $references[$table] = (int) $statement->fetchColumn();
        }

        return $references;
    }

    public static function create(PDO $connection, array $room): void
    {
        $statement = $connection->prepare(
            'INSERT INTO rooms (room_number, capacity, monthly_rent, status)
             VALUES (:room_number, :capacity, :monthly_rent, :status)'
        );
        $statement->execute([
            'room_number' => $room['room_number'],
            'capacity' => $room['capacity'],
            'monthly_rent' => $room['monthly_rent'],
            'status' => $room['status'],
        ]);
    }

    public static function update(PDO $connection, int $roomId, array $room): void
    {
        $connection->beginTransaction();

        try {
            $statement = $connection->prepare(
                'SELECT room_number FROM rooms WHERE room_id = :room_id FOR UPDATE'
            );
            $statement->execute(['room_id' => $roomId]);
            $existingRoomNumber = $statement->fetchColumn();

            if ($existingRoomNumber === false) {
                throw new DomainException('This room no longer exists.');
            }

            $occupantCount = self::countOccupants($connection, (string) $existingRoomNumber);
            if ((int) $room['capacity'] < $occupantCount) {
                throw new DomainException('Capacity cannot be lower than the number of current occupants.');
            }

            if (strcasecmp((string) $existingRoomNumber, $room['room_number']) !== 0) {
                $newRoomOccupantCount = self::countOccupants($connection, $room['room_number']);
                if ($occupantCount > 0 || $newRoomOccupantCount > 0) {
                    throw new DomainException('The room number cannot be changed while students are assigned to either room number.');
                }
            }

            $update = $connection->prepare(
                'UPDATE rooms
                 SET room_number = :room_number, capacity = :capacity,
                     monthly_rent = :monthly_rent, status = :status
                 WHERE room_id = :room_id'
            );
            $update->execute([
                'room_number' => $room['room_number'],
                'capacity' => $room['capacity'],
                'monthly_rent' => $room['monthly_rent'],
                'status' => $room['status'],
                'room_id' => $roomId,
            ]);

            $connection->commit();
        } catch (PDOException | DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public static function deleteSafely(PDO $connection, int $roomId): array
    {
        $connection->beginTransaction();

        try {
            $statement = $connection->prepare(
                'SELECT room_number FROM rooms WHERE room_id = :room_id FOR UPDATE'
            );
            $statement->execute(['room_id' => $roomId]);
            $roomNumber = $statement->fetchColumn();

            if ($roomNumber === false) {
                $connection->rollBack();
                return ['success' => false, 'message' => 'This room no longer exists.'];
            }

            $occupantCount = self::countOccupants($connection, (string) $roomNumber);
            $references = self::getReferenceCounts($connection, $roomId);

            if ($occupantCount > 0 || $references['bookings'] > 0 || $references['maintenance'] > 0) {
                $connection->rollBack();
                return [
                    'success' => false,
                    'message' => 'This room cannot be deleted while students, booking records, or maintenance records refer to it.',
                ];
            }

            $delete = $connection->prepare('DELETE FROM rooms WHERE room_id = :room_id');
            $delete->execute(['room_id' => $roomId]);
            $connection->commit();

            return ['success' => true, 'message' => 'Room deleted.'];
        } catch (PDOException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }
}
