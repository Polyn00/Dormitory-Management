<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/room.php';
require_once __DIR__ . '/student.php';
require_once __DIR__ . '/admin_notification.php';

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
                b.occupancy_type,
                b.room_monthly_rent,
                b.student_monthly_rent,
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

    public static function createForStudent(PDO $connection, int $userId, array $bookingData): void
    {
        $roomId = filter_var($bookingData['room_id'] ?? null, FILTER_VALIDATE_INT);
        $occupancyType = $bookingData['occupancy_type'] ?? null;
        $checkInDate = $bookingData['check_in_date'] ?? null;
        $checkOutDate = $bookingData['check_out_date'] ?? null;

        if ($roomId === false || $roomId < 1
            || !is_string($occupancyType)
            || !in_array($occupancyType, Room::occupancyTypes(), true)) {
            throw new DomainException('Select a valid room and occupancy type.');
        }

        $parseDate = static function ($value): ?string {
            if (!is_string($value)) {
                return null;
            }

            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            $dateErrors = DateTimeImmutable::getLastErrors();
            if ($date === false
                || ($dateErrors !== false
                    && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
                || $date->format('Y-m-d') !== $value) {
                return null;
            }

            return $value;
        };
        $checkInDate = $parseDate($checkInDate);
        $checkOutDate = $checkOutDate === null ? null : $parseDate($checkOutDate);
        $currentDate = self::currentDate($connection);

        if ($checkInDate === null || $checkInDate < $currentDate
            || ($bookingData['check_out_date'] ?? null) !== null && $checkOutDate === null
            || ($checkOutDate !== null && $checkOutDate <= $checkInDate)) {
            throw new DomainException('Enter a valid move-in date and an optional later move-out date.');
        }

        $connection->beginTransaction();

        try {
            $rangeEnd = $checkOutDate ?? '9999-12-31';
            $placement = Room::assertCanAllocate(
                $connection,
                (int) $roomId,
                $occupancyType,
                $checkInDate,
                $rangeEnd
            );
            $room = Room::find($connection, (int) $roomId);
            $requestedBeds = $occupancyType === 'Private Room' ? 2 : 1;
            if ($room === null || $room['effective_status'] !== 'Available'
                || (int) $room['available_beds'] < $requestedBeds) {
                throw new DomainException('This room is full or unavailable and cannot accept a booking request.');
            }

            $studentQuery = $connection->prepare(
                'SELECT s.student_id, s.student_name, u.registration_status
                 FROM students AS s
                 INNER JOIN users AS u
                   ON u.user_id = s.user_id
                  AND u.role = \'student\'
                  AND u.is_active = 1
                 WHERE u.user_id = :user_id
                 ORDER BY s.student_id
                 LIMIT 2
                 FOR UPDATE'
            );
            $studentQuery->execute(['user_id' => $userId]);
            $students = $studentQuery->fetchAll();
            if (count($students) !== 1) {
                throw new DomainException('An active student account linked to exactly one student record is required to request a room.');
            }
            $studentId = (int) $students[0]['student_id'];
            if ($students[0]['registration_status'] === 'Rejected') {
                throw new DomainException('Booking requests are unavailable because identity verification was rejected. Contact the dormitory administrator.');
            }

            self::assertNoStudentConflict(
                $connection,
                $studentId,
                $checkInDate,
                $rangeEnd,
                0
            );

            $insert = $connection->prepare(
                'INSERT INTO bookings (
                    student_id, room_id, booking_date, check_in_date, check_out_date,
                    booking_status, occupancy_type, room_monthly_rent, student_monthly_rent
                 ) VALUES (
                    :student_id, :room_id, CURDATE(), :check_in_date, :check_out_date,
                    \'Pending\', :occupancy_type, :room_monthly_rent, :student_monthly_rent
                 )'
            );
            $insert->execute([
                'student_id' => $studentId,
                'room_id' => (int) $roomId,
                'check_in_date' => $checkInDate,
                'check_out_date' => $checkOutDate,
                'occupancy_type' => $occupancyType,
                'room_monthly_rent' => $placement['monthly_rent'],
                'student_monthly_rent' => $placement['student_monthly_rent'],
            ]);
            $bookingId = (int) $connection->lastInsertId();
            Student::recordPortalNotification(
                $connection,
                $userId,
                $studentId,
                'Booking',
                'Your booking request #' . $bookingId . ' was submitted and is pending administrator review.',
                $bookingId,
                'Booking Request Submitted'
            );
            AdminNotification::recordForAdministrators(
                $connection,
                'Booking',
                'New Booking Request',
                $students[0]['student_name'] . ' submitted a booking request for Room '
                    . $room['room_number'] . ' (booking #' . $bookingId . ').',
                $bookingId,
                'booking-submitted:' . $bookingId
            );

            $connection->commit();
        } catch (PDOException | DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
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

    public static function getForStudentUser(PDO $connection, int $userId): array
    {
        $statement = $connection->prepare(
            'SELECT * FROM (' . self::bookingSelectSql() . ') AS booking_rows
             WHERE student_id IN (
                SELECT s.student_id
                FROM students AS s
                INNER JOIN users AS u ON u.user_id = s.user_id
                WHERE u.user_id = :user_id
                  AND u.role = \'student\'
                  AND u.is_active = 1
                  AND (SELECT COUNT(*) FROM students AS linked WHERE linked.user_id = u.user_id) = 1
             )
             ORDER BY booking_date DESC, booking_id DESC'
        );
        $statement->execute(['user_id' => $userId]);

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
            'SELECT s.student_id, s.student_name, s.contact_number, s.room_number,
                    s.residency_status, s.occupancy_type, s.agreed_monthly_rent
             FROM students s
             INNER JOIN users u ON u.user_id = s.user_id AND u.role = \'student\' AND u.is_active = 1
             INNER JOIN (SELECT user_id FROM students GROUP BY user_id HAVING COUNT(*) = 1) valid_link ON valid_link.user_id = s.user_id
             WHERE s.residency_status IS NULL
                OR s.residency_status IN (\'Pending\', \'Pending Move-in\', \'Active\', \'Active Resident\')
             ORDER BY student_name, student_id'
        )->fetchAll();
    }

    public static function getRooms(PDO $connection): array
    {
        return Room::getRooms($connection);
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
            if ($booking['occupancy_type'] === null) {
                throw new DomainException('This legacy booking has no reviewed occupancy agreement. Edit it and select a room type before approval.');
            }
            if ($booking['check_out_date'] !== null
                && $booking['check_out_date'] < self::currentDate($connection)) {
                throw new DomainException('A booking with a past move-out date cannot be approved.');
            }

            self::lockRooms($connection, [(int) $booking['room_id']]);
            self::lockStudents($connection, [(int) $booking['student_id']]);
            self::assertStudentEligibleForApproval($connection, (int) $booking['student_id']);
            $range = self::bookingRange($booking);
            self::assertNoStudentConflict(
                $connection,
                (int) $booking['student_id'],
                $range['start'],
                $range['end'],
                $bookingId,
                $booking['occupancy_type']
            );
            self::assertRoomCapacity(
                $connection,
                (int) $booking['room_id'],
                (int) $booking['student_id'],
                $range['start'],
                $range['end'],
                $bookingId,
                $booking['occupancy_type']
            );

            $update = $connection->prepare(
                'UPDATE bookings SET booking_status = \'Approved\' WHERE booking_id = :booking_id'
            );

            $update->execute(['booking_id' => $bookingId]);
            self::notifyStudent(
                $connection,
                (int) $booking['student_id'],
                'Booking',
                'Booking request #' . $bookingId . ' was approved. Room assignment and move-in still require administrator confirmation.',
                $bookingId,
                'Booking Request Approved'
            );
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

    public static function releaseApprovedReservation(PDO $connection, int $bookingId): void
    {
        self::changeStatus($connection, $bookingId, 'Cancelled', ['Approved']);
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

            $placement = Room::assertCanAllocate(
                $connection,
                (int) $bookingData['room_id'],
                $bookingData['occupancy_type'],
                $bookingData['check_in_date'] ?? $bookingData['booking_date'],
                $bookingData['check_out_date'] ?? '9999-12-31',
                (int) $bookingData['student_id'],
                $bookingId
            );

            $update = $connection->prepare(
                'UPDATE bookings
                 SET student_id = :student_id, room_id = :room_id,
                     booking_date = :booking_date, check_in_date = :check_in_date,
                     check_out_date = :check_out_date, occupancy_type = :occupancy_type,
                     room_monthly_rent = :room_monthly_rent,
                     student_monthly_rent = :student_monthly_rent
                 WHERE booking_id = :booking_id'
            );
            $update->execute([
                'student_id' => $bookingData['student_id'],
                'room_id' => $bookingData['room_id'],
                'booking_date' => $bookingData['booking_date'],
                'check_in_date' => $bookingData['check_in_date'],
                'check_out_date' => $bookingData['check_out_date'],
                'occupancy_type' => $bookingData['occupancy_type'],
                'room_monthly_rent' => $placement['monthly_rent'],
                'student_monthly_rent' => $placement['student_monthly_rent'],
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

    public static function canReleaseReservation(array $booking): bool
    {
        return $booking['stored_status'] === 'Approved'
            && $booking['effective_status'] === 'Approved';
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
            if ($newStatus === 'Rejected' || $newStatus === 'Cancelled') {
                self::notifyStudent(
                    $connection,
                    (int) $booking['student_id'],
                    'Booking',
                    'Booking request #' . $bookingId . ' was ' . strtolower($newStatus) . '.',
                    $bookingId,
                    $newStatus === 'Rejected' ? 'Booking Request Rejected' : 'Booking Request Cancelled'
                );
            }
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
                    b.occupancy_type,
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

    private static function assertStudentEligibleForApproval(PDO $connection, int $studentId): void
    {
        $statement = $connection->prepare(
            'SELECT u.is_active, u.registration_status
             FROM students AS s
             INNER JOIN users AS u ON u.user_id = s.user_id AND u.role = \'student\'
             WHERE s.student_id = :student_id
             FOR UPDATE'
        );
        $statement->execute(['student_id' => $studentId]);
        $account = $statement->fetch();
        if (!$account || (int) $account['is_active'] !== 1) {
            throw new DomainException('The linked student account is disabled or unavailable; this booking cannot be approved.');
        }
        if ($account['registration_status'] !== null && $account['registration_status'] !== 'Approved') {
            throw new DomainException('Identity verification must be approved before this booking can be approved.');
        }
    }

    private static function notifyStudent(
        PDO $connection,
        int $studentId,
        string $type,
        string $message,
        int $bookingId,
        string $title
    ): void {
        $statement = $connection->prepare(
            'SELECT s.user_id
             FROM students AS s
             INNER JOIN users AS u ON u.user_id = s.user_id AND u.role = \'student\'
             WHERE s.student_id = :student_id
               AND (SELECT COUNT(*) FROM students AS linked WHERE linked.user_id = u.user_id) = 1'
        );
        $statement->execute(['student_id' => $studentId]);
        $userId = $statement->fetchColumn();
        if ($userId !== false && $userId !== null) {
            Student::recordPortalNotification(
                $connection,
                (int) $userId,
                $studentId,
                $type,
                $message,
                $bookingId,
                $title,
                'booking:' . strtolower(str_replace(' ', '-', $title)) . ':' . $bookingId
            );
        }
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
        int $excludedBookingId,
        string $occupancyType
    ): void {
        Room::assertCanAllocate($connection, $roomId, $occupancyType, $rangeStart, $rangeEnd, $studentId, $excludedBookingId);
    }
}
