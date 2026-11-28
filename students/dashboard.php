<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../partials/icons.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/payment.php';
require_once __DIR__ . '/../models/student.php';

require_login('student');

$connection = Database::connect();
$userId = (int) $_SESSION['user_id'];
$student = Payment::getStudentForUser($connection, $userId);

if ($_SERVER['REQUEST_METHOD'] === 'GET'
    && isset($_GET['action'])
    && is_string($_GET['action'])
    && $_GET['action'] === 'monthly_summary') {
    $requestedMonth = isset($_GET['billing_month']) && is_string($_GET['billing_month'])
        ? trim($_GET['billing_month'])
        : '';
    if ($student === null || Payment::normalizeBillingMonth($requestedMonth) === null) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'A valid linked student and billing month are required.']);
        exit;
    }

    $summary = Payment::getMonthlySummary($connection, (int) $student['student_id'], $requestedMonth);
    if ($summary === null) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'The linked student record could not be found.']);
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($summary, JSON_THROW_ON_ERROR);
    exit;
}

$currentDate = Payment::currentDate($connection);
$csrfToken = $_SESSION['student_payment_csrf_token'] ?? '';
if (!is_string($csrfToken) || $csrfToken === '') {
    $csrfToken = bin2hex(random_bytes(32));
    $_SESSION['student_payment_csrf_token'] = $csrfToken;
}
$paymentFlash = $_SESSION['student_payment_flash'] ?? null;
unset($_SESSION['student_payment_flash']);
$readString = static function (array $source, string $key): string {
    return isset($source[$key]) && is_string($source[$key]) ? trim($source[$key]) : '';
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $errors = [];
    if (!hash_equals($csrfToken, $readString($_POST, 'csrf_token'))) {
        $errors[] = 'Your session token has expired. Reload the page and try again.';
    }

    $submissionToken = $readString($_POST, 'submission_token');
    $expectedSubmissionToken = $_SESSION['student_payment_submission_token'] ?? '';
    unset($_SESSION['student_payment_submission_token']);
    if ($expectedSubmissionToken === '' || !hash_equals($expectedSubmissionToken, $submissionToken)) {
        $errors[] = 'This payment form was already submitted or has expired. Review the refreshed form before trying again.';
    }

    $billingMonthInput = $readString($_POST, 'billing_month');
    $amountInput = $readString($_POST, 'amount');
    $paymentDateInput = $readString($_POST, 'payment_date');
    $paymentMethodInput = $readString($_POST, 'payment_method');
    if (Payment::normalizeBillingMonth($billingMonthInput) === null) {
        $errors[] = 'Select a valid billing month.';
    }
    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amountInput) || (float) $amountInput <= 0) {
        $errors[] = 'Amount paid must be greater than zero and have no more than two decimal places.';
    }
    $paymentDate = DateTimeImmutable::createFromFormat('!Y-m-d', $paymentDateInput);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if ($paymentDateInput === ''
        || $paymentDate === false
        || ($dateErrors !== false
            && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $paymentDate->format('Y-m-d') !== $paymentDateInput
        || $paymentDateInput > $currentDate) {
        $errors[] = 'Enter a valid payment date no later than today.';
    }
    if (!in_array($paymentMethodInput, Payment::methods(), true)) {
        $errors[] = 'Select Cash or GCash as the payment method.';
    }
    if ($student === null) {
        $errors[] = 'Your account is not linked to exactly one active student record.';
    }

    if ($errors === []) {
        try {
            Payment::createStudentSubmission($connection, $userId, [
                'amount' => number_format((float) $amountInput, 2, '.', ''),
                'payment_date' => $paymentDateInput,
                'billing_month' => $billingMonthInput,
                'payment_method' => $paymentMethodInput,
            ]);
            $_SESSION['student_payment_flash'] = [
                'type' => 'success',
                'message' => 'Payment submitted for administrator verification. It will not reduce your balance until approved.',
            ];
        } catch (DomainException $exception) {
            $_SESSION['student_payment_flash'] = [
                'type' => 'error',
                'message' => $exception->getMessage(),
            ];
        } catch (PDOException $exception) {
            error_log('Student payment submission database error: ' . $exception->getMessage());
            $_SESSION['student_payment_flash'] = [
                'type' => 'error',
                'message' => 'Your payment could not be submitted because of a database error.',
            ];
        }
    } else {
        $_SESSION['student_payment_flash'] = [
            'type' => 'error',
            'message' => implode(' ', $errors),
        ];
    }

    $redirectMonth = Payment::normalizeBillingMonth($billingMonthInput) === null
        ? Payment::currentBillingMonth($connection)
        : $billingMonthInput;
    header('Location: dashboard.php?' . http_build_query(['billing_month' => $redirectMonth]), true, 303);
    exit;
}

