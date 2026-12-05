<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../partials/icons.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/payment.php';

require_login('admin');

$connection = Database::connect();
if (empty($_SESSION['payment_csrf_token'])) {
    $_SESSION['payment_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['payment_csrf_token'];
$flash = $_SESSION['payment_flash'] ?? null;
unset($_SESSION['payment_flash']);

$students = Payment::getStudents($connection);
$studentIds = array_map('strval', array_column($students, 'student_id'));
$roomNumbers = Payment::getRoomNumbers($connection);
$orphanPayments = Payment::getOrphanPayments($connection);
$unassignedPayments = Payment::getUnassignedPayments($connection);
$currentDate = Payment::currentDate($connection);
$currentBillingMonth = Payment::currentBillingMonth($connection);
$errors = [];
$parseId = static function ($value): int {
    if (!is_string($value) && !is_int($value)) {
        return 0;
    }

    $id = filter_var($value, FILTER_VALIDATE_INT);
    return $id !== false && $id > 0 ? (int) $id : 0;
};
$readString = static function (array $source, string $key): string {
    return isset($source[$key]) && is_string($source[$key]) ? trim($source[$key]) : '';
};
$parseDate = [DormDate::class, 'parse'];
$paymentId = 0;
$selectedPayment = null;

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $readString($_GET, 'action') === 'month_summary') {
    $studentId = $parseId($_GET['student_id'] ?? 0);
    $billingMonthInput = $readString($_GET, 'billing_month');
    if ($studentId < 1 || Payment::normalizeBillingMonth($billingMonthInput) === null) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Select a valid student and billing month.']);
        exit;
    }

    $monthlySummary = Payment::getMonthlySummary($connection, $studentId, $billingMonthInput);
    if ($monthlySummary === null) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'The selected student could not be found.']);
        exit;
    }
    $monthlySummary['billing_issue'] = Payment::getBillingEligibilityIssue($connection, $studentId, $billingMonthInput);

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($monthlySummary, JSON_THROW_ON_ERROR);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $readString($_POST, 'csrf_token');
    if (!hash_equals($csrfToken, $submittedToken)) {
        $_SESSION['payment_flash'] = [
            'type' => 'error',
            'message' => 'Your session token has expired. Reload the page and try again.',
        ];
        header('Location: payments.php', true, 303);
        exit;
    }

    $postAction = $readString($_POST, 'action');
    if ($postAction === 'walkin') {
        $submissionToken = $readString($_POST, 'submission_token');
        $expectedSubmissionToken = $_SESSION['payment_submission_token'] ?? '';
        unset($_SESSION['payment_submission_token']);
        if ($expectedSubmissionToken === '' || !hash_equals($expectedSubmissionToken, $submissionToken)) {
            $errors[] = 'This payment form was already submitted or has expired. Review the refreshed form before trying again.';
        } else {
            $studentId = $parseId($_POST['student_id'] ?? 0);
            $amountInput = $readString($_POST, 'amount');
            $paymentDateInput = $readString($_POST, 'payment_date');
            $paymentMethodInput = $readString($_POST, 'payment_method');
            $billingMonthInput = $readString($_POST, 'billing_month');
            $paymentDate = $parseDate($paymentDateInput);

            if (!in_array((string) $studentId, $studentIds, true)) {
                $errors[] = 'Select an existing student.';
            }
            if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amountInput)
                || (float) $amountInput <= 0) {
                $errors[] = 'Amount must be greater than zero and have no more than eight whole digits and two decimal places.';
            }
            if ($paymentDate === null || $paymentDate > $currentDate) {
                $errors[] = 'Enter a valid payment date no later than today.';
            }
            if (Payment::normalizeBillingMonth($billingMonthInput) === null) {
                $errors[] = 'Select a valid billing month.';
            }
            if (!in_array($paymentMethodInput, Payment::methods(), true)) {
                $errors[] = 'Select Cash or GCash as the payment method.';
            }
            if ($readString($_POST, 'confirm_received') !== 'yes') {
                $errors[] = 'Confirm that you received the walk-in payment.';
            }
            if ($errors === []) {
                try {
                    Payment::createWalkIn($connection, (int) $_SESSION['user_id'], $studentId, [
                        'amount' => number_format((float) $amountInput, 2, '.', ''),
                        'payment_date' => $paymentDate,
                        'billing_month' => $billingMonthInput,
                        'payment_method' => $paymentMethodInput,
                        'reference_number' => $readString($_POST, 'reference_number'),
                    ]);
                } catch (DomainException $exception) {
                    $errors[] = $exception->getMessage();
                } catch (PDOException $exception) {
                    error_log('Payment creation database error: ' . $exception->getMessage());
                    $errors[] = 'The payment could not be recorded because of a database error.';
                }
            }
        }
        $_SESSION['payment_flash'] = $errors === []
            ? [
                'type' => 'success',
                'message' => $paymentMethodInput === 'Cash'
                    ? 'Cash payment recorded and applied to the student’s balance.'
                    : 'Walk-in GCash payment recorded as Pending. Verify the transaction before marking it as Paid.',
            ]
            : [
                'type' => 'error',
                'message' => implode(' ', $errors),
            ];
        header('Location: payments.php', true, 303);
        exit;
    }

    if ($postAction === 'verify') {
        $paymentId = $parseId($_POST['payment_id'] ?? 0);
        if ($paymentId < 1) {
            $errors[] = 'The payment to verify could not be identified.';
        }
        if ($readString($_POST, 'confirm_verified') !== 'yes') {
            $errors[] = 'Confirm that you verified the submitted payment before marking it as Paid.';
        }
        if ($errors === []) {
            try {
                Payment::verify(
                    $connection,
                    $paymentId,
                    (int) $_SESSION['user_id']
                );
                $_SESSION['payment_flash'] = [
                    'type' => 'success',
                    'message' => 'Payment verified and marked as Paid.',
                ];
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Payment status update database error: ' . $exception->getMessage());
                $errors[] = 'The payment status could not be updated because of a database error.';
            }
        }
        if ($errors !== []) {
            $_SESSION['payment_flash'] = [
                'type' => 'error',
                'message' => implode(' ', $errors),
            ];
        }
        header('Location: payments.php', true, 303);
        exit;
    }

    if ($postAction === 'reconcile-billing-month') {
        $paymentId = $parseId($_POST['payment_id'] ?? 0);
        $billingMonth = $readString($_POST, 'billing_month');
        if ($paymentId < 1 || Payment::normalizeBillingMonth($billingMonth) === null) $errors[] = 'Choose a valid payment and billing month.';
        if ($readString($_POST, 'confirm_reconciliation') !== 'yes') $errors[] = 'Confirm that source records support this billing month.';
        if ($errors === []) {
            try {
                Payment::reconcileBillingMonth($connection, $paymentId, $billingMonth, (int) $_SESSION['user_id']);
                $_SESSION['payment_flash'] = ['type' => 'success', 'message' => 'Payment billing month assigned. Its amount and status were preserved.'];
            } catch (DomainException $exception) {
                $_SESSION['payment_flash'] = ['type' => 'error', 'message' => $exception->getMessage()];
            } catch (PDOException $exception) {
                error_log('Payment reconciliation database error: ' . $exception->getMessage());
                $_SESSION['payment_flash'] = ['type' => 'error', 'message' => 'The payment could not be reconciled because of a database error.'];
            }
        } else {
            $_SESSION['payment_flash'] = ['type' => 'error', 'message' => implode(' ', $errors)];
        }
        header('Location: payments.php', true, 303);
        exit;
    }

    if ($postAction === 'reject') {
        $paymentId = $parseId($_POST['payment_id'] ?? 0);
        $rejectionReason = $readString($_POST, 'rejection_reason');
        if ($paymentId < 1) {
            $errors[] = 'The payment to reject could not be identified.';
        }
        if ($rejectionReason === '' || strlen($rejectionReason) > 1000) {
            $errors[] = 'Enter a rejection reason of 1-1000 characters.';
        }
        if ($errors === []) {
            try {
                Payment::reject(
                    $connection,
                    $paymentId,
                    (int) $_SESSION['user_id'],
                    $rejectionReason
                );
                $_SESSION['payment_flash'] = [
                    'type' => 'success',
                    'message' => 'Payment rejected. The reason is available in payment history.',
                ];
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Payment rejection database error: ' . $exception->getMessage());
                $errors[] = 'The payment could not be rejected because of a database error.';
            }
        }
        if ($errors !== []) {
            $_SESSION['payment_flash'] = [
                'type' => 'error',
                'message' => implode(' ', $errors),
            ];
        }
        header('Location: payments.php', true, 303);
        exit;
    }

    $_SESSION['payment_flash'] = [
        'type' => 'error',
        'message' => $postAction === 'edit' || $postAction === 'add' || $postAction === 'paid'
            ? 'Editing records and adding payments through the legacy workflow are disabled.'
            : 'The requested payment action is invalid.',
    ];
    header('Location: payments.php', true, 303);
    exit;
}

