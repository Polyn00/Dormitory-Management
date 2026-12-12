<?php
require_once __DIR__ . '/student_education.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/admin_notification.php';

class Student
{
    public static function isValidUsername(string $username): bool
    {
        return preg_match('/\A[A-Za-z0-9._-]{3,50}\z/', $username) === 1;
    }

    public static function isValidEmailAddress(?string $emailAddress): bool
    {
        return $emailAddress === null
            || $emailAddress === ''
            || (strlen($emailAddress) <= 254
                && filter_var($emailAddress, FILTER_VALIDATE_EMAIL) !== false);
    }

    public static function isValidContactNumber(string $contactNumber): bool
    {
        $digits = preg_match_all('/[0-9]/', $contactNumber);
        return $contactNumber !== ''
            && strlen($contactNumber) <= 20
            && preg_match('/\A[0-9+(). -]{7,20}\z/', $contactNumber) === 1
            && $digits !== false
            && $digits >= 7;
    }

    public static function registerPublicRenter(
        PDO $connection,
        string $fullName,
        string $emailAddress,
        string $contactNumber,
        string $username,
        string $password,
        array $education,
        int $selectedRoomId = 0
    ): int {
        require_once __DIR__ . '/room.php';
        $fullName = trim($fullName);
        $emailAddress = trim($emailAddress);
        $contactNumber = trim($contactNumber);
        $nameLength = preg_match_all('/./us', $fullName);
        if ($fullName === '' || $nameLength === false || $nameLength > 100
            || preg_match('/[\x00-\x1F\x7F]/', $fullName)) {
            throw new DomainException('Enter a valid full name no longer than 100 characters.');
        }
        if (!self::isValidEmailAddress($emailAddress) || $emailAddress === '') {
            throw new DomainException('Enter a valid email address.');
        }
        if (!self::isValidContactNumber($contactNumber)) {
            throw new DomainException('Enter a contact number with at least 7 digits and no more than 20 characters.');
        }
        if (!self::isValidUsername($username)) {
            throw new DomainException('Username must be 3-50 characters using letters, numbers, dots, underscores, or hyphens.');
        }
        if (strlen($password) < 12 || strlen($password) > 72) {
            throw new DomainException('Password must be 12-72 bytes long.');
        }

        $education = StudentEducation::validate($education);
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if ($passwordHash === false) {
            throw new RuntimeException('The password could not be secured.');
        }

        $connection->beginTransaction();
        try {
            if ($selectedRoomId > 0 && Room::find($connection, $selectedRoomId) === null) {
                throw new DomainException('The selected room no longer exists. Choose a room again before registering.');
            }

            $duplicateStudent = $connection->prepare(
                'SELECT student_id
                 FROM students
                 WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(:student_name))
                   AND TRIM(contact_number) = :contact_number
                 LIMIT 1
                 FOR UPDATE'
            );
            $duplicateStudent->execute([
                'student_name' => $fullName,
                'contact_number' => $contactNumber,
            ]);
            if ($duplicateStudent->fetchColumn() !== false) {
                throw new DomainException(
                    'A student record with this name and contact number already exists. Contact the dormitory administrator to verify and link your existing record; a duplicate profile was not created.'
                );
            }

            $accountConflict = $connection->prepare(
                'SELECT user_id
                 FROM users
                 WHERE username = :username
                    OR email_address = :email_address
                    OR username = :email_as_username
                    OR email_address = :username_as_email
                 LIMIT 1
                 FOR UPDATE'
            );
            $accountConflict->execute([
                'username' => $username,
                'email_address' => $emailAddress,
                'email_as_username' => $emailAddress,
                'username_as_email' => $username,
            ]);
            if ($accountConflict->fetchColumn() !== false) {
                throw new DomainException('That username or email address is already in use.');
            }

            $createUser = $connection->prepare(
                'INSERT INTO users (
                    username, full_name, email_address, password_hash, role, is_active, registration_status,
                    registration_room_id
                 ) VALUES (
                    :username, :full_name, :email_address, :password_hash, \'student\', 1, \'Pending\',
                    :registration_room_id
                 )'
            );
            $createUser->execute([
                'username' => $username,
                'full_name' => $fullName,
                'email_address' => $emailAddress,
                'password_hash' => $passwordHash,
                'registration_room_id' => $selectedRoomId > 0 ? $selectedRoomId : null,
            ]);
            $userId = (int) $connection->lastInsertId();

            $createStudent = $connection->prepare(
                'INSERT INTO students (user_id, student_name, contact_number, email_address, education_level, school_name, course_program, year_level)
                 VALUES (:user_id, :student_name, :contact_number, :email_address, :education_level, :school_name, :course_program, :year_level)'
            );
            $createStudent->execute([
                'user_id' => $userId,
                'student_name' => $fullName,
                'contact_number' => $contactNumber,
                'email_address' => $emailAddress,
            ] + $education);
            $studentId = (int) $connection->lastInsertId();
            self::recordPortalNotification(
                $connection,
                $userId,
                $studentId,
                'Registration',
                'Your account was created successfully. You can sign in now. Identity verification, booking approval, and residency are reviewed separately.',
                null,
                'Registration Submitted',
                'registration:' . $userId
            );
            AdminNotification::recordForAdministrators(
                $connection,
                'Registration',
                'New Student Registration',
                $fullName . ' created a student account and is awaiting identity verification.',
                $userId,
                'registration:' . $userId
            );