$submissionToken = $_SESSION['student_payment_submission_token'] ?? '';
if (!is_string($submissionToken) || $submissionToken === '') {
    $submissionToken = bin2hex(random_bytes(32));
    $_SESSION['student_payment_submission_token'] = $submissionToken;
}
$billingMonthInput = isset($_GET['billing_month']) && is_string($_GET['billing_month'])
    ? trim($_GET['billing_month'])
    : '';
if (Payment::normalizeBillingMonth($billingMonthInput) === null) {
    $billingMonthInput = Payment::currentBillingMonth($connection);
}
$paymentSummary = [
    'total_payments' => 0,
    'paid_payments' => 0,
    'pending_payments' => 0,
    'overdue_payments' => 0,
    'outstanding_balance' => 0,
];
$payments = [];
$bookings = [];
$monthlySummary = null;

if ($student !== null) {
    $paymentSummary = Payment::getStudentSummary($connection, (int) $student['student_id']);
    $monthlySummary = Payment::getMonthlySummary(
        $connection,
        (int) $student['student_id'],
        $billingMonthInput
    );
    $payments = Payment::getStudentPaymentsForUser($connection, $userId);
    $bookings = Student::getBookings($connection, (int) $student['student_id']);
}

$pageTitle = 'Student Dashboard';
$pageSubtitle = 'View your profile, room assignment, bookings, and payments.';
$activePage = 'student-dashboard';
$navigationLabel = 'Student navigation';
$userBadgeLabel = 'STUDENT';
$menuItems = [
    'STUDENT' => [
        'student-dashboard' => [
            'label' => 'Dashboard',
            'icon' => 'students',
            'link' => 'dashboard.php',
        ],
    ],
    'SYSTEM' => [
        'logout' => [
            'label' => 'Logout',
            'icon' => 'logout',
            'link' => '../access/logout.php',
        ],
    ],
];

include __DIR__ . '/../partials/header.php';
?>