$requestedAction = isset($_GET['action']) && is_string($_GET['action'])
    ? $_GET['action']
    : '';
$panelAction = in_array($requestedAction, ['view', 'verify', 'reject'], true) ? $requestedAction : '';
if ($requestedAction === 'edit') {
    $errors[] = 'Editing payment records is disabled.';
}

if ($panelAction !== '') {
    $paymentId = $parseId($_GET['id'] ?? 0);
    if ($paymentId > 0) {
        $selectedPayment = Payment::find($connection, $paymentId);
    }

    if ($selectedPayment === null) {
        $errors[] = 'The requested payment could not be found.';
        $panelAction = '';
    } elseif (in_array($panelAction, ['verify', 'reject'], true)
            && ($selectedPayment['payment_status'] !== 'Pending'
                || $selectedPayment['student_name'] === null
                || $selectedPayment['submitted_at'] === null
                || $selectedPayment['payment_source'] === null)) {
        $errors[] = 'This action is not available for the payment’s current status.';
        $panelAction = '';
    }
}

if (empty($_SESSION['payment_submission_token'])) {
    $_SESSION['payment_submission_token'] = bin2hex(random_bytes(32));
}
$submissionToken = $_SESSION['payment_submission_token'];

$search = $readString($_GET, 'search');
$summaryMonthInput = $readString($_GET, 'summary_month');
if (Payment::normalizeBillingMonth($summaryMonthInput) === null) {
    $summaryMonthInput = $currentBillingMonth;
}
$monthlySummaries = Payment::getMonthlySummaries($connection, $summaryMonthInput);
$statusFilter = $readString($_GET, 'status');
if (!in_array($statusFilter, Payment::statuses(), true)) {
    $statusFilter = '';
}
$paymentDateInput = $readString($_GET, 'payment_date');
$paymentDateFilter = $parseDate($paymentDateInput);
if ($paymentDateFilter === null) {
    if ($paymentDateInput !== '') $errors[] = 'Enter a valid payment date to filter the records.';
    $paymentDateInput = '';
}
$roomFilter = $readString($_GET, 'room_number');
if (!in_array($roomFilter, $roomNumbers, true)) {
    $roomFilter = '';
}

