<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/student.php';

class Payment
{
    private static function paymentSelectSql(): string
    {
        return <<<'SQL'
            SELECT
                p.payment_id,
                p.student_id,
                s.student_name,
                s.contact_number,
                s.room_number,
                p.amount,
                p.payment_date,
                p.billing_month,
                p.billing_month_reconciled_at,
                p.billing_month_reconciled_by,
                p.payment_method,
                p.reference_number,
                p.payment_status,
                p.payment_source,
                p.submitted_at,
                p.verified_at,
                p.rejected_at,
                p.rejection_reason,
                p.verified_by,
                verifier.username AS verified_by_username,
                p.rejected_by,
                rejector.username AS rejected_by_username,
                reconciler.username AS billing_month_reconciled_by_username,
                bill.monthly_rent
            FROM payments AS p
            LEFT JOIN students AS s ON s.student_id = p.student_id
            LEFT JOIN student_monthly_bills AS bill
              ON bill.student_id = p.student_id
             AND bill.billing_month = p.billing_month
            LEFT JOIN users AS verifier ON verifier.user_id = p.verified_by
            LEFT JOIN users AS rejector ON rejector.user_id = p.rejected_by
            LEFT JOIN users AS reconciler ON reconciler.user_id = p.billing_month_reconciled_by
        SQL;
    }

    public static function normalizeBillingMonth(string $month): ?string
    {
        if (preg_match('/\A(?:1\d{3}|[2-9]\d{3})-(?:0[1-9]|1[0-2])\z/D', $month) !== 1) {
            return null;
        }

        return $month . '-01';
    }

    public static function currentBillingMonth(PDO $connection): string
    {
        return substr(self::currentDate($connection), 0, 7);
    }

    public static function statuses(): array
    {
        return ['Pending', 'Paid', 'Rejected', 'Overdue'];
    }

    public static function methods(): array
    {
        return ['Cash', 'GCash'];
    }

    public static function currentDate(PDO $connection): string
    {
        return (string) $connection->query('SELECT CURDATE()')->fetchColumn();
    }

