<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/room.php';

class Booking
{
    private static function bookingSelectSql(): string
    {
        return <<<'SQL'
            SELECT
                b.booking_id,
                b.student_id,
                s.student_name,
                s.contact_number,
                s.room_number AS assigned_room_number,
                b.room_id,
                r.room_number,
                r.capacity AS room_capacity,
                r.monthly_rent,
                r.status AS room_status,
                b.booking_date,
                b.check_in_date,
                b.check_out_date,
                b.booking_status AS stored_status,
                CASE
                    WHEN b.booking_status = 'Approved'
                        AND b.check_out_date IS NOT NULL
                        AND b.check_out_date < CURDATE() THEN 'Completed'
                    ELSE b.booking_status
                END AS effective_status
            FROM bookings AS b
            INNER JOIN students AS s ON s.student_id = b.student_id
            INNER JOIN rooms AS r ON r.room_id = b.room_id
        SQL;
    }

    public static function statuses(): array
    {
        return ['Pending', 'Approved', 'Completed', 'Rejected', 'Cancelled'];
    }

    public static function currentDate(PDO $connection): string
    {
        return (string) $connection->query('SELECT CURDATE()')->fetchColumn();
    }

    public static function supportsRejectedStatus(PDO $connection): bool
    {
        $statement = $connection->prepare(
            'SELECT COLUMN_TYPE
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table_name
               AND COLUMN_NAME = :column_name'
        );
        $statement->execute([
            'table_name' => 'bookings',
            'column_name' => 'booking_status',
        ]);
        $columnType = $statement->fetchColumn();

        return is_string($columnType) && strpos($columnType, "'Rejected'") !== false;
    }