            $connection->commit();
            return $userId;
        } catch (PDOException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            if ($exception->getCode() === '23000' && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('That username or email address is already in use.');
            }
            throw $exception;
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public static function getPendingPublicRegistrations(PDO $connection): array
    {
        return $connection->query(
            'SELECT u.user_id, u.username, u.email_address, u.created_at, u.is_active, u.registration_status,
                    r.room_number AS selected_room_number,
                    s.student_id, s.student_name, s.contact_number,
                    s.education_level, s.school_name, s.course_program, s.year_level,
                    (SELECT COUNT(*) FROM students AS linked WHERE linked.user_id = u.user_id) AS linked_student_count
             FROM users AS u
             LEFT JOIN students AS s ON s.user_id = u.user_id
             LEFT JOIN rooms AS r ON r.room_id = u.registration_room_id
             WHERE u.role = \'student\' AND (u.registration_status = \'Pending\'
                OR (u.registration_status IS NULL AND u.is_active = 1 AND s.student_id IS NOT NULL))
             ORDER BY u.created_at, u.user_id'
        )->fetchAll();
    }

    public static function getPublicRegistrationReviewHistory(PDO $connection): array
    {
        return $connection->query(
            'SELECT registration_review_id, username, full_name, email_address,
                    selected_room_number, registration_status, rejection_reason,
                    reviewer_name, reviewed_at
             FROM public_registration_review_history
             ORDER BY reviewed_at DESC, registration_review_id DESC
             LIMIT 100'
        )->fetchAll();
    }

    public static function approvePublicRenterRegistration(
        PDO $connection,
        int $userId,
        int $adminUserId
    ): array {
        if ($userId < 1) {
            throw new DomainException('Select a valid pending renter registration.');
        }
        self::assertAdministrator($connection, $adminUserId);
        $connection->beginTransaction();
        try {
            $registration = $connection->prepare(
                'SELECT u.user_id, u.username, u.full_name, u.email_address,
                        u.registration_room_id, u.is_active, s.student_id, s.student_name, s.contact_number,
                        r.room_number AS selected_room_number,
                        (SELECT COUNT(*) FROM students AS linked WHERE linked.user_id = u.user_id) AS linked_student_count
                 FROM users AS u
                 LEFT JOIN students AS s ON s.user_id = u.user_id
                 LEFT JOIN rooms AS r ON r.room_id = u.registration_room_id
                 WHERE u.user_id = :user_id
                   AND u.role = \'student\'
                   AND (u.registration_status = \'Pending\' OR (u.registration_status IS NULL AND u.is_active = 1))
                 FOR UPDATE'
            );
            $registration->execute(['user_id' => $userId]);
            $rows = $registration->fetchAll();
            if (count($rows) !== 1 || (int) $rows[0]['linked_student_count'] !== 1
                || $rows[0]['student_id'] === null) {
                throw new DomainException('This registration is no longer pending or its student profile needs administrator review.');
            }
            $student = $rows[0];
            self::assertNoUnresolvedIdentityReview($connection, (int) $student['student_id']);
            $possibleDuplicate = $connection->prepare(
                'SELECT student_id
                 FROM students
                 WHERE student_id <> :student_id
                   AND LOWER(TRIM(student_name)) = LOWER(TRIM(:student_name))
                   AND TRIM(contact_number) = :contact_number
                 LIMIT 1
                 FOR UPDATE'
            );
            $possibleDuplicate->execute([
                'student_id' => $student['student_id'],
                'student_name' => $student['student_name'],
                'contact_number' => $student['contact_number'],
            ]);
            if ($possibleDuplicate->fetchColumn() !== false) {
                throw new DomainException('A matching student record now exists. Resolve the identity match before approving this account.');
            }

            $reviewedAt = (string) $connection->query('SELECT NOW()')->fetchColumn();
            $approve = $connection->prepare(
                'UPDATE users
                 SET registration_status = \'Approved\',
                     registration_reviewed_by = :admin_user_id,
                     registration_reviewed_at = :reviewed_at,
                     registration_rejection_reason = NULL
                 WHERE user_id = :user_id
                   AND role = \'student\'
                   AND (registration_status = \'Pending\' OR (registration_status IS NULL AND is_active = 1))'
            );
            $approve->execute([
                'admin_user_id' => $adminUserId,
                'reviewed_at' => $reviewedAt,
                'user_id' => $userId,
            ]);
            if ($approve->rowCount() !== 1) {
                throw new DomainException('This registration changed before approval. Review the current account status.');
            }
            $student['is_active'] = (int) $student['is_active'];
            self::recordPublicRegistrationReview($connection, $student, $adminUserId, 'Approved', null, $reviewedAt);
            self::recordPortalNotification($connection, $userId, (int) $student['student_id'], 'Identity verification',
                'The dormitory administrator verified your identity. You can review your account status in My Profile.',
                (int) $student['student_id'], 'Identity Verified', 'identity-verified:' . $userId);
            $connection->commit();
            return $student;
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public static function rejectPublicRenterRegistration(
        PDO $connection,
        int $userId,
        int $adminUserId,
        string $rejectionReason
    ): array {
        $rejectionReason = trim($rejectionReason);
        $reasonLength = preg_match_all('/./us', $rejectionReason);
        if ($userId < 1) {
            throw new DomainException('Select a valid pending renter registration.');
        }
        if ($rejectionReason === '' || $reasonLength === false || $reasonLength > 1000
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $rejectionReason)) {
            throw new DomainException('Enter a customer-facing rejection reason of 1-1000 characters.');
        }
        self::assertAdministrator($connection, $adminUserId);
        $connection->beginTransaction();
        try {
            $registration = $connection->prepare(
                'SELECT u.user_id, u.username, u.full_name, u.email_address,
                        u.registration_room_id, u.is_active, s.student_id, s.student_name,
                        r.room_number AS selected_room_number,
                        (SELECT COUNT(*) FROM students AS linked WHERE linked.user_id = u.user_id) AS linked_student_count
                 FROM users AS u
                 LEFT JOIN students AS s ON s.user_id = u.user_id
                 LEFT JOIN rooms AS r ON r.room_id = u.registration_room_id
                 WHERE u.user_id = :user_id
                   AND u.role = \'student\'
                   AND u.registration_status = \'Pending\'
                 FOR UPDATE'
            );
            $registration->execute(['user_id' => $userId]);
            $rows = $registration->fetchAll();
            if (count($rows) !== 1 || (int) $rows[0]['linked_student_count'] !== 1
                || $rows[0]['student_id'] === null) {
                throw new DomainException('This registration is no longer pending or its student profile needs administrator review.');
            }

            $reviewedAt = (string) $connection->query('SELECT NOW()')->fetchColumn();
            $reject = $connection->prepare(
                'UPDATE users
                 SET registration_status = \'Rejected\',
                     registration_reviewed_by = :admin_user_id,
                     registration_reviewed_at = :reviewed_at,
                     registration_rejection_reason = :rejection_reason
                 WHERE user_id = :user_id
                   AND role = \'student\'
                   AND registration_status = \'Pending\''
            );
            $reject->execute([
                'admin_user_id' => $adminUserId,
                'reviewed_at' => $reviewedAt,
                'rejection_reason' => $rejectionReason,
                'user_id' => $userId,
            ]);
            if ($reject->rowCount() !== 1) {
                throw new DomainException('This registration changed before rejection. Review the current account status.');
            }

            $student = $rows[0];
            self::recordPublicRegistrationReview(
                $connection,
                $student,
                $adminUserId,
                'Rejected',
                $rejectionReason,
                $reviewedAt
            );
            $connection->commit();
            return $student;
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    private static function recordPublicRegistrationReview(
        PDO $connection,
        array $registration,
        int $adminUserId,
        string $status,
        ?string $rejectionReason,
        string $reviewedAt
    ): void {
        $reviewer = $connection->prepare(
            'SELECT COALESCE(NULLIF(full_name, \'\'), username)
             FROM users
             WHERE user_id = :user_id AND role = \'admin\' AND is_active = 1'
        );
        $reviewer->execute(['user_id' => $adminUserId]);
        $reviewerName = $reviewer->fetchColumn();
        if (!is_string($reviewerName) || $reviewerName === '') {
            throw new DomainException('The reviewing administrator could not be identified.');
        }

        $history = $connection->prepare(
            'INSERT INTO public_registration_review_history (
                user_id, username, full_name, email_address, selected_room_number,
                registration_status, rejection_reason, reviewer_id, reviewer_name, reviewed_at
             ) VALUES (
                :user_id, :username, :full_name, :email_address, :selected_room_number,
                :registration_status, :rejection_reason, :reviewer_id, :reviewer_name, :reviewed_at
             )'
        );
        $history->execute([
            'user_id' => $registration['user_id'],
            'username' => $registration['username'],
            'full_name' => $registration['full_name'] ?: $registration['student_name'],
            'email_address' => $registration['email_address'],
            'selected_room_number' => $registration['selected_room_number'],
            'registration_status' => $status,
            'rejection_reason' => $rejectionReason,
            'reviewer_id' => $adminUserId,
            'reviewer_name' => $reviewerName,
            'reviewed_at' => $reviewedAt,
        ]);

        $notificationTitle = $status === 'Approved'
            ? 'Identity Verification Approved'
            : 'Identity Verification Rejected';
        $notificationMessage = $status === 'Approved'
            ? 'Your identity has been successfully verified by dormitory management. You may now continue with your booking process.'
            : 'Your identity verification could not be approved. Reason: ' . $rejectionReason
                . ' Please update your identity information and contact dormitory management if you need assistance.';
        self::recordPortalNotification(
            $connection,
            (int) $registration['user_id'],
            (int) $registration['student_id'],
            'Identity verification',
            $notificationMessage,
            null,
            $notificationTitle,
            'identity:' . strtolower($status) . ':' . (int) $registration['user_id']
        );
    }

    public static function getStats(PDO $connection): array
    {
        return $connection->query(
            'SELECT
                (SELECT COUNT(*) FROM users WHERE role = \'student\') AS total_accounts,
                (SELECT COUNT(*) FROM users WHERE role = \'student\' AND registration_status IS NOT NULL) AS registered_customers,
                COUNT(DISTINCT s.student_id) AS total_students,
                COUNT(DISTINCT CASE WHEN s.is_active = 1 THEN s.student_id END) AS active_students,
                COUNT(DISTINCT CASE WHEN s.is_active = 0 THEN s.student_id END) AS inactive_students,
                (SELECT COUNT(DISTINCT resident.student_id) FROM students AS resident
                 INNER JOIN rooms AS assigned ON assigned.room_number = resident.room_number
                 WHERE resident.residency_status IN (\'Active\', \'Active Resident\')
                   AND resident.move_in_date <= CURDATE()
                   AND (resident.move_out_date IS NULL OR resident.move_out_date > CURDATE())
                   AND resident.occupancy_type IS NOT NULL AND resident.agreed_monthly_rent IS NOT NULL
                   AND (assigned.capacity > 1 OR resident.occupancy_type = \'Private Room\')) AS residents_active,
                COUNT(DISTINCT CASE
                    WHEN s.is_active_resident = 0
                     AND (s.residency_status IS NULL OR s.residency_status NOT IN (\'Inactive\', \'Moved Out\'))
                     AND (s.residency_status IN (\'Pending\', \'Pending Move-in\') OR s.has_reservation = 1)
                    THEN s.student_id END) AS residents_pending,
                COUNT(DISTINCT CASE WHEN s.residency_status IN (\'Inactive\', \'Moved Out\') THEN s.student_id END) AS residents_inactive,
                COUNT(DISTINCT CASE WHEN s.residency_status IS NULL AND s.has_reservation = 0 THEN s.student_id END) AS residency_needs_review,
                COUNT(DISTINCT CASE WHEN s.has_any_booking = 1 THEN s.student_id END) AS students_with_bookings
             FROM (
                SELECT s.student_id, s.residency_status, u.is_active,
                    EXISTS (
                        SELECT 1 FROM bookings AS booking
                        WHERE booking.student_id = s.student_id AND booking.booking_status = \'Approved\'
                          AND (COALESCE(booking.actual_check_in_date, booking.check_in_date, booking.booking_date) >= CURDATE()
                               OR COALESCE(booking.actual_check_out_date, booking.check_out_date, \'9999-12-31\') > CURDATE())
                    ) AS has_reservation,
                    EXISTS (
                        SELECT 1 FROM bookings AS booking
                        WHERE booking.student_id = s.student_id
                    ) AS has_any_booking,
                    CASE WHEN u.is_active = 1
                         AND (u.registration_status IS NULL OR u.registration_status = \'Approved\')
                         AND s.residency_status IN (\'Active\', \'Active Resident\')
                         AND s.occupancy_type IS NOT NULL AND s.agreed_monthly_rent IS NOT NULL
                         AND (s.move_in_date IS NULL OR s.move_in_date <= CURDATE())
                         AND (s.move_out_date IS NULL OR s.move_out_date > CURDATE())
                         AND room.room_id IS NOT NULL
                         AND (
                            u.registration_status IS NULL OR EXISTS (
                                SELECT 1 FROM bookings AS booking
                                WHERE booking.student_id = s.student_id
                                  AND booking.booking_status = \'Approved\'
                                  AND booking.room_id = room.room_id
                                  AND booking.occupancy_type = s.occupancy_type
                                  AND COALESCE(booking.actual_check_in_date, booking.check_in_date, booking.booking_date) <= COALESCE(s.move_in_date, CURDATE())
                                  AND (COALESCE(booking.actual_check_out_date, booking.check_out_date) IS NULL OR COALESCE(booking.actual_check_out_date, booking.check_out_date) > COALESCE(s.move_in_date, CURDATE()))
                                  AND COALESCE(booking.actual_check_in_date, booking.check_in_date, booking.booking_date) <= CURDATE()
                                  AND (COALESCE(booking.actual_check_out_date, booking.check_out_date) IS NULL OR COALESCE(booking.actual_check_out_date, booking.check_out_date) > CURDATE())
                            )
                         )
                         THEN 1 ELSE 0 END AS is_active_resident
                FROM students AS s
                INNER JOIN users AS u ON u.user_id = s.user_id AND u.role = \'student\'
                INNER JOIN (
                    SELECT user_id FROM students WHERE user_id IS NOT NULL
                    GROUP BY user_id HAVING COUNT(*) = 1
                ) AS links ON links.user_id = u.user_id
                LEFT JOIN rooms AS room ON room.room_number = s.room_number
             ) AS s'
        )->fetch();
    }

    public static function getRecentAccounts(PDO $connection, int $limit = 8): array
    {
        $limit = max(1, min(25, $limit));
        return $connection->query(
            'SELECT u.user_id, u.username,
                    COALESCE(NULLIF(student.student_name, \'\'), NULLIF(u.full_name, \'\'), u.username) AS name,
                    CASE
                        WHEN student.room_number IS NOT NULL AND student.room_number <> \'\'
                            THEN CONCAT(\'Room \', student.room_number,
                                IF(student.residency_status IS NULL, \' · needs review\', \' · assigned\'))
                        WHEN preferred_room.room_number IS NOT NULL
                            THEN CONCAT(\'Room \', preferred_room.room_number, \' · preference\')
                        ELSE \'Not assigned\'
                    END AS room_label,
                    DATE_FORMAT(u.created_at, \'%b %e, %Y\') AS date_joined,
                    CASE u.registration_status
                        WHEN \'Approved\' THEN \'Verified\'
                        WHEN \'Pending\' THEN \'Pending verification\'
                        WHEN \'Rejected\' THEN \'Rejected\'
                        ELSE \'Legacy account\'
                    END AS identity_status,
                    u.is_active
             FROM users AS u
             LEFT JOIN (
                SELECT user_id, MIN(student_id) AS student_id
                FROM students WHERE user_id IS NOT NULL GROUP BY user_id HAVING COUNT(*) = 1
             ) AS linked ON linked.user_id = u.user_id
             LEFT JOIN students AS student ON student.student_id = linked.student_id
             LEFT JOIN rooms AS preferred_room ON preferred_room.room_id = u.registration_room_id
             WHERE u.role = \'student\'
             ORDER BY u.created_at DESC, u.user_id DESC
             LIMIT ' . $limit
        )->fetchAll();
    }

    public static function getStudents(PDO $connection, string $search = '', string $status = ''): array
    {
        $sql = <<<'SQL'
            SELECT
                s.student_id,
                s.user_id,
                s.student_name,
                s.first_name, s.middle_name, s.last_name, s.gender, s.date_of_birth,
                s.profile_picture_path,
                s.email_address, s.home_address, s.education_level, s.school_name, s.course_program, s.year_level,
                s.emergency_contact_person, s.emergency_contact_relationship, s.emergency_contact_number,
                s.residency_status, s.occupancy_type, s.move_in_date, s.move_out_date,
                s.agreed_room_rent, s.agreed_monthly_rent,
                s.contact_number,
                s.room_number,
                u.username AS account_username,
                u.role AS account_role,
                u.is_active AS account_is_active,
                u.registration_status AS account_registration_status,
                u.registration_rejection_reason AS account_rejection_reason,
                u.registration_reviewed_at AS account_identity_reviewed_at,
                u.created_at AS account_created_at,
                (
                    SELECT COUNT(*)
                    FROM students AS linked_student
                    WHERE linked_student.user_id = s.user_id
                ) AS account_student_count,
                (SELECT COUNT(*) FROM bookings AS b WHERE b.student_id = s.student_id) AS booking_count,
                (SELECT COUNT(*) FROM payments AS p WHERE p.student_id = s.student_id) AS payment_count
            FROM students AS s
            INNER JOIN users AS u ON u.user_id = s.user_id AND u.role = 'student'
            INNER JOIN (
                SELECT user_id FROM students WHERE user_id IS NOT NULL
                GROUP BY user_id HAVING COUNT(*) = 1
            ) AS valid_link ON valid_link.user_id = s.user_id
        SQL;
        $parameters = [];

        $conditions = [];
        if ($search !== '') {
            $conditions[] = '(s.student_name LIKE :name_search OR CAST(s.student_id AS CHAR) LIKE :id_search)';
            $searchTerm = '%' . $search . '%';
            $parameters['name_search'] = $searchTerm;
            $parameters['id_search'] = $searchTerm;
        }
        if (in_array($status, ['Active Resident', 'Pending Move-in', 'Moved Out', 'Active', 'Pending', 'Inactive'], true)) {
            $aliases = [
                'Active Resident' => ['Active Resident', 'Active'], 'Active' => ['Active Resident', 'Active'],
                'Pending Move-in' => ['Pending Move-in', 'Pending'], 'Pending' => ['Pending Move-in', 'Pending'],
                'Moved Out' => ['Moved Out', 'Inactive'], 'Inactive' => ['Moved Out', 'Inactive'],
            ];
            $conditions[] = 's.residency_status IN (:residency_status_new, :residency_status_legacy)';
            $parameters['residency_status_new'] = $aliases[$status][0];
            $parameters['residency_status_legacy'] = $aliases[$status][1];
        } elseif ($status === 'Review') {
            $conditions[] = 's.residency_status IS NULL';
        }
        if ($conditions !== []) $sql .= ' WHERE ' . implode(' AND ', $conditions);

        $sql .= ' ORDER BY s.student_name, s.student_id';
        $statement = $connection->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll();
    }

    public static function isActiveResidentForUser(PDO $connection, int $userId): bool
    {
        $statement = $connection->prepare(
            'SELECT s.student_id
             FROM students AS s
             INNER JOIN users AS u
               ON u.user_id = s.user_id
              AND u.role = \'student\'
              AND u.is_active = 1
             INNER JOIN rooms AS room
               ON room.room_number = s.room_number
             WHERE u.user_id = :user_id
               AND s.residency_status IN (\'Active\', \'Active Resident\')
               AND s.occupancy_type IS NOT NULL
               AND s.agreed_monthly_rent IS NOT NULL
               AND (s.move_in_date IS NULL OR s.move_in_date <= CURDATE())
               AND (s.move_out_date IS NULL OR s.move_out_date > CURDATE())
               AND (u.registration_status IS NULL OR u.registration_status = \'Approved\')
               AND (
                    u.registration_status IS NULL
                    OR EXISTS (
                        SELECT 1
                        FROM bookings AS booking
                        WHERE booking.student_id = s.student_id
                          AND booking.booking_status = \'Approved\'
                          AND booking.room_id = room.room_id
                          AND booking.occupancy_type = s.occupancy_type
                          AND COALESCE(booking.actual_check_in_date, booking.check_in_date, booking.booking_date) <= COALESCE(s.move_in_date, CURDATE())
                          AND (COALESCE(booking.actual_check_out_date, booking.check_out_date) IS NULL OR COALESCE(booking.actual_check_out_date, booking.check_out_date) > COALESCE(s.move_in_date, CURDATE()))
                          AND COALESCE(booking.actual_check_in_date, booking.check_in_date, booking.booking_date) <= CURDATE()
                          AND (COALESCE(booking.actual_check_out_date, booking.check_out_date) IS NULL OR COALESCE(booking.actual_check_out_date, booking.check_out_date) > CURDATE())
                    )
               )
               AND (
                    SELECT COUNT(*)
                    FROM students AS linked
                    WHERE linked.user_id = u.user_id
               ) = 1
             LIMIT 1'
        );
        $statement->execute(['user_id' => $userId]);

        return $statement->fetchColumn() !== false;
    }

    public static function assertActiveResidentForUser(PDO $connection, int $userId): void
    {
        if (!self::isActiveResidentForUser($connection, $userId)) {
            throw new DomainException('This feature is available only after identity verification, room assignment, and move-in are confirmed.');
        }
    }

    public static function recordPortalNotification(
        PDO $connection,
        int $userId,
        int $studentId,
        string $type,
        string $message,
        ?int $relatedId,
        ?string $title = null,
        ?string $deduplicationKey = null
    ): void {
        $allowedTypes = [
            'Registration', 'Identity verification', 'Booking', 'Room assignment', 'Move-in',
            'Monthly billing', 'Payment', 'Payment reminder', 'Maintenance',
        ];
        $title = trim((string) $title);
        if ($title === '') {
            $title = match ($type) {
                'Identity verification' => 'Identity Verification Update',
                'Booking' => 'Booking Update',
                'Room assignment' => 'Room Assignment Update',
                'Move-in' => 'Move-in Confirmed',
                'Monthly billing' => 'Monthly Rent Bill Available',
                'Payment' => 'Payment Update',
                'Payment reminder' => 'Rent Payment Reminder',
                'Maintenance' => 'Maintenance Request Update',
                default => 'Account Update',
            };
        }
        $deduplicationKey = $deduplicationKey ?? hash(
            'sha256',
            implode('|', [$userId, $studentId, $type, $relatedId ?? '', $title, $message])
        );
        if ($userId < 1 || $studentId < 1 || !in_array($type, $allowedTypes, true)
            || trim($message) === '' || mb_strlen($message, 'UTF-8') > 1000
            || mb_strlen($title, 'UTF-8') > 150 || $deduplicationKey === ''
            || strlen($deduplicationKey) > 190) {
            throw new DomainException('The student notification could not be recorded.');
        }

        $connection->exec("SET time_zone = '+08:00'");
        $statement = $connection->prepare(
            'INSERT INTO student_portal_notifications
                (user_id, student_id, notification_type, title, message, related_id, deduplication_key)
             VALUES
                (:user_id, :student_id, :notification_type, :title, :message, :related_id, :deduplication_key)
             ON DUPLICATE KEY UPDATE notification_id = notification_id'
        );
        $statement->execute([
            'user_id' => $userId,
            'student_id' => $studentId,
            'notification_type' => $type,
            'title' => $title,
            'message' => $message,
            'related_id' => $relatedId,
            'deduplication_key' => $deduplicationKey,
        ]);
    }

    public static function getPortalNotifications(
        PDO $connection,
        int $userId,
        int $limit = 8,
        int $offset = 0,
        bool $unreadOnly = false
    ): array
    {
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $unreadFilter = $unreadOnly ? ' AND read_at IS NULL' : '';
        $statement = $connection->prepare(
            'SELECT notification_id, notification_type, title, message, related_id, created_at, read_at
             FROM student_portal_notifications
             WHERE user_id = :user_id
               ' . $unreadFilter . '
             ORDER BY created_at DESC, notification_id DESC
             LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $statement->execute(['user_id' => $userId]);

        return $statement->fetchAll();
    }

    public static function getUnreadPortalNotificationCount(PDO $connection, int $userId): int
    {
        $statement = $connection->prepare(
            'SELECT COUNT(*)
             FROM student_portal_notifications
             WHERE user_id = :user_id AND read_at IS NULL'
        );
        $statement->execute(['user_id' => $userId]);
        return (int) $statement->fetchColumn();
    }

    public static function getPortalNotificationCount(PDO $connection, int $userId): int
    {
        $statement = $connection->prepare(
            'SELECT COUNT(*)
             FROM student_portal_notifications
             WHERE user_id = :user_id'
        );
        $statement->execute(['user_id' => $userId]);
        return (int) $statement->fetchColumn();
    }

    public static function markPortalNotificationRead(PDO $connection, int $userId, int $notificationId): void
    {
        $statement = $connection->prepare(
            'UPDATE student_portal_notifications
             SET read_at = COALESCE(read_at, CURRENT_TIMESTAMP)
             WHERE notification_id = :notification_id AND user_id = :user_id'
        );
        $statement->execute([
            'notification_id' => $notificationId,
            'user_id' => $userId,
        ]);
    }

    public static function markAllPortalNotificationsRead(PDO $connection, int $userId): void
    {
        $statement = $connection->prepare(
            'UPDATE student_portal_notifications
             SET read_at = CURRENT_TIMESTAMP
             WHERE user_id = :user_id AND read_at IS NULL'
        );
        $statement->execute(['user_id' => $userId]);
    }

    public static function residencyStatuses(): array
    {
        return ['Pending Move-in', 'Active Resident', 'Moved Out'];
    }

    public static function residencyLabel(?string $status): string
    {
        return match ($status) {
            'Active', 'Active Resident' => 'Active resident',
            'Pending', 'Pending Move-in' => 'Reserved',
            'Inactive', 'Moved Out' => 'Former resident',
            default => 'Not yet a resident',
        };
    }

    public static function profileRelationships(): array
    {
        return ['Parent', 'Guardian', 'Spouse', 'Sibling', 'Relative', 'Friend', 'Other'];
    }

    public static function updateOwnProfile(
        PDO $connection,
        int $userId,
        int $studentId,
        array $input,
        ?string $newPicturePath = null,
        bool $removePicture = false
    ): ?string
    {
        if ($userId < 1 || $studentId < 1) throw new DomainException('Your student profile could not be verified.');
        if ($newPicturePath !== null && preg_match('/\A[a-f0-9]{48}\.(?:jpg|png|webp)\z/D', $newPicturePath) !== 1) {
            throw new DomainException('The selected profile image could not be verified.');
        }
        $name = trim((string) ($input['full_name'] ?? ''));
        $nameLength = mb_strlen($name, 'UTF-8');
        if ($name === '' || $nameLength > 100 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new DomainException('Enter a valid full name of 1-100 characters.');
        }
        $gender = trim((string) ($input['gender'] ?? ''));
        $allowedGenders = ['Female', 'Male', 'Non-binary', 'Prefer not to say'];
        if ($gender !== '' && !in_array($gender, $allowedGenders, true)) throw new DomainException('Select a valid gender.');
        $dob = trim((string) ($input['date_of_birth'] ?? ''));
        if ($dob !== '' && (!self::isValidDate($dob) || $dob >= (string) $connection->query('SELECT CURDATE()')->fetchColumn())) {
            throw new DomainException('Enter a valid date of birth earlier than today.');
        }
        $fields = [
            'contact_number' => [20, trim((string) ($input['contact_number'] ?? ''))],
            'email_address' => [254, trim((string) ($input['email_address'] ?? ''))],
            'home_address' => [500, trim((string) ($input['home_address'] ?? ''))],
            'emergency_contact_person' => [150, trim((string) ($input['emergency_contact_person'] ?? ''))],
            'emergency_contact_relationship' => [100, trim((string) ($input['emergency_contact_relationship'] ?? ''))],
            'emergency_contact_number' => [30, trim((string) ($input['emergency_contact_number'] ?? ''))],
        ];
        foreach ($fields as $key => [$maximum, $value]) {
            if (mb_strlen($value, 'UTF-8') > $maximum || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                throw new DomainException(ucwords(str_replace('_', ' ', $key)) . ' is invalid or too long.');
            }
        }
        if ($fields['email_address'][1] !== '' && !self::isValidEmailAddress($fields['email_address'][1])) {
            throw new DomainException('Enter a valid email address no longer than 254 characters.');
        }
        $connection->beginTransaction();
        try {
            $lock = $connection->prepare('SELECT s.student_id,s.education_level,s.school_name,s.course_program,s.year_level,
                       s.emergency_contact_relationship,s.profile_picture_path
                FROM students s INNER JOIN users u ON u.user_id=s.user_id AND u.role=\'student\' AND u.is_active=1
                WHERE s.student_id=:student_id AND s.user_id=:user_id ORDER BY s.student_id LIMIT 2 FOR UPDATE');
            $lock->execute(['student_id' => $studentId, 'user_id' => $userId]);
            $ownedRecords = $lock->fetchAll();
            if (count($ownedRecords) !== 1) throw new DomainException('You may only update your own single active student profile.');
            $existing = $ownedRecords[0];
            $relationship = $fields['emergency_contact_relationship'][1];
            if ($relationship !== '' && !in_array($relationship, self::profileRelationships(), true)
                && $relationship !== (string) ($existing['emergency_contact_relationship'] ?? '')) {
                throw new DomainException('Select a valid emergency contact relationship.');
            }
            $education = StudentEducation::validate($input, $existing);
            $parts = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $firstName = $parts[0] ?? $name;
            $lastName = count($parts) > 1 ? array_pop($parts) : null;
            $middleName = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : null;
            $update = $connection->prepare('UPDATE students s
                INNER JOIN users u ON u.user_id=s.user_id AND u.role=\'student\' AND u.is_active=1
                SET s.student_name=:student_name,s.first_name=:first_name,s.middle_name=:middle_name,s.last_name=:last_name,
                    s.gender=:gender,s.date_of_birth=:date_of_birth,s.contact_number=:contact_number,
                    s.email_address=:email_address,s.home_address=:home_address,s.education_level=:education_level,s.school_name=:school_name,
                    s.course_program=:course_program,s.year_level=:year_level,
                    s.emergency_contact_person=:emergency_contact_person,
                    s.emergency_contact_relationship=:emergency_contact_relationship,
                    s.emergency_contact_number=:emergency_contact_number,u.full_name=:account_full_name,
                    s.profile_picture_path=:profile_picture_path
                WHERE s.student_id=:student_id AND s.user_id=:user_id');
            $update->execute([
                'student_name' => $name, 'first_name' => $firstName, 'middle_name' => $middleName, 'last_name' => $lastName,
                'gender' => $gender !== '' ? $gender : null, 'date_of_birth' => $dob !== '' ? $dob : null,
                'contact_number' => $fields['contact_number'][1] !== '' ? $fields['contact_number'][1] : null,
                'email_address' => $fields['email_address'][1] !== '' ? $fields['email_address'][1] : null,
                'home_address' => $fields['home_address'][1] !== '' ? $fields['home_address'][1] : null,
                'emergency_contact_person' => $fields['emergency_contact_person'][1] !== '' ? $fields['emergency_contact_person'][1] : null,
                'emergency_contact_relationship' => $relationship !== '' ? $relationship : null,
                'emergency_contact_number' => $fields['emergency_contact_number'][1] !== '' ? $fields['emergency_contact_number'][1] : null,
                'account_full_name' => $name,
                'profile_picture_path' => $removePicture ? null : ($newPicturePath ?? $existing['profile_picture_path']),
                'student_id' => $studentId, 'user_id' => $userId,
            ] + $education);
            $connection->commit();
            $oldPicture = is_string($existing['profile_picture_path']) ? $existing['profile_picture_path'] : null;
            $pictureChanged = $removePicture || $newPicturePath !== null;
            return $pictureChanged && $oldPicture !== $newPicturePath ? $oldPicture : null;
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $exception;
        }
    }

    public static function updateOwnProfilePicture(PDO $connection, int $userId, int $studentId, ?string $picturePath): ?string
    {
        if ($picturePath !== null && preg_match('/\A[a-f0-9]{48}\.(?:jpg|png|webp)\z/D', $picturePath) !== 1) {
            throw new DomainException('The selected profile image could not be verified.');
        }
        $connection->beginTransaction();
        try {
            $lock = $connection->prepare('SELECT s.profile_picture_path FROM students s
                INNER JOIN users u ON u.user_id=s.user_id AND u.role=\'student\' AND u.is_active=1
                WHERE s.student_id=:student_id AND s.user_id=:user_id ORDER BY s.student_id LIMIT 2 FOR UPDATE');
            $lock->execute(['student_id' => $studentId, 'user_id' => $userId]);
            $records = $lock->fetchAll();
            if (count($records) !== 1) throw new DomainException('You may only change the picture on your own active student profile.');
            $oldPath = $records[0]['profile_picture_path'];
            $update = $connection->prepare('UPDATE students s
                INNER JOIN users u ON u.user_id=s.user_id AND u.role=\'student\' AND u.is_active=1
                SET s.profile_picture_path=:picture WHERE s.student_id=:student_id AND s.user_id=:user_id');
            $update->execute(['picture' => $picturePath, 'student_id' => $studentId, 'user_id' => $userId]);
            $connection->commit();
            return is_string($oldPath) ? $oldPath : null;
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $exception;
        }
    }

    public static function assertAdministrator(PDO $connection, int $adminUserId): void
    {
        $statement = $connection->prepare('SELECT COUNT(*) FROM users WHERE user_id = :user_id AND role = \'admin\' AND is_active = 1');
        $statement->execute(['user_id' => $adminUserId]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new DomainException('An active administrator account is required for this action.');
        }
    }

    private static function assertNoUnresolvedIdentityReview(PDO $connection, int $studentId): void
    {
        $review = $connection->prepare("SELECT 1 FROM student_identity_reviews
            WHERE (student_id_low=? OR student_id_high=?) AND review_status <> 'Confirmed Different People'
            LIMIT 1 FOR UPDATE");
        $review->execute([$studentId, $studentId]);
        if ($review->fetchColumn() !== false) {
            throw new DomainException('Resolve the conflicting student identity records before proceeding.');
        }
    }

    public static function assertVerifiedBookingAccount(PDO $connection, int $studentId): void
    {
        $query = $connection->prepare("SELECT u.is_active,u.registration_status,
                (SELECT COUNT(*) FROM students AS linked WHERE linked.user_id=u.user_id) AS linked_count
            FROM students s JOIN users u ON u.user_id=s.user_id AND u.role='student'
            WHERE s.student_id=? FOR UPDATE");
        $query->execute([$studentId]);
        $account = $query->fetch();
        if (!$account || (int) $account['is_active'] !== 1 || (int) $account['linked_count'] !== 1) {
            throw new DomainException('An active student account linked to exactly one student record is required.');
        }
        if ($account['registration_status'] !== 'Approved') {
            throw new DomainException('A dormitory administrator must verify the student’s identity before this booking can proceed.');
        }
        self::assertNoUnresolvedIdentityReview($connection, $studentId);
    }

    public static function createStudentWithProfileAndAccount(PDO $connection, array $profile, string $username, string $password, int $adminUserId): int
    {
        require_once __DIR__ . '/room.php';
        self::assertAdministrator($connection, $adminUserId);
        if (($profile['identity_verified'] ?? '') !== 'yes') {
            throw new DomainException('Confirm that you verified the student’s identity and information.');
        }
        $fullName = trim(implode(' ', array_filter([
            trim((string) ($profile['first_name'] ?? '')),
            trim((string) ($profile['middle_name'] ?? '')),
            trim((string) ($profile['last_name'] ?? '')),
        ], static fn(string $part): bool => $part !== '')));
        $firstName = trim((string) ($profile['first_name'] ?? ''));
        $lastName = trim((string) ($profile['last_name'] ?? ''));
        $nameLength = preg_match_all('/./us', $fullName);
        if ($firstName === '' || $lastName === '' || $fullName === '' || $nameLength === false || $nameLength > 100) {
            throw new DomainException('Enter a valid first and last name (100 characters maximum).');
        }
        if (!in_array($profile['gender'] ?? null, ['Female', 'Male', 'Non-binary', 'Prefer not to say'], true)) {
            throw new DomainException('Select a valid gender option.');
        }
        if (!self::isValidDate((string) ($profile['date_of_birth'] ?? ''))) {
            throw new DomainException('Enter a valid date of birth.');
        }
        $today = (string) $connection->query('SELECT CURDATE()')->fetchColumn();
        if ((string) $profile['date_of_birth'] >= $today) {
            throw new DomainException('Date of birth must be earlier than today.');
        }
        foreach (['contact_number' => 20, 'home_address' => 500,
            'emergency_contact_person' => 150, 'emergency_contact_relationship' => 100, 'emergency_contact_number' => 30] as $key => $max) {
            $value = trim((string) ($profile[$key] ?? ''));
            if ($value === '' || mb_strlen($value, 'UTF-8') > $max || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                throw new DomainException('Enter a valid ' . str_replace('_', ' ', $key) . '.');
            }
            $profile[$key] = $value;
        }
        $education = StudentEducation::validate($profile);
        $email = trim((string) ($profile['email_address'] ?? ''));
        if (!self::isValidEmailAddress($email) || $email === '') throw new DomainException('Enter a valid email address.');
        if (!self::isValidUsername($username)) throw new DomainException('Username must be 3-50 characters using letters, numbers, dots, underscores, or hyphens.');
        if (strlen($password) < 12 || strlen($password) > 72) throw new DomainException('Passwords must be 12-72 bytes long.');
        if (!in_array($profile['occupancy_type'] ?? null, Room::occupancyTypes(), true)) throw new DomainException('Select Private Room or Shared Room.');

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if ($passwordHash === false) throw new RuntimeException('The student password could not be hashed.');
        $connection->beginTransaction();
        try {
            $roomId = (int) ($profile['room_id'] ?? 0);
            if ($roomId < 1) throw new DomainException('Select a room preference.');
            $room = Room::find($connection, $roomId);
            if ($room === null) throw new DomainException('The selected room no longer exists.');
            $bedsRequired = Room::bedsRequired((int) $room['capacity'], $profile['occupancy_type']);
            if ($room['effective_status'] !== 'Available' || (int) $room['available_beds'] < $bedsRequired) {
                throw new DomainException('Choose a room with enough available beds for the selected occupancy.');
            }
            $duplicate = $connection->prepare('SELECT student_id FROM students WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(:name)) AND contact_number <=> :contact LIMIT 1 FOR UPDATE');
            $duplicate->execute(['name' => $fullName, 'contact' => $profile['contact_number']]);
            if ($duplicate->fetchColumn() !== false) throw new DomainException('A student with this name and contact number already exists. Review and link the verified legacy record instead.');
            $accountConflict = $connection->prepare('SELECT user_id FROM users WHERE username = :username OR email_address = :email OR username = :email OR email_address = :username LIMIT 1 FOR UPDATE');
            $accountConflict->execute(['username' => $username, 'email' => $email]);
            if ($accountConflict->fetchColumn() !== false) throw new DomainException('That username or email address is already in use.');

            $user = $connection->prepare('INSERT INTO users
                (username, full_name, email_address, password_hash, role, is_active, registration_status,
                 registration_room_id, registration_reviewed_by, registration_reviewed_at)
                VALUES (:username, :full_name, :email, :password_hash, \'student\', 1, \'Approved\', :room_id, :admin_id, NOW())');
            $user->execute([
                'username' => $username,
                'full_name' => $fullName,
                'email' => $email,
                'password_hash' => $passwordHash,
                'room_id' => $roomId,
                'admin_id' => $adminUserId,
            ]);
            $userId = (int) $connection->lastInsertId();
            $student = $connection->prepare(<<<'SQL'
                INSERT INTO students (
                    user_id, student_name, first_name, middle_name, last_name, gender, date_of_birth,
                    contact_number, email_address, home_address, education_level, school_name, course_program, year_level,
                    emergency_contact_person, emergency_contact_relationship, emergency_contact_number
                ) VALUES (
                    :user_id, :student_name, :first_name, :middle_name, :last_name, :gender, :date_of_birth,
                    :contact_number, :email_address, :home_address, :education_level, :school_name, :course_program, :year_level,
                    :emergency_contact_person, :emergency_contact_relationship, :emergency_contact_number
                )
            SQL);
            $student->execute([
                'user_id' => $userId, 'student_name' => $fullName,
                'first_name' => trim($profile['first_name']), 'middle_name' => trim((string) ($profile['middle_name'] ?? '')) ?: null,
                'last_name' => trim($profile['last_name']), 'gender' => $profile['gender'], 'date_of_birth' => $profile['date_of_birth'],
                'contact_number' => $profile['contact_number'], 'email_address' => $email, 'home_address' => $profile['home_address'],
                'emergency_contact_person' => $profile['emergency_contact_person'], 'emergency_contact_relationship' => $profile['emergency_contact_relationship'],
                'emergency_contact_number' => $profile['emergency_contact_number'],
            ] + $education);
            $studentId = (int) $connection->lastInsertId();
            $connection->commit();
            return $studentId;
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            if ($exception instanceof PDOException && $exception->getCode() === '23000' && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('That username, email address, or student record is already in use.');
            }
            throw $exception;
        }
    }

    private static function isValidDate(string $value): bool
    {
        return DormDate::parse($value) !== null;
    }

    public static function getLegacyStudents(PDO $connection): array
    {
        return $connection->query(<<<'SQL'
            SELECT s.student_id, s.user_id, s.student_name, s.contact_number, s.room_number,
                   u.username AS account_username, u.role AS account_role,
                   (SELECT COUNT(*) FROM students x WHERE x.user_id = s.user_id) AS account_student_count,
                   (SELECT COUNT(*) FROM bookings b WHERE b.student_id = s.student_id) AS booking_count,
                   (SELECT COUNT(*) FROM payments p WHERE p.student_id = s.student_id) AS payment_count
            FROM students s LEFT JOIN users u ON u.user_id = s.user_id
            WHERE s.user_id IS NULL OR u.user_id IS NULL OR u.role <> 'student'
               OR (SELECT COUNT(*) FROM students x WHERE x.user_id = s.user_id) <> 1
            ORDER BY s.student_id
        SQL)->fetchAll();
    }

    public static function createStudentWithAccount(
        PDO $connection,
        string $name,
        ?string $contact,
        string $username,
        string $email,
        string $password,
        int $roomId
    ): int {
        if (!self::isValidUsername($username) || !self::isValidEmailAddress($email) || $email === null || $email === '') {
            throw new DomainException('Enter a valid unique username and email address.');
        }
        if (strlen($password) < 12 || strlen($password) > 72) {
            throw new DomainException('Passwords must be 12-72 bytes long.');
        }
        $nameLength = preg_match_all('/./us', $name);
        if ($name === '' || $nameLength === false || $nameLength > 100 || preg_match('/[\\x00-\\x1F\\x7F]/', $name)) {
            throw new DomainException('Enter a valid full name (100 characters maximum).');
        }
        if ($contact !== null && (strlen($contact) > 20 || preg_match('/[\\x00-\\x1F\\x7F]/', $contact))) {
            throw new DomainException('Contact number must be 20 characters or fewer.');
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if ($passwordHash === false) {
            throw new RuntimeException('The student password could not be hashed.');
        }
        $connection->beginTransaction();
        try {
            $roomQuery = $connection->prepare('SELECT room_id, room_number, capacity, status FROM rooms WHERE room_id = :id FOR UPDATE');
            $roomQuery->execute(['id' => $roomId]);
            $room = $roomQuery->fetch();
            if (!$room || $room['status'] === 'Maintenance') {
                throw new DomainException('Choose an available room.');
            }
            $occupancyQuery = $connection->prepare(
                'SELECT COUNT(*) FROM students WHERE room_number = :room_number'
            );
            $occupancyQuery->execute(['room_number' => $room['room_number']]);
            $occupied = (int) $occupancyQuery->fetchColumn();
            $reservationQuery = $connection->prepare(<<<'SQL'
                SELECT COUNT(DISTINCT b.student_id)
                FROM bookings b
                INNER JOIN students s ON s.student_id = b.student_id
                WHERE b.room_id = :room_id AND b.booking_status = 'Approved'
                  AND COALESCE(b.actual_check_in_date, b.check_in_date, b.booking_date) <= CURDATE()
                  AND (COALESCE(b.actual_check_out_date, b.check_out_date) IS NULL OR COALESCE(b.actual_check_out_date, b.check_out_date) > CURDATE())
                  AND (s.room_number IS NULL OR s.room_number <> :room_number)
            SQL);
            $reservationQuery->execute(['room_id' => $roomId, 'room_number' => $room['room_number']]);
            $reserved = (int) $reservationQuery->fetchColumn();
            if ($occupied + $reserved >= (int) $room['capacity']) {
                throw new DomainException('The selected room has no available bed.');
            }

            $duplicate = $connection->prepare(
                'SELECT student_id FROM students WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(:name)) AND contact_number <=> :contact LIMIT 1 FOR UPDATE'
            );
            $duplicate->execute(['name' => $name, 'contact' => $contact]);
            if ($duplicate->fetchColumn() !== false) {
                throw new DomainException('A student with this name and contact number already exists. Review legacy records and link the verified record instead.');
            }
            $conflict = $connection->prepare('SELECT user_id FROM users WHERE username = :username OR email_address = :email OR username = :email OR email_address = :username LIMIT 1 FOR UPDATE');
            $conflict->execute(['username' => $username, 'email' => $email]);
            if ($conflict->fetchColumn() !== false) {
                throw new DomainException('That username or email address is already in use.');
            }
            $user = $connection->prepare('INSERT INTO users (username, full_name, email_address, password_hash, role, is_active) VALUES (:username, :name, :email, :hash, \'student\', 1)');
            $user->execute(['username' => $username, 'name' => $name, 'email' => $email, 'hash' => $passwordHash]);
            $userId = (int) $connection->lastInsertId();
            $student = $connection->prepare('INSERT INTO students (user_id, student_name, contact_number, room_number) VALUES (:user_id, :name, :contact, :room_number)');
            $student->execute(['user_id' => $userId, 'name' => $name, 'contact' => $contact, 'room_number' => $room['room_number']]);
            $studentId = (int) $connection->lastInsertId();
            $connection->commit();
            return $studentId;
        } catch (PDOException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            if ($exception->getCode() === '23000' && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('That username or email address is already in use.');
            }
            throw $exception;
        } catch (DomainException $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $exception;
        }
    }

    public static function find(PDO $connection, int $studentId): ?array
    {
        $statement = $connection->prepare(
            'SELECT
                s.student_id,
                s.user_id,
                s.student_name,
                s.first_name, s.middle_name, s.last_name, s.gender, s.date_of_birth,
                s.profile_picture_path,
                s.contact_number,
                s.email_address, s.home_address, s.education_level, s.school_name, s.course_program, s.year_level,
                s.emergency_contact_person, s.emergency_contact_relationship, s.emergency_contact_number,
                s.room_number,
                s.residency_status, s.occupancy_type, s.move_in_date, s.move_out_date,
                s.agreed_room_rent, s.agreed_monthly_rent,
                u.username AS account_username,
                u.email_address AS account_email,
                u.role AS account_role,
                u.is_active AS account_is_active,
                u.registration_status AS account_registration_status,
                u.registration_rejection_reason AS account_rejection_reason,
                u.registration_reviewed_at AS account_identity_reviewed_at,
                u.created_at AS account_created_at,
                (
                    SELECT COUNT(*)
                    FROM students AS linked_student
                    WHERE linked_student.user_id = s.user_id
                ) AS account_student_count
             FROM students AS s
             LEFT JOIN users AS u ON u.user_id = s.user_id
             WHERE s.student_id = :student_id'
        );
        $statement->execute(['student_id' => $studentId]);
        $student = $statement->fetch();

        return $student === false ? null : $student;
    }

    public static function updateResidencyStatus(PDO $connection, int $studentId, string $status, string $effectiveDate, int $adminUserId): void
    {
        require_once __DIR__ . '/room.php';
        require_once __DIR__ . '/payment.php';
        self::assertAdministrator($connection, $adminUserId);
        if (!in_array($status, self::residencyStatuses(), true) || !self::isValidDate($effectiveDate)) {
            throw new DomainException('Select a supported residency status and valid effective date.');
        }
        $today = (string) $connection->query('SELECT CURDATE()')->fetchColumn();
        if ($status === 'Active Resident' && $effectiveDate > $today) {
            throw new DomainException('An active resident cannot have a future move-in date.');
        }
        if ($status === 'Moved Out' && $effectiveDate > $today) {
            throw new DomainException('The actual move-out date cannot be in the future.');
        }
        if ($status === 'Pending Move-in' && $effectiveDate < $today) {
            throw new DomainException('Scheduled move-in must be today or later.');
        }
        $connection->beginTransaction();
        try {
            $query = $connection->prepare('SELECT s.student_id, s.user_id, s.student_name, s.room_number,
                    s.occupancy_type, s.agreed_monthly_rent, s.residency_status, s.move_in_date, s.move_out_date,
                    u.registration_status, u.is_active
                FROM students AS s
                LEFT JOIN users AS u ON u.user_id = s.user_id AND u.role = \'student\'
                WHERE s.student_id = :student_id
                FOR UPDATE');
            $query->execute(['student_id' => $studentId]);
            $student = $query->fetch();
            if (!$student) throw new DomainException('The student record no longer exists.');
            if ($status === 'Moved Out') {
                if ($student['move_in_date'] === null || $effectiveDate < $student['move_in_date']
                    || !in_array($student['residency_status'], ['Active', 'Active Resident'], true)) {
                    throw new DomainException('Confirm actual move-in before recording a move-out on or after that date.');
                }
                self::assertActualResidencyDate($connection, $studentId, $effectiveDate);
                Payment::snapshotStayBills($connection, $studentId, max($student['move_in_date'], DormDate::shift($effectiveDate, -1)));
            }
            if ($status === 'Active Resident') {
                if ($student['user_id'] !== null && !in_array($student['residency_status'], ['Active', 'Active Resident'], true)) {
                    self::assertVerifiedBookingAccount($connection, $studentId);
                }
                self::assertActualResidencyDate($connection, $studentId, $effectiveDate);
                if ($student['move_out_date'] !== null && $effectiveDate > $student['move_out_date']
                    && in_array($student['residency_status'], ['Active', 'Active Resident'], true)) {
                    throw new DomainException('Actual move-in must fall before the recorded end of the current stay.');
                }
            }
            if (in_array($status, ['Active Resident', 'Pending Move-in'], true)) {
                if ($student['room_number'] === null || $student['occupancy_type'] === null || $student['agreed_monthly_rent'] === null) {
                    throw new DomainException('A confirmed room assignment and rental agreement are required before recording residency.');
                }
                $roomQuery = $connection->prepare('SELECT room_id FROM rooms WHERE room_number = :room_number');
                $roomQuery->execute(['room_number' => $student['room_number']]);
                $roomId = (int) $roomQuery->fetchColumn();
                if ($roomId < 1) throw new DomainException('The legacy room assignment must be resolved before recording residency.');
                $review = $connection->prepare("SELECT 1 FROM booking_occupancy_reviews AS review
                    JOIN bookings AS booking USING (booking_id)
                    WHERE booking.student_id=? AND booking.room_id=? AND booking.booking_status='Approved'
                      AND review.actual_move_in IS NULL AND COALESCE(booking.actual_check_out_date, booking.check_out_date, '9999-12-31')>CURDATE()
                    LIMIT 1");
                $review->execute([$studentId, $roomId]);
                if ($review->fetchColumn() !== false) {
                    throw new DomainException('Confirm actual move-in from the corrected booking in Booking Management.');
                }
                Room::assertCanAllocate($connection, $roomId, $student['occupancy_type'], $effectiveDate, '9999-12-31', $studentId);
            }
            if ($status === 'Active Resident') {
                if ($student['registration_status'] !== null
                    && ($student['registration_status'] !== 'Approved' || (int) $student['is_active'] !== 1)) {
                    throw new DomainException('Identity verification and active account access are required before confirming move-in.');
                }
                $approvedBooking = $connection->prepare(
                    'SELECT booking_id
                     FROM bookings
                     WHERE student_id = :student_id
                       AND booking_status = \'Approved\'
                       AND room_id = :room_id
                       AND occupancy_type = :occupancy_type
                       AND booking_date <= :booked_by
                       AND actual_check_out_date IS NULL
                       AND (check_out_date IS NULL OR check_out_date > :move_in_date)
                     ORDER BY (COALESCE(actual_check_in_date, check_in_date, booking_date) <= :arrival) DESC,
                       ABS(DATEDIFF(COALESCE(check_in_date, booking_date), :actual_date)), booking_id DESC
                     LIMIT 1
                     FOR UPDATE'
                );
                $approvedBooking->execute([
                    'student_id' => $studentId,
                    'room_id' => $roomId,
                    'occupancy_type' => $student['occupancy_type'],
                    'move_in_date' => $effectiveDate,
                    'booked_by' => $effectiveDate,
                    'arrival' => $effectiveDate,
                    'actual_date' => $effectiveDate,
                ]);
                $approvedBookingId = $approvedBooking->fetchColumn();
                if ($approvedBookingId === false && $student['registration_status'] !== null) {
                    throw new DomainException('An approved booking covering the actual move-in date is required before confirming residency.');
                }
                if ($approvedBookingId !== false) {
                    $actualArrival = $connection->prepare('UPDATE bookings SET actual_check_in_date=? WHERE booking_id=?');
                    $actualArrival->execute([$effectiveDate, $approvedBookingId]);
                }
            }
            $update = $connection->prepare('UPDATE students
                SET residency_status = :status,
                    move_in_date = CASE WHEN :is_moved_out = 1 THEN move_in_date ELSE :move_in_date END,
                    move_out_date = CASE WHEN :is_moved_out_2 = 1 THEN :move_out_date ELSE move_out_date END
                WHERE student_id = :student_id');
            $isMovedOut = $status === 'Moved Out' ? 1 : 0;
            $update->execute(['status' => $status, 'is_moved_out' => $isMovedOut, 'move_in_date' => $effectiveDate, 'is_moved_out_2' => $isMovedOut, 'move_out_date' => $effectiveDate, 'student_id' => $studentId]);
            $history = $connection->prepare('INSERT INTO student_residency_history (student_id, old_status, new_status, effective_date, changed_by) VALUES (:student_id, :old_status, :new_status, :effective_date, :admin_id)');
            $history->execute(['student_id' => $studentId, 'old_status' => $student['residency_status'], 'new_status' => $status, 'effective_date' => $effectiveDate, 'admin_id' => $adminUserId]);
            if ($status === 'Active Resident'
                && !in_array($student['residency_status'], ['Active', 'Active Resident'], true)) {
                Payment::createMoveInBill($connection, $studentId, $effectiveDate);
                if ($student['user_id'] !== null) {
                    self::recordPortalNotification(
                        $connection,
                        (int) $student['user_id'],
                        $studentId,
                        'Move-in',
                        'Your move-in was confirmed. You are now recorded as an active resident.',
                        null
                    );
                }
            }
            if ($student['room_number'] !== null) {
                $roomQuery = $connection->prepare('SELECT room_id FROM rooms WHERE room_number = :room_number');
                $roomQuery->execute(['room_number' => $student['room_number']]);
                $roomId = (int) $roomQuery->fetchColumn();
                if ($roomId > 0) {
                    if ($status === 'Moved Out') {
                        $stay = $connection->prepare("SELECT booking_id FROM bookings
                            WHERE student_id=? AND room_id=? AND booking_status='Approved' AND actual_check_out_date IS NULL
                              AND (actual_check_in_date=? OR (actual_check_in_date IS NULL
                                   AND COALESCE(check_in_date,booking_date)<=? AND COALESCE(check_out_date,'9999-12-31')>?))
                            ORDER BY actual_check_in_date DESC, COALESCE(check_in_date,booking_date) DESC, booking_id DESC
                            LIMIT 1 FOR UPDATE");
                        $stay->execute([$studentId, $roomId, $student['move_in_date'], $student['move_in_date'], $student['move_in_date']]);
                        $stayId = $stay->fetchColumn();
                        if ($stayId !== false) {
                            $closeStay = $connection->prepare('UPDATE bookings SET actual_check_out_date=? WHERE booking_id=?');
                            $closeStay->execute([$effectiveDate, $stayId]);
                        }
                    }
                    Room::refreshStatus($connection, $roomId);
                }
            }
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $exception;
        }
    }

    private static function assertActualResidencyDate(PDO $connection, int $studentId, string $date): void
    {
        $latest = self::latestActualResidencyDate($connection, $studentId);
        if ($latest !== null && $date < $latest) {
            throw new DomainException('The actual date cannot precede the latest confirmed residency event (' . $latest . ').');
        }
    }

    public static function latestActualResidencyDate(PDO $connection, int $studentId): ?string
    {
        $history = $connection->prepare("SELECT MAX(effective_date) FROM student_residency_history
            WHERE student_id=? AND new_status IN ('Active','Active Resident','Moved Out')");
        $history->execute([$studentId]);
        return $history->fetchColumn() ?: null;
    }

    public static function updateRentalAgreement(PDO $connection, int $studentId, string $occupancyType, string $effectiveDate, int $adminUserId): void
    {
        require_once __DIR__ . '/room.php';
        self::assertAdministrator($connection, $adminUserId);
        if (!in_array($occupancyType, Room::occupancyTypes(), true) || !self::isValidDate($effectiveDate)) {
            throw new DomainException('Select a valid occupancy type and effective date.');
        }
        $connection->beginTransaction();
        try {
            $query = $connection->prepare('SELECT student_id, room_number, residency_status FROM students WHERE student_id = :student_id FOR UPDATE');
            $query->execute(['student_id' => $studentId]);
            $student = $query->fetch();
            if (!$student || $student['room_number'] === null) throw new DomainException('A valid room assignment is required before changing the rental agreement.');
            $roomQuery = $connection->prepare('SELECT room_id FROM rooms WHERE room_number = :room_number');
            $roomQuery->execute(['room_number' => $student['room_number']]);
            $roomId = (int) $roomQuery->fetchColumn();
            if ($roomId < 1) throw new DomainException('The legacy room assignment must be resolved before changing its agreement.');
            $room = Room::assertCanAllocate($connection, $roomId, $occupancyType, $effectiveDate, '9999-12-31', $studentId);
            $update = $connection->prepare('UPDATE students SET occupancy_type = :occupancy_type, agreed_room_rent = :room_rent, agreed_monthly_rent = :student_rent WHERE student_id = :student_id');
            $update->execute(['occupancy_type' => $occupancyType, 'room_rent' => $room['monthly_rent'], 'student_rent' => $room['student_monthly_rent'], 'student_id' => $studentId]);
            $history = $connection->prepare('INSERT INTO student_rental_agreement_history (student_id, occupancy_type, room_monthly_rent, student_monthly_rent, effective_date, changed_by) VALUES (:student_id, :occupancy_type, :room_rent, :student_rent, :effective_date, :admin_id)');
            $history->execute(['student_id' => $studentId, 'occupancy_type' => $occupancyType, 'room_rent' => $room['monthly_rent'], 'student_rent' => $room['student_monthly_rent'], 'effective_date' => $effectiveDate, 'admin_id' => $adminUserId]);
            Room::refreshStatus($connection, $roomId);
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $exception;
        }
    }

    public static function getCurrentRoomAssignmentState(PDO $connection, int $studentId): array
    {
        $statement = $connection->prepare('SELECT s.room_number,s.occupancy_type,s.agreed_room_rent,s.agreed_monthly_rent,
                s.move_in_date,s.move_out_date,s.residency_status,room.room_id AS assigned_room_id
            FROM students s LEFT JOIN rooms room ON room.room_number=s.room_number
            WHERE s.student_id=:student_id');
        $statement->execute(['student_id' => $studentId]);
        $profile = $statement->fetch();
        if (!$profile) {
            return ['room_number' => null, 'room_exists' => false, 'approved_bookings' => [], 'reservation_booking' => null, 'conflicts' => [], 'under_review' => false];
        }

        $bookings = $connection->prepare('SELECT b.booking_id,b.room_id,r.room_number,b.occupancy_type,
                b.room_monthly_rent,b.student_monthly_rent,COALESCE(b.check_in_date, b.booking_date) AS check_in_date,
                b.actual_check_in_date,COALESCE(b.actual_check_out_date,b.check_out_date) AS check_out_date,
                EXISTS (SELECT 1 FROM booking_occupancy_reviews AS review WHERE review.booking_id=b.booking_id
                    AND review.actual_move_in IS NULL AND review.requested_room_id=b.room_id
                    AND review.revised_occupancy=b.occupancy_type AND review.revised_room_rent=b.room_monthly_rent
                    AND review.revised_student_rent=b.student_monthly_rent) AS reviewed_reservation
            FROM bookings b LEFT JOIN rooms r ON r.room_id=b.room_id
            WHERE b.student_id=:student_id AND b.booking_status=\'Approved\'
              AND COALESCE(b.actual_check_out_date, b.check_out_date, \'9999-12-31\')>CURDATE()
            ORDER BY (COALESCE(b.actual_check_in_date, b.check_in_date, b.booking_date)<=CURDATE()) DESC,
                COALESCE(b.actual_check_in_date, b.check_in_date, b.booking_date),b.booking_id DESC');
        $bookings->execute(['student_id' => $studentId]);
        $approved = $bookings->fetchAll();
        $conflicts = array_values(array_filter($approved, static function (array $booking) use ($profile): bool {
            if ((int) $booking['reviewed_reservation'] === 1 && $profile['assigned_room_id'] !== null
                && (int) $booking['room_id'] !== (int) $profile['assigned_room_id']
                && in_array($profile['residency_status'], ['Active', 'Active Resident'], true)
                && $profile['move_in_date'] !== null && $profile['agreed_monthly_rent'] !== null) return false;
            if ($profile['room_number'] === null) {
                return in_array($profile['residency_status'], ['Active', 'Active Resident', 'Pending', 'Pending Move-in'], true);
            }
            if ($profile['assigned_room_id'] === null
                || (string) $booking['room_number'] !== (string) $profile['room_number']) return true;
            if ($booking['occupancy_type'] !== $profile['occupancy_type']) return true;
            if ($profile['move_in_date'] !== null
                && (($booking['actual_check_in_date'] ?? $booking['check_in_date']) > $profile['move_in_date']
                    || ($booking['check_out_date'] !== null && $booking['check_out_date'] <= $profile['move_in_date']))) return true;
            if (($booking['room_monthly_rent'] === null) !== ($profile['agreed_room_rent'] === null)) return true;
            if ($profile['agreed_room_rent'] !== null && (float) $profile['agreed_room_rent'] !== (float) $booking['room_monthly_rent']) return true;
            if (($booking['student_monthly_rent'] === null) !== ($profile['agreed_monthly_rent'] === null)) return true;
            return $profile['agreed_monthly_rent'] !== null && (float) $profile['agreed_monthly_rent'] !== (float) $booking['student_monthly_rent'];
        }));
        $invalidAssignedRoom = $profile['room_number'] !== null && $profile['assigned_room_id'] === null;
        $reservationBooking = null;
        foreach ($approved as $booking) {
            if ($profile['room_number'] !== null && (string) $booking['room_number'] === (string) $profile['room_number']) {
                $reservationBooking = $booking;
                break;
            }
            if ($reservationBooking === null) $reservationBooking = $booking;
        }

        return [
            'room_number' => $profile['room_number'],
            'room_exists' => $profile['assigned_room_id'] !== null,
            'approved_bookings' => $approved,
            'reservation_booking' => $reservationBooking,
            'conflicts' => $conflicts,
            'under_review' => $invalidAssignedRoom || $conflicts !== [],
        ];
    }

    public static function confirmRoomAssignment(
        PDO $connection,
        int $studentId,
        int $roomId,
        string $occupancyType,
        string $checkInDate,
        ?string $checkOutDate,
        int $retainedBookingId,
        bool $cancelOtherApprovedBookings,
        string $decisionNote,
        int $adminUserId,
        bool $confirmActualMoveIn = false
    ): array {
        require_once __DIR__ . '/room.php';
        self::assertAdministrator($connection, $adminUserId);
        $decisionNote = trim($decisionNote);
        if ($studentId < 1 || $roomId < 1 || !in_array($occupancyType, Room::occupancyTypes(), true)
            || !self::isValidDate($checkInDate) || ($checkOutDate !== null && !self::isValidDate($checkOutDate))
            || ($checkOutDate !== null && $checkOutDate <= $checkInDate)
            || mb_strlen($decisionNote, 'UTF-8') < 10 || mb_strlen($decisionNote, 'UTF-8') > 500) {
            throw new DomainException('Enter a room, occupancy type, valid stay dates, and a resolution note of 10-500 characters.');
        }

        $connection->beginTransaction();
        try {
            $studentQuery = $connection->prepare('SELECT s.student_id,s.user_id,s.room_number,s.occupancy_type,
                    s.agreed_room_rent,s.agreed_monthly_rent,s.move_in_date,s.move_out_date,s.residency_status,
                    u.registration_status,u.is_active
                FROM students AS s
                LEFT JOIN users AS u ON u.user_id=s.user_id AND u.role=\'student\'
                WHERE s.student_id=:student_id FOR UPDATE');
            $studentQuery->execute(['student_id' => $studentId]);
            $student = $studentQuery->fetch();
            if (!$student) throw new DomainException('The student record no longer exists.');
            if ($confirmActualMoveIn) {
                self::assertVerifiedBookingAccount($connection, $studentId);
            }
            if ($student['registration_status'] !== null) {
                if ($student['registration_status'] !== 'Approved') {
                    throw new DomainException('Identity verification must be approved before assigning a room.');
                }
                if ((int) $student['is_active'] !== 1) {
                    throw new DomainException('This account is disabled. Do not assign accommodation until an administrator restores access.');
                }
                if ($retainedBookingId < 1) {
                    throw new DomainException('A matching approved booking is required before assigning a room to a registered customer.');
                }
            }

            $endDate = $checkOutDate ?? '9999-12-31';
            $bookingQuery = $connection->prepare('SELECT b.booking_id,b.room_id,r.room_number,b.occupancy_type,
                    b.room_monthly_rent,b.student_monthly_rent,b.booking_date,b.actual_check_in_date,
                    COALESCE(b.actual_check_in_date, b.check_in_date, b.booking_date) AS check_in_date,b.check_out_date
                FROM bookings b LEFT JOIN rooms r ON r.room_id=b.room_id
                WHERE b.student_id=:student_id AND b.booking_status=\'Approved\'
                  AND COALESCE(b.actual_check_in_date, b.check_in_date, b.booking_date)<:range_end
                  AND COALESCE(b.actual_check_out_date, b.check_out_date, \'9999-12-31\')>:range_start
                ORDER BY b.booking_id FOR UPDATE');
            $bookingQuery->execute(['student_id' => $studentId, 'range_end' => $endDate, 'range_start' => $checkInDate]);
            $overlappingBookings = $bookingQuery->fetchAll();
            $retainedBooking = null;
            foreach ($overlappingBookings as $booking) {
                if ((int) $booking['booking_id'] === $retainedBookingId) $retainedBooking = $booking;
            }
            if ($retainedBookingId > 0 && ($retainedBooking === null || (int) $retainedBooking['room_id'] !== $roomId)) {
                throw new DomainException('The booking selected to remain approved must overlap these dates and match the confirmed room.');
            }
            $reviewQuery = $connection->prepare('SELECT * FROM booking_occupancy_reviews WHERE booking_id=? ORDER BY review_id DESC LIMIT 1 FOR UPDATE');
            $reviewQuery->execute([$retainedBookingId]);
            $review = $reviewQuery->fetch();
            $today = (string) $connection->query('SELECT CURDATE()')->fetchColumn();
            if (!$confirmActualMoveIn && $checkInDate < $today) {
                throw new DomainException('Scheduled move-in must be today or later. Use residency confirmation for actual historical dates.');
            }
            if ($review && $review['actual_move_in'] === null && !$confirmActualMoveIn) {
                throw new DomainException('Confirm the actual move-in or transfer from the reviewed booking in Booking Management.');
            }
            if (!$confirmActualMoveIn && !empty($retainedBooking['actual_check_in_date'])) {
                throw new DomainException('Use residency management for a stay whose actual move-in is already confirmed.');
            }
            if (!$confirmActualMoveIn && $retainedBooking !== null && $checkInDate !== $retainedBooking['check_in_date']) {
                throw new DomainException('Use Reschedule Move-in on the approved booking before confirming a different scheduled date.');
            }
            if ($confirmActualMoveIn && ($retainedBooking === null || $retainedBooking['actual_check_in_date'] !== null
                || $checkInDate > $today || $retainedBooking['booking_date'] > $checkInDate
                || ($retainedBooking['check_out_date'] !== null && $retainedBooking['check_out_date'] <= $today)
                || (in_array($student['residency_status'], ['Active', 'Active Resident'], true)
                    && $student['move_in_date'] !== null && $student['move_in_date'] > $checkInDate)
                || $retainedBooking['occupancy_type'] !== $occupancyType || $retainedBooking['room_monthly_rent'] === null
                || Room::calculateStudentRent($retainedBooking['room_monthly_rent'], $occupancyType)
                    !== $retainedBooking['student_monthly_rent']
                || ($review && ($review['actual_move_in'] !== null
                    || $retainedBooking['occupancy_type'] !== $review['revised_occupancy']
                    || $retainedBooking['room_monthly_rent'] !== $review['revised_room_rent']
                    || $retainedBooking['student_monthly_rent'] !== $review['revised_student_rent']
                    || (int) $review['requested_room_id'] !== $roomId))
                || $checkOutDate !== $retainedBooking['check_out_date'])) {
                throw new DomainException('Confirm an open approved agreement and choose a date from the booking date through today, within the stay and on or after any prior residency dates.');
            }
            if ($confirmActualMoveIn) {
                self::assertActualResidencyDate($connection, $studentId, $checkInDate);
                $pending = $connection->prepare("SELECT booking_id FROM bookings
                    WHERE student_id=? AND booking_status='Pending'
                      AND COALESCE(actual_check_in_date, check_in_date, booking_date)<? AND COALESCE(actual_check_out_date, check_out_date, '9999-12-31')>?
                    LIMIT 1 FOR UPDATE");
                $pending->execute([$studentId, $endDate, $checkInDate]);
                if ($pending->fetchColumn() !== false) {
                    throw new DomainException('Resolve the overlapping pending booking before confirming this move-in.');
                }
            }
            $cancelledBookings = array_values(array_filter($overlappingBookings, static fn(array $booking): bool => (int) $booking['booking_id'] !== $retainedBookingId));
            $endedBooking = null;
            if ($confirmActualMoveIn && count($cancelledBookings) === 1) {
                $prior = $cancelledBookings[0];
                if ($prior['room_number'] === $student['room_number'] && (int) $prior['room_id'] !== $roomId
                    && in_array($student['residency_status'], ['Active', 'Active Resident'], true)
                    && $student['move_in_date'] !== null && $student['move_in_date'] <= $checkInDate
                    && $prior['check_in_date'] <= $student['move_in_date']
                    && $prior['occupancy_type'] === $student['occupancy_type']) {
                    $endedBooking = $prior;
                    $cancelledBookings = [];
                }
            }
            if ($cancelledBookings !== [] && !$cancelOtherApprovedBookings) {
                throw new DomainException('Review the overlapping approved bookings and explicitly authorize cancelling the ones that will not remain approved.');
            }

            $room = Room::assertCanAllocate($connection, $roomId, $occupancyType, $checkInDate, $endDate, $studentId, $retainedBookingId);
            if ($confirmActualMoveIn) {
                if ($endedBooking !== null) {
                    require_once __DIR__ . '/payment.php';
                    Payment::snapshotStayBills($connection, $studentId, DormDate::shift(substr($checkInDate, 0, 7) . '-01', -1));
                }
                $room['monthly_rent'] = $retainedBooking['room_monthly_rent'];
                $room['student_monthly_rent'] = $retainedBooking['student_monthly_rent'];
                $actualArrival = $connection->prepare('UPDATE bookings SET actual_check_in_date=? WHERE booking_id=?');
                $actualArrival->execute([$checkInDate, $retainedBookingId]);
                if ($endedBooking !== null) {
                    $endPriorBooking = $connection->prepare('UPDATE bookings SET actual_check_out_date=? WHERE booking_id=?');
                    $endPriorBooking->execute([$checkInDate, $endedBooking['booking_id']]);
                }
            } elseif ($retainedBooking !== null) {
                if ($retainedBooking['occupancy_type'] !== $occupancyType
                    || $retainedBooking['check_out_date'] !== $checkOutDate
                    || $retainedBooking['room_monthly_rent'] === null
                    || Room::calculateStudentRent($retainedBooking['room_monthly_rent'], $occupancyType)
                        !== $retainedBooking['student_monthly_rent']) {
                    throw new DomainException('The assignment must match the approved booking. Use the controlled occupancy review for a correction to the agreement.');
                }
                $room['monthly_rent'] = $retainedBooking['room_monthly_rent'];
                $room['student_monthly_rent'] = $retainedBooking['student_monthly_rent'];
            }
            if ($cancelledBookings !== []) {
                $cancelIds = array_map(static fn(array $booking): int => (int) $booking['booking_id'], $cancelledBookings);
                $placeholders = implode(',', array_fill(0, count($cancelIds), '?'));
                $cancelQuery = $connection->prepare("UPDATE bookings SET booking_status='Cancelled' WHERE student_id=? AND booking_status='Approved' AND booking_id IN ($placeholders)");
                $cancelQuery->execute(array_merge([$studentId], $cancelIds));
                if ($cancelQuery->rowCount() !== count($cancelIds)) throw new DomainException('One or more approved bookings changed while resolving this assignment. Reload and review again.');
            } else {
                $cancelIds = [];
            }

            $oldRoomQuery = $connection->prepare('SELECT room_id FROM rooms WHERE room_number=:room_number');
            $oldRoomQuery->execute(['room_number' => $student['room_number']]);
            $oldRoomId = (int) $oldRoomQuery->fetchColumn();
            if (!$confirmActualMoveIn && $oldRoomId > 0 && $oldRoomId !== $roomId
                && in_array($student['residency_status'], ['Active', 'Active Resident'], true)) {
                throw new DomainException('Use Confirm Actual Move-in on the destination booking when the student actually transfers. Their current room remains assigned until then.');
            }
            $hasConfirmedMoveIn = in_array($student['residency_status'], ['Active', 'Active Resident'], true)
                && $student['move_in_date'] !== null && $student['move_in_date'] <= $today && $checkInDate <= $today;
            $assignmentResidencyStatus = $confirmActualMoveIn ? 'Active Resident' : ($hasConfirmedMoveIn
                ? $student['residency_status']
                : 'Pending Move-in');
            $updateStudent = $connection->prepare('UPDATE students SET room_number=:room_number,occupancy_type=:occupancy_type,
                agreed_room_rent=:room_rent,agreed_monthly_rent=:student_rent,move_in_date=:check_in_date,move_out_date=:check_out_date,
                residency_status=:residency_status
                WHERE student_id=:student_id');
            $updateStudent->execute([
                'room_number' => $room['room_number'],
                'occupancy_type' => $occupancyType,
                'room_rent' => $room['monthly_rent'],
                'student_rent' => $room['student_monthly_rent'],
                'check_in_date' => $checkInDate,
                'check_out_date' => $checkOutDate,
                'residency_status' => $assignmentResidencyStatus,
                'student_id' => $studentId,
            ]);
            if ($confirmActualMoveIn || $assignmentResidencyStatus !== $student['residency_status']) {
                $residencyHistory = $connection->prepare(
                    'INSERT INTO student_residency_history
                        (student_id, old_status, new_status, effective_date, changed_by)
                     VALUES (:student_id, :old_status, :new_status, :effective_date, :admin_id)'
                );
                $residencyHistory->execute([
                    'student_id' => $studentId,
                    'old_status' => $student['residency_status'],
                    'new_status' => $assignmentResidencyStatus,
                    'effective_date' => $checkInDate,
                    'admin_id' => $adminUserId,
                ]);
            }
            $agreementHistory = $connection->prepare('INSERT INTO student_rental_agreement_history
                (student_id,occupancy_type,room_monthly_rent,student_monthly_rent,effective_date,changed_by)
                VALUES (:student_id,:occupancy_type,:room_rent,:student_rent,:effective_date,:admin_id)');
            $agreementHistory->execute([
                'student_id' => $studentId, 'occupancy_type' => $occupancyType,
                'room_rent' => $room['monthly_rent'], 'student_rent' => $room['student_monthly_rent'],
                'effective_date' => $checkInDate, 'admin_id' => $adminUserId,
            ]);
            $history = $connection->prepare('INSERT INTO student_room_assignment_history
                (student_id,old_room_number,new_room_number,old_occupancy_type,new_occupancy_type,
                 old_room_monthly_rent,new_room_monthly_rent,old_student_monthly_rent,new_student_monthly_rent,
                 old_move_in_date,old_move_out_date,new_move_in_date,new_move_out_date,retained_booking_id,
                 cancelled_booking_ids,decision_note,changed_by)
                VALUES (:student_id,:old_room,:new_room,:old_occupancy,:new_occupancy,:old_room_rent,:new_room_rent,
                 :old_student_rent,:new_student_rent,:old_check_in,:old_check_out,:new_check_in,:new_check_out,
                 :retained_booking,:cancelled_ids,:decision_note,:admin_id)');
            $history->execute([
                'student_id' => $studentId, 'old_room' => $student['room_number'], 'new_room' => $room['room_number'],
                'old_occupancy' => $student['occupancy_type'], 'new_occupancy' => $occupancyType,
                'old_room_rent' => $student['agreed_room_rent'], 'new_room_rent' => $room['monthly_rent'],
                'old_student_rent' => $student['agreed_monthly_rent'], 'new_student_rent' => $room['student_monthly_rent'],
                'old_check_in' => $student['move_in_date'], 'old_check_out' => $student['move_out_date'],
                'new_check_in' => $checkInDate, 'new_check_out' => $checkOutDate,
                'retained_booking' => $retainedBookingId > 0 ? $retainedBookingId : null,
                'cancelled_ids' => json_encode($cancelIds, JSON_THROW_ON_ERROR),
                'decision_note' => $decisionNote, 'admin_id' => $adminUserId,
            ]);
            if ($confirmActualMoveIn && $review) {
                $confirmReview = $connection->prepare('UPDATE booking_occupancy_reviews
                    SET actual_move_in=?, confirmed_by=?, confirmed_at=NOW() WHERE review_id=?');
                $confirmReview->execute([$checkInDate, $adminUserId, $review['review_id']]);
            }
            if ($student['user_id'] !== null) {
                self::recordPortalNotification(
                    $connection,
                    (int) $student['user_id'],
                    $studentId,
                    $confirmActualMoveIn ? 'Move-in' : 'Room assignment',
                    $confirmActualMoveIn
                        ? 'Your actual move-in to Room ' . $room['room_number'] . ' was confirmed.'
                        : 'Room ' . $room['room_number'] . ' was assigned to you. Move-in still requires administrator confirmation.',
                    null
                );
            }
            foreach (array_unique(array_filter(array_merge([$oldRoomId, $roomId], array_map(static fn(array $booking): int => (int) $booking['room_id'], $cancelledBookings)))) as $refreshRoomId) {
                Room::refreshStatus($connection, (int) $refreshRoomId);
            }
            if ($confirmActualMoveIn && !in_array($student['residency_status'], ['Active', 'Active Resident'], true)) {
                require_once __DIR__ . '/payment.php';
                Payment::createMoveInBill($connection, $studentId, $checkInDate);
            }
            $connection->commit();
            return ['room_number' => $room['room_number'], 'occupancy_type' => $occupancyType,
                'room_monthly_rent' => $room['monthly_rent'], 'student_monthly_rent' => $room['student_monthly_rent'],
                'cancelled_booking_ids' => $cancelIds];
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $exception;
        }
    }

    public static function createStudentAccount(
        PDO $connection,
        int $studentId,
        string $username,
        string $password,
        bool $replaceAdministratorLink,
        ?string $emailAddress,
        int $adminUserId,
        bool $identityVerified
    ): void {
        self::assertAdministrator($connection, $adminUserId);
        if (!$identityVerified) {
            throw new DomainException('Confirm that you verified the student’s identity and information.');
        }
        if ($studentId < 1) {
            throw new DomainException('Select a valid existing student record.');
        }
        if (!self::isValidUsername($username)) {
            throw new DomainException('Username must be 3-50 characters using letters, numbers, dots, underscores, or hyphens.');
        }
        if (!self::isValidEmailAddress($emailAddress)) {
            throw new DomainException('Enter a valid email address no longer than 254 characters.');
        }
        if (strlen($password) < 12 || strlen($password) > 72) {
            throw new DomainException('Temporary passwords must be 12-72 bytes long.');
        }

        if ($emailAddress === '') {
            $emailAddress = null;
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if ($passwordHash === false) {
            throw new RuntimeException('The student password could not be hashed.');
        }

        $connection->beginTransaction();

        try {
            $studentQuery = $connection->prepare(
                'SELECT student_id, student_name, user_id
                 FROM students
                 WHERE student_id = :student_id
                 FOR UPDATE'
            );
            $studentQuery->execute(['student_id' => $studentId]);
            $student = $studentQuery->fetch();
            if ($student === false) {
                throw new DomainException('The selected student record no longer exists.');
            }

            $existingUserId = $student['user_id'] === null ? null : (int) $student['user_id'];
            self::assertNoUnresolvedIdentityReview($connection, $studentId);
            if ($existingUserId !== null) {
                $existingUserQuery = $connection->prepare(
                    'SELECT role
                     FROM users
                     WHERE user_id = :user_id
                     FOR UPDATE'
                );
                $existingUserQuery->execute(['user_id' => $existingUserId]);
                $existingRole = $existingUserQuery->fetchColumn();
                if ($existingRole === false) {
                    throw new DomainException('The student record has an invalid account link. No changes were made.');
                }
                if ($existingRole === 'student') {
                    throw new DomainException('This student already has a linked student account.');
                }
                if ($existingRole !== 'admin' || !$replaceAdministratorLink) {
                    throw new DomainException('This student record has a conflicting account link and cannot receive an account yet.');
                }

                $linkedStudentsQuery = $connection->prepare(
                    'SELECT student_id
                     FROM students
                     WHERE user_id = :user_id
                     FOR UPDATE'
                );
                $linkedStudentsQuery->execute(['user_id' => $existingUserId]);
                $linkedStudentIds = array_map('intval', $linkedStudentsQuery->fetchAll(PDO::FETCH_COLUMN));
                if ($linkedStudentIds !== [$studentId]) {
                    throw new DomainException('The admin account is linked to multiple student records. No links were changed.');
                }
            }

            $usernameQuery = $connection->prepare(
                'SELECT user_id FROM users WHERE username = :username LIMIT 1'
            );
            $usernameQuery->execute(['username' => $username]);
            if ($usernameQuery->fetchColumn() !== false) {
                throw new DomainException('That username is already in use.');
            }

            $usernameEmailQuery = $connection->prepare(
                'SELECT user_id
                 FROM users
                 WHERE email_address = :email_address
                 LIMIT 1
                 FOR UPDATE'
            );
            $usernameEmailQuery->execute(['email_address' => $username]);
            if ($usernameEmailQuery->fetchColumn() !== false) {
                throw new DomainException('That username is already in use as an email address.');
            }

            if ($emailAddress !== null) {
                $emailQuery = $connection->prepare(
                    'SELECT user_id, username
                     FROM users
                     WHERE email_address = :email_address
                        OR username = :username
                     LIMIT 1
                     FOR UPDATE'
                );
                $emailQuery->execute([
                    'email_address' => $emailAddress,
                    'username' => $emailAddress,
                ]);
                $emailConflict = $emailQuery->fetch();
                if ($emailConflict !== false) {
                    if ($emailConflict['username'] === $emailAddress) {
                        throw new DomainException('That email address is already in use as a username.');
                    }
                    throw new DomainException('That email address is already in use.');
                }
            }

            $insertUser = $connection->prepare(
                'INSERT INTO users (username, full_name, email_address, password_hash, role, is_active,
                    registration_status, registration_reviewed_by, registration_reviewed_at)
                 VALUES (:username, :full_name, :email_address, :password_hash, \'student\', 1, \'Approved\', :admin_id, NOW())'
            );
            $insertUser->execute([
                'username' => $username,
                'full_name' => $student['student_name'],
                'email_address' => $emailAddress,
                'password_hash' => $passwordHash,
                'admin_id' => $adminUserId,
            ]);
            $newUserId = (int) $connection->lastInsertId();

            $linkStudent = $connection->prepare(
                'UPDATE students
                 SET user_id = :new_user_id
                 WHERE student_id = :student_id
                   AND ' . ($existingUserId === null ? 'user_id IS NULL' : 'user_id = :existing_user_id')
            );
            $parameters = [
                'new_user_id' => $newUserId,
                'student_id' => $studentId,
            ];
            if ($existingUserId !== null) {
                $parameters['existing_user_id'] = $existingUserId;
            }
            $linkStudent->execute($parameters);
            if ($linkStudent->rowCount() !== 1) {
                throw new DomainException('The student account link changed before it could be saved. No account was created.');
            }

            $connection->commit();
        } catch (PDOException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            if ($exception->getCode() === '23000' && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('That username or email address is already in use.');
            }
            throw $exception;
        } catch (DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public static function resetStudentPassword(PDO $connection, int $studentId, int $expectedUserId, int $adminUserId): string
    {
        self::assertAdministrator($connection, $adminUserId);
        // 128 bits of randomness. The clear value is returned once to the authorized administrator.
        $temporaryPassword = bin2hex(random_bytes(16));
        $hash = password_hash($temporaryPassword, PASSWORD_DEFAULT);
        if ($hash === false) throw new RuntimeException('Password hashing failed.');

        $connection->beginTransaction();
        try {
            $profile = $connection->prepare('SELECT user_id FROM students WHERE student_id = ? FOR UPDATE');
            $profile->execute([$studentId]);
            $userId = (int) $profile->fetchColumn();
            if ($userId < 1 || $userId !== $expectedUserId) {
                throw new DomainException('The linked account changed. Reopen the student record and verify their identity again.');
            }
            $links = $connection->prepare('SELECT student_id FROM students WHERE user_id = ? FOR UPDATE');
            $links->execute([$userId]);
            if (array_map('intval', $links->fetchAll(PDO::FETCH_COLUMN)) !== [$studentId]) {
                throw new DomainException('This account is linked to multiple student records. Resolve the account conflict first.');
            }
            $update = $connection->prepare(
                "UPDATE users SET password_hash = ?, password_change_required = 1 WHERE user_id = ? AND role = 'student'"
            );
            $update->execute([$hash, $userId]);
            if ($update->rowCount() !== 1) throw new DomainException('Only student accounts can be reset here.');

            $otpTable = $connection->query("SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = 'password_reset_challenges'")->fetchColumn();
            if ((int) $otpTable === 1) {
                $invalidate = $connection->prepare('UPDATE password_reset_challenges SET invalidated_at = UTC_TIMESTAMP()
                    WHERE user_id = ? AND consumed_at IS NULL AND invalidated_at IS NULL');
                $invalidate->execute([$userId]);
            }
            $audit = $connection->prepare('INSERT INTO student_password_reset_history (student_user_id, administrator_user_id) VALUES (?, ?)');
            $audit->execute([$userId, $adminUserId]);
            $connection->commit();
            return $temporaryPassword;
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $exception;
        }
    }

    public static function getBookings(PDO $connection, int $studentId): array
    {
        $statement = $connection->prepare(
            'SELECT
                b.booking_id,
                b.room_id,
                b.occupancy_type,
                b.room_monthly_rent,
                b.student_monthly_rent,
                r.room_number,
                b.booking_date,
                b.check_in_date,
                b.actual_check_in_date,
                b.check_out_date,
                b.actual_check_out_date,
                CASE WHEN b.booking_status=\'Approved\'
                    AND COALESCE(b.actual_check_out_date,b.check_out_date)<=CURDATE()
                    THEN \'Completed\' ELSE b.booking_status END AS booking_status
             FROM bookings AS b
             LEFT JOIN rooms AS r ON r.room_id = b.room_id
             WHERE b.student_id = :student_id
             ORDER BY b.booking_date DESC, b.booking_id DESC'
        );
        $statement->execute(['student_id' => $studentId]);

        return $statement->fetchAll();
    }

    public static function getRoomAssignmentHistory(PDO $connection, int $studentId): array
    {
        $statement = $connection->prepare('SELECT history.*,admin.username AS administrator_username
            FROM student_room_assignment_history history
            INNER JOIN users admin ON admin.user_id=history.changed_by
            WHERE history.student_id=:student_id
            ORDER BY history.created_at DESC,history.assignment_history_id DESC');
        $statement->execute(['student_id' => $studentId]);
        return $statement->fetchAll();
    }

    public static function getPayments(PDO $connection, int $studentId): array
    {
        $statement = $connection->prepare(
            'SELECT payment_id, amount, payment_date, billing_month, payment_method, payment_status
             FROM payments
             WHERE student_id = :student_id
             ORDER BY payment_date DESC, payment_id DESC'
        );
        $statement->execute(['student_id' => $studentId]);

        return $statement->fetchAll();
    }

    public static function getUnresolvedIdentityReviews(PDO $connection): array
    {
        return $connection->query(
            'SELECT
                review.student_id_low,
                review.student_id_high,
                review.review_status,
                low_student.student_name AS low_student_name,
                high_student.student_name AS high_student_name
             FROM student_identity_reviews AS review
             INNER JOIN students AS low_student
                ON low_student.student_id = review.student_id_low
             INNER JOIN students AS high_student
                ON high_student.student_id = review.student_id_high
             WHERE review.review_status = \'Needs Further Review\'
             ORDER BY review.student_id_low, review.student_id_high'
        )->fetchAll();
    }

    public static function identityReviewStatuses(): array
    {
        return [
            'Needs Further Review',
            'Confirmed Same Person',
            'Confirmed Different People',
        ];
    }

    public static function getIdentityReviews(PDO $connection): array
    {
        return $connection->query(
            'SELECT student_id_low, student_id_high, review_status, reviewed_by, reviewed_at
             FROM student_identity_reviews
             ORDER BY student_id_low, student_id_high'
        )->fetchAll();
    }

    public static function findIdentityReview(PDO $connection, int $studentIdLow, int $studentIdHigh): ?array
    {
        $statement = $connection->prepare(
            'SELECT
                review.student_id_low,
                review.student_id_high,
                review.review_status,
                review.reviewed_by,
                review.reviewed_at,
                reviewer.username AS reviewer_username,
                low_student.student_name AS low_student_name,
                low_student.user_id AS low_user_id,
                low_student.contact_number AS low_contact_number,
                low_student.room_number AS low_room_number,
                low_user.username AS low_username,
                low_user.role AS low_user_role,
                low_user.is_active AS low_user_active,
                high_student.student_name AS high_student_name,
                high_student.user_id AS high_user_id,
                high_student.contact_number AS high_contact_number,
                high_student.room_number AS high_room_number,
                high_user.username AS high_username,
                high_user.role AS high_user_role,
                high_user.is_active AS high_user_active
             FROM student_identity_reviews AS review
             INNER JOIN students AS low_student
                ON low_student.student_id = review.student_id_low
             INNER JOIN students AS high_student
                ON high_student.student_id = review.student_id_high
             LEFT JOIN users AS low_user ON low_user.user_id = low_student.user_id
             LEFT JOIN users AS high_user ON high_user.user_id = high_student.user_id
             LEFT JOIN users AS reviewer ON reviewer.user_id = review.reviewed_by
             WHERE review.student_id_low = :student_id_low
               AND review.student_id_high = :student_id_high'
        );
        $statement->execute([
            'student_id_low' => $studentIdLow,
            'student_id_high' => $studentIdHigh,
        ]);
        $review = $statement->fetch();

        return $review === false ? null : $review;
    }

    public static function saveIdentityReview(
        PDO $connection,
        int $studentIdLow,
        int $studentIdHigh,
        string $reviewStatus,
        int $reviewedBy
    ): void {
        if ($studentIdLow < 1 || $studentIdHigh <= $studentIdLow) {
            throw new DomainException('The student identity pair is invalid.');
        }
        if (!in_array($reviewStatus, self::identityReviewStatuses(), true)) {
            throw new DomainException('Select a valid identity review outcome.');
        }
        if ($reviewedBy < 1) {
            throw new DomainException('The reviewing administrator could not be identified.');
        }

        $connection->beginTransaction();

        try {
            $lock = $connection->prepare(
                'SELECT student_id_low
                 FROM student_identity_reviews
                 WHERE student_id_low = :student_id_low
                   AND student_id_high = :student_id_high
                 FOR UPDATE'
            );
            $lock->execute([
                'student_id_low' => $studentIdLow,
                'student_id_high' => $studentIdHigh,
            ]);
            if ($lock->fetchColumn() === false) {
                throw new DomainException('This student pair is not registered for identity review.');
            }

            $statement = $connection->prepare(
                'UPDATE student_identity_reviews
                 SET review_status = :review_status,
                     reviewed_by = :reviewed_by,
                     reviewed_at = CURRENT_TIMESTAMP
                 WHERE student_id_low = :student_id_low
                   AND student_id_high = :student_id_high'
            );
            $statement->execute([
                'review_status' => $reviewStatus,
                'reviewed_by' => $reviewedBy,
                'student_id_low' => $studentIdLow,
                'student_id_high' => $studentIdHigh,
            ]);
            $connection->commit();
        } catch (PDOException | DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public static function getReferenceCounts(PDO $connection, int $studentId): array
    {
        $counts = [];
        foreach (['bookings', 'payments'] as $table) {
            $statement = $connection->prepare(
                'SELECT COUNT(*) FROM ' . $table . ' WHERE student_id = :student_id'
            );
            $statement->execute(['student_id' => $studentId]);
            $counts[$table] = (int) $statement->fetchColumn();
        }

        $account = $connection->prepare(
            'SELECT COUNT(*)
             FROM students
             WHERE student_id = :student_id AND user_id IS NOT NULL'
        );
        $account->execute(['student_id' => $studentId]);
        $counts['student_accounts'] = (int) $account->fetchColumn();

        $identityReviews = $connection->prepare(
            'SELECT
                COUNT(*) AS identity_reviews,
                COALESCE(SUM(review_status = \'Needs Further Review\'), 0) AS pending_identity_reviews
             FROM student_identity_reviews
             WHERE student_id_low = :student_id_low
                OR student_id_high = :student_id_high'
        );
        $identityReviews->execute([
            'student_id_low' => $studentId,
            'student_id_high' => $studentId,
        ]);
        $reviewCounts = $identityReviews->fetch();
        $counts['identity_reviews'] = (int) $reviewCounts['identity_reviews'];
        $counts['pending_identity_reviews'] = (int) $reviewCounts['pending_identity_reviews'];

        return $counts;
    }

    public static function update(PDO $connection, int $studentId, string $studentName, ?string $contactNumber, array $educationInput): void
    {
        $connection->beginTransaction();

        try {
            $lock = $connection->prepare(
                'SELECT education_level, school_name, course_program, year_level
                 FROM students WHERE student_id = :student_id FOR UPDATE'
            );
            $lock->execute(['student_id' => $studentId]);
            $existing = $lock->fetch();
            if ($existing === false) {
                throw new DomainException('The student record no longer exists.');
            }

            $review = $connection->prepare(
                'SELECT review_status
                 FROM student_identity_reviews
                 WHERE student_id_low = :student_id_low
                    OR student_id_high = :student_id_high
                 FOR UPDATE'
            );
            $review->execute([
                'student_id_low' => $studentId,
                'student_id_high' => $studentId,
            ]);
            foreach ($review->fetchAll(PDO::FETCH_COLUMN) as $reviewStatus) {
                if ($reviewStatus === 'Needs Further Review') {
                    throw new DomainException(
                        'This profile is read-only while identity verification is required.'
                    );
                }
            }

            $education = StudentEducation::validate($educationInput, $existing);
            $statement = $connection->prepare(
                'UPDATE students
                 SET student_name = :student_name, contact_number = :contact_number,
                     education_level = :education_level, school_name = :school_name,
                     course_program = :course_program, year_level = :year_level
                 WHERE student_id = :student_id'
            );
            $statement->execute([
                'student_name' => $studentName,
                'contact_number' => $contactNumber,
                'student_id' => $studentId,
            ] + $education);
            $connection->commit();
        } catch (PDOException | DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public static function deleteSafely(PDO $connection, int $studentId): array
    {
        $connection->beginTransaction();

        try {
            $lock = $connection->prepare(
                'SELECT student_id FROM students WHERE student_id = :student_id FOR UPDATE'
            );
            $lock->execute(['student_id' => $studentId]);
            if ($lock->fetchColumn() === false) {
                throw new DomainException('The student record no longer exists.');
            }

            $review = $connection->prepare(
                'SELECT student_id_low
                 FROM student_identity_reviews
                 WHERE student_id_low = :student_id_low
                    OR student_id_high = :student_id_high
                 FOR UPDATE'
            );
            $review->execute([
                'student_id_low' => $studentId,
                'student_id_high' => $studentId,
            ]);
            if ($review->fetchColumn() !== false) {
                $connection->rollBack();
                return [
                    'success' => false,
                    'message' => sprintf(
                        'Student #%d is part of an identity review and cannot be deleted. Both profiles are retained.',
                        $studentId
                    ),
                ];
            }

            $references = self::getReferenceCounts($connection, $studentId);
            if ($references['student_accounts'] > 0) {
                $connection->rollBack();
                return [
                    'success' => false,
                    'message' => sprintf(
                        'Student #%d cannot be deleted while a login account is linked. The account was not changed.',
                        $studentId
                    ),
                ];
            }
            if ($references['bookings'] > 0 || $references['payments'] > 0) {
                $connection->rollBack();
                return [
                    'success' => false,
                    'message' => sprintf(
                        'Student #%d cannot be deleted because it has %d booking record(s) and %d payment record(s).',
                        $studentId,
                        $references['bookings'],
                        $references['payments']
                    ),
                ];
            }

            $statement = $connection->prepare(
                'DELETE FROM students WHERE student_id = :student_id'
            );
            $statement->execute(['student_id' => $studentId]);
            if ($statement->rowCount() !== 1) {
                throw new DomainException('The student record could not be deleted. Refresh and try again.');
            }

            $connection->commit();
            return ['success' => true, 'message' => 'Student record deleted successfully.'];
        } catch (PDOException | DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }
}