$paymentStats = Payment::getStats($connection);
$payments = Payment::getPayments($connection, [
    'search' => $search,
    'status' => $statusFilter,
    'payment_date' => $paymentDateFilter,
    'room_number' => $roomFilter,
]);

$pageTitle = 'Payment Management';
$pageSubtitle = 'Monitor student payments, manage outstanding balances, and maintain payment records.';
$activePage = 'payments';
$renderPageHeadingAction = static function () use ($students): void {
    ?>
    <button class="room-button room-button-primary" type="button" <?= $students !== [] ? 'data-payment-add-trigger' : 'disabled' ?>>
        <?= icon('add') ?><span>Record Walk-in Payment</span>
    </button>
    <?php
};

include __DIR__ . '/../partials/header.php';
?>

<div class="rooms-page payments-page">
    <?php if (is_array($flash)): ?>
        <div class="room-notice <?= $flash['type'] === 'success' ? 'success' : 'error' ?>" role="status">
            <?= htmlspecialchars($flash['message'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php foreach ($errors as $error): ?>
        <div class="room-notice error" role="alert">
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endforeach; ?>

    <?php if ($orphanPayments !== []): ?>
        <div class="room-notice error" role="alert">
            Payment records reference missing students and are view-only: <?php foreach ($orphanPayments as $index => $orphan): ?><?= $index > 0 ? ', ' : '' ?>#<?= (int) $orphan['payment_id'] ?><?php endforeach; ?>. Reconcile these records manually; they are excluded from valid-student statistics.
        </div>
    <?php endif; ?>

    <?php if ($students === []): ?>
        <div class="room-notice" role="status">No students available. Register students first.</div>
    <?php endif; ?>

    <section class="area-cards">
        <div class="cards payment-stats">
            <article class="card sky">
                <div class="card-icon"><?= icon('payments') ?></div>
                <div class="card-info"><p>Total Payments</p><h2><?= number_format((int) $paymentStats['total_payments']) ?></h2></div>
            </article>
            <article class="card lime">
                <div class="card-icon"><?= icon('check') ?></div>
                <div class="card-info"><p>Paid Payments</p><h2><?= number_format((int) $paymentStats['paid_payments']) ?></h2></div>
            </article>
            <article class="card lavender">
                <div class="card-icon"><?= icon('requests') ?></div>
                <div class="card-info"><p>Pending Payments</p><h2><?= number_format((int) $paymentStats['pending_payments']) ?></h2></div>
            </article>
            <article class="card overdue-card">
                <div class="card-icon"><?= icon('requests') ?></div>
                <div class="card-info"><p>Overdue Payments</p><h2><?= number_format((int) $paymentStats['overdue_payments']) ?></h2></div>
            </article>
            <article class="card lavender">
                <div class="card-icon"><?= icon('requests') ?></div>
                <div class="card-info"><p>Rejected Payments</p><h2><?= number_format((int) $paymentStats['rejected_payments']) ?></h2></div>
            </article>
            <article class="card mint">
                <div class="card-icon"><?= icon('payments') ?></div>
                <div class="card-info"><p>Total Collected</p><h2 class="payment-total-amount">₱<?= number_format((float) $paymentStats['total_collected'], 2) ?></h2></div>
            </article>
        </div>
    </section>

    <section class="panel room-list-panel">
        <div class="panel-head room-list-heading">
            <div>
                <h2>Monthly balances</h2>
                <p>Verified payments and remaining rent for the selected billing month.</p>
            </div>
            <form method="get" action="payments.php" class="room-filter-form monthly-balance-filter">
                <label class="room-field" for="summary-billing-month">
                    <span>Billing month</span>
                    <input id="summary-billing-month" name="summary_month" type="month" value="<?= htmlspecialchars($summaryMonthInput, ENT_QUOTES, 'UTF-8') ?>" required>
                </label>
                <button class="room-button room-button-secondary" type="submit">View Month</button>
            </form>
        </div>
        <div class="table-container">
            <table class="room-table">
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Room</th>
                        <th>Monthly Rent</th>
                        <th>Total Paid</th>
                        <th>Remaining Balance</th>
                        <th>Due Date</th>
                        <th>Payment Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($monthlySummaries === []): ?>
                        <tr><td class="empty" colspan="7">No student records are available.</td></tr>
                    <?php else: ?>
                        <?php foreach ($monthlySummaries as $summary): ?>
                            <?php
                            $monthlyStatusClass = $summary['payment_status'] === 'Fully Paid'
                                ? 'paid'
                                : ($summary['payment_status'] === 'Partially Paid'
                                    ? 'pending'
                                    : ($summary['is_overdue'] ? 'overdue' : ''));
                            ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($summary['student_name'], ENT_QUOTES, 'UTF-8') ?></strong><small class="payment-subtext">Student #<?= (int) $summary['student_id'] ?></small><small class="payment-subtext"><?= htmlspecialchars($summary['occupancy_type'] ?? 'Occupancy needs review', ENT_QUOTES, 'UTF-8') ?></small></td>
                                <td><?= htmlspecialchars($summary['room_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <?= $summary['monthly_rent'] === null ? '—' : '₱' . number_format((float) $summary['monthly_rent'], 2) ?>
                                    <?php if ($summary['is_prorated']): ?><small class="payment-subtext">Prorated first-month rent</small><?php endif; ?>
                                </td>
                                <td>₱<?= number_format((float) $summary['total_paid'], 2) ?></td>
                                <td><?= $summary['remaining_balance'] === null ? '—' : '₱' . number_format((float) $summary['remaining_balance'], 2) ?></td>
                                <td><?= $summary['billing_due_date'] === null ? '—' : (new DateTimeImmutable($summary['billing_due_date']))->format('M j, Y') ?></td>
                                <td><span class="payment-status <?= $monthlyStatusClass ?>"><?= htmlspecialchars($summary['payment_status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div class="room-notice payment-record-note">
        Record cash after receiving it in person. GCash submissions remain Pending until an administrator verifies the transfer. Use reconciliation to assign billing months to historical payments.
    </div>

    <dialog class="record-dialog" id="payment-add-dialog" data-open-on-load="false" aria-labelledby="payment-add-title">
        <section class="panel room-context-panel payment-dialog-panel">
            <div class="panel-head">
                <div>
                    <h2 id="payment-add-title">Record Walk-in Payment</h2>
                    <p>Cash is applied to the balance when recorded. Walk-in GCash stays Pending until verified.</p>
                </div>
                <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
            </div>
            <form method="post" action="payments.php" class="room-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="walkin">
                <input type="hidden" name="submission_token" value="<?= htmlspecialchars($submissionToken, ENT_QUOTES, 'UTF-8') ?>">
                <div class="room-form-grid payment-form-grid">
                    <label class="room-field" for="payment-student">
                        <span>Student</span>
                        <select id="payment-student" name="student_id" required>
                            <option value="">Select a student</option>
                            <?php foreach ($students as $student): ?>
                                <option
                                    value="<?= (int) $student['student_id'] ?>"
                                    <?= $student['monthly_rent'] === null ? 'disabled' : '' ?>>
                                    Student #<?= (int) $student['student_id'] ?> · <?= htmlspecialchars($student['student_name'], ENT_QUOTES, 'UTF-8') ?>
                                    <?= $student['room_number'] !== null ? ' · Room ' . htmlspecialchars($student['room_number'], ENT_QUOTES, 'UTF-8') : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="room-field" for="payment-reference-number" id="payment-reference-field" hidden>
                        <span>GCash Reference Number</span>
                        <input id="payment-reference-number" name="reference_number" type="text" minlength="6" maxlength="100" autocomplete="off">
                    </label>
                    <label class="room-field" for="payment-billing-month">
                        <span>Billing Month</span>
                        <input id="payment-billing-month" name="billing_month" type="month" value="<?= htmlspecialchars($currentBillingMonth, ENT_QUOTES, 'UTF-8') ?>" required>
                    </label>
                    <label class="room-field" for="payment-amount">
                        <span>Amount</span>
                        <input id="payment-amount" name="amount" type="number" inputmode="decimal" min="0.01" max="99999999.99" step="0.01" required>
                    </label>
                    <label class="room-field" for="payment-date">
                        <span>Payment Date</span>
                        <input id="payment-date" name="payment_date" type="date" data-relative-max="0" max="<?= htmlspecialchars($currentDate, ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($currentDate, ENT_QUOTES, 'UTF-8') ?>" required>
                    </label>
                    <label class="room-field" for="payment-method">
                        <span>Payment Method</span>
                        <select id="payment-method" name="payment_method" required>
                            <?php foreach (Payment::methods() as $method): ?>
                                <option value="<?= htmlspecialchars($method, ENT_QUOTES, 'UTF-8') ?>" <?= $method === 'Cash' ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($method, ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
                <p class="room-muted" id="payment-monthly-balance" aria-live="polite"></p>
                <label class="payment-confirm-check">
                    <input type="checkbox" name="confirm_received" value="yes" required>
                    <span>I confirm that I received this walk-in payment.</span>
                </label>
                <div class="room-form-actions">
                    <button class="room-button room-button-primary" type="submit" <?= $students === [] ? 'disabled' : '' ?>>
                        <?= icon('add') ?><span>Record Walk-in Payment</span>
                    </button>
                </div>
            </form>
        </section>
    </dialog>

    <?php if ($panelAction === 'view'): ?>
            <dialog class="record-dialog" data-open-on-load="true" aria-labelledby="payment-view-title">
                <section class="panel room-context-panel payment-dialog-panel">
                    <div class="panel-head">
                        <div>
                            <h2 id="payment-view-title">Payment #<?= (int) $selectedPayment['payment_id'] ?></h2>
                            <p>Recorded payment details from the existing payments table.</p>
                        </div>
                        <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                    </div>
                    <dl class="room-details-grid payment-details-grid">
                        <div><dt>Payment ID</dt><dd>#<?= (int) $selectedPayment['payment_id'] ?></dd></div>
                        <div><dt>Student</dt><dd><?= $selectedPayment['student_name'] === null ? 'Missing student #' . (int) $selectedPayment['student_id'] : htmlspecialchars($selectedPayment['student_name'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Contact Number</dt><dd><?= htmlspecialchars($selectedPayment['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Room</dt><dd><?= htmlspecialchars($selectedPayment['room_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Billing Month</dt><dd><?= $selectedPayment['billing_month'] === null ? 'Unassigned' : htmlspecialchars(substr($selectedPayment['billing_month'], 0, 7), ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <?php if ($selectedPayment['billing_month_reconciled_at'] !== null): ?>
                            <div><dt>Billing Month Reconciled</dt><dd><?= htmlspecialchars($selectedPayment['billing_month_reconciled_at'], ENT_QUOTES, 'UTF-8') ?><?= $selectedPayment['billing_month_reconciled_by_username'] ? ' by ' . htmlspecialchars($selectedPayment['billing_month_reconciled_by_username'], ENT_QUOTES, 'UTF-8') : '' ?></dd></div>
                        <?php endif; ?>
                        <div><dt><?= $selectedPayment['is_prorated'] ? 'Prorated First-Month Rent' : 'Monthly Rent' ?></dt><dd><?= $selectedPayment['monthly_rent'] === null ? '—' : '₱' . number_format((float) $selectedPayment['monthly_rent'], 2) ?></dd></div>
                        <div><dt>Amount</dt><dd>₱<?= number_format((float) $selectedPayment['amount'], 2) ?></dd></div>
                        <div><dt>Payment Date</dt><dd><?= htmlspecialchars($selectedPayment['payment_date'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Payment Method</dt><dd><?= htmlspecialchars($selectedPayment['payment_method'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Reference Number</dt><dd><?= htmlspecialchars($selectedPayment['reference_number'] ?? 'Not provided', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <?php if ($selectedPayment['has_receipt']): ?>
                            <div><dt>Proof of Payment</dt><dd><a class="room-button room-button-secondary" href="../students/payment_image.php?kind=receipt&amp;id=<?= (int) $selectedPayment['payment_id'] ?>" target="_blank" rel="noopener">View Receipt</a></dd></div>
                        <?php endif; ?>
                        <div><dt>Source</dt><dd><?= htmlspecialchars($selectedPayment['payment_source'] ?? 'Historical / unknown', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Submitted</dt><dd><?= htmlspecialchars($selectedPayment['submitted_at'] ?? 'Unknown (historical record)', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Status</dt><dd><span class="payment-status <?= strtolower(htmlspecialchars($selectedPayment['payment_status'], ENT_QUOTES, 'UTF-8')) ?>"><?= htmlspecialchars($selectedPayment['payment_status'], ENT_QUOTES, 'UTF-8') ?></span></dd></div>
                        <?php if ($selectedPayment['verified_at'] !== null): ?>
                            <div><dt>Verified</dt><dd><?= htmlspecialchars($selectedPayment['verified_at'], ENT_QUOTES, 'UTF-8') ?><?= $selectedPayment['verified_by_username'] === null ? '' : ' by ' . htmlspecialchars($selectedPayment['verified_by_username'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <?php endif; ?>
                        <?php if ($selectedPayment['rejected_at'] !== null): ?>
                            <div><dt>Rejected</dt><dd><?= htmlspecialchars($selectedPayment['rejected_at'], ENT_QUOTES, 'UTF-8') ?><?= $selectedPayment['rejected_by_username'] === null ? '' : ' by ' . htmlspecialchars($selectedPayment['rejected_by_username'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                            <div><dt>Rejection Reason</dt><dd><?= nl2br(htmlspecialchars($selectedPayment['rejection_reason'] ?? '', ENT_QUOTES, 'UTF-8')) ?></dd></div>
                        <?php endif; ?>
                    </dl>
                    <p class="room-muted">Historical payments without a billing month remain unassigned and are excluded from monthly balances.</p>
                </section>
            </dialog>
        <?php elseif ($panelAction === 'verify'): ?>
            <dialog class="record-dialog" data-open-on-load="true" aria-labelledby="payment-confirm-title">
                <section class="panel room-context-panel payment-dialog-panel payment-confirm-panel">
                    <div class="panel-head">
                        <div>
                            <h2 id="payment-confirm-title">Verify Submitted Payment</h2>
                            <p>Payment #<?= (int) $selectedPayment['payment_id'] ?> · <?= htmlspecialchars($selectedPayment['student_name'], ENT_QUOTES, 'UTF-8') ?> · ₱<?= number_format((float) $selectedPayment['amount'], 2) ?></p>
                        </div>
                        <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                    </div>
                    <p>Check the payment details against the actual transaction before approving.</p>
                    <?php if ($selectedPayment['has_receipt']): ?>
                        <p><a class="room-button room-button-secondary" href="../students/payment_image.php?kind=receipt&amp;id=<?= (int) $selectedPayment['payment_id'] ?>" target="_blank" rel="noopener">View Receipt</a></p>
                    <?php endif; ?>
                    <form method="post" action="payments.php" class="room-form">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="verify">
                        <input type="hidden" name="payment_id" value="<?= (int) $selectedPayment['payment_id'] ?>">
                        <label class="payment-confirm-check">
                            <input type="checkbox" name="confirm_verified" value="yes" required>
                            <span>I verified this submitted payment and confirm it was received.</span>
                        </label>
                        <div class="room-form-actions">
                            <button class="room-button room-button-primary" type="submit"><?= icon('check') ?><span>Verify and Mark Paid</span></button>
                            <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Go Back</button>
                        </div>
                    </form>
                </section>
            </dialog>
        <?php elseif ($panelAction === 'reject'): ?>
            <dialog class="record-dialog" data-open-on-load="true" aria-labelledby="payment-reject-title">
                <section class="panel room-context-panel payment-dialog-panel">
                    <div class="panel-head">
                        <div>
                            <h2 id="payment-reject-title">Reject Payment</h2>
                            <p>Payment #<?= (int) $selectedPayment['payment_id'] ?> · <?= htmlspecialchars($selectedPayment['student_name'], ENT_QUOTES, 'UTF-8') ?> · ₱<?= number_format((float) $selectedPayment['amount'], 2) ?></p>
                        </div>
                        <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                    </div>
                    <form method="post" action="payments.php" class="room-form">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="reject">
                        <input type="hidden" name="payment_id" value="<?= (int) $selectedPayment['payment_id'] ?>">
                        <label class="room-field" for="payment-rejection-reason">
                            <span>Rejection reason</span>
                            <textarea id="payment-rejection-reason" name="rejection_reason" maxlength="1000" required></textarea>
                        </label>
                        <div class="room-form-actions">
                            <button class="room-button room-button-primary" type="submit">Reject Payment</button>
                            <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Go Back</button>
                        </div>
                    </form>
                </section>
            </dialog>
    <?php endif; ?>

    <section class="panel room-list-panel">
        <div class="panel-head room-list-heading">
            <div>
                <h2>Payment Records</h2>
                <p><?= number_format(count($payments)) ?> payment(s) shown</p>
            </div>
        </div>

        <form method="get" action="payments.php" class="room-filter-form payment-filter-form">
            <label class="room-field room-search-field" for="payment-search">
                <span>Search student name or ID</span>
                <input id="payment-search" name="search" type="search" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" placeholder="Student name or ID">
            </label>
            <label class="room-field" for="payment-status-filter">
                <span>Status</span>
                <select id="payment-status-filter" name="status">
                    <option value="">All statuses</option>
                    <?php foreach (Payment::statuses() as $status): ?>
                        <option value="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="room-field" for="payment-date-filter">
                <span>Payment date</span>
                <input id="payment-date-filter" name="payment_date" type="date" value="<?= htmlspecialchars($paymentDateInput, ENT_QUOTES, 'UTF-8') ?>">
            </label>
            <label class="room-field" for="payment-room-filter">
                <span>Room</span>
                <select id="payment-room-filter" name="room_number">
                    <option value="">All rooms</option>
                    <?php foreach ($roomNumbers as $roomNumber): ?>
                        <option value="<?= htmlspecialchars($roomNumber, ENT_QUOTES, 'UTF-8') ?>" <?= $roomFilter === $roomNumber ? 'selected' : '' ?>>
                            Room <?= htmlspecialchars($roomNumber, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="room-button room-button-secondary" type="submit"><?= icon('search') ?><span>Filter</span></button>
            <?php if ($search !== '' || $statusFilter !== '' || $paymentDateInput !== '' || $roomFilter !== ''): ?>
                <a class="room-button room-button-secondary" href="payments.php">Clear Filters</a>
            <?php endif; ?>
        </form>

        <div class="table-container">
            <table class="room-table payment-table">
                <thead>
                    <tr>
                        <th>Payment ID</th>
                        <th>Student</th>
                        <th>Room</th>
                        <th>Billing Month</th>
                        <th>Amount</th>
                        <th>Payment Date</th>
                        <th>Method</th>
                        <th>Source</th>
                        <th>Submitted</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($payments === []): ?>
                        <tr><td class="empty" colspan="11">No payment records match your filters.</td></tr>
                    <?php else: ?>
                        <?php foreach ($payments as $payment): ?>
                            <?php
                            $rowActions = [
                                'view' => 'payments.php?action=view&id=' . (int) $payment['payment_id'],
                            ];
                            if ($payment['payment_status'] === 'Pending'
                                && $payment['submitted_at'] !== null
                                && $payment['payment_source'] !== null) {
                                $rowActions['verify'] = 'payments.php?action=verify&id=' . (int) $payment['payment_id'];
                                $rowActions['reject'] = 'payments.php?action=reject&id=' . (int) $payment['payment_id'];
                            }
                            ?>
                            <tr>
                                <td><strong>#<?= (int) $payment['payment_id'] ?></strong></td>
                                <td>
                                    <strong><?= $payment['student_name'] === null ? 'Missing student #' . (int) $payment['student_id'] : htmlspecialchars($payment['student_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <small class="payment-subtext">Student #<?= (int) $payment['student_id'] ?> · <?= htmlspecialchars($payment['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></small>
                                </td>
                                <td><?= htmlspecialchars($payment['room_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= $payment['billing_month'] === null ? 'Unassigned' : htmlspecialchars(substr($payment['billing_month'], 0, 7), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>₱<?= number_format((float) $payment['amount'], 2) ?></td>
                                <td><?= htmlspecialchars($payment['payment_date'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($payment['payment_method'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($payment['payment_source'] ?? 'Historical / unknown', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($payment['submitted_at'] ?? 'Unknown', ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <span class="payment-status <?= strtolower(htmlspecialchars($payment['payment_status'], ENT_QUOTES, 'UTF-8')) ?>"><?= htmlspecialchars($payment['payment_status'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php if ($payment['payment_status'] === 'Rejected' && $payment['rejection_reason'] !== null): ?>
                                        <small class="payment-subtext"><?= htmlspecialchars($payment['rejection_reason'], ENT_QUOTES, 'UTF-8') ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <button
                                        class="room-icon-button record-actions-trigger"
                                        type="button"
                                        aria-label="Actions for payment #<?= (int) $payment['payment_id'] ?>"
                                        aria-haspopup="menu"
                                        aria-expanded="false"
                                        aria-controls="record-action-menu"
                                        <?php foreach ($rowActions as $action => $url): ?>
                                            data-url-<?= htmlspecialchars($action, ENT_QUOTES, 'UTF-8') ?>="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>"
                                        <?php endforeach; ?>
                                        title="Actions">
                                        <?= icon('more', 16) ?>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="record-action-menu" id="record-action-menu" role="menu" aria-label="Payment actions" hidden>
            <a href="#" role="menuitem" data-record-action="view"><?= icon('view', 16) ?><span>View Details</span></a>
            <a href="#" role="menuitem" data-record-action="verify"><?= icon('check', 16) ?><span>Verify Payment</span></a>
            <a href="#" class="danger" role="menuitem" data-record-action="reject"><?= icon('reject', 16) ?><span>Reject Payment</span></a>
        </div>
    </section>

    <?php if ($unassignedPayments !== []): ?>
        <details class="panel room-list-panel admin-review-accordion payment-reconciliation-panel" data-review-table>
            <summary class="admin-review-summary">
                <span><strong>Legacy Payments Needing Review</strong><small>Reconcile historical billing months without changing payment amounts or statuses.</small></span>
                <span class="admin-review-count"><?= number_format(count($unassignedPayments)) ?> unresolved</span>
                <?php include __DIR__ . '/../partials/admin-review-toggle.php'; ?>
            </summary>
            <div class="admin-review-content">
                <div class="admin-review-controls payment-legacy-review-controls">
                    <label class="room-field">
                        <span>Search legacy payments</span>
                        <input type="search" data-review-search placeholder="Payment ID, student, date, method">
                    </label>
                    <div class="admin-review-pagination" aria-label="Legacy payment pagination">
                        <button class="room-button room-button-secondary" type="button" data-review-prev>Previous</button>
                        <span data-review-page>Page 1</span>
                        <button class="room-button room-button-secondary" type="button" data-review-next>Next</button>
                    </div>
                </div>
                <div class="table-container">
                    <table class="room-table admin-compact-table">
                        <thead><tr><th>Payment</th><th>Student record</th><th>Date / method</th><th>Source</th><th>Amount / status</th><th>Reconciliation</th></tr></thead>
                        <tbody>
                        <?php foreach ($unassignedPayments as $legacyPayment): ?>
                            <tr>
                                <td>#<?= (int) $legacyPayment['payment_id'] ?></td>
                                <td><?= htmlspecialchars($legacyPayment['student_name'] ?? ('Missing student #' . (int) $legacyPayment['student_id']), ENT_QUOTES, 'UTF-8') ?> · #<?= (int) $legacyPayment['student_id'] ?></td>
                                <td><?= htmlspecialchars($legacyPayment['payment_date'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($legacyPayment['payment_method'] ?? 'Unknown method', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($legacyPayment['payment_source'] ?? 'Historical / unknown', ENT_QUOTES, 'UTF-8') ?></td>
                                <td>₱<?= number_format((float) $legacyPayment['amount'], 2) ?> · <?= htmlspecialchars($legacyPayment['payment_status'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <?php if ($legacyPayment['student_name'] !== null && $legacyPayment['occupancy_type'] !== null && $legacyPayment['agreed_monthly_rent'] !== null): ?>
                                        <form method="post" class="payment-reconcile-form">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="reconcile-billing-month">
                                            <input type="hidden" name="payment_id" value="<?= (int) $legacyPayment['payment_id'] ?>">
                                            <label><span class="sr-only">Verified billing month for payment #<?= (int) $legacyPayment['payment_id'] ?></span><input type="month" name="billing_month" value="<?= htmlspecialchars($currentBillingMonth, ENT_QUOTES, 'UTF-8') ?>" required></label>
                                            <label class="payment-reconcile-confirm"><input type="checkbox" name="confirm_reconciliation" value="yes" required><span>Source confirms month</span></label>
                                            <button type="submit" class="room-button room-button-secondary">Assign month</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="payment-subtext">Needs student link and confirmed rental agreement before a bill can be associated.</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </details>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../partials/footer.php'; ?>