    public static function getStats(PDO $connection): array
    {
        $statement = $connection->query(
            'SELECT
                COUNT(*) AS total_payments,
                COALESCE(SUM(p.payment_status = \'Paid\'), 0) AS paid_payments,
                COALESCE(SUM(p.payment_status = \'Pending\'), 0) AS pending_payments,
                COALESCE(SUM(p.payment_status = \'Overdue\'), 0) AS overdue_payments,
                COALESCE(SUM(p.payment_status = \'Rejected\'), 0) AS rejected_payments,
                COALESCE(SUM(CASE WHEN p.payment_status = \'Paid\' THEN p.amount ELSE 0 END), 0) AS total_collected,
                COALESCE(SUM(p.amount), 0) AS total_recorded_amount
             FROM payments AS p
             INNER JOIN students AS s ON s.student_id = p.student_id'
        );

        return $statement->fetch();
    }

    public static function getPayments(PDO $connection, array $filters = []): array
    {
        $sql = 'SELECT * FROM (' . self::paymentSelectSql() . ') AS payment_rows';
        $conditions = [];
        $parameters = [];

        if (!empty($filters['search'])) {
            $conditions[] = '(student_name LIKE :student_search OR CAST(student_id AS CHAR) LIKE :id_search)';
            $search = '%' . $filters['search'] . '%';
            $parameters['student_search'] = $search;
            $parameters['id_search'] = $search;
        }

        if (!empty($filters['status'])) {
            $conditions[] = 'payment_status = :status';
            $parameters['status'] = $filters['status'];
        }

        if (!empty($filters['payment_date'])) {
            $conditions[] = 'payment_date = :payment_date';
            $parameters['payment_date'] = $filters['payment_date'];
        }

        if (!empty($filters['room_number'])) {
            $conditions[] = 'room_number = :room_number';
            $parameters['room_number'] = $filters['room_number'];
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $sql .= ' ORDER BY payment_date DESC, payment_id DESC';
        $statement = $connection->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll();
    }

    public static function find(PDO $connection, int $paymentId): ?array
    {
        $statement = $connection->prepare(
            'SELECT * FROM (' . self::paymentSelectSql() . ') AS payment_rows
             WHERE payment_id = :payment_id'
        );
        $statement->execute(['payment_id' => $paymentId]);
        $payment = $statement->fetch();

        return $payment === false ? null : $payment;
    }

    public static function getStudents(PDO $connection): array
    {
        return $connection->query(
            'SELECT
                s.student_id,
                s.student_name,
                s.contact_number,
                s.room_number,
                s.occupancy_type,
                s.agreed_room_rent,
                s.agreed_monthly_rent AS monthly_rent
             FROM students AS s
             LEFT JOIN rooms AS r ON r.room_number = s.room_number
             ORDER BY s.student_name, s.student_id'
        )->fetchAll();
    }

    public static function getStudentForUser(PDO $connection, int $userId): ?array
    {
        $statement = $connection->prepare(
            'SELECT s.student_id, s.student_name, s.contact_number, s.room_number,
                    s.residency_status, s.occupancy_type, s.agreed_room_rent, s.agreed_monthly_rent,
                    s.move_in_date, s.move_out_date
             FROM students AS s
             INNER JOIN users AS u
               ON u.user_id = s.user_id
              AND u.role = \'student\'
              AND u.is_active = 1
             WHERE s.user_id = :user_id
             ORDER BY s.student_id
             LIMIT 2'
        );
        $statement->execute(['user_id' => $userId]);
        $students = $statement->fetchAll();

        return count($students) === 1 ? $students[0] : null;
    }

    public static function getStudentSummary(PDO $connection, int $studentId): array
    {
        $statement = $connection->prepare(
            'SELECT
                COUNT(p.payment_id) AS total_payments,
                COALESCE(SUM(p.payment_status = \'Paid\'), 0) AS paid_payments,
                COALESCE(SUM(p.payment_status = \'Pending\'), 0) AS pending_payments,
                COALESCE(SUM(p.payment_status = \'Overdue\'), 0) AS overdue_payments,
                COALESCE(SUM(
                    CASE WHEN p.payment_status IN (\'Pending\', \'Overdue\')
                         THEN p.amount ELSE 0 END
                ), 0) AS outstanding_balance
             FROM students AS s
             LEFT JOIN payments AS p ON p.student_id = s.student_id
             WHERE s.student_id = :student_id
             GROUP BY s.student_id'
        );
        $statement->execute(['student_id' => $studentId]);
        $summary = $statement->fetch();

        return $summary === false
            ? [
                'total_payments' => 0,
                'paid_payments' => 0,
                'pending_payments' => 0,
                'overdue_payments' => 0,
                'outstanding_balance' => 0,
            ]
            : $summary;
    }

    private static function monthlySummarySql(bool $singleStudent): string
    {
        return '
            SELECT
                s.student_id,
                s.student_name,
                s.room_number,
                s.occupancy_type,
                s.agreed_room_rent,
                s.agreed_monthly_rent,
                room.monthly_rent AS room_monthly_rent,
                bill.monthly_rent AS bill_monthly_rent,
                bill.occupancy_type AS bill_occupancy_type,
                bill.room_monthly_rent AS bill_room_monthly_rent,
                COALESCE(SUM(
                    CASE WHEN payment.payment_status = \'Paid\'
                         THEN payment.amount ELSE 0 END
                ), 0) AS total_paid,
                COALESCE(SUM(
                    CASE WHEN payment.payment_status = \'Pending\'
                         THEN payment.amount ELSE 0 END
                ), 0) AS reserved_amount
            FROM students AS s
            LEFT JOIN rooms AS room ON room.room_number = s.room_number
            LEFT JOIN student_monthly_bills AS bill
              ON bill.student_id = s.student_id
             AND bill.billing_month = :bill_month
            LEFT JOIN payments AS payment
              ON payment.student_id = s.student_id
             AND payment.billing_month = :payment_month
            ' . ($singleStudent ? 'WHERE s.student_id = :student_id' : '') . '
            GROUP BY
                s.student_id,
                s.student_name,
                s.room_number,
                s.occupancy_type,
                s.agreed_room_rent,
                s.agreed_monthly_rent,
                room.monthly_rent,
                bill.monthly_rent,
                bill.occupancy_type,
                bill.room_monthly_rent
            ' . ($singleStudent ? '' : 'ORDER BY s.student_name, s.student_id');
    }

    private static function moneyToCents(string $amount): int
    {
        if (preg_match('/\A(\d+)(?:\.(\d{1,2}))?\z/D', $amount, $matches) !== 1) {
            throw new UnexpectedValueException('A stored payment amount has an invalid format.');
        }

        $fraction = str_pad($matches[2] ?? '', 2, '0');
        return ((int) $matches[1] * 100) + (int) $fraction;
    }

    private static function formatMonthlySummary(array $summary): array
    {
        $rent = $summary['bill_monthly_rent'] !== null
            ? $summary['bill_monthly_rent']
            : ($summary['agreed_monthly_rent'] !== null
                ? $summary['agreed_monthly_rent']
                : null);
        $summary['occupancy_type'] = $summary['bill_occupancy_type'] ?? $summary['occupancy_type'];
        $summary['room_monthly_rent'] = $summary['bill_room_monthly_rent']
            ?? $summary['agreed_room_rent']
            ?? $summary['room_monthly_rent'];
        $paidCents = self::moneyToCents((string) $summary['total_paid']);
        $reservedCents = self::moneyToCents((string) $summary['reserved_amount']);
        $rentCents = $rent === null ? null : self::moneyToCents((string) $rent);
        $balanceCents = $rentCents === null ? null : max(0, $rentCents - $paidCents);

        $summary['monthly_rent'] = $rent;
        $summary['total_paid'] = number_format($paidCents / 100, 2, '.', '');
        $summary['remaining_balance'] = $balanceCents === null
            ? null
            : number_format($balanceCents / 100, 2, '.', '');
        $summary['available_for_new_payment'] = $rentCents === null
            ? null
            : number_format(max(0, $rentCents - $paidCents - $reservedCents) / 100, 2, '.', '');
        $summary['payment_status'] = $rentCents === null
            ? ($summary['room_number'] === null ? 'Not assigned' : 'Rental pending')
            : ($paidCents >= $rentCents
                ? 'Fully Paid'
                : ($reservedCents > 0
                    ? ($paidCents > 0 ? 'Partially Paid' : 'Pending verification')
                    : ($paidCents === 0 ? 'Unpaid' : 'Partially Paid')));

        unset(
            $summary['bill_monthly_rent'],
            $summary['reserved_amount'],
            $summary['bill_occupancy_type'],
            $summary['bill_room_monthly_rent']
        );

        return $summary;
    }

    public static function getMonthlySummary(
        PDO $connection,
        int $studentId,
        string $billingMonth
    ): ?array {
        $billingMonthDate = self::normalizeBillingMonth($billingMonth);
        if ($studentId < 1 || $billingMonthDate === null) {
            throw new InvalidArgumentException('A valid student and billing month are required.');
        }

        $statement = $connection->prepare(self::monthlySummarySql(true));
        $statement->execute([
            'bill_month' => $billingMonthDate,
            'payment_month' => $billingMonthDate,
            'student_id' => $studentId,
        ]);
        $summary = $statement->fetch();

        if ($summary === false) return null;
        $formatted = self::formatMonthlySummary($summary);
        $assignment = Student::getCurrentRoomAssignmentState($connection, $studentId);
        $formatted['room_assignment_pending'] = $assignment['under_review'];
        return $formatted;
    }

    public static function getMonthlySummaries(PDO $connection, string $billingMonth): array
    {
        $billingMonthDate = self::normalizeBillingMonth($billingMonth);
        if ($billingMonthDate === null) {
            throw new InvalidArgumentException('A valid billing month is required.');
        }

        $statement = $connection->prepare(self::monthlySummarySql(false));
        $statement->execute([
            'bill_month' => $billingMonthDate,
            'payment_month' => $billingMonthDate,
        ]);

        $summaries = [];
        foreach ($statement->fetchAll() as $summary) {
            $summaries[] = self::formatMonthlySummary($summary);
        }

        return $summaries;
    }

    public static function getStudentPayments(PDO $connection, int $studentId): array
    {
        $statement = $connection->prepare(
            'SELECT
                payment_id,
                amount,
                payment_date,
                submitted_at,
                billing_month,
                payment_method,
                payment_status,
                payment_source,
                rejection_reason,
                verified_at,
                rejected_at
             FROM payments
             WHERE student_id = :student_id
             ORDER BY payment_date DESC, payment_id DESC'
        );
        $statement->execute(['student_id' => $studentId]);

        return $statement->fetchAll();
    }

    public static function getStudentPaymentsForUser(PDO $connection, int $userId): array
    {
        $statement = $connection->prepare(
            'SELECT
                p.payment_id,
                p.amount,
                p.payment_date,
                p.submitted_at,
                p.billing_month,
                p.payment_method,
                p.reference_number,
                p.payment_status,
                p.payment_source,
                p.rejection_reason,
                p.verified_at,
                p.rejected_at
             FROM payments AS p
             INNER JOIN students AS s ON s.student_id = p.student_id
             INNER JOIN users AS u
               ON u.user_id = s.user_id
              AND u.role = \'student\'
              AND u.is_active = 1
             WHERE s.user_id = :user_id
             ORDER BY p.submitted_at DESC, p.payment_id DESC'
        );
        $statement->execute(['user_id' => $userId]);

        return $statement->fetchAll();
    }

    public static function getRoomNumbers(PDO $connection): array
    {
        return $connection->query(
            'SELECT DISTINCT room_number
             FROM students
             WHERE room_number IS NOT NULL AND room_number <> \'\'
             ORDER BY room_number'
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function getUnsupportedMethodPayments(PDO $connection): array
    {
        return $connection->query(
            'SELECT p.payment_id, p.student_id, s.student_name, p.payment_method
             FROM payments AS p
             LEFT JOIN students AS s ON s.student_id = p.student_id
             WHERE p.payment_method IS NOT NULL
               AND TRIM(p.payment_method) <> \'\'
               AND UPPER(TRIM(p.payment_method)) NOT IN (\'CASH\', \'GCASH\')
             ORDER BY p.payment_id'
        )->fetchAll();
    }

    public static function getOrphanPayments(PDO $connection): array
    {
        return $connection->query(
            'SELECT p.payment_id, p.student_id, p.amount, p.payment_date, p.payment_method, p.payment_status
             FROM payments AS p
             LEFT JOIN students AS s ON s.student_id = p.student_id
             WHERE s.student_id IS NULL
             ORDER BY p.payment_id'
        )->fetchAll();
    }

    public static function getUnassignedPayments(PDO $connection): array
    {
        return $connection->query('SELECT p.payment_id,p.student_id,s.student_name,s.occupancy_type,s.agreed_monthly_rent,p.amount,p.payment_date,p.payment_method,p.payment_source,p.payment_status
            FROM payments p LEFT JOIN students s ON s.student_id=p.student_id
            WHERE p.billing_month IS NULL ORDER BY p.payment_date,p.payment_id')->fetchAll();
    }

    public static function reconcileBillingMonth(PDO $connection, int $paymentId, string $billingMonth, int $adminUserId): void
    {
        $month=self::normalizeBillingMonth($billingMonth);
        if($paymentId<1||$month===null) throw new DomainException('Choose a valid payment and billing month.');
        $connection->beginTransaction();
        try {
            self::assertAdmin($connection,$adminUserId);
            $q=$connection->prepare('SELECT payment_id,student_id,amount,billing_month FROM payments WHERE payment_id=:id FOR UPDATE');$q->execute(['id'=>$paymentId]);$payment=$q->fetch();
            if(!$payment||$payment['billing_month']!==null)throw new DomainException('This payment is no longer available for reconciliation.');
            $bill=self::lockOrCreateMonthlyBill($connection,(int)$payment['student_id'],$month);
            $totals=$connection->prepare('SELECT COALESCE(SUM(CASE WHEN payment_status=\'Paid\' THEN amount ELSE 0 END),0) paid,COALESCE(SUM(CASE WHEN payment_status=\'Pending\' THEN amount ELSE 0 END),0) pending FROM payments WHERE student_id=:sid AND billing_month=:month');
            $totals->execute(['sid'=>$payment['student_id'],'month'=>$month]);$tot=$totals->fetch();
            $limit=self::moneyToCents((string)$bill['monthly_rent']);$requested=self::moneyToCents((string)$payment['amount']);$reserved=self::moneyToCents((string)$tot['paid'])+self::moneyToCents((string)$tot['pending']);
            if($requested+$reserved>$limit)throw new DomainException('The selected month does not have enough confirmed rent balance for this payment. No records were changed.');
            $u=$connection->prepare('UPDATE payments SET billing_month=:month,billing_month_reconciled_at=CURRENT_TIMESTAMP,billing_month_reconciled_by=:admin_id WHERE payment_id=:id AND billing_month IS NULL');$u->execute(['month'=>$month,'admin_id'=>$adminUserId,'id'=>$paymentId]);
            if($u->rowCount()!==1)throw new DomainException('The payment changed during reconciliation.');
            $connection->commit();
        } catch(Throwable $e) {if($connection->inTransaction())$connection->rollBack();throw $e;}
    }

    public static function getDuplicateStudentGroups(PDO $connection): array
    {
        return $connection->query(
            'SELECT
                s.student_name,
                s.room_number,
                GROUP_CONCAT(DISTINCT s.student_id ORDER BY s.student_id) AS student_ids,
                GROUP_CONCAT(DISTINCT p.payment_id ORDER BY p.payment_id) AS payment_ids
             FROM students AS s
             LEFT JOIN payments AS p ON p.student_id = s.student_id
             GROUP BY s.student_name, s.contact_number, s.room_number
             HAVING COUNT(DISTINCT s.student_id) > 1
             ORDER BY s.student_name'
        )->fetchAll();
    }

    private static function lockOrCreateMonthlyBill(
        PDO $connection,
        int $studentId,
        string $billingMonth
    ): array {
        $studentQuery = $connection->prepare(
            'SELECT s.student_id, s.room_number, s.occupancy_type, s.agreed_monthly_rent,
                    s.agreed_room_rent, room.monthly_rent AS room_monthly_rent
             FROM students AS s
             LEFT JOIN rooms AS room ON room.room_number = s.room_number
             WHERE s.student_id = :student_id
             FOR UPDATE'
        );
        $studentQuery->execute(['student_id' => $studentId]);
        $student = $studentQuery->fetch();
        if ($student === false) {
            throw new DomainException('The selected student no longer exists.');
        }
        if (Student::getCurrentRoomAssignmentState($connection, $studentId)['under_review']) {
            throw new DomainException('Payment submission is unavailable until the room assignment is confirmed by an administrator.');
        }

        $billQuery = $connection->prepare(
            'SELECT monthly_rent, occupancy_type, room_monthly_rent
             FROM student_monthly_bills
             WHERE student_id = :student_id AND billing_month = :billing_month
             FOR UPDATE'
        );
        $billQuery->execute([
            'student_id' => $studentId,
            'billing_month' => $billingMonth,
        ]);
        $bill = $billQuery->fetch();
        if ($bill !== false) {
            return $bill;
        }
        if ($student['room_number'] === null || $student['occupancy_type'] === null || $student['agreed_monthly_rent'] === null) {
            throw new DomainException('An administrator must confirm your room and rental agreement before payments can be submitted.');
        }

        $studentRent = $student['agreed_monthly_rent'];
        $fullRoomRent = $student['agreed_room_rent'];

        $insertBill = $connection->prepare(
            'INSERT INTO student_monthly_bills (student_id, billing_month, monthly_rent, occupancy_type, room_monthly_rent)
             VALUES (:student_id, :billing_month, :monthly_rent, :occupancy_type, :room_monthly_rent)'
        );
        $insertBill->execute([
            'student_id' => $studentId,
            'billing_month' => $billingMonth,
            'monthly_rent' => $studentRent,
            'occupancy_type' => $student['occupancy_type'],
            'room_monthly_rent' => $fullRoomRent,
        ]);

        return ['monthly_rent' => $studentRent, 'occupancy_type' => $student['occupancy_type'], 'room_monthly_rent' => $fullRoomRent];
    }

    private static function validateSubmission(PDO $connection, array $payment): array
    {
        $method = $payment['payment_method'] ?? null;
        if (!in_array($method, self::methods(), true)) {
            throw new DomainException('Select Cash or GCash as the payment method.');
        }
        $reference = trim((string) ($payment['reference_number'] ?? ''));
        if ($method === 'GCash' && (strlen($reference) < 6 || strlen($reference) > 100)) {
            throw new DomainException('Enter a valid GCash reference number (6–100 characters).');
        }
        if (!isset($payment['amount'])
            || !is_string($payment['amount'])
            || preg_match('/\A\d{1,8}(?:\.\d{1,2})?\z/D', $payment['amount']) !== 1
            || self::moneyToCents($payment['amount']) < 1) {
            throw new DomainException('Amount must be greater than zero and have no more than two decimal places.');
        }
        $billingMonth = self::normalizeBillingMonth((string) ($payment['billing_month'] ?? ''));
        if ($billingMonth === null) {
            throw new DomainException('Select a valid billing month.');
        }
        $paymentDate = $payment['payment_date'] ?? null;
        if (!is_string($paymentDate)
            || preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $paymentDate) !== 1
            || DateTimeImmutable::createFromFormat('!Y-m-d', $paymentDate) === false
            || DateTimeImmutable::createFromFormat('!Y-m-d', $paymentDate)->format('Y-m-d') !== $paymentDate) {
            throw new DomainException('Enter a valid payment date.');
        }
        if ($paymentDate > self::currentDate($connection)) {
            throw new DomainException('Payment date cannot be in the future.');
        }

        return [
            'amount_cents' => self::moneyToCents($payment['amount']),
            'billing_month' => $billingMonth,
            'reference_number' => $method === 'GCash' ? $reference : null,
        ];
    }

    private static function assertAdmin(PDO $connection, int $adminUserId): void
    {
        $statement = $connection->prepare(
            'SELECT user_id
             FROM users
             WHERE user_id = :user_id AND role = \'admin\' AND is_active = 1
             FOR UPDATE'
        );
        $statement->execute(['user_id' => $adminUserId]);
        if ($statement->fetchColumn() === false) {
            throw new DomainException('An active administrator account is required for this action.');
        }
    }

    private static function lockStudentForUser(PDO $connection, int $userId): int
    {
        $statement = $connection->prepare(
            'SELECT s.student_id
             FROM students AS s
             INNER JOIN users AS u
               ON u.user_id = s.user_id
              AND u.role = \'student\'
              AND u.is_active = 1
             WHERE s.user_id = :user_id
             ORDER BY s.student_id
             LIMIT 2
             FOR UPDATE'
        );
        $statement->execute(['user_id' => $userId]);
        $students = $statement->fetchAll(PDO::FETCH_COLUMN);
        if (count($students) !== 1) {
            throw new DomainException('Your account is not linked to exactly one active student record.');
        }

        return (int) $students[0];
    }

    private static function createPendingPayment(
        PDO $connection,
        int $studentId,
        array $payment,
        string $source
    ): void {
        $validated = self::validateSubmission($connection, $payment);
        $billingMonth = $validated['billing_month'];
        $bill = self::lockOrCreateMonthlyBill($connection, $studentId, $billingMonth);
        $rentCents = self::moneyToCents((string) $bill['monthly_rent']);
        $amountCents = $validated['amount_cents'];

        $totals = $connection->prepare(
            'SELECT
                COALESCE(SUM(CASE WHEN payment_status = \'Paid\' THEN amount ELSE 0 END), 0) AS total_paid,
                COALESCE(SUM(CASE WHEN payment_status = \'Pending\' THEN amount ELSE 0 END), 0) AS reserved_amount
             FROM payments
             WHERE student_id = :student_id AND billing_month = :billing_month'
        );
        $totals->execute([
            'student_id' => $studentId,
            'billing_month' => $billingMonth,
        ]);
        $monthlyTotals = $totals->fetch();
        $paidCents = self::moneyToCents((string) $monthlyTotals['total_paid']);
        $reservedCents = self::moneyToCents((string) $monthlyTotals['reserved_amount']);
        $outstandingCents = max(0, $rentCents - $paidCents);
        $availableCents = max(0, $outstandingCents - $reservedCents);
        if ($amountCents > $outstandingCents) {
            throw new DomainException('The amount cannot exceed the remaining balance for this billing month.');
        }
        if ($amountCents > $availableCents) {
            throw new DomainException('Pending payments already reserve that portion of this billing month’s balance.');
        }

        $statement = $connection->prepare(
            'INSERT INTO payments
                (student_id, amount, payment_date, submitted_at, billing_month,
                 payment_method, payment_source, payment_status, reference_number)
             VALUES
                (:student_id, :amount, :payment_date, CURRENT_TIMESTAMP, :billing_month,
                 :payment_method, :payment_source, \'Pending\', :reference_number)'
        );
        $statement->execute([
            'student_id' => $studentId,
            'amount' => $payment['amount'],
            'payment_date' => $payment['payment_date'],
            'billing_month' => $billingMonth,
            'payment_method' => $payment['payment_method'],
            'payment_source' => $source,
            'reference_number' => $validated['reference_number'],
        ]);
    }

    public static function createStudentSubmission(PDO $connection, int $userId, array $payment): void
    {
        $connection->beginTransaction();
        try {
            $studentId = self::lockStudentForUser($connection, $userId);
            self::createPendingPayment($connection, $studentId, $payment, 'Student Submission');
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public static function createWalkIn(
        PDO $connection,
        int $adminUserId,
        int $studentId,
        array $payment
    ): void {
        if ($studentId < 1) {
            throw new DomainException('Select an existing student.');
        }

        $connection->beginTransaction();
        try {
            self::assertAdmin($connection, $adminUserId);
            self::createPendingPayment($connection, $studentId, $payment, 'Walk-in');
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    private static function lockPaymentBill(PDO $connection, int $studentId, ?string $billingMonth): array
    {
        if ($billingMonth === null) {
            throw new DomainException('This historical payment has no billing month and cannot be verified or rejected.');
        }

        $student = $connection->prepare(
            'SELECT student_id FROM students WHERE student_id = :student_id FOR UPDATE'
        );
        $student->execute(['student_id' => $studentId]);
        if ($student->fetchColumn() === false) {
            throw new DomainException('The student linked to this payment no longer exists.');
        }

        $bill = $connection->prepare(
            'SELECT monthly_rent
             FROM student_monthly_bills
             WHERE student_id = :student_id AND billing_month = :billing_month
             FOR UPDATE'
        );
        $bill->execute([
            'student_id' => $studentId,
            'billing_month' => $billingMonth,
        ]);
        $monthlyBill = $bill->fetch();
        if ($monthlyBill === false) {
            throw new DomainException('The monthly bill linked to this payment no longer exists.');
        }

        return $monthlyBill;
    }

    private static function findForUpdate(PDO $connection, int $paymentId): ?array
    {
        $statement = $connection->prepare(
            'SELECT payment_id, student_id, amount, billing_month, payment_status,
                    payment_source, submitted_at
             FROM payments
             WHERE payment_id = :payment_id
             FOR UPDATE'
        );
        $statement->execute(['payment_id' => $paymentId]);
        $payment = $statement->fetch();

        return $payment === false ? null : $payment;
    }

    public static function verify(PDO $connection, int $paymentId, int $adminUserId): void
    {
        $connection->beginTransaction();
        try {
            self::assertAdmin($connection, $adminUserId);

            $lookup = $connection->prepare(
                'SELECT student_id, billing_month FROM payments WHERE payment_id = :payment_id'
            );
            $lookup->execute(['payment_id' => $paymentId]);
            $reference = $lookup->fetch();
            if ($reference === false) {
                throw new DomainException('This payment no longer exists.');
            }
            $monthlyBill = self::lockPaymentBill(
                $connection,
                (int) $reference['student_id'],
                $reference['billing_month']
            );
            $payment = self::findForUpdate($connection, $paymentId);
            if ($payment === null || $payment['payment_status'] !== 'Pending') {
                throw new DomainException('Only a pending payment can be verified, and it can be verified only once.');
            }
            if ($payment['submitted_at'] === null || $payment['payment_source'] === null) {
                throw new DomainException('This historical payment has no submission metadata and cannot be verified through this workflow.');
            }

            $paid = $connection->prepare(
                'SELECT COALESCE(SUM(amount), 0)
                 FROM payments
                 WHERE student_id = :student_id
                   AND billing_month = :billing_month
                   AND payment_status = \'Paid\''
            );
            $paid->execute([
                'student_id' => $payment['student_id'],
                'billing_month' => $payment['billing_month'],
            ]);
            $paidCents = self::moneyToCents((string) $paid->fetchColumn());
            $rentCents = self::moneyToCents((string) $monthlyBill['monthly_rent']);
            if ($paidCents + self::moneyToCents((string) $payment['amount']) > $rentCents) {
                throw new DomainException('This payment would exceed the monthly rent after verified payments.');
            }

            $update = $connection->prepare(
                'UPDATE payments
                 SET payment_status = \'Paid\',
                     verified_at = CURRENT_TIMESTAMP,
                     verified_by = :admin_user_id
                 WHERE payment_id = :payment_id AND payment_status = \'Pending\''
            );
            $update->execute([
                'admin_user_id' => $adminUserId,
                'payment_id' => $paymentId,
            ]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('This payment was already reviewed. Refresh the records and try again.');
            }
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public static function reject(
        PDO $connection,
        int $paymentId,
        int $adminUserId,
        string $reason
    ): void {
        $reason = trim($reason);
        if ($reason === '' || strlen($reason) > 1000) {
            throw new DomainException('Enter a rejection reason of 1-1000 characters.');
        }

        $connection->beginTransaction();
        try {
            self::assertAdmin($connection, $adminUserId);

            $lookup = $connection->prepare(
                'SELECT student_id, billing_month FROM payments WHERE payment_id = :payment_id'
            );
            $lookup->execute(['payment_id' => $paymentId]);
            $reference = $lookup->fetch();
            if ($reference === false) {
                throw new DomainException('This payment no longer exists.');
            }
            self::lockPaymentBill(
                $connection,
                (int) $reference['student_id'],
                $reference['billing_month']
            );
            $payment = self::findForUpdate($connection, $paymentId);
            if ($payment === null || $payment['payment_status'] !== 'Pending') {
                throw new DomainException('Only a pending payment can be rejected, and it can be rejected only once.');
            }
            if ($payment['submitted_at'] === null || $payment['payment_source'] === null) {
                throw new DomainException('This historical payment has no submission metadata and cannot be rejected through this workflow.');
            }

            $update = $connection->prepare(
                'UPDATE payments
                 SET payment_status = \'Rejected\',
                     rejected_at = CURRENT_TIMESTAMP,
                     rejected_by = :admin_user_id,
                     rejection_reason = :rejection_reason
                 WHERE payment_id = :payment_id AND payment_status = \'Pending\''
            );
            $update->execute([
                'admin_user_id' => $adminUserId,
                'rejection_reason' => $reason,
                'payment_id' => $paymentId,
            ]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('This payment was already reviewed. Refresh the records and try again.');
            }
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }
}
