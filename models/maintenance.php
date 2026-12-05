<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/student.php';
require_once __DIR__ . '/room.php';
require_once __DIR__ . '/admin_notification.php';
require_once __DIR__ . '/student_profile_image.php';

class MaintenanceRequest
{
    public const PHOTO_DIRECTORY = __DIR__ . '/../storage/private/maintenance_images';

    public static function categories(): array
    {
        return ['Electrical', 'Plumbing', 'Furniture', 'Door / Lock', 'Internet / Wi-Fi', 'Cleaning', 'Other'];
    }

    public static function priorities(): array
    {
        return ['Low', 'Normal', 'High', 'Urgent'];
    }

    private static function requestSelectSql(): string
    {
        return <<<'SQL'
            SELECT
                m.maintenance_id,
                m.room_id,
                m.issue_description,
                m.issue_category,
                m.issue_title,
                m.priority,
                m.photo_filename,
                m.admin_remarks,
                m.student_id,
                m.request_date,
                m.scheduled_date,
                m.completed_date,
                CASE WHEN m.maintenance_status = 'Resolved' THEN 'Completed' ELSE m.maintenance_status END AS maintenance_status,
                r.room_number,
                s.student_name AS submitted_by_student,
                s.contact_number AS student_contact,
                s.room_number AS current_room_number,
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
        return ['Pending', 'In Progress', 'Completed', 'Rejected'];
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

    public static function getRequests(PDO $connection, string $search = '', string $status = '', int $roomId = 0): array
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
            $conditions[] = $status === 'Completed'
                ? "m.maintenance_status IN (:status, 'Resolved')" : 'm.maintenance_status = :status';
            $parameters['status'] = $status;
        }
        if ($roomId > 0) {
            $conditions[] = 'm.room_id = :room_id';
            $parameters['room_id'] = $roomId;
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

    public static function findForStudentUser(PDO $connection, int $userId, int $maintenanceId): ?array
    {
        $query = $connection->prepare(self::requestSelectSql() . '
            INNER JOIN users AS owner ON owner.user_id=s.user_id
            WHERE m.maintenance_id=? AND owner.user_id=? AND owner.role=\'student\' AND owner.is_active=1');
        $query->execute([$maintenanceId, $userId]);
        return $query->fetch() ?: null;
    }

    public static function studentEligibility(PDO $connection, int $userId, bool $lock = false): array
    {
        $query = $connection->prepare('SELECT s.student_id,s.student_name,s.room_number,s.occupancy_type,
                s.agreed_monthly_rent,s.residency_status,s.move_in_date,s.move_out_date,u.registration_status,
                r.room_id,r.capacity,CURDATE() AS today
            FROM users u LEFT JOIN students s ON s.user_id=u.user_id LEFT JOIN rooms r ON r.room_number=s.room_number
            WHERE u.user_id=? AND u.role=\'student\' AND u.is_active=1 LIMIT 2' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$userId]);
        $records = $query->fetchAll();
        if (count($records) !== 1 || $records[0]['student_id'] === null) {
            return ['resident' => null, 'issues' => ['Ask the administrator to verify the student record linked to your account.']];
        }
        $resident = $records[0];
        $issues = [];
        if ($resident['registration_status'] === 'Rejected') {
            $issues[] = 'Your identity verification was rejected. Contact the dormitory administrator.';
        } elseif ($resident['registration_status'] !== null && $resident['registration_status'] !== 'Approved') {
            $issues[] = 'An administrator must approve your identity verification.';
        }
        if ($resident['room_id'] === null) {
            $issues[] = 'An administrator must confirm your room assignment.';
        }
        if ($resident['occupancy_type'] === null || $resident['agreed_monthly_rent'] === null
            || ($resident['room_id'] !== null && !in_array($resident['occupancy_type'], Room::occupancyTypes((int) $resident['capacity']), true))) {
            $issues[] = 'An administrator must confirm a valid occupancy and rental agreement.';
        }
        if ($resident['move_in_date'] === null || $resident['move_in_date'] > $resident['today']
            || !in_array($resident['residency_status'], ['Active', 'Active Resident'], true)) {
            $issues[] = in_array($resident['residency_status'], ['Inactive', 'Moved Out'], true)
                ? 'Your previous stay has ended. Maintenance requests require a current room assignment and move-in.'
                : 'An administrator must confirm your actual move-in.';
        } elseif ($resident['move_out_date'] !== null && $resident['move_out_date'] <= $resident['today']) {
            $issues[] = 'Your recorded stay has ended. Contact the administrator if you still occupy this room.';
        }
        if ($issues === [] && !Student::isActiveResidentForUser($connection, $userId)) {
            $issues[] = 'An administrator must reconcile your approved booking with your current room and actual move-in.';
        }
        if ($issues === []) {
            $assignment = Student::getCurrentRoomAssignmentState($connection, (int) $resident['student_id']);
            foreach ($assignment['conflicts'] as $conflict) {
                if (($conflict['actual_check_in_date'] ?? $conflict['check_in_date']) <= $resident['today']) {
                    $issues[] = 'An administrator must resolve the conflicting room assignment or rental agreement.';
                    break;
                }
            }
        }

        return ['resident' => $resident, 'issues' => $issues];
    }

