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
                COUNT(DISTINCT b.student_id) AS students_with_bookings
             FROM students AS s
             LEFT JOIN bookings AS b ON b.student_id = s.student_id'
        )->fetch();
    }

    public static function getStudents(PDO $connection, string $search = ''): array
    {
        $sql = <<<'SQL'
            SELECT
                s.student_id,
                s.user_id,
                s.student_name,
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
            LEFT JOIN users AS u ON u.user_id = s.user_id
        SQL;
        $parameters = [];

        if ($search !== '') {
            $sql .= ' WHERE s.student_name LIKE :name_search
                      OR CAST(s.student_id AS CHAR) LIKE :id_search';
            $searchTerm = '%' . $search . '%';
            $parameters['name_search'] = $searchTerm;
            $parameters['id_search'] = $searchTerm;
        }

        $sql .= ' ORDER BY s.student_name, s.student_id';
        $statement = $connection->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll();
    }

    public static function find(PDO $connection, int $studentId): ?array
    {
        $statement = $connection->prepare(
            'SELECT
                s.student_id,
                s.user_id,
                s.student_name,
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
                ) AS account_student_count
             FROM students AS s
             LEFT JOIN users AS u ON u.user_id = s.user_id
             WHERE s.student_id = :student_id'
        );
        $statement->execute(['student_id' => $studentId]);
        $student = $statement->fetch();

        return $student === false ? null : $student;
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