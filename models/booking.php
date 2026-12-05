<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/room.php';
require_once __DIR__ . '/student.php';
require_once __DIR__ . '/admin_notification.php';

class Booking
{
    private const LEGACY_MOVE_IN = "EXISTS (
        SELECT 1 FROM students AS resident JOIN rooms AS assigned USING (room_number)
        WHERE resident.student_id=b.student_id AND assigned.room_id=b.room_id
          AND resident.residency_status IN ('Active','Active Resident')
          AND resident.occupancy_type=b.occupancy_type
          AND resident.move_in_date BETWEEN COALESCE(b.check_in_date,b.booking_date) AND CURDATE()
          AND (resident.move_out_date IS NULL OR resident.move_out_date > CURDATE())
          AND (b.check_out_date IS NULL OR resident.move_in_date < b.check_out_date)
    )";

    private static function bookingSelectSql(): string
    {
        return str_replace('__LEGACY_MOVE_IN__', self::LEGACY_MOVE_IN, <<<'SQL'
            SELECT
                b.booking_id,
                b.student_id,
                s.student_name,
                s.contact_number,
                u.user_id AS identity_user_id,
                CASE
                    WHEN u.user_id IS NULL THEN 'No student account'
                    WHEN (SELECT COUNT(*) FROM students AS linked WHERE linked.user_id = u.user_id) <> 1
                        OR EXISTS (SELECT 1 FROM student_identity_reviews AS review
                            WHERE (review.student_id_low = s.student_id OR review.student_id_high = s.student_id)
                                AND review.review_status <> 'Confirmed Different People') THEN 'Account conflict'
                    WHEN u.is_active <> 1 THEN 'Account disabled'
                    WHEN u.registration_status = 'Approved' THEN 'Verified'
                    WHEN u.registration_status = 'Rejected' THEN 'Rejected'
                    WHEN u.registration_status = 'Pending' THEN 'Pending verification'
                    ELSE 'Unverified'
                END AS identity_status,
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
                b.actual_check_in_date,
                b.check_out_date,
                b.actual_check_out_date,
                GREATEST(b.booking_date, COALESCE((
                    SELECT MAX(history.effective_date) FROM student_residency_history AS history
                    WHERE history.student_id = b.student_id AND history.new_status IN ('Active', 'Active Resident', 'Moved Out')
                ), b.booking_date), CASE WHEN s.residency_status IN ('Active', 'Active Resident')
                    THEN COALESCE(s.move_in_date, b.booking_date) ELSE b.booking_date END) AS earliest_actual_move_in,
                b.booking_status AS stored_status,
                __LEGACY_MOVE_IN__ AS legacy_move_in_confirmed,
                (SELECT review_id FROM booking_occupancy_reviews
                 WHERE booking_id = b.booking_id AND actual_move_in IS NULL
                 ORDER BY review_id DESC LIMIT 1) AS pending_occupancy_review_id,
                EXISTS (SELECT 1 FROM booking_occupancy_reviews WHERE booking_id = b.booking_id
                        AND actual_move_in IS NOT NULL) AS reviewed_move_in_confirmed,
                CASE
                    WHEN b.booking_status = 'Approved'
                        AND COALESCE(b.actual_check_out_date, b.check_out_date) IS NOT NULL
                        AND COALESCE(b.actual_check_out_date, b.check_out_date) <= CURDATE() THEN 'Completed'
                    ELSE b.booking_status
                END AS effective_status
            FROM bookings AS b
            INNER JOIN students AS s ON s.student_id = b.student_id
            INNER JOIN rooms AS r ON r.room_id = b.room_id
            LEFT JOIN users AS u ON u.user_id = s.user_id AND u.role = 'student'
        SQL);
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
        if (($bookingData['check_out_date'] ?? '') !== '') {
            throw new DomainException('Booking requests are open-ended. Actual move-out is recorded through residency management.');
        }

        if ($roomId === false || $roomId < 1
            || !is_string($occupancyType)
            || !in_array($occupancyType, Room::occupancyTypes(), true)) {
            throw new DomainException('Select a valid room and occupancy type.');
        }

        $parseDate = [DormDate::class, 'parse'];
        $checkInDate = $parseDate($checkInDate);
        if ($checkInDate === null || $checkInDate < self::currentDate($connection)) {
            throw new DomainException('Enter a move-in date that is today or later.');
        }

        $connection->beginTransaction();

        try {
            $rangeEnd = '9999-12-31';
            // Lock both resources before the first consistent read of booking and occupancy data.
            self::lockRooms($connection, [(int) $roomId]);

            $studentQuery = $connection->prepare(
                'SELECT s.student_id, s.student_name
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
            Student::assertVerifiedBookingAccount($connection, $studentId);

            $placement = Room::assertCanAllocate(
                $connection,
                (int) $roomId,
                $occupancyType,
                $checkInDate,
                $rangeEnd
            );
            $room = Room::find($connection, (int) $roomId);
            $requestedBeds = Room::bedsRequired((int) $placement['capacity'], $occupancyType);
            if ($room === null || $room['effective_status'] !== 'Available'
                || (int) $room['available_beds'] < $requestedBeds) {
                throw new DomainException('This room is full or unavailable and cannot accept a booking request.');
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
                    student_id, room_id, booking_date, check_in_date,
                    booking_status, occupancy_type, room_monthly_rent, student_monthly_rent
                 ) VALUES (
                    :student_id, :room_id, CURDATE(), :check_in_date,
                    \'Pending\', :occupancy_type, :room_monthly_rent, :student_monthly_rent
                 )'
            );
            $insert->execute([
                'student_id' => $studentId,
                'room_id' => (int) $roomId,
                'check_in_date' => $checkInDate,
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
            if (!self::hasValidOccupancyAgreement($booking)) {
                throw new DomainException('This request has an invalid occupancy or rental agreement. Reject it and ask the student to submit a corrected request.');
            }
            if ($booking['check_out_date'] !== null
                && $booking['check_out_date'] <= self::currentDate($connection)) {
                throw new DomainException('A booking whose stay has ended cannot be approved.');
            }

            self::lockRooms($connection, [(int) $booking['room_id']]);
            self::lockStudents($connection, [(int) $booking['student_id']]);
            Student::assertVerifiedBookingAccount($connection, (int) $booking['student_id']);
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

    public static function requiresOccupancyReview(array $booking): bool
    {
        return self::canReleaseReservation($booking) && !self::hasValidOccupancyAgreement($booking);
    }

    private static function hasValidOccupancyAgreement(array $booking): bool
    {
        return in_array($booking['occupancy_type'], Room::occupancyTypes((int) $booking['room_capacity']), true)
            && $booking['room_monthly_rent'] !== null && $booking['student_monthly_rent'] !== null
            && Room::calculateStudentRent($booking['room_monthly_rent'], $booking['occupancy_type'])
                === $booking['student_monthly_rent'];
    }

    public static function canReschedule(array $booking): bool
    {
        return ($booking['stored_status'] === 'Pending' || self::canReleaseReservation($booking))
            && empty($booking['actual_check_in_date']) && empty($booking['actual_check_out_date']);
    }

    public static function occupancyReviews(PDO $connection, int $bookingId): array
    {
        $query = $connection->prepare('SELECT review.*, admin.username FROM booking_occupancy_reviews AS review
            LEFT JOIN users AS admin ON admin.user_id = review.changed_by
            WHERE review.booking_id = ? ORDER BY review.review_id DESC');
        $query->execute([$bookingId]);
        return $query->fetchAll();
    }

    public static function occupancyReviewFingerprint(array $booking): string
    {
        return hash('sha256', json_encode(array_values(array_intersect_key($booking, array_flip([
            'booking_id', 'assigned_room_number', 'room_id', 'room_capacity', 'monthly_rent', 'occupancy_type',
            'room_monthly_rent', 'student_monthly_rent', 'check_in_date', 'check_out_date',
        ]))), JSON_THROW_ON_ERROR));
    }

    public static function canConfirmActualMoveIn(array $booking): bool
    {
        return self::canReleaseReservation($booking) && !self::requiresOccupancyReview($booking);
    }

    public static function confirmActualMoveIn(PDO $connection, int $bookingId, int $adminId, string $date,
        ?string $snapshot = null): void
    {
        $booking = self::find($connection, $bookingId);
        if ($booking === null || !self::canConfirmActualMoveIn($booking)) {
            throw new DomainException('This booking is not ready for actual move-in confirmation.');
        }
        if ($snapshot !== null && !hash_equals(self::occupancyReviewFingerprint($booking), $snapshot)) {
            throw new DomainException('The booking changed while this form was open. Review the current booking before confirming move-in.');
        }
        Student::confirmRoomAssignment($connection, (int) $booking['student_id'], (int) $booking['room_id'],
            $booking['occupancy_type'], $date, $booking['check_out_date'], $bookingId, false,
            'Actual move-in confirmed for booking #' . $bookingId . '.', $adminId, true);
    }

    public static function scheduleHistory(PDO $connection, int $bookingId): array
    {
        $query = $connection->prepare('SELECT history.*, admin.username
            FROM booking_schedule_history AS history LEFT JOIN users AS admin ON admin.user_id=history.changed_by
            WHERE history.booking_id=? ORDER BY history.schedule_change_id DESC');
        $query->execute([$bookingId]);
        return $query->fetchAll();
    }

    public static function historicalDateReviews(PDO $connection, int $bookingId): array
    {
        $query = $connection->prepare('SELECT reviews.*, admin.username
            FROM booking_actual_date_reviews AS reviews LEFT JOIN users AS admin ON admin.user_id=reviews.reviewed_by
            WHERE reviews.booking_id=? ORDER BY reviews.date_review_id DESC');
        $query->execute([$bookingId]);
        return $query->fetchAll();
    }

    public static function recordHistoricalDateReview(PDO $connection, int $bookingId, int $adminId,
        string $date, string $note): void
    {
        Student::assertAdministrator($connection, $adminId);
        if (DormDate::parse($date) === null || $date > self::currentDate($connection)
            || mb_strlen($note) < 10 || mb_strlen($note) > 500) {
            throw new DomainException('Enter today or an earlier date and document the discrepancy in 10–500 characters.');
        }
        $review = $connection->prepare("INSERT INTO booking_actual_date_reviews
            (booking_id,recorded_actual_date,proposed_actual_date,review_note,reviewed_by)
            SELECT booking_id,actual_check_in_date,?,?,? FROM bookings
            WHERE booking_id=? AND booking_status='Approved'");
        $review->execute([$date, $note, $adminId, $bookingId]);
        if ($review->rowCount() !== 1) {
            throw new DomainException('The booking is unavailable for historical date review.');
        }
    }

    public static function reschedule(PDO $connection, int $bookingId, int $adminId, string $date,
        string $reason, string $previousDate): void
    {
        Student::assertAdministrator($connection, $adminId);
        if (DormDate::parse($date) === null || $date < self::currentDate($connection)
            || mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw new DomainException('Choose today or a future date and enter a rescheduling reason of 10–500 characters.');
        }
        $connection->beginTransaction();
        try {
            $booking = self::findForUpdate($connection, $bookingId);
            if ($booking === null || !self::canReschedule($booking)
                || ($booking['check_in_date'] ?? '') !== $previousDate) {
                throw new DomainException('This reservation changed or is no longer awaiting move-in. Reload the booking before rescheduling.');
            }
            if ($date === ($booking['check_in_date'] ?? $booking['booking_date'])) {
                throw new DomainException('Choose a different scheduled move-in date.');
            }
            $end = $booking['check_out_date'] ?? '9999-12-31';
            if ($date >= $end) {
                throw new DomainException('Scheduled move-in must be before the expected move-out.');
            }
            if (!self::hasValidOccupancyAgreement($booking)) {
                throw new DomainException('Resolve the occupancy agreement before changing the schedule.');
            }
            $roomId = (int) $booking['room_id'];
            $studentId = (int) $booking['student_id'];
            self::lockRooms($connection, [$roomId]);
            self::lockStudents($connection, [$studentId]);
            self::assertNoStudentConflict($connection, $studentId, $date, $end, $bookingId, $roomId);
            self::assertRoomCapacity($connection, $roomId, $studentId, $date, $end, $bookingId, $booking['occupancy_type']);
            $update = $connection->prepare('UPDATE bookings SET check_in_date=? WHERE booking_id=?');
            $update->execute([$date, $bookingId]);
            $history = $connection->prepare('INSERT INTO booking_schedule_history
                (booking_id,previous_check_in_date,revised_check_in_date,reason,changed_by) VALUES (?,?,?,?,?)');
            $history->execute([$bookingId, $booking['check_in_date'], $date, $reason, $adminId]);
            $scheduleChangeId = (int) $connection->lastInsertId();
            if ($booking['stored_status'] === 'Approved') {
                $pendingAssignment = $connection->prepare("UPDATE students JOIN rooms USING (room_number)
                    SET students.move_in_date=? WHERE students.student_id=? AND rooms.room_id=?
                      AND students.residency_status IN ('Pending', 'Pending Move-in') AND students.move_in_date=?");
                $pendingAssignment->execute([$date, $studentId, $roomId, $booking['check_in_date'] ?? $booking['booking_date']]);
            }
            self::notifyStudent($connection, $studentId, 'Booking',
                'The scheduled move-in for booking #' . $bookingId . ' changed from '
                    . ($booking['check_in_date'] ?? $booking['booking_date']) . ' to ' . $date . '.',
                $bookingId, 'Move-in Rescheduled', 'booking-rescheduled:' . $scheduleChangeId);
            Room::refreshStatus($connection, $roomId);
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $exception;
        }
    }

    public static function correctOccupancy(PDO $connection, int $bookingId, int $adminId, string $type,
        string $reason, bool $discussed, string $fingerprint): void
    {
        Student::assertAdministrator($connection, $adminId);
        if (!$discussed || mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw new DomainException('Confirm the revised agreement was discussed with the student and enter a reason of 10–500 characters.');
        }
        $connection->beginTransaction();
        try {
            $locked = self::findForUpdate($connection, $bookingId);
            if ($locked === null) throw new DomainException('This booking no longer exists.');
            self::lockStudents($connection, [(int) $locked['student_id']]);
            self::lockRooms($connection, [(int) $locked['room_id']]);
            $booking = self::find($connection, $bookingId);
            if (!self::requiresOccupancyReview($booking)
                || !hash_equals(self::occupancyReviewFingerprint($booking), $fingerprint)) {
                throw new DomainException('The booking or room rate changed. Reload and review the agreement again.');
            }
            $range = self::bookingRange($booking);
            $room = Room::assertCanAllocate($connection, (int) $booking['room_id'], $type,
                $range['start'], $range['end'], (int) $booking['student_id'], $bookingId);
            $update = $connection->prepare('UPDATE bookings SET occupancy_type=?, room_monthly_rent=?, student_monthly_rent=? WHERE booking_id=?');
            $update->execute([$type, $room['monthly_rent'], $room['student_monthly_rent'], $bookingId]);
            $audit = $connection->prepare('INSERT INTO booking_occupancy_reviews
                (booking_id,changed_by,original_occupancy,original_room_rent,original_student_rent,revised_occupancy,
                 revised_room_rent,revised_student_rent,assigned_room_number,requested_room_id,scheduled_move_in,
                 correction_reason,discussed_with_student) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1)');
            $audit->execute([$bookingId, $adminId, $booking['occupancy_type'], $booking['room_monthly_rent'],
                $booking['student_monthly_rent'], $type, $room['monthly_rent'], $room['student_monthly_rent'],
                $booking['assigned_room_number'], $booking['room_id'], $range['start'], $reason]);
            self::notifyStudent($connection, (int) $booking['student_id'], 'Booking',
                'Booking #' . $bookingId . ' for Room ' . $room['room_number'] . ' was corrected to '
                . ($type === 'Private Room' ? 'Single Occupancy' : 'Shared Occupancy') . ' at ₱'
                . number_format((float) $room['student_monthly_rent'], 2)
                . ' per month. The scheduled move-in is ' . $range['start'] . '. The reservation is awaiting actual move-in confirmation.',
                $bookingId, 'Booking Occupancy Corrected');
            Room::refreshStatus($connection, (int) $booking['room_id']);
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $exception;
        }
    }

    public static function canReleaseReservation(array $booking): bool
    {
        return $booking['stored_status'] === 'Approved'
            && $booking['effective_status'] === 'Approved' && empty($booking['reviewed_move_in_confirmed'])
            && empty($booking['actual_check_in_date']) && empty($booking['legacy_move_in_confirmed']);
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
                || ($booking['booking_status'] === 'Approved' && !self::canReleaseReservation($booking))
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
                    b.check_in_date, b.actual_check_in_date, b.check_out_date, b.actual_check_out_date,
                    b.booking_status, b.booking_status AS stored_status,
                    ' . self::LEGACY_MOVE_IN . ' AS legacy_move_in_confirmed,
                    b.occupancy_type, b.room_monthly_rent, b.student_monthly_rent,
                    (SELECT capacity FROM rooms WHERE room_id = b.room_id) AS room_capacity,
                    (SELECT review_id FROM booking_occupancy_reviews WHERE booking_id = b.booking_id
                     AND actual_move_in IS NULL ORDER BY review_id DESC LIMIT 1) AS pending_occupancy_review_id,
                    EXISTS (SELECT 1 FROM booking_occupancy_reviews WHERE booking_id = b.booking_id
                            AND actual_move_in IS NOT NULL) AS reviewed_move_in_confirmed,
                    CASE
                        WHEN b.booking_status = \'Approved\'
                            AND COALESCE(b.actual_check_out_date, b.check_out_date) IS NOT NULL
                            AND COALESCE(b.actual_check_out_date, b.check_out_date) <= CURDATE() THEN \'Completed\'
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

    private static function notifyStudent(
        PDO $connection,
        int $studentId,
        string $type,
        string $message,
        int $bookingId,
        string $title,
        ?string $notificationKey = null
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
                $notificationKey ?? 'booking:' . strtolower(str_replace(' ', '-', $title)) . ':' . $bookingId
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
            'start' => $booking['actual_check_in_date'] ?? $booking['check_in_date'] ?? $booking['booking_date'],
            'end' => $booking['actual_check_out_date'] ?? $booking['check_out_date'] ?? '9999-12-31',
        ];
    }

    private static function assertNoStudentConflict(
        PDO $connection,
        int $studentId,
        string $rangeStart,
        string $rangeEnd,
        int $excludedBookingId,
        int $transferDestinationId = 0
    ): void {
        $statement = $connection->prepare(
            'SELECT COUNT(*)
             FROM bookings
             WHERE student_id = :student_id
               AND booking_id <> :booking_id
               AND booking_status IN (\'Pending\', \'Approved\')
               AND COALESCE(actual_check_out_date, check_out_date, \'9999-12-31\') > :range_start
               AND COALESCE(actual_check_in_date, check_in_date, booking_date) < :range_end
               AND NOT EXISTS (
                   SELECT 1 FROM students AS resident JOIN rooms AS assigned USING (room_number)
                   WHERE resident.student_id = bookings.student_id
                     AND assigned.room_id = bookings.room_id AND assigned.room_id <> :transfer_destination
                     AND :transfer_enabled > 0 AND bookings.booking_status = \'Approved\'
                     AND resident.residency_status IN (\'Active\', \'Active Resident\')
                     AND resident.move_in_date IS NOT NULL AND resident.move_in_date <= CURDATE()
                     AND (resident.move_out_date IS NULL OR resident.move_out_date > CURDATE())
                     AND resident.occupancy_type = bookings.occupancy_type
                     AND COALESCE(bookings.actual_check_in_date, bookings.check_in_date, bookings.booking_date) <= resident.move_in_date
               )'
        );
        $statement->execute([
            'student_id' => $studentId,
            'booking_id' => $excludedBookingId,
            'range_start' => $rangeStart,
            'range_end' => $rangeEnd,
            'transfer_destination' => $transferDestinationId,
            'transfer_enabled' => $transferDestinationId,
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