    public static function createForStudent(PDO $connection, int $userId, array $data, ?array $photo = null): void
    {
        $category = trim((string) ($data['category'] ?? ''));
        $priority = trim((string) ($data['priority'] ?? ''));
        $title = trim((string) ($data['title'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));
        if (!in_array($category, self::categories(), true) || !in_array($priority, self::priorities(), true)
            || mb_strlen($title) < 3 || mb_strlen($title) > 150
            || mb_strlen($description) < 10 || mb_strlen($description) > 5000) {
            throw new DomainException('Choose a category and priority, enter a title of 3 to 150 characters and a description of 10 to 5,000 characters.');
        }
        $filename = null;
        $connection->beginTransaction();
        try {
            $eligibility = self::studentEligibility($connection, $userId, true);
            if ($eligibility['issues'] !== []) {
                throw new DomainException(implode(' ', $eligibility['issues']));
            }
            $resident = $eligibility['resident'];
            if ($photo !== null && ($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if (in_array($photo['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                    throw new DomainException('Choose a photo up to 2 MB.');
                }
                if (!is_string($photo['tmp_name'] ?? null) || !is_int($photo['size'] ?? null)) {
                    throw new DomainException('Choose a valid JPG, PNG, or WebP photo.');
                }
                $filename = StudentProfileImage::storeUploaded($photo, self::PHOTO_DIRECTORY);
            }
            $insert = $connection->prepare("INSERT INTO maintenance
                (room_id, student_id, issue_category, priority, issue_title, issue_description, photo_filename, request_date, maintenance_status)
                VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE(), 'Pending')");
            $insert->execute([$resident['room_id'], $resident['student_id'], $category, $priority, $title, $description, $filename]);
            $maintenanceId = (int) $connection->lastInsertId();
            AdminNotification::recordForAdministrators(
                $connection,
                'Maintenance',
                'New Maintenance Request',
                $resident['student_name'] . ' submitted request #' . $maintenanceId
                    . ' for Room ' . $resident['room_number'] . ': ' . $title,
                $maintenanceId,
                'maintenance-submitted:' . $maintenanceId
            );
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            StudentProfileImage::delete($filename, self::PHOTO_DIRECTORY);
            throw $exception;
        }
    }

    public static function updateStatus(PDO $connection, int $maintenanceId, string $status,
        string $scheduledDate = '', string $completedDate = '', ?string $remarks = null): void
    {
        if (!in_array($status, self::statuses(), true)) {
            throw new DomainException('Select a valid maintenance status.');
        }
        if ($remarks !== null && mb_strlen($remarks) > 2000) {
            throw new DomainException('Enter remarks of up to 2,000 characters.');
        }

        $connection->beginTransaction();

        try {
            $existing = $connection->prepare(
                'SELECT maintenance_id, student_id, maintenance_status, request_date, scheduled_date, completed_date, admin_remarks
                 FROM maintenance
                 WHERE maintenance_id = :maintenance_id
                 FOR UPDATE'
            );
            $existing->execute(['maintenance_id' => $maintenanceId]);
            $request = $existing->fetch();
            if ($request === false) {
                throw new DomainException('The maintenance request could not be found.');
            }
            $today = (string) $connection->query('SELECT CURDATE()')->fetchColumn();
            $previousStatus = $request['maintenance_status'] === 'Resolved' ? 'Completed' : $request['maintenance_status'];
            $closed = $status === 'Completed';
            $remarks = $remarks === null ? $request['admin_remarks'] : (trim($remarks) ?: null);
            $scheduled = $request['scheduled_date'];
            $completed = $request['completed_date'];
            if (in_array($status, ['Pending', 'In Progress'], true) && $scheduledDate !== '') {
                if (DormDate::parse($scheduledDate) === null || ($scheduledDate !== $scheduled && $scheduledDate < $today)) {
                    throw new DomainException('Select today or a future date to schedule maintenance.');
                }
                $scheduled = $scheduledDate;
            }
            if ($closed && ($completedDate !== '' || $previousStatus !== $status)) {
                $completed = $completedDate ?: ($completed ?? $today);
                if (DormDate::parse($completed) === null || $completed > $today || $completed < substr($request['request_date'], 0, 10)) {
                    throw new DomainException('Maintenance completion must be on or after the request date and no later than today.');
                }
            }
            if (!$closed && $previousStatus !== $status) {
                $completed = null;
            }
            if ($previousStatus !== $status || $scheduled !== $request['scheduled_date']
                || $completed !== $request['completed_date'] || $remarks !== $request['admin_remarks']) {
                $update = $connection->prepare('UPDATE maintenance
                    SET maintenance_status=?, scheduled_date=?, completed_date=?, admin_remarks=? WHERE maintenance_id=?');
                $update->execute([$status, $scheduled, $completed, $remarks, $maintenanceId]);
                if ($request['student_id'] !== null) {
                    $recipient = $connection->prepare(
                        'SELECT s.user_id
                         FROM students AS s
                         INNER JOIN users AS u ON u.user_id = s.user_id AND u.role = \'student\'
                         WHERE s.student_id = :student_id
                           AND (SELECT COUNT(*) FROM students AS linked WHERE linked.user_id = u.user_id) = 1'
                    );
                    $recipient->execute(['student_id' => $request['student_id']]);
                    $userId = $recipient->fetchColumn();
                    if ($userId !== false && $userId !== null) {
                        Student::recordPortalNotification(
                            $connection,
                            (int) $userId,
                            (int) $request['student_id'],
                            'Maintenance',
                            'Maintenance request #' . $maintenanceId . ' was updated. Current status: ' . $status . '.',
                            $maintenanceId,
                            'Maintenance Request ' . $status,
                            'maintenance:' . $maintenanceId . ':' . bin2hex(random_bytes(12))
                        );
                    }
                }
            }
            $connection->commit();
        } catch (PDOException | DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }
}
