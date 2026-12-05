<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/room_photo.php';

class Room
{
    public const SUPPORTED_CAPACITIES = [1, 2];

    private static function roomSelectSql(): string
    {
        return <<<'SQL'
            SELECT
                r.room_id,
                r.room_number,
                LEAST(r.capacity, 2) AS capacity,
                r.monthly_rent,
                r.description,
                r.amenities,
                r.status AS stored_status,
                COALESCE(occupancy.occupied_beds, 0) AS occupied_beds,
                COALESCE(student_reservations.reserved_beds, 0)
                    + COALESCE(bookings.reserved_beds, 0) AS reserved_beds,
                COALESCE(occupancy.actual_occupants, 0) AS actual_occupants,
                COALESCE(occupancy.verified_occupied_beds, 0) AS verified_occupied_beds,
                CASE
                    WHEN r.capacity = 1
                     AND COALESCE(occupancy.shared_beds, 0) + COALESCE(student_reservations.shared_beds, 0) + COALESCE(bookings.shared_beds, 0) > 0 THEN 'Conflict'
                    WHEN COALESCE(occupancy.private_beds, 0) + COALESCE(student_reservations.private_beds, 0) + COALESCE(bookings.private_beds, 0) > 0
                     AND COALESCE(occupancy.shared_beds, 0) + COALESCE(student_reservations.shared_beds, 0) + COALESCE(bookings.shared_beds, 0) > 0 THEN 'Conflict'
                    WHEN COALESCE(occupancy.private_beds, 0) + COALESCE(student_reservations.private_beds, 0) + COALESCE(bookings.private_beds, 0) > 0 THEN 'Private Room'
                    WHEN COALESCE(occupancy.shared_beds, 0) + COALESCE(student_reservations.shared_beds, 0) + COALESCE(bookings.shared_beds, 0) > 0 THEN 'Shared Room'
                    WHEN COALESCE(occupancy.occupied_beds, 0) + COALESCE(student_reservations.reserved_beds, 0)
                        + COALESCE(bookings.reserved_beds, 0) > 0 THEN 'Legacy review'
                    ELSE '—'
                END AS occupancy_type,
                GREATEST(
                    LEAST(r.capacity, 2) - COALESCE(occupancy.occupied_beds, 0)
                    - COALESCE(student_reservations.reserved_beds, 0)
                    - COALESCE(bookings.reserved_beds, 0), 0
                ) AS available_beds,
                CASE
                    WHEN r.status = 'Maintenance' OR EXISTS (
                        SELECT 1 FROM maintenance AS m
                        WHERE m.room_id = r.room_id AND m.maintenance_status = 'In Progress'
                    ) THEN 'Maintenance'
                    WHEN COALESCE(occupancy.occupied_beds, 0)
                            + COALESCE(student_reservations.reserved_beds, 0)
                            + COALESCE(bookings.reserved_beds, 0) >= LEAST(r.capacity, 2) THEN 'Full'
                    ELSE 'Available'
                END AS effective_status
            FROM rooms AS r
            LEFT JOIN (
                SELECT room_number,
                    SUM(CASE WHEN occupancy_type = 'Private Room' THEN LEAST(capacity, 2) ELSE 1 END) AS occupied_beds,
                    SUM(CASE WHEN occupancy_type = 'Private Room' THEN LEAST(capacity, 2) ELSE 0 END) AS private_beds,
                    SUM(CASE WHEN occupancy_type = 'Shared Room' THEN 1 ELSE 0 END) AS shared_beds,
                    SUM(CASE WHEN residency_status IN ('Active', 'Active Resident')
                        AND move_in_date IS NOT NULL AND agreed_monthly_rent IS NOT NULL
                        AND (occupancy_type = 'Private Room' OR (occupancy_type = 'Shared Room' AND capacity > 1))
                        THEN CASE WHEN occupancy_type = 'Private Room' THEN LEAST(capacity, 2) ELSE 1 END
                        ELSE 0 END) AS verified_occupied_beds,
                    COUNT(*) AS actual_occupants
                FROM students JOIN rooms USING (room_number)
                WHERE room_number IS NOT NULL AND room_number <> ''
                  AND (residency_status IN ('Active', 'Active Resident') OR residency_status IS NULL)
                  AND (move_in_date IS NULL OR move_in_date <= CURDATE())
                  AND (move_out_date IS NULL OR move_out_date > CURDATE())
                GROUP BY room_number
            ) AS occupancy ON occupancy.room_number = r.room_number
            LEFT JOIN (
                SELECT room_number,
                    SUM(CASE WHEN occupancy_type = 'Private Room' THEN LEAST(capacity, 2) ELSE 1 END) AS reserved_beds,
                    SUM(CASE WHEN occupancy_type = 'Private Room' THEN LEAST(capacity, 2) ELSE 0 END) AS private_beds,
                    SUM(CASE WHEN occupancy_type = 'Shared Room' THEN 1 ELSE 0 END) AS shared_beds
                FROM students JOIN rooms USING (room_number)
                WHERE residency_status IN ('Pending', 'Pending Move-in')
                  AND room_number IS NOT NULL AND room_number <> ''
                  AND (move_in_date IS NULL OR move_in_date <= CURDATE())
                  AND (move_out_date IS NULL OR move_out_date > CURDATE())
                GROUP BY room_number
            ) AS student_reservations ON student_reservations.room_number = r.room_number
            LEFT JOIN (
                SELECT room_id,
                    SUM(reserved_beds) AS reserved_beds,
                    SUM(private_beds) AS private_beds,
                    SUM(shared_beds) AS shared_beds
                FROM (
                    SELECT b.room_id, b.student_id,
                        MAX(GREATEST(
                            (CASE WHEN b.occupancy_type = 'Private Room' THEN LEAST(booked_room.capacity, 2) ELSE 1 END)
                            - (CASE WHEN assigned.student_id IS NULL THEN 0
                                    WHEN assigned.occupancy_type = 'Private Room' THEN LEAST(booked_room.capacity, 2) ELSE 1 END),
                            0
                        )) AS reserved_beds,
                        MAX(CASE WHEN b.occupancy_type = 'Private Room' THEN 1 ELSE 0 END) AS private_beds,
                        MAX(CASE WHEN b.occupancy_type = 'Shared Room' THEN 1 ELSE 0 END) AS shared_beds
                    FROM bookings AS b
                    INNER JOIN students AS booked_student ON booked_student.student_id = b.student_id
                    INNER JOIN rooms AS booked_room ON booked_room.room_id = b.room_id
                    LEFT JOIN students AS assigned ON assigned.student_id = b.student_id
                      AND assigned.room_number = booked_room.room_number
                      AND (assigned.residency_status IN ('Active', 'Active Resident', 'Pending', 'Pending Move-in')
                           OR assigned.residency_status IS NULL)
                      AND (assigned.move_in_date IS NULL OR assigned.move_in_date <= CURDATE())
                      AND (assigned.move_out_date IS NULL OR assigned.move_out_date > CURDATE())
                    WHERE b.booking_status = 'Approved'
                      AND COALESCE(b.actual_check_in_date, b.check_in_date, b.booking_date) <= CURDATE()
                      AND (COALESCE(b.actual_check_out_date, b.check_out_date) IS NULL OR COALESCE(b.actual_check_out_date, b.check_out_date) > CURDATE())
                    GROUP BY b.room_id, b.student_id
                ) AS unique_reservations
                GROUP BY room_id
            ) AS bookings ON bookings.room_id = r.room_id
        SQL;
    }

