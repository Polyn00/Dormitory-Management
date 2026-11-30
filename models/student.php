<?php
require_once __DIR__ . '/database.php';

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

    public static function getStats(PDO $connection): array
    {
        return $connection->query(
            'SELECT
                COUNT(DISTINCT s.student_id) AS total_students,
                COUNT(DISTINCT CASE WHEN u.is_active = 1 THEN s.student_id END) AS active_students,
                COUNT(DISTINCT CASE WHEN u.is_active = 0 THEN s.student_id END) AS inactive_students,
                COUNT(DISTINCT CASE WHEN s.residency_status IN (\'Active\', \'Active Resident\') THEN s.student_id END) AS residents_active,
                COUNT(DISTINCT CASE WHEN s.residency_status IN (\'Pending\', \'Pending Move-in\') THEN s.student_id END) AS residents_pending,
                COUNT(DISTINCT CASE WHEN s.residency_status IN (\'Inactive\', \'Moved Out\') THEN s.student_id END) AS residents_inactive,
                COUNT(DISTINCT CASE WHEN s.residency_status IS NULL THEN s.student_id END) AS residency_needs_review,
                COUNT(DISTINCT b.student_id) AS students_with_bookings
             FROM students AS s
             INNER JOIN users AS u ON u.user_id = s.user_id AND u.role = \'student\'
             INNER JOIN (
                SELECT user_id, COUNT(*) AS linked_count FROM students
                WHERE user_id IS NOT NULL GROUP BY user_id
             ) AS links ON links.user_id = u.user_id AND links.linked_count = 1
             LEFT JOIN bookings AS b ON b.student_id = s.student_id'
        )->fetch();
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
                s.email_address, s.home_address, s.school_name, s.course_program, s.year_level,
                s.emergency_contact_person, s.emergency_contact_relationship, s.emergency_contact_number,
                s.residency_status, s.occupancy_type, s.move_in_date, s.move_out_date,
                s.agreed_room_rent, s.agreed_monthly_rent,
                s.contact_number,
                s.room_number,
                u.username AS account_username,
                u.role AS account_role,
                u.is_active AS account_is_active,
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

    public static function residencyStatuses(): array
    {
        return ['Pending Move-in', 'Active Resident', 'Moved Out'];
    }

    public static function residencyLabel(?string $status): string
    {
        return match ($status) {
            'Active', 'Active Resident' => 'Active Resident',
            'Pending', 'Pending Move-in' => 'Pending Move-in',
            'Inactive', 'Moved Out' => 'Moved Out',
            default => 'Needs Review',
        };
    }

    public static function profileYearLevels(): array
    {
        return ['1st Year', '2nd Year', '3rd Year', '4th Year', '5th Year', 'Graduate', '1', '2', '3', '4', '5', 'Other'];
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
            'school_name' => [200, trim((string) ($input['school_name'] ?? ''))],
            'course_program' => [200, trim((string) ($input['course_program'] ?? ''))],
            'year_level' => [50, trim((string) ($input['year_level'] ?? ''))],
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
            $lock = $connection->prepare('SELECT s.student_id,s.year_level,s.emergency_contact_relationship,s.profile_picture_path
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
            $yearLevel = $fields['year_level'][1];
            if ($yearLevel !== '' && !in_array($yearLevel, self::profileYearLevels(), true)
                && $yearLevel !== (string) ($existing['year_level'] ?? '')) {
                throw new DomainException('Select a valid year level.');
            }
            $parts = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $firstName = $parts[0] ?? $name;
            $lastName = count($parts) > 1 ? array_pop($parts) : null;
            $middleName = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : null;
            $update = $connection->prepare('UPDATE students s
                INNER JOIN users u ON u.user_id=s.user_id AND u.role=\'student\' AND u.is_active=1
                SET s.student_name=:student_name,s.first_name=:first_name,s.middle_name=:middle_name,s.last_name=:last_name,
                    s.gender=:gender,s.date_of_birth=:date_of_birth,s.contact_number=:contact_number,
                    s.email_address=:email_address,s.home_address=:home_address,s.school_name=:school_name,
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
                'school_name' => $fields['school_name'][1] !== '' ? $fields['school_name'][1] : null,
                'course_program' => $fields['course_program'][1] !== '' ? $fields['course_program'][1] : null,
                'year_level' => $yearLevel !== '' ? $yearLevel : null,
                'emergency_contact_person' => $fields['emergency_contact_person'][1] !== '' ? $fields['emergency_contact_person'][1] : null,
                'emergency_contact_relationship' => $relationship !== '' ? $relationship : null,
                'emergency_contact_number' => $fields['emergency_contact_number'][1] !== '' ? $fields['emergency_contact_number'][1] : null,
                'account_full_name' => $name,
                'profile_picture_path' => $removePicture ? null : ($newPicturePath ?? $existing['profile_picture_path']),
                'student_id' => $studentId, 'user_id' => $userId,
            ]);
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

    public static function createStudentWithProfileAndAccount(PDO $connection, array $profile, string $username, string $password, int $adminUserId): int
    {
        require_once __DIR__ . '/room.php';
        self::assertAdministrator($connection, $adminUserId);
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
        foreach (['date_of_birth', 'move_in_date'] as $dateKey) {
            if (!self::isValidDate((string) ($profile[$dateKey] ?? ''))) {
                throw new DomainException('Enter a valid ' . ($dateKey === 'date_of_birth' ? 'date of birth' : 'move-in date') . '.');
            }
        }
        $today = (string) $connection->query('SELECT CURDATE()')->fetchColumn();
        if ((string) $profile['date_of_birth'] >= $today) {
            throw new DomainException('Date of birth must be earlier than today.');
        }
        if (($profile['residency_status'] ?? null) === 'Active Resident' && (string) $profile['move_in_date'] > $today) {
            throw new DomainException('An active resident cannot have a future move-in date.');
        }
        foreach (['contact_number' => 20, 'home_address' => 500, 'school_name' => 200, 'course_program' => 200, 'year_level' => 50,
            'emergency_contact_person' => 150, 'emergency_contact_relationship' => 100, 'emergency_contact_number' => 30] as $key => $max) {
            $value = trim((string) ($profile[$key] ?? ''));
            if ($value === '' || mb_strlen($value, 'UTF-8') > $max || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                throw new DomainException('Enter a valid ' . str_replace('_', ' ', $key) . '.');
            }
            $profile[$key] = $value;
        }
        $email = trim((string) ($profile['email_address'] ?? ''));
        if (!self::isValidEmailAddress($email) || $email === '') throw new DomainException('Enter a valid email address.');
        if (!self::isValidUsername($username)) throw new DomainException('Username must be 3-50 characters using letters, numbers, dots, underscores, or hyphens.');
        if (strlen($password) < 12 || strlen($password) > 72) throw new DomainException('Passwords must be 12-72 bytes long.');
        if (!in_array($profile['occupancy_type'] ?? null, Room::occupancyTypes(), true)) throw new DomainException('Select Private Room or Shared Room.');
        if (!in_array($profile['residency_status'] ?? null, self::residencyStatuses(), true)) throw new DomainException('Select a valid residency status.');

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if ($passwordHash === false) throw new RuntimeException('The student password could not be hashed.');
        $connection->beginTransaction();
        try {
            $placement = null;
            $roomId = (int) ($profile['room_id'] ?? 0);
            if ($roomId < 1) throw new DomainException('Select a valid room assignment.');
            if ($profile['residency_status'] !== 'Moved Out') {
                $placement = Room::assertCanAllocate(
                    $connection,
                    $roomId,
                    $profile['occupancy_type'],
                    $profile['move_in_date']
                );
            } else {
                $roomQuery = $connection->prepare('SELECT room_id, room_number, monthly_rent FROM rooms WHERE room_id = :room_id FOR UPDATE');
                $roomQuery->execute(['room_id' => $roomId]);
                $placement = $roomQuery->fetch();
                if (!$placement) throw new DomainException('The selected room no longer exists.');
                $placement['student_monthly_rent'] = Room::calculateStudentRent((string) $placement['monthly_rent'], $profile['occupancy_type']);
            }
            $duplicate = $connection->prepare('SELECT student_id FROM students WHERE LOWER(TRIM(student_name)) = LOWER(TRIM(:name)) AND contact_number <=> :contact LIMIT 1 FOR UPDATE');
            $duplicate->execute(['name' => $fullName, 'contact' => $profile['contact_number']]);
            if ($duplicate->fetchColumn() !== false) throw new DomainException('A student with this name and contact number already exists. Review and link the verified legacy record instead.');
            $accountConflict = $connection->prepare('SELECT user_id FROM users WHERE username = :username OR email_address = :email OR username = :email OR email_address = :username LIMIT 1 FOR UPDATE');
            $accountConflict->execute(['username' => $username, 'email' => $email]);
            if ($accountConflict->fetchColumn() !== false) throw new DomainException('That username or email address is already in use.');

            $user = $connection->prepare('INSERT INTO users (username, full_name, email_address, password_hash, role, is_active) VALUES (:username, :full_name, :email, :password_hash, \'student\', 1)');
            $user->execute(['username' => $username, 'full_name' => $fullName, 'email' => $email, 'password_hash' => $passwordHash]);
            $userId = (int) $connection->lastInsertId();
            $student = $connection->prepare(<<<'SQL'
                INSERT INTO students (
                    user_id, student_name, first_name, middle_name, last_name, gender, date_of_birth,
                    contact_number, email_address, home_address, school_name, course_program, year_level,
                    emergency_contact_person, emergency_contact_relationship, emergency_contact_number,
                    room_number, residency_status, occupancy_type, move_in_date, move_out_date,
                    agreed_room_rent, agreed_monthly_rent
                ) VALUES (
                    :user_id, :student_name, :first_name, :middle_name, :last_name, :gender, :date_of_birth,
                    :contact_number, :email_address, :home_address, :school_name, :course_program, :year_level,
                    :emergency_contact_person, :emergency_contact_relationship, :emergency_contact_number,
                    :room_number, :residency_status, :occupancy_type, :move_in_date, :move_out_date,
                    :agreed_room_rent, :agreed_monthly_rent
                )
            SQL);
            $student->execute([
                'user_id' => $userId, 'student_name' => $fullName,
                'first_name' => trim($profile['first_name']), 'middle_name' => trim((string) ($profile['middle_name'] ?? '')) ?: null,
                'last_name' => trim($profile['last_name']), 'gender' => $profile['gender'], 'date_of_birth' => $profile['date_of_birth'],
                'contact_number' => $profile['contact_number'], 'email_address' => $email, 'home_address' => $profile['home_address'],
                'school_name' => $profile['school_name'], 'course_program' => $profile['course_program'], 'year_level' => $profile['year_level'],
                'emergency_contact_person' => $profile['emergency_contact_person'], 'emergency_contact_relationship' => $profile['emergency_contact_relationship'],
                'emergency_contact_number' => $profile['emergency_contact_number'], 'room_number' => $placement['room_number'],
                'residency_status' => $profile['residency_status'], 'occupancy_type' => $profile['occupancy_type'],
                'move_in_date' => $profile['move_in_date'], 'move_out_date' => $profile['residency_status'] === 'Moved Out' ? $profile['move_in_date'] : null,
                'agreed_room_rent' => $placement['monthly_rent'], 'agreed_monthly_rent' => $placement['student_monthly_rent'],
            ]);
            $studentId = (int) $connection->lastInsertId();
            $residency = $connection->prepare('INSERT INTO student_residency_history (student_id, old_status, new_status, effective_date, changed_by) VALUES (:student_id, NULL, :status, :effective_date, :admin_id)');
            $residency->execute(['student_id' => $studentId, 'status' => $profile['residency_status'], 'effective_date' => $profile['move_in_date'], 'admin_id' => $adminUserId]);
            $agreement = $connection->prepare('INSERT INTO student_rental_agreement_history (student_id, occupancy_type, room_monthly_rent, student_monthly_rent, effective_date, changed_by) VALUES (:student_id, :occupancy_type, :room_rent, :student_rent, :effective_date, :admin_id)');
            $agreement->execute(['student_id' => $studentId, 'occupancy_type' => $profile['occupancy_type'], 'room_rent' => $placement['monthly_rent'], 'student_rent' => $placement['student_monthly_rent'], 'effective_date' => $profile['move_in_date'], 'admin_id' => $adminUserId]);
            Room::refreshStatus($connection, $roomId);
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
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();
        return $date !== false
            && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            && $date->format('Y-m-d') === $value;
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
                  AND COALESCE(b.check_in_date, b.booking_date) <= CURDATE()
                  AND (b.check_out_date IS NULL OR b.check_out_date > CURDATE())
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
                s.email_address, s.home_address, s.school_name, s.course_program, s.year_level,
                s.emergency_contact_person, s.emergency_contact_relationship, s.emergency_contact_number,
                s.room_number,
                s.residency_status, s.occupancy_type, s.move_in_date, s.move_out_date,
                s.agreed_room_rent, s.agreed_monthly_rent,
                u.username AS account_username,
                u.email_address AS account_email,
                u.role AS account_role,
                u.is_active AS account_is_active,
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
        $connection->beginTransaction();
        try {
            $query = $connection->prepare('SELECT student_id, user_id, student_name, room_number, occupancy_type, agreed_monthly_rent, residency_status, move_in_date, move_out_date FROM students WHERE student_id = :student_id FOR UPDATE');
            $query->execute(['student_id' => $studentId]);
            $student = $query->fetch();
            if (!$student) throw new DomainException('The student record no longer exists.');
            if (in_array($status, ['Active Resident', 'Pending Move-in'], true)) {
                if ($student['room_number'] === null || $student['occupancy_type'] === null || $student['agreed_monthly_rent'] === null) {
                    throw new DomainException('A confirmed room assignment and rental agreement are required before recording residency.');
                }
                $roomQuery = $connection->prepare('SELECT room_id FROM rooms WHERE room_number = :room_number');
                $roomQuery->execute(['room_number' => $student['room_number']]);
                $roomId = (int) $roomQuery->fetchColumn();
                if ($roomId < 1) throw new DomainException('The legacy room assignment must be resolved before recording residency.');
                Room::assertCanAllocate($connection, $roomId, $student['occupancy_type'], $effectiveDate, '9999-12-31', $studentId);
            }
            $update = $connection->prepare('UPDATE students SET residency_status = :status, move_in_date = CASE WHEN :is_moved_out = 1 THEN move_in_date ELSE :move_in_date END, move_out_date = CASE WHEN :is_moved_out_2 = 1 THEN :move_out_date ELSE NULL END WHERE student_id = :student_id');
            $isMovedOut = $status === 'Moved Out' ? 1 : 0;
            $update->execute(['status' => $status, 'is_moved_out' => $isMovedOut, 'move_in_date' => $effectiveDate, 'is_moved_out_2' => $isMovedOut, 'move_out_date' => $effectiveDate, 'student_id' => $studentId]);
            $history = $connection->prepare('INSERT INTO student_residency_history (student_id, old_status, new_status, effective_date, changed_by) VALUES (:student_id, :old_status, :new_status, :effective_date, :admin_id)');
            $history->execute(['student_id' => $studentId, 'old_status' => $student['residency_status'], 'new_status' => $status, 'effective_date' => $effectiveDate, 'admin_id' => $adminUserId]);
            if ($student['room_number'] !== null) {
                $roomQuery = $connection->prepare('SELECT room_id FROM rooms WHERE room_number = :room_number');
                $roomQuery->execute(['room_number' => $student['room_number']]);
                $roomId = (int) $roomQuery->fetchColumn();
                if ($roomId > 0) {
                    if ($status === 'Moved Out') {
                        // Keep each booking record, but close its reservation only after an administrator confirms actual move-out.
                        $closeBookings = $connection->prepare("UPDATE bookings SET booking_status = CASE WHEN booking_status = 'Approved' THEN 'Completed' ELSE 'Cancelled' END WHERE student_id = :student_id AND booking_status IN ('Pending', 'Approved')");
                        $closeBookings->execute(['student_id' => $studentId]);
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
                s.move_in_date,s.move_out_date,room.room_id AS assigned_room_id
            FROM students s LEFT JOIN rooms room ON room.room_number=s.room_number
            WHERE s.student_id=:student_id');
        $statement->execute(['student_id' => $studentId]);
        $profile = $statement->fetch();
        if (!$profile) return ['room_number' => null, 'room_exists' => false, 'approved_bookings' => [], 'conflicts' => [], 'under_review' => false];

        $bookings = $connection->prepare('SELECT b.booking_id,b.room_id,r.room_number,b.occupancy_type,
                b.room_monthly_rent,b.student_monthly_rent,COALESCE(b.check_in_date,b.booking_date) AS check_in_date,b.check_out_date
            FROM bookings b LEFT JOIN rooms r ON r.room_id=b.room_id
            WHERE b.student_id=:student_id AND b.booking_status=\'Approved\'
              AND COALESCE(b.check_in_date,b.booking_date)<=CURDATE()
              AND (b.check_out_date IS NULL OR b.check_out_date>CURDATE())
            ORDER BY b.booking_id');
        $bookings->execute(['student_id' => $studentId]);
        $approved = $bookings->fetchAll();
        $conflicts = array_values(array_filter($approved, static function (array $booking) use ($profile): bool {
            if ($profile['room_number'] === null || $profile['assigned_room_id'] === null
                || (string) $booking['room_number'] !== (string) $profile['room_number']) return true;
            if ($booking['occupancy_type'] !== $profile['occupancy_type']) return true;
            if ($booking['check_in_date'] !== $profile['move_in_date']) return true;
            if ($booking['check_out_date'] !== $profile['move_out_date']) return true;
            if (($booking['room_monthly_rent'] === null) !== ($profile['agreed_room_rent'] === null)) return true;
            if ($profile['agreed_room_rent'] !== null && (float) $profile['agreed_room_rent'] !== (float) $booking['room_monthly_rent']) return true;
            if (($booking['student_monthly_rent'] === null) !== ($profile['agreed_monthly_rent'] === null)) return true;
            return $profile['agreed_monthly_rent'] !== null && (float) $profile['agreed_monthly_rent'] !== (float) $booking['student_monthly_rent'];
        }));
        $invalidAssignedRoom = $profile['room_number'] !== null && $profile['assigned_room_id'] === null;

        return [
            'room_number' => $profile['room_number'],
            'room_exists' => $profile['assigned_room_id'] !== null,
            'approved_bookings' => $approved,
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
        int $adminUserId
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
            $studentQuery = $connection->prepare('SELECT student_id,room_number,occupancy_type,agreed_room_rent,
                    agreed_monthly_rent,move_in_date,move_out_date
                FROM students WHERE student_id=:student_id FOR UPDATE');
            $studentQuery->execute(['student_id' => $studentId]);
            $student = $studentQuery->fetch();
            if (!$student) throw new DomainException('The student record no longer exists.');

            $endDate = $checkOutDate ?? '9999-12-31';
            $bookingQuery = $connection->prepare('SELECT b.booking_id,b.room_id,r.room_number,b.occupancy_type,
                    b.room_monthly_rent,b.student_monthly_rent,COALESCE(b.check_in_date,b.booking_date) AS check_in_date,b.check_out_date
                FROM bookings b LEFT JOIN rooms r ON r.room_id=b.room_id
                WHERE b.student_id=:student_id AND b.booking_status=\'Approved\'
                  AND COALESCE(b.check_in_date,b.booking_date)<:range_end
                  AND COALESCE(b.check_out_date,\'9999-12-31\')>:range_start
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
            $cancelledBookings = array_values(array_filter($overlappingBookings, static fn(array $booking): bool => (int) $booking['booking_id'] !== $retainedBookingId));
            if ($cancelledBookings !== [] && !$cancelOtherApprovedBookings) {
                throw new DomainException('Review the overlapping approved bookings and explicitly authorize cancelling the ones that will not remain approved.');
            }

            $room = Room::assertCanAllocate($connection, $roomId, $occupancyType, $checkInDate, $endDate, $studentId, $retainedBookingId);
            if ($retainedBooking !== null) {
                $updateBooking = $connection->prepare('UPDATE bookings SET occupancy_type=:occupancy_type,
                    room_monthly_rent=:room_rent,student_monthly_rent=:student_rent,
                    check_in_date=:check_in_date,check_out_date=:check_out_date
                    WHERE booking_id=:booking_id AND student_id=:student_id AND booking_status=\'Approved\'');
                $updateBooking->execute([
                    'occupancy_type' => $occupancyType,
                    'room_rent' => $room['monthly_rent'],
                    'student_rent' => $room['student_monthly_rent'],
                    'check_in_date' => $checkInDate,
                    'check_out_date' => $checkOutDate,
                    'booking_id' => $retainedBookingId,
                    'student_id' => $studentId,
                ]);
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
            $updateStudent = $connection->prepare('UPDATE students SET room_number=:room_number,occupancy_type=:occupancy_type,
                agreed_room_rent=:room_rent,agreed_monthly_rent=:student_rent,move_in_date=:check_in_date,move_out_date=:check_out_date
                WHERE student_id=:student_id');
            $updateStudent->execute([
                'room_number' => $room['room_number'],
                'occupancy_type' => $occupancyType,
                'room_rent' => $room['monthly_rent'],
                'student_rent' => $room['student_monthly_rent'],
                'check_in_date' => $checkInDate,
                'check_out_date' => $checkOutDate,
                'student_id' => $studentId,
            ]);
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
            foreach (array_unique(array_filter(array_merge([$oldRoomId, $roomId], array_map(static fn(array $booking): int => (int) $booking['room_id'], $cancelledBookings)))) as $refreshRoomId) {
                Room::refreshStatus($connection, (int) $refreshRoomId);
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
        ?string $emailAddress = null
    ): void {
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
                'INSERT INTO users (username, full_name, email_address, password_hash, role, is_active)
                 VALUES (:username, :full_name, :email_address, :password_hash, \'student\', 1)'
            );
            $insertUser->execute([
                'username' => $username,
                'full_name' => $student['student_name'],
                'email_address' => $emailAddress,
                'password_hash' => $passwordHash,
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

    public static function resetStudentPassword(PDO $connection, int $studentId, string $password): void
    {
        if ($studentId < 1) {
            throw new DomainException('Select a valid student account.');
        }
        if (strlen($password) < 12 || strlen($password) > 72) {
            throw new DomainException('Temporary passwords must be 12-72 bytes long.');
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if ($passwordHash === false) {
            throw new RuntimeException('The student password could not be hashed.');
        }

        $connection->beginTransaction();

        try {
            $studentQuery = $connection->prepare(
                'SELECT user_id
                 FROM students
                 WHERE student_id = :student_id
                 FOR UPDATE'
            );
            $studentQuery->execute(['student_id' => $studentId]);
            $userId = $studentQuery->fetchColumn();
            if ($userId === false || $userId === null) {
                throw new DomainException('This student does not have a linked account to reset.');
            }
            $userId = (int) $userId;

            $linkedStudentsQuery = $connection->prepare(
                'SELECT student_id
                 FROM students
                 WHERE user_id = :user_id
                 FOR UPDATE'
            );
            $linkedStudentsQuery->execute(['user_id' => $userId]);
            $linkedStudentIds = array_map('intval', $linkedStudentsQuery->fetchAll(PDO::FETCH_COLUMN));
            if ($linkedStudentIds !== [$studentId]) {
                throw new DomainException('This account is linked to multiple student records. Its password cannot be reset here.');
            }

            $update = $connection->prepare(
                'UPDATE users
                 SET password_hash = :password_hash
                 WHERE user_id = :user_id AND role = \'student\''
            );
            $update->execute([
                'password_hash' => $passwordHash,
                'user_id' => $userId,
            ]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Only a student account can be reset here.');
            }

            $connection->commit();
        } catch (PDOException | DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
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
                b.check_out_date,
                b.booking_status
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

    public static function update(PDO $connection, int $studentId, string $studentName, ?string $contactNumber): void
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

            $statement = $connection->prepare(
                'UPDATE students
                 SET student_name = :student_name, contact_number = :contact_number
                 WHERE student_id = :student_id'
            );
            $statement->execute([
                'student_name' => $studentName,
                'contact_number' => $contactNumber,
                'student_id' => $studentId,
            ]);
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