    public static function getStats(PDO $connection): array
    {
        $statement = $connection->query(
            'SELECT
                COUNT(*) AS total_bookings,
                COALESCE(SUM(effective_status = \'Pending\'), 0) AS pending_requests,
                COALESCE(SUM(effective_status = \'Approved\'), 0) AS approved_bookings,
                COALESCE(SUM(effective_status = \'Rejected\'), 0) AS rejected_bookings
             FROM (' . self::bookingSelectSql() . ') AS booking_rows'
        );

        return $statement->fetch();
    }

    public static function getBookings(PDO $connection, array $filters = []): array
    {
        $sql = 'SELECT * FROM (' . self::bookingSelectSql() . ') AS booking_rows';
        $conditions = [];
        $parameters = [];

        if (!empty($filters['search'])) {
            $conditions[] = '(student_name LIKE :student_search OR CAST(booking_id AS CHAR) LIKE :id_search)';
            $search = '%' . $filters['search'] . '%';
            $parameters['student_search'] = $search;
            $parameters['id_search'] = $search;
        }

        if (!empty($filters['status'])) {
            $conditions[] = 'effective_status = :status';
            $parameters['status'] = $filters['status'];
        }

        if (!empty($filters['room_id'])) {
            $conditions[] = 'room_id = :room_id';
            $parameters['room_id'] = $filters['room_id'];
        }

        if (!empty($filters['booking_date'])) {
            $conditions[] = 'booking_date = :booking_date';
            $parameters['booking_date'] = $filters['booking_date'];
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $sql .= ' ORDER BY booking_date DESC, booking_id DESC';
        $statement = $connection->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll();
    }

    public static function find(PDO $connection, int $bookingId): ?array
    {
        $statement = $connection->prepare(
            'SELECT * FROM (' . self::bookingSelectSql() . ') AS booking_rows
             WHERE booking_id = :booking_id'
        );
        $statement->execute(['booking_id' => $bookingId]);
        $booking = $statement->fetch();

        return $booking === false ? null : $booking;
    }

    public static function getStudents(PDO $connection): array
    {
        return $connection->query(
            'SELECT student_id, student_name, contact_number, room_number
             FROM students
             ORDER BY student_name, student_id'
        )->fetchAll();
    }

    public static function getRooms(PDO $connection): array
    {
        return $connection->query(
            'SELECT room_id, room_number, capacity, status
             FROM rooms
             ORDER BY room_number'
        )->fetchAll();
    }

    public static function approve(PDO $connection, int $bookingId): void
    {
        $connection->beginTransaction();

        try {
            $booking = self::findForUpdate($connection, $bookingId);
            if ($booking === null) {
                throw new DomainException('This booking no longer exists.');
            }
            if ($booking['booking_status'] !== 'Pending') {
                throw new DomainException('Only pending bookings can be approved.');
            }
            if ($booking['check_out_date'] !== null
                && $booking['check_out_date'] < self::currentDate($connection)) {
                throw new DomainException('A booking with a past check-out date cannot be approved.');
            }

            self::lockRooms($connection, [(int) $booking['room_id']]);
            self::lockStudents($connection, [(int) $booking['student_id']]);
            $range = self::bookingRange($booking);
            self::assertNoStudentConflict(
                $connection,
                (int) $booking['student_id'],
                $range['start'],
                $range['end'],
                $bookingId
            );
            self::assertRoomCapacity(
                $connection,
                (int) $booking['room_id'],
                (int) $booking['student_id'],
                $range['start'],
                $range['end'],
                $bookingId
            );

            $update = $connection->prepare(
                'UPDATE bookings SET booking_status = \'Approved\' WHERE booking_id = :booking_id'
            );

            $update->execute(['booking_id' => $bookingId]);
            Room::refreshStatus($connection, (int) $booking['room_id']);
            $connection->commit();
        } catch (PDOException | DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public static function reject(PDO $connection, int $bookingId): void
    {
        if (!self::supportsRejectedStatus($connection)) {
            throw new DomainException('The database migration for the Rejected status has not been applied.');
        }

        self::changeStatus($connection, $bookingId, 'Rejected', ['Pending']);
    }

    public static function cancel(PDO $connection, int $bookingId): void
    {
        self::changeStatus($connection, $bookingId, 'Cancelled', ['Pending', 'Approved']);
    }

    public static function update(PDO $connection, int $bookingId, array $bookingData): void
    {
        $connection->beginTransaction();

        try {
            $booking = self::findForUpdate($connection, $bookingId);
            if ($booking === null) {
                throw new DomainException('This booking no longer exists.');
            }
            if (!self::canEdit($booking)) {
                throw new DomainException('Completed, rejected, and cancelled bookings cannot be edited.');
            }

            self::lockRooms($connection, [
                (int) $booking['room_id'],
                (int) $bookingData['room_id'],
            ]);
            self::lockStudents($connection, [
                (int) $booking['student_id'],
                (int) $bookingData['student_id'],
            ]);

            self::assertNoStudentConflict(
                $connection,
                (int) $bookingData['student_id'],
                $bookingData['check_in_date'] ?? $bookingData['booking_date'],
                $bookingData['check_out_date'] ?? '9999-12-31',
                $bookingId
            );

            self::assertRoomCapacity(
                $connection,
                (int) $bookingData['room_id'],
                (int) $bookingData['student_id'],
                $bookingData['check_in_date'] ?? $bookingData['booking_date'],
                $bookingData['check_out_date'] ?? '9999-12-31',
                $bookingId
            );

            $update = $connection->prepare(
                'UPDATE bookings
                 SET student_id = :student_id, room_id = :room_id,
                     booking_date = :booking_date, check_in_date = :check_in_date,
                     check_out_date = :check_out_date
                 WHERE booking_id = :booking_id'
            );
            $update->execute([
                'student_id' => $bookingData['student_id'],
                'room_id' => $bookingData['room_id'],
                'booking_date' => $bookingData['booking_date'],
                'check_in_date' => $bookingData['check_in_date'],
                'check_out_date' => $bookingData['check_out_date'],
                'booking_id' => $bookingId,
            ]);

            if ($booking['booking_status'] === 'Approved') {
                Room::refreshStatus($connection, (int) $booking['room_id']);
                Room::refreshStatus($connection, (int) $bookingData['room_id']);
            }

            $connection->commit();
        } catch (PDOException | DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public static function canEdit(array $booking): bool
    {
        return $booking['stored_status'] === 'Pending'
            || ($booking['stored_status'] === 'Approved' && $booking['effective_status'] === 'Approved');
    }

    public static function canCancel(array $booking): bool
    {
        return in_array($booking['stored_status'], ['Pending', 'Approved'], true)
            && $booking['effective_status'] !== 'Completed';
    }

    private static function changeStatus(PDO $connection, int $bookingId, string $newStatus, array $allowedStatuses): void
    {
        $connection->beginTransaction();

        try {
            $booking = self::findForUpdate($connection, $bookingId);
            if ($booking === null) {
                throw new DomainException('This booking no longer exists.');
            }
            if (!in_array($booking['booking_status'], $allowedStatuses, true)
                || ($booking['effective_status'] ?? '') === 'Completed') {
                throw new DomainException('This booking cannot be changed from its current status.');
            }

            self::lockRooms($connection, [(int) $booking['room_id']]);
            self::lockStudents($connection, [(int) $booking['student_id']]);

            $update = $connection->prepare(
                'UPDATE bookings SET booking_status = :status WHERE booking_id = :booking_id'
            );
            $update->execute([
                'status' => $newStatus,
                'booking_id' => $bookingId,
            ]);
            if ($booking['booking_status'] === 'Approved') {
                Room::refreshStatus($connection, (int) $booking['room_id']);
            }
            $connection->commit();
        } catch (PDOException | DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    private static function findForUpdate(PDO $connection, int $bookingId): ?array
    {
        $statement = $connection->prepare(
            'SELECT b.booking_id, b.student_id, b.room_id, b.booking_date,
                    b.check_in_date, b.check_out_date, b.booking_status,
                    CASE
                        WHEN b.booking_status = \'Approved\'
                            AND b.check_out_date IS NOT NULL
                            AND b.check_out_date < CURDATE() THEN \'Completed\'
                        ELSE b.booking_status
                    END AS effective_status
             FROM bookings AS b
             WHERE b.booking_id = :booking_id
             FOR UPDATE'
        );
        $statement->execute(['booking_id' => $bookingId]);
        $booking = $statement->fetch();

        return $booking === false ? null : $booking;
    }

    private static function lockRooms(PDO $connection, array $roomIds): void
    {
        $roomIds = array_values(array_unique(array_map('intval', $roomIds)));
        sort($roomIds, SORT_NUMERIC);

        $statement = $connection->prepare('SELECT room_id FROM rooms WHERE room_id = :room_id FOR UPDATE');
        foreach ($roomIds as $roomId) {
            $statement->execute(['room_id' => $roomId]);
            if ($statement->fetchColumn() === false) {
                throw new DomainException('The selected room no longer exists.');
            }
        }
    }

    private static function lockStudents(PDO $connection, array $studentIds): void
    {
        $studentIds = array_values(array_unique(array_map('intval', $studentIds)));
        sort($studentIds, SORT_NUMERIC);

        $statement = $connection->prepare(
            'SELECT student_id FROM students WHERE student_id = :student_id FOR UPDATE'
        );
        foreach ($studentIds as $studentId) {
            $statement->execute(['student_id' => $studentId]);
            if ($statement->fetchColumn() === false) {
                throw new DomainException('The selected student no longer exists.');
            }
        }
    }

    private static function bookingRange(array $booking): array
    {
        return [
            'start' => $booking['check_in_date'] ?? $booking['booking_date'],
            'end' => $booking['check_out_date'] ?? '9999-12-31',
        ];
    }

    private static function assertNoStudentConflict(
        PDO $connection,
        int $studentId,
        string $rangeStart,
        string $rangeEnd,
        int $excludedBookingId
    ): void {
        $statement = $connection->prepare(
            'SELECT COUNT(*)
             FROM bookings
             WHERE student_id = :student_id
               AND booking_id <> :booking_id
               AND booking_status IN (\'Pending\', \'Approved\')
               AND COALESCE(check_out_date, \'9999-12-31\') > :range_start
               AND COALESCE(check_in_date, booking_date) < :range_end'
        );
        $statement->execute([
            'student_id' => $studentId,
            'booking_id' => $excludedBookingId,
            'range_start' => $rangeStart,
            'range_end' => $rangeEnd,
        ]);

        if ((int) $statement->fetchColumn() > 0) {
            throw new DomainException('This student already has a pending or approved booking for overlapping dates.');
        }
    }

    private static function assertRoomCapacity(
        PDO $connection,
        int $roomId,
        int $studentId,
        string $rangeStart,
        string $rangeEnd,
        int $excludedBookingId
    ): void {
        $roomStatement = $connection->prepare(
            'SELECT room_number, capacity
             FROM rooms
             WHERE room_id = :room_id
             FOR UPDATE'
        );
        $roomStatement->execute(['room_id' => $roomId]);
        $room = $roomStatement->fetch();

        if ($room === false) {
            throw new DomainException('The selected room no longer exists.');
        }
        if (Room::find($connection, $roomId)['effective_status'] === 'Maintenance') {
            throw new DomainException('A room under maintenance cannot accept an approved booking.');
        }

        $occupiedStatement = $connection->prepare(
            'SELECT COUNT(*) FROM students WHERE room_number = :room_number'
        );
        $occupiedStatement->execute(['room_number' => $room['room_number']]);
        $occupiedBeds = (int) $occupiedStatement->fetchColumn();

        $studentRoomStatement = $connection->prepare(
            'SELECT room_number FROM students WHERE student_id = :student_id'
        );
        $studentRoomStatement->execute(['student_id' => $studentId]);
        $studentRoomNumber = $studentRoomStatement->fetchColumn();
        if ($studentRoomNumber === false) {
            throw new DomainException('The selected student no longer exists.');
        }
        $additionalBed = strcasecmp((string) $studentRoomNumber, (string) $room['room_number']) === 0 ? 0 : 1;

        $reservationStatement = $connection->prepare(
            'SELECT COUNT(DISTINCT b.student_id)
             FROM bookings AS b
             INNER JOIN students AS s ON s.student_id = b.student_id
             WHERE b.room_id = :room_id
               AND b.booking_id <> :booking_id
               AND b.booking_status = \'Approved\'
               AND COALESCE(b.check_out_date, \'9999-12-31\') > :range_start
               AND COALESCE(b.check_in_date, b.booking_date) < :range_end
               AND (s.room_number IS NULL OR s.room_number <> :room_number)'
        );
        $reservationStatement->execute([
            'room_id' => $roomId,
            'booking_id' => $excludedBookingId,
            'range_start' => $rangeStart,
            'range_end' => $rangeEnd,
            'room_number' => $room['room_number'],
        ]);
        $reservedBeds = (int) $reservationStatement->fetchColumn();

        if ($occupiedBeds + $reservedBeds + $additionalBed > (int) $room['capacity']) {
            throw new DomainException('The requested room does not have enough capacity for these dates.');
        }
    }
}