    public static function statuses(): array
    {
        return ['Available', 'Full', 'Maintenance'];
    }

    public static function getStats(PDO $connection): array
    {
        $statement = $connection->query(
            'SELECT
                COUNT(*) AS total_rooms,
                COALESCE(SUM(effective_status = \'Available\'), 0) AS available_rooms,
                COALESCE(SUM(effective_status = \'Full\'), 0) AS full_rooms,
                COALESCE(SUM(effective_status = \'Maintenance\'), 0) AS maintenance_rooms,
                COALESCE(SUM(capacity), 0) AS total_beds,
                COALESCE(SUM(occupied_beds), 0) AS occupied_beds,
                COALESCE(SUM(verified_occupied_beds), 0) AS verified_occupied_beds,
                COALESCE(SUM(CASE WHEN effective_status = \'Maintenance\' THEN 0 ELSE available_beds END), 0) AS vacant_beds
             FROM (' . self::roomSelectSql() . ') AS room_rows'
        );

        return $statement->fetch();
    }

    public static function occupancyTypes(int $capacity = 2): array
    {
        return $capacity === 1 ? ['Private Room'] : ['Private Room', 'Shared Room'];
    }

    public static function bedsRequired(int $capacity, string $occupancyType): int
    {
        if (!in_array($occupancyType, self::occupancyTypes($capacity), true)) {
            throw new DomainException('A one-bed room supports Single Occupancy only.');
        }
        return $occupancyType === 'Private Room' ? $capacity : 1;
    }

    public static function calculateStudentRent(string $fullRoomRent, string $occupancyType): string
    {
        if (!in_array($occupancyType, self::occupancyTypes(), true)
            || preg_match('/\A\d{1,8}(?:\.\d{1,2})?\z/D', $fullRoomRent) !== 1) {
            throw new InvalidArgumentException('Valid room rent and occupancy type are required.');
        }
        $cents = (int) round((float) $fullRoomRent * 100);
        return number_format($occupancyType === 'Private Room' ? $cents / 100 : $cents / 200, 2, '.', '');
    }

    public static function assertCanAllocate(
        PDO $connection,
        int $roomId,
        string $occupancyType,
        string $rangeStart,
        string $rangeEnd = '9999-12-31',
        int $excludeStudentId = 0,
        int $excludeBookingId = 0
    ): array {
        if (!in_array($occupancyType, self::occupancyTypes(), true)) {
            throw new DomainException('Select Private Room or Shared Room.');
        }
        $roomQuery = $connection->prepare('SELECT room_id, room_number, LEAST(capacity, 2) AS capacity, monthly_rent FROM rooms WHERE room_id = :room_id FOR UPDATE');
        $roomQuery->execute(['room_id' => $roomId]);
        $room = $roomQuery->fetch();
        if ($room === false) {
            throw new DomainException('The selected room no longer exists.');
        }
        $requestedBeds = self::bedsRequired((int) $room['capacity'], $occupancyType);
        $maintenance = $connection->prepare("SELECT status = 'Maintenance' OR EXISTS (SELECT 1 FROM maintenance WHERE room_id = :room_id AND maintenance_status = 'In Progress') FROM rooms WHERE room_id = :room_id_check");
        $maintenance->execute(['room_id' => $roomId, 'room_id_check' => $roomId]);
        if ((int) $maintenance->fetchColumn() === 1) {
            throw new DomainException('A room under maintenance cannot accept new occupants or reservations.');
        }

        $assignmentQuery = $connection->prepare(<<<'SQL'
            SELECT COALESCE(SUM(CASE WHEN occupancy_type = 'Private Room' THEN LEAST(capacity, 2) ELSE 1 END), 0)
            FROM students JOIN rooms USING (room_number)
            WHERE room_number = :room_number
              AND student_id <> :exclude_student
              AND (residency_status IN ('Active', 'Active Resident', 'Pending', 'Pending Move-in')
                   OR residency_status IS NULL)
              AND (move_in_date IS NULL OR move_in_date < :range_end)
              AND (move_out_date IS NULL OR move_out_date > :range_start)
        SQL);
        $assignmentQuery->execute([
            'room_number' => $room['room_number'],
            'exclude_student' => $excludeStudentId,
            'range_end' => $rangeEnd,
            'range_start' => $rangeStart,
        ]);
        $assignedBeds = (int) $assignmentQuery->fetchColumn();
        $bookingQuery = $connection->prepare(<<<'SQL'
            SELECT COALESCE(SUM(reserved_beds), 0)
            FROM (
                SELECT b.student_id, MAX(GREATEST(
                    (CASE WHEN b.occupancy_type = 'Private Room' THEN LEAST(configured.capacity, 2) ELSE 1 END)
                    - (CASE WHEN assigned.student_id IS NULL THEN 0
                            WHEN assigned.occupancy_type = 'Private Room' THEN LEAST(configured.capacity, 2) ELSE 1 END),
                    0
                )) AS reserved_beds
                FROM bookings b
                JOIN rooms AS configured ON configured.room_id = b.room_id
                LEFT JOIN students AS assigned ON assigned.student_id = b.student_id
                  AND assigned.room_number = :room_number
                  AND (assigned.residency_status IN ('Active', 'Active Resident', 'Pending', 'Pending Move-in')
                       OR assigned.residency_status IS NULL)
                  AND (assigned.move_in_date IS NULL OR (
                    assigned.move_in_date < :assignment_range_end
                    AND assigned.move_in_date < COALESCE(b.actual_check_out_date, b.check_out_date, '9999-12-31')
                  ))
                  AND (assigned.move_out_date IS NULL OR (
                    assigned.move_out_date > :assignment_range_start
                    AND assigned.move_out_date > COALESCE(b.actual_check_in_date, b.check_in_date, b.booking_date)
                  ))
                WHERE b.room_id = :room_id
                  AND b.booking_id <> :exclude_booking
                  AND b.student_id <> :exclude_student
                  AND b.booking_status = 'Approved'
                  AND COALESCE(b.actual_check_in_date, b.check_in_date, b.booking_date) < :range_end
                  AND COALESCE(b.actual_check_out_date, b.check_out_date, '9999-12-31') > :range_start
                GROUP BY b.student_id
            ) AS reservations
        SQL);
        $bookingQuery->execute([
            'room_id' => $roomId,
            'exclude_booking' => $excludeBookingId,
            'exclude_student' => $excludeStudentId,
            'range_end' => $rangeEnd,
            'range_start' => $rangeStart,
            'assignment_range_end' => $rangeEnd,
            'assignment_range_start' => $rangeStart,
            'room_number' => $room['room_number'],
        ]);
        $reservedBeds = (int) $bookingQuery->fetchColumn();
        if ($assignedBeds + $reservedBeds + $requestedBeds > (int) $room['capacity']) {
            throw new DomainException('The selected room does not have enough available bed space for these dates.');
        }
        $room['student_monthly_rent'] = self::calculateStudentRent((string) $room['monthly_rent'], $occupancyType);
        return $room;
    }

    public static function getOccupancyIssues(PDO $connection): array
    {
        $issues = [];
        $invalid = $connection->query(<<<'SQL'
            SELECT s.student_id, s.student_name, s.room_number
            FROM students s LEFT JOIN rooms r ON r.room_number = s.room_number
            WHERE s.room_number IS NOT NULL AND s.room_number <> '' AND r.room_id IS NULL
            ORDER BY s.room_number, s.student_id
        SQL)->fetchAll();
        foreach ($invalid as $row) $issues[] = ['type' => 'Invalid room reference', 'room_number' => $row['room_number'], 'details' => 'Student #' . $row['student_id'] . ' ' . $row['student_name'] . ' is assigned to a room number that does not exist.'];

        $legacy = $connection->query(<<<'SQL'
            SELECT s.student_id, s.student_name, s.room_number, s.residency_status, s.occupancy_type
            FROM students s
            WHERE s.room_number IS NOT NULL AND s.room_number <> ''
              AND (s.residency_status IS NULL OR s.occupancy_type IS NULL)
            ORDER BY s.room_number, s.student_id
        SQL)->fetchAll();
        foreach ($legacy as $row) $issues[] = ['type' => 'Legacy occupancy review', 'room_number' => $row['room_number'], 'details' => 'Student #' . $row['student_id'] . ' ' . $row['student_name'] . ' remains counted conservatively; residency or occupancy terms are unreviewed.'];

        $overfull = $connection->query(<<<'SQL'
            SELECT r.room_number, r.capacity,
                SUM(CASE WHEN s.occupancy_type = 'Private Room' THEN LEAST(r.capacity, 2) ELSE 1 END) AS assigned_beds,
                GROUP_CONCAT(s.student_id ORDER BY s.student_id) AS student_ids
            FROM rooms r JOIN students s ON s.room_number = r.room_number
            WHERE (s.residency_status IN ('Active', 'Active Resident') OR s.residency_status IS NULL)
              AND (s.move_in_date IS NULL OR s.move_in_date <= CURDATE())
              AND (s.move_out_date IS NULL OR s.move_out_date > CURDATE())
            GROUP BY r.room_id HAVING assigned_beds > LEAST(r.capacity, 2)
        SQL)->fetchAll();
        foreach ($overfull as $row) $issues[] = ['type' => 'Over-capacity room', 'room_number' => $row['room_number'], 'details' => 'Assigned bed spaces exceed capacity ' . min((int) $row['capacity'], 2) . '; student IDs: ' . $row['student_ids'] . '.'];

        $duplicates = $connection->query(<<<'SQL'
            SELECT r.room_number, a.student_id, a.booking_id AS first_booking, b.booking_id AS second_booking
            FROM bookings a JOIN bookings b ON b.room_id = a.room_id AND b.student_id = a.student_id AND b.booking_id > a.booking_id
            JOIN rooms r ON r.room_id = a.room_id
            WHERE a.booking_status IN ('Pending', 'Approved') AND b.booking_status IN ('Pending', 'Approved')
              AND (COALESCE(a.actual_check_out_date, a.check_out_date) IS NULL OR COALESCE(a.actual_check_out_date, a.check_out_date) > CURDATE())
              AND (COALESCE(b.actual_check_out_date, b.check_out_date) IS NULL OR COALESCE(b.actual_check_out_date, b.check_out_date) > CURDATE())
              AND COALESCE(a.actual_check_in_date, a.check_in_date, a.booking_date) < COALESCE(b.actual_check_out_date, b.check_out_date, '9999-12-31')
              AND COALESCE(b.actual_check_in_date, b.check_in_date, b.booking_date) < COALESCE(a.actual_check_out_date, a.check_out_date, '9999-12-31')
        SQL)->fetchAll();
        foreach ($duplicates as $row) $issues[] = ['type' => 'Overlapping booking records', 'room_number' => $row['room_number'], 'details' => 'Bookings #' . $row['first_booking'] . ' and #' . $row['second_booking'] . ' overlap for Student #' . $row['student_id'] . '.'];

        $mismatches = $connection->query(<<<'SQL'
            SELECT b.booking_id, b.student_id, s.student_name, r.room_number AS booking_room, s.room_number AS assigned_room
            FROM bookings b
            INNER JOIN students s ON s.student_id = b.student_id
            INNER JOIN rooms r ON r.room_id = b.room_id
            WHERE b.booking_status IN ('Pending', 'Approved')
              AND (COALESCE(b.actual_check_out_date, b.check_out_date) IS NULL OR COALESCE(b.actual_check_out_date, b.check_out_date) > CURDATE())
              AND s.room_number IS NOT NULL AND s.room_number <> ''
              AND s.room_number <> r.room_number
              AND COALESCE(b.actual_check_in_date, b.check_in_date, b.booking_date) < COALESCE(b.actual_check_out_date, b.check_out_date, '9999-12-31')
            ORDER BY b.booking_id
        SQL)->fetchAll();
        foreach ($mismatches as $row) $issues[] = ['type' => 'Booking and assignment room conflict', 'room_number' => $row['booking_room'], 'details' => 'Booking #' . $row['booking_id'] . ' for Student #' . $row['student_id'] . ' (' . $row['student_name'] . ') is in room ' . $row['booking_room'] . ' while the student profile points to room ' . $row['assigned_room'] . '.'];

        $unsupported = $connection->query(<<<'SQL'
            SELECT b.booking_id, r.room_number
            FROM bookings b JOIN rooms r ON r.room_id = b.room_id
            WHERE r.capacity = 1 AND b.occupancy_type = 'Shared Room'
              AND b.booking_status IN ('Pending', 'Approved')
              AND (COALESCE(b.actual_check_out_date, b.check_out_date) IS NULL OR COALESCE(b.actual_check_out_date, b.check_out_date) > CURDATE())
            ORDER BY b.booking_id
        SQL)->fetchAll();
        foreach ($unsupported as $row) {
            $issues[] = [
                'type' => 'Booking occupancy requires review',
                'room_number' => $row['room_number'],
                'details' => 'Booking #' . $row['booking_id'] . ' uses Shared Room occupancy for a one-bed room. Review its recorded agreement.',
            ];
        }

        foreach (self::getRooms($connection) as $room) {
            $usedBeds = (int) $room['occupied_beds'] + (int) $room['reserved_beds'];
            if ($usedBeds > (int) $room['capacity'] || $room['occupancy_type'] === 'Conflict') {
                $issues[] = ['type' => 'Room occupancy conflict', 'room_number' => $room['room_number'], 'details' => 'Room ' . $room['room_number'] . ' has ' . $usedBeds . ' occupied or reserved bed spaces against a capacity of ' . (int) $room['capacity'] . '. Review overlapping assignments and reservations.'];
            }
        }
        return $issues;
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
            'SELECT student_id, student_name, contact_number, residency_status, occupancy_type
             FROM students
             WHERE room_number = :room_number
               AND (residency_status IN (\'Active\', \'Active Resident\') OR residency_status IS NULL)
               AND (move_in_date IS NULL OR move_in_date <= CURDATE())
               AND (move_out_date IS NULL OR move_out_date > CURDATE())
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
        self::validateRoomNumber((string) ($room['room_number'] ?? ''));
        if (!in_array(filter_var($room['capacity'] ?? null, FILTER_VALIDATE_INT), self::SUPPORTED_CAPACITIES, true)) {
            throw new DomainException('Choose one or two bed spaces for the new room.');
        }
        if (!in_array($room['status'] ?? null, ['Available', 'Maintenance'], true)) {
            throw new DomainException('Select Available or Maintenance as the initial room status.');
        }
        self::assertUniqueRoomNumber($connection, (string) $room['room_number']);

        $statement = $connection->prepare(
            'INSERT INTO rooms (room_number, capacity, monthly_rent, status, description, amenities)
             VALUES (:room_number, :capacity, :monthly_rent, :status, :description, :amenities)'
        );
        $statement->execute([
            'room_number' => $room['room_number'],
            'capacity' => $room['capacity'],
            'monthly_rent' => $room['monthly_rent'],
            'status' => $room['status'],
            'description' => self::normalizePublicText((string) ($room['description'] ?? ''), 1500, 'Room description'),
            'amenities' => self::normalizePublicText((string) ($room['amenities'] ?? ''), 2500, 'Room facilities'),
        ]);
    }

    public static function update(PDO $connection, int $roomId, array $room): void
    {
        self::validateRoomNumber((string) ($room['room_number'] ?? ''));
        if (!in_array($room['status'] ?? null, ['Available', 'Maintenance'], true)) {
            throw new DomainException('Select Available or Maintenance as the room status.');
        }
        $ownsTransaction = !$connection->inTransaction();
        if ($ownsTransaction) $connection->beginTransaction();

        try {
            $statement = $connection->prepare(
                'SELECT room_number, capacity, description, amenities FROM rooms WHERE room_id = :room_id FOR UPDATE'
            );
            $statement->execute(['room_id' => $roomId]);
            $existingRoom = $statement->fetch();

            if ($existingRoom === false) {
                throw new DomainException('This room no longer exists.');
            }

            $existingRoomNumber = (string) $existingRoom['room_number'];
            $existingCapacity = (int) $existingRoom['capacity'];
            if ($existingCapacity < 1 || $existingCapacity > 2) {
                throw new DomainException('This room has a nonstandard capacity and must be reviewed before it can be edited.');
            }
            if ((int) ($room['capacity'] ?? $existingCapacity) !== $existingCapacity) {
                throw new DomainException('Room capacity is preserved when editing room details.');
            }

            if (strcasecmp((string) $existingRoomNumber, $room['room_number']) !== 0) {
                self::assertUniqueRoomNumber($connection, (string) $room['room_number'], $roomId);
                $legacyAssignments = $connection->prepare(
                    'SELECT student_id FROM students WHERE room_number = :room_number FOR UPDATE'
                );
                $legacyAssignments->execute(['room_number' => $room['room_number']]);
                if ($legacyAssignments->fetchColumn() !== false) {
                    throw new DomainException('That room number is referenced by legacy student assignments. Resolve those references before reusing it.');
                }
            }

            $update = $connection->prepare(
                'UPDATE rooms
                 SET room_number = :room_number, monthly_rent = :monthly_rent, status = :status,
                     description = :description, amenities = :amenities
                 WHERE room_id = :room_id'
            );
            $update->execute([
                'room_number' => $room['room_number'],
                'monthly_rent' => $room['monthly_rent'],
                'status' => $room['status'],
                'description' => self::normalizePublicText(
                    (string) ($room['description'] ?? $existingRoom['description'] ?? ''),
                    1500,
                    'Room description'
                ),
                'amenities' => self::normalizePublicText(
                    (string) ($room['amenities'] ?? $existingRoom['amenities'] ?? ''),
                    2500,
                    'Room facilities'
                ),
                'room_id' => $roomId,
            ]);

            if ($existingRoomNumber !== $room['room_number']) {
                $reassign = $connection->prepare(
                    'UPDATE students SET room_number = :new_room_number WHERE room_number = :old_room_number'
                );
                $reassign->execute([
                    'new_room_number' => $room['room_number'],
                    'old_room_number' => $existingRoomNumber,
                ]);
            }

            if ($ownsTransaction) $connection->commit();
        } catch (PDOException | DomainException $exception) {
            if ($ownsTransaction && $connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    private static function validateRoomNumber(string $roomNumber): void
    {
        $length = preg_match_all('/./us', $roomNumber);
        if ($roomNumber === ''
            || $length === false
            || $length > 20
            || preg_match('/[\x00-\x1F\x7F]/', $roomNumber) === 1) {
            throw new DomainException('Enter a valid room number of 1-20 characters.');
        }
    }

    private static function normalizePublicText(string $value, int $maxLength, string $label): ?string
    {
        $value = trim($value);
        $length = preg_match_all('/./us', $value);
        if ($length === false || $length > $maxLength
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw new DomainException($label . ' is too long or contains invalid characters.');
        }

        return $value === '' ? null : $value;
    }

    private static function assertUniqueRoomNumber(PDO $connection, string $roomNumber, int $excludeRoomId = 0): void
    {
        $statement = $connection->prepare(
            'SELECT room_id FROM rooms WHERE room_number = :room_number AND room_id <> :exclude_room_id LIMIT 1 FOR UPDATE'
        );
        $statement->execute(['room_number' => $roomNumber, 'exclude_room_id' => $excludeRoomId]);
        if ($statement->fetchColumn() !== false) {
            throw new DomainException('That room number is already in use.');
        }
    }

    private static function countAllocatedBeds(PDO $connection, string $roomNumber): int
    {
        $statement = $connection->prepare(<<<'SQL'
            SELECT COALESCE(SUM(CASE WHEN occupancy_type = 'Private Room' THEN LEAST(capacity, 2) ELSE 1 END), 0)
            FROM students JOIN rooms USING (room_number)
            WHERE room_number = :room_number
              AND (residency_status IN ('Active', 'Active Resident', 'Pending', 'Pending Move-in')
                   OR residency_status IS NULL)
              AND (move_in_date IS NULL OR move_in_date <= CURDATE())
              AND (move_out_date IS NULL OR move_out_date > CURDATE())
        SQL);
        $statement->execute(['room_number' => $roomNumber]);
        return (int) $statement->fetchColumn();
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
            $roomPhotos = RoomPhoto::getForRoom($connection, $roomId);
            $delete->execute(['room_id' => $roomId]);
            $connection->commit();
            RoomPhoto::deleteStoredFiles(array_column($roomPhotos, 'stored_filename'));

            return ['success' => true, 'message' => 'Room deleted.'];
        } catch (PDOException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }
}