<div class="rooms-page student-payments-page">
    <?php if (is_array($paymentFlash)): ?>
        <div class="room-notice <?= $paymentFlash['type'] === 'success' ? 'success' : 'error' ?>" role="status">
            <?= htmlspecialchars($paymentFlash['message'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($student === null): ?>
        <div class="room-notice error" role="alert">
            Your account is not linked to exactly one student record. No payment information is available. Contact the administrator to link your account.
        </div>
    <?php else: ?>
        <section class="panel student-profile-panel">
            <div class="panel-head">
                <div>
                    <h2>My Profile</h2>
                    <p>Your student record and current room assignment.</p>
                </div>
            </div>
            <dl class="room-details-grid">
                <div><dt>Student ID</dt><dd>#<?= (int) $student['student_id'] ?></dd></div>
                <div><dt>Full Name</dt><dd><?= htmlspecialchars($student['student_name'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                <div><dt>Contact Number</dt><dd><?= htmlspecialchars($student['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                <div><dt>Assigned Room</dt><dd><?= htmlspecialchars($student['room_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
            </dl>
        </section>

        <section class="cards student-payment-stats" aria-label="My payment summary">
            <article class="card sky">
                <div class="card-icon"><?= icon('payments') ?></div>
                <div class="card-info">
                    <p>Total Payments</p>
                    <h2><?= number_format((int) $paymentSummary['total_payments']) ?></h2>
                </div>
            </article>
            <article class="card lime">
                <div class="card-icon"><?= icon('check') ?></div>
                <div class="card-info">
                    <p>Paid</p>
                    <h2><?= number_format((int) $paymentSummary['paid_payments']) ?></h2>
                </div>
            </article>
            <article class="card lavender">
                <div class="card-icon"><?= icon('requests') ?></div>
                <div class="card-info">
                    <p>Pending</p>
                    <h2><?= number_format((int) $paymentSummary['pending_payments']) ?></h2>
                </div>
            </article>
            <article class="card overdue-card">
                <div class="card-icon"><?= icon('requests') ?></div>
                <div class="card-info">
                    <p>Overdue</p>
                    <h2><?= number_format((int) $paymentSummary['overdue_payments']) ?></h2>
                </div>
            </article>
            <article class="card mint">
                <div class="card-icon"><?= icon('payments') ?></div>
                <div class="card-info">
                    <p>Pending / Overdue Amount</p>
                    <h2>₱<?= number_format((float) $paymentSummary['outstanding_balance'], 2) ?></h2>
                </div>
            </article>
        </section>

        <section class="panel student-profile-panel">
            <div class="panel-head">
                <div>
                    <h2>Monthly Payment Balance</h2>
                    <p>Only payments verified as Paid reduce this month’s balance.</p>
                </div>
                <form method="get" action="dashboard.php" class="room-filter-form">
                    <label class="room-field" for="student-billing-month">
                        <span>Billing month</span>
                        <input id="student-billing-month" name="billing_month" type="month" value="<?= htmlspecialchars($billingMonthInput, ENT_QUOTES, 'UTF-8') ?>" required>
                    </label>
                    <button class="room-button room-button-secondary" type="submit">View Month</button>
                </form>
            </div>
            <?php
            $monthlyStatusClass = $monthlySummary['payment_status'] === 'Fully Paid'
                ? 'paid'
                : ($monthlySummary['payment_status'] === 'Partially Paid'
                    ? 'pending'
                    : ($monthlySummary['payment_status'] === 'Unpaid' ? 'overdue' : ''));
            ?>
            <dl class="room-details-grid">
                <div><dt>Billing Month</dt><dd id="student-billing-month-display"><?= htmlspecialchars($billingMonthInput, ENT_QUOTES, 'UTF-8') ?></dd></div>
                <div><dt>Room</dt><dd><?= htmlspecialchars($monthlySummary['room_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                <div><dt>Monthly Rent</dt><dd id="student-monthly-rent-display"><?= $monthlySummary['monthly_rent'] === null ? '—' : '₱' . number_format((float) $monthlySummary['monthly_rent'], 2) ?></dd></div>
                <div><dt>Total Verified Payments</dt><dd id="student-total-paid-display">₱<?= number_format((float) $monthlySummary['total_paid'], 2) ?></dd></div>
                <div><dt>Remaining Balance</dt><dd id="student-balance-display"><?= $monthlySummary['remaining_balance'] === null ? '—' : '₱' . number_format((float) $monthlySummary['remaining_balance'], 2) ?></dd></div>
                <div><dt>Payment Status</dt><dd><span id="student-payment-status-display" class="payment-status <?= $monthlyStatusClass ?>"><?= htmlspecialchars($monthlySummary['payment_status'], ENT_QUOTES, 'UTF-8') ?></span></dd></div>
            </dl>
        </section>

        <section class="panel student-profile-panel">
            <div class="panel-head">
                <div>
                    <h2>Submit a Payment</h2>
                    <p>Submissions remain Pending until an administrator verifies receipt.</p>
                </div>
            </div>
            <form method="post" action="dashboard.php" class="room-form" id="student-payment-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="submission_token" value="<?= htmlspecialchars($submissionToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="submit_payment">
                <div class="room-form-grid payment-form-grid">
                    <label class="room-field" for="student-payment-billing-month">
                        <span>Billing Month</span>
                        <input id="student-payment-billing-month" name="billing_month" type="month" value="<?= htmlspecialchars($billingMonthInput, ENT_QUOTES, 'UTF-8') ?>" required>
                    </label>
                    <label class="room-field" for="student-payment-monthly-rent">
                        <span>Monthly Rent</span>
                        <input id="student-payment-monthly-rent" type="text" value="<?= $monthlySummary['monthly_rent'] === null ? 'No assigned room rent' : '₱' . number_format((float) $monthlySummary['monthly_rent'], 2) ?>" readonly>
                    </label>
                    <label class="room-field" for="student-payment-amount">
                        <span>Amount Paid</span>
                        <input
                            id="student-payment-amount"
                            name="amount"
                            type="number"
                            min="0.01"
                            max="<?= $monthlySummary['available_for_new_payment'] === null ? '0.00' : htmlspecialchars((string) $monthlySummary['available_for_new_payment'], ENT_QUOTES, 'UTF-8') ?>"
                            step="0.01"
                            required>
                    </label>
                    <label class="room-field" for="student-payment-date">
                        <span>Payment Date</span>
                        <input id="student-payment-date" name="payment_date" type="date" max="<?= htmlspecialchars($currentDate, ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($currentDate, ENT_QUOTES, 'UTF-8') ?>" required>
                    </label>
                    <label class="room-field" for="student-payment-method">
                        <span>Payment Method</span>
                        <select id="student-payment-method" name="payment_method" required>
                            <?php foreach (Payment::methods() as $method): ?>
                                <option value="<?= htmlspecialchars($method, ENT_QUOTES, 'UTF-8') ?>" <?= $method === 'Cash' ? 'selected' : '' ?>><?= htmlspecialchars($method, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
                <p class="room-muted" id="student-payment-availability">
                    Available to submit after pending submissions: ₱<?= number_format((float) ($monthlySummary['available_for_new_payment'] ?? 0), 2) ?>.
                    Pending and rejected payments do not reduce your official balance.
                </p>
                <div class="room-form-actions">
                    <button class="room-button room-button-primary" type="submit" <?= $monthlySummary['available_for_new_payment'] === null || (float) $monthlySummary['available_for_new_payment'] <= 0 ? 'disabled' : '' ?>>
                        <?= icon('payments') ?><span>Submit Payment</span>
                    </button>
                </div>
            </form>
        </section>

        <section class="panel room-list-panel">
            <div class="panel-head room-list-heading">
                <div>
                    <h2>My Booking History</h2>
                    <p><?= number_format(count($bookings)) ?> booking record(s)</p>
                </div>
            </div>
            <div class="table-container">
                <table class="room-table student-history-table">
                    <thead>
                        <tr>
                            <th>Booking ID</th>
                            <th>Room</th>
                            <th>Booking Date</th>
                            <th>Check-in</th>
                            <th>Check-out</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($bookings === []): ?>
                            <tr><td class="empty" colspan="6">No booking records are available for your account.</td></tr>
                        <?php else: ?>
                            <?php foreach ($bookings as $booking): ?>
                                <tr>
                                    <td><strong>#<?= (int) $booking['booking_id'] ?></strong></td>
                                    <td><?= htmlspecialchars($booking['room_number'] ?? ('Room #' . (int) $booking['room_id']), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($booking['booking_date'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($booking['check_in_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($booking['check_out_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($booking['booking_status'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel student-maintenance-note">
            <div class="panel-head">
                <div>
                    <h2>Maintenance Requests</h2>
                    <p>Student-specific request history is not available.</p>
                </div>
            </div>
            <p class="room-muted">Maintenance records are currently associated with rooms rather than individual students, so this dashboard cannot safely identify which requests belong to you.</p>
        </section>

        <section class="panel student-payment-instructions">
            <div class="panel-head">
                <div>
                    <h2>Payment Instructions</h2>
                    <p>Submit each payment for administrator verification. Walk-in payments can also be recorded by the administrator.</p>
                </div>
            </div>
            <div class="student-instruction-grid">
                <article>
                    <h3>Cash</h3>
                    <p>Pay the dormitory administrator in person and keep your receipt. An administrator updates your payment status after confirming receipt.</p>
                </article>
                <article>
                    <h3>GCash</h3>
                    <p>Request the official GCash payment details from the dormitory administrator. After sending payment, provide the transaction receipt for manual verification. DormEase does not process or verify GCash transactions.</p>
                </article>
            </div>
            <p class="room-muted">Submitting a payment only records your notification. It does not process a transaction or connect to a payment service. Only an administrator can verify or reject it.</p>
        </section>

        <section class="panel room-list-panel">
            <div class="panel-head room-list-heading">
                <div>
                    <h2>My Payment History</h2>
                    <p><?= number_format(count($payments)) ?> payment record(s)</p>
                </div>
            </div>
            <div class="table-container">
                <table class="room-table student-payment-table">
                    <thead>
                        <tr>
                            <th>Payment ID</th>
                            <th>Billing Month</th>
                            <th>Payment Date</th>
                            <th>Source</th>
                            <th>Submitted</th>
                            <th>Payment Method</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Rejection Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($payments === []): ?>
                            <tr><td class="empty" colspan="9">No payment records are available for your account.</td></tr>
                        <?php else: ?>
                            <?php foreach ($payments as $payment): ?>
                                <tr>
                                    <td><strong>#<?= (int) $payment['payment_id'] ?></strong></td>
                                    <td><?= $payment['billing_month'] === null ? 'Unassigned' : htmlspecialchars(substr($payment['billing_month'], 0, 7), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($payment['payment_date'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($payment['payment_source'] ?? 'Historical / unknown', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($payment['submitted_at'] ?? 'Unknown', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($payment['payment_method'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>₱<?= number_format((float) $payment['amount'], 2) ?></td>
                                    <td><span class="payment-status <?= strtolower(htmlspecialchars($payment['payment_status'], ENT_QUOTES, 'UTF-8')) ?>"><?= htmlspecialchars($payment['payment_status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td><?= $payment['rejection_reason'] === null ? '—' : nl2br(htmlspecialchars($payment['rejection_reason'], ENT_QUOTES, 'UTF-8')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../partials/footer.php'; ?>
