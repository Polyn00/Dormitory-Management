<?php
require_once __DIR__ . '/_bootstrap.php';

$currentDate = Payment::currentDate($connection);
$currentMonth = substr($currentDate, 0, 7);
$readString = static fn(array $values, string $key): string => is_string($values[$key] ?? null) ? trim($values[$key]) : '';
$month = $readString($_GET, 'billing_month');
if (Payment::normalizeBillingMonth($month) === null) {
    $month = $currentMonth;
}
$method = ($_GET['method'] ?? '') === 'gcash' ? 'gcash' : 'cash';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedMonth = $readString($_POST, 'billing_month');
    $submittedToken = $readString($_POST, 'submission_token');
    $expectedToken = $_SESSION['student_payment_submission_token'] ?? '';
    if (!hash_equals($portalCsrf, $readString($_POST, 'csrf_token'))
        || $expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
        $_SESSION['student_portal_flash'] = ['type' => 'error', 'message' => 'This payment form has expired. Reload and review your balance before trying again.'];
    } else {
        unset($_SESSION['student_payment_submission_token']);
        try {
            Payment::createStudentSubmission($connection, $portalUserId, [
                'amount' => $readString($_POST, 'amount'),
                'payment_date' => $readString($_POST, 'payment_date'),
                'billing_month' => $selectedMonth,
                'payment_method' => $readString($_POST, 'payment_method'),
                'reference_number' => $readString($_POST, 'reference_number'),
            ], $_FILES['receipt'] ?? []);
            $_SESSION['student_portal_flash'] = ['type' => 'success', 'message' => 'GCash payment submitted. Your balance updates after administrator verification.'];
        } catch (DomainException $exception) {
            $_SESSION['student_portal_flash'] = ['type' => 'error', 'message' => $exception->getMessage()];
        } catch (PDOException $exception) {
            error_log('Student payment submission database error: ' . $exception->getMessage());
            $_SESSION['student_portal_flash'] = ['type' => 'error', 'message' => 'The payment could not be submitted. Please try again.'];
        }
    }
    $redirectMonth = Payment::normalizeBillingMonth($selectedMonth) !== null ? $selectedMonth : $month;
    header('Location: payments.php?billing_month=' . rawurlencode($redirectMonth) . '&method=gcash', true, 303);
    exit;
}

$studentId = (int) ($portalStudent['student_id'] ?? 0);
$billingIssue = Payment::getBillingEligibilityIssue($connection, $studentId, $month);
$summary = $studentId > 0 ? Payment::getMonthlySummary($connection, $studentId, $month) : null;
if ($billingIssue !== null && empty($summary['has_bill'])) $summary = null;
if (($_GET['action'] ?? '') === 'monthly_summary') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($billingIssue !== null) {
        http_response_code(403);
    }
    echo json_encode($billingIssue !== null ? ['error' => $billingIssue] : $summary, JSON_THROW_ON_ERROR);
    exit;
}

$_SESSION['student_payment_submission_token'] ??= bin2hex(random_bytes(32));
$paymentSubmissionToken = $_SESSION['student_payment_submission_token'];
$configuration = PaymentConfiguration::get($connection);
$gcashConfigured = PaymentConfiguration::hasGCash($configuration);
$payments = $portalStudent ? Payment::getStudentPaymentsForUser($connection, $portalUserId) : [];
$billingDueDate = $summary['billing_due_date'] ?? null;
$billingPeriodLabel = DateTimeImmutable::createFromFormat('!Y-m', $month)->format('F Y');
$availableAmount = (float) ($summary['available_for_new_payment'] ?? 0);
$balance = (float) ($summary['remaining_balance'] ?? 0);
$hasPending = $availableAmount < $balance;
$paymentStatus = $summary ? match (true) {
    $balance <= 0 => 'Paid',
    $hasPending => 'Pending',
    $summary['is_overdue'] => 'Overdue',
    (float) $summary['total_paid'] > 0 => 'Partially paid',
    default => 'Unpaid',
} : null;

$paymentMethods = [
    'cash' => ['Cash', 'Pay at the dormitory office', 'banknote'],
    'gcash' => ['GCash', 'Pay using your GCash wallet', 'smartphone'],
];
$gcashIssues = [];
if (!$gcashConfigured) {
    $gcashIssues[] = 'The official GCash account has not been configured. Contact the dormitory administrator.';
}
if ($billingIssue !== null) {
    $gcashIssues[] = $billingIssue;
} elseif ($availableAmount <= 0) {
    $gcashIssues[] = $balance > 0
        ? 'Payments awaiting verification cover this month’s outstanding balance.'
        : 'This month’s rent is paid.';
}
$canPayWithGCash = $gcashIssues === [];

render_student_header('My Payments', 'Review your rent, submit a GCash receipt, and track payments.', 'student-payments', $portalMenu);
?>
<div class="student-portal-content student-payments-page">
    <?php if ($portalFlash): ?><div class="room-notice <?= $esc($portalFlash['type']) ?>" role="status"><?= $esc($portalFlash['message']) ?></div><?php endif; ?>

    <section class="panel payment-section" aria-labelledby="monthly-balance">
        <div class="payment-section-heading payment-balance-heading">
            <h2 id="monthly-balance">Monthly Balance</h2>
            <form method="get" class="payment-month-picker">
                <input type="hidden" name="method" value="<?= $esc($method) ?>" data-payment-method-input>
                <label class="room-field"><span>Billing month</span><input type="month" name="billing_month" value="<?= $esc($month) ?>" required></label>
                <button class="room-button room-button-secondary" type="submit">View</button>
            </form>
        </div>

        <div class="payment-balance-grid">
            <div class="payment-balance-amount">
                <span>Outstanding balance</span>
                <strong><?= $summary ? $money($summary['remaining_balance']) : 'Unavailable' ?></strong>
                <span><?= $esc($billingPeriodLabel) ?></span>
            </div>
            <dl class="payment-balance-facts">
                <div><dt><?= !empty($summary['is_prorated']) ? 'Prorated first-month rent' : 'Monthly rent' ?></dt><dd><?= $summary ? $money($summary['monthly_rent']) : '—' ?></dd></div>
                <div><dt>Amount paid</dt><dd><?= $summary ? $money($summary['total_paid']) : '—' ?></dd></div>
                <div><dt>Payment due date</dt><dd><?= $billingDueDate ? $esc($dateLabel($billingDueDate)) : '—' ?></dd></div>
                <div><dt>Room number</dt><dd><?= $esc($summary['room_number'] ?? $portalStudent['room_number'] ?? '—') ?></dd></div>
                <div><dt>Occupancy arrangement</dt><dd><?= $esc($summary['occupancy_type'] ?? $portalStudent['occupancy_type'] ?? '—') ?></dd></div>
                <div><dt>Payment status</dt><dd><span class="payment-status <?= $esc(strtolower(str_replace(' ', '-', $paymentStatus ?? 'unpaid'))) ?>"><?= $esc($paymentStatus ?? 'Unavailable') ?></span></dd></div>
            </dl>
        </div>
        <?php if ($billingIssue !== null): ?>
            <p class="payment-context-note" role="status"><?= $esc($billingIssue) ?></p>
        <?php elseif ($hasPending): ?>
            <p class="payment-context-note"><?= $money($balance - $availableAmount) ?> awaiting verification. Approved payments reduce your outstanding balance.</p>
        <?php endif; ?>
    </section>

    <section class="panel payment-section" aria-labelledby="make-payment">
        <div class="payment-section-heading"><h2 id="make-payment">Make a Payment</h2></div>
        <nav class="payment-method-options" aria-label="Payment method">
            <?php foreach ($paymentMethods as $key => [$label, $description, $icon]): ?>
                <a class="payment-method-card" href="?billing_month=<?= $esc($month) ?>&amp;method=<?= $esc($key) ?>"
                   data-payment-method="<?= $esc($key) ?>" aria-controls="payment-panel-<?= $esc($key) ?>"
                   <?= $method === $key ? 'aria-current="true"' : '' ?>>
                    <span class="payment-method-icon"><?= icon($icon, 22) ?></span>
                    <span class="payment-method-copy"><strong><?= $esc($label) ?></strong><span><?= $esc($description) ?></span></span>
                    <span class="payment-method-indicator" aria-hidden="true"></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <section class="payment-detail-panel" id="payment-panel-cash" aria-labelledby="cash-instructions" <?= $method !== 'cash' ? 'hidden' : '' ?>>
            <h3 id="cash-instructions">Cash Payment Instructions</h3>
            <ol class="cash-payment-steps">
                <li><strong>Visit the dormitory office</strong><span>Pay your rent in person.</span></li>
                <li><strong>Pay the administrator</strong><span>The administrator receives and records your payment.</span></li>
                <li><strong>Check My Payments</strong><span>Your balance and Payment History update once the payment is recorded.</span></li>
            </ol>
            <?php if ($configuration['cash_instructions'] !== ''): ?>
                <p class="payment-context-note"><?= nl2br($esc($configuration['cash_instructions'])) ?></p>
            <?php endif; ?>
            <?php if ($summary && $hasPending): ?>
                <p class="payment-context-note">Confirm the amount still available to pay with the administrator before paying in cash.</p>
            <?php endif; ?>
        </section>

        <section class="payment-detail-panel" id="payment-panel-gcash" aria-labelledby="gcash-details" <?= $method !== 'gcash' ? 'hidden' : '' ?>>
            <h3 id="gcash-details">GCash Payment Details</h3>
            <?php if ($gcashIssues): ?>
                <div class="payment-context-note payment-gcash-availability" role="status" id="gcash-availability">
                    <?php foreach ($gcashIssues as $issue): ?><p><?= $esc($issue) ?></p><?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="gcash-transfer-details">
                <div>
                    <dl class="gcash-account-details">
                        <div><dt>Official GCash account name</dt><dd><?= $gcashConfigured ? $esc($configuration['gcash_account_name']) : 'Not configured' ?></dd></div>
                        <div><dt>Official GCash account number</dt><dd>
                            <span data-gcash-number><?= $gcashConfigured ? $esc($configuration['gcash_account_number']) : 'Not configured' ?></span>
                            <button class="room-button room-button-secondary payment-copy-button" type="button" data-gcash-copy <?= !$canPayWithGCash ? 'disabled' : '' ?>><?= icon('copy', 15) ?> Copy number</button>
                        </dd></div>
                    </dl>
                    <span class="payment-copy-status" data-copy-status role="status"></span>
                    <?php if ($canPayWithGCash): ?>
                        <p class="payment-transfer-instructions">Transfer up to <strong><?= $money($availableAmount) ?></strong> to the official account using your GCash wallet. Enter the transaction details and upload the receipt below.</p>
                    <?php endif; ?>
                    <?php if ($gcashConfigured && $configuration['gcash_instructions'] !== ''): ?><p class="payment-transfer-instructions"><?= nl2br($esc($configuration['gcash_instructions'])) ?></p><?php endif; ?>
                </div>
                <?php if ($gcashConfigured && $configuration['has_qr']): ?>
                    <figure class="payment-qr">
                        <button type="button" class="payment-qr-open" data-dialog-trigger="gcash-qr-dialog" aria-haspopup="dialog">
                            <img src="payment_image.php?kind=qr" alt=""><span>Enlarge QR</span>
                        </button>
                    </figure>
                    <dialog class="record-dialog payment-qr-dialog" id="gcash-qr-dialog" aria-labelledby="gcash-qr-title">
                        <section class="panel room-context-panel">
                            <div class="panel-head">
                                <h2 id="gcash-qr-title">Official GCash QR code</h2>
                                <button type="button" class="room-button room-button-secondary" data-record-dialog-close>Close</button>
                            </div>
                            <img loading="lazy" src="payment_image.php?kind=qr" alt="Official dormitory GCash QR code">
                        </section>
                    </dialog>
                <?php endif; ?>
            </div>
            <form method="post" action="payments.php" enctype="multipart/form-data" class="payment-gcash-form" data-gcash-form <?= $gcashIssues ? 'aria-describedby="gcash-availability"' : '' ?>>
                <input type="hidden" name="csrf_token" value="<?= $esc($portalCsrf) ?>">
                <input type="hidden" name="submission_token" value="<?= $esc($paymentSubmissionToken) ?>">
                <input type="hidden" name="payment_method" value="GCash">
                <fieldset class="payment-form-fields" <?= !$canPayWithGCash ? 'disabled' : '' ?>>
                    <legend>Submit your transfer</legend>
                    <div class="gcash-input-grid">
                        <label class="room-field"><span>Billing month</span><input type="month" name="billing_month" value="<?= $esc($month) ?>" readonly required></label>
                        <label class="room-field"><span>Payment amount (₱)</span><input type="number" name="amount" inputmode="decimal" min="0.01" max="<?= $esc($summary['available_for_new_payment'] ?? '0') ?>" step="0.01" placeholder="0.00" required></label>
                        <label class="room-field"><span>GCash reference number</span><input name="reference_number" maxlength="100" minlength="6" pattern="[A-Za-z0-9\-]{6,100}" autocomplete="off" placeholder="Enter the transaction reference" required></label>
                        <label class="room-field"><span>Payment date</span><input type="date" name="payment_date" data-relative-max="0" max="<?= $esc($currentDate) ?>" value="<?= $esc($currentDate) ?>" required></label>
                    </div>
                    <div class="payment-upload">
                        <input id="payment-receipt" type="file" name="receipt" accept="image/jpeg,image/png,image/webp" data-max-bytes="<?= StudentProfileImage::MAX_BYTES ?>" aria-describedby="receipt-help receipt-feedback" required>
                        <label class="payment-upload-label" for="payment-receipt">
                            <span class="payment-method-icon"><?= icon('upload', 21) ?></span>
                            <span><strong>Upload proof of payment</strong><span id="receipt-help">JPG, PNG or WebP · Up to 2 MB</span></span>
                        </label>
                        <div class="payment-receipt-preview" data-receipt-preview hidden>
                            <img alt="Receipt preview" data-receipt-image>
                            <span data-receipt-name></span>
                            <button type="button" class="room-button room-button-secondary" data-receipt-remove>Remove receipt</button>
                        </div>
                        <p class="payment-receipt-feedback" id="receipt-feedback" role="status"></p>
                    </div>
                </fieldset>
                <div class="payment-submit-row">
                    <button class="room-button room-button-primary" type="submit" <?= !$canPayWithGCash ? 'disabled' : '' ?>>Submit Payment</button>
                    <p>Admin verifies the transfer before it reduces your balance.</p>
                </div>
            </form>
        </section>
    </section>

    <section class="panel payment-section payment-history" aria-labelledby="payment-history">
        <div class="payment-section-heading"><h2 id="payment-history">Payment History</h2><span class="payment-history-count"><?= count($payments) ?> <?= count($payments) === 1 ? 'record' : 'records' ?></span></div>
        <div class="table-container"><table class="room-table student-history-table">
            <thead><tr><th>Payment ID</th><th>Billing month</th><th>Payment date</th><th>Payment method</th><th>Amount</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
                <?php if (!$payments): ?><tr><td class="empty" colspan="7">No payment records are available.</td></tr>
                <?php else: foreach ($payments as $payment): ?>
                <tr id="payment-<?= (int) $payment['payment_id'] ?>" class="notification-record-target">
                    <td>#<?= (int) $payment['payment_id'] ?></td>
                    <td><?= $payment['billing_month'] ? $esc(substr($payment['billing_month'], 0, 7)) : 'Unassigned · administrator review' ?></td>
                    <td><?= $esc($dateLabel($payment['payment_date'])) ?></td>
                    <td><?= $esc($payment['payment_method'] ?? 'Not recorded') ?></td>
                    <td><?= $money($payment['amount']) ?></td>
                    <td><span class="payment-status <?= $esc(strtolower((string) $payment['payment_status'])) ?>"><?= $esc($payment['payment_status'] ?? 'Unknown') ?></span></td>
                    <?php
                    $details = [
                        'id' => (int) $payment['payment_id'],
                        'month' => $payment['billing_month'] ? substr($payment['billing_month'], 0, 7) : 'Unassigned · administrator review',
                        'date' => $dateLabel($payment['payment_date']),
                        'method' => $payment['payment_method'] ?? 'Not recorded',
                        'reference' => $payment['reference_number'] ?? 'Not provided',
                        'amount' => $money($payment['amount']),
                        'status' => $payment['payment_status'] ?? 'Unknown',
                        'reason' => $payment['rejection_reason'] ?? 'None',
                        'source' => $payment['payment_source'] ?? 'Historical / unknown',
                        'receipt' => (bool) $payment['has_receipt'],
                    ];
                    ?>
                    <td><button type="button" class="room-button room-button-secondary payment-history-action" data-payment-details="<?= $esc(json_encode($details, JSON_INVALID_UTF8_SUBSTITUTE)) ?>">View Details</button></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table></div>
    </section>

    <dialog class="record-dialog student-portal-dialog" id="student-payment-details-dialog" data-open-on-load="false" aria-labelledby="payment-details-title">
        <section class="student-dialog-form">
            <header class="student-dialog-header"><div><h2 id="payment-details-title">Payment Details</h2><p>Recorded submission information.</p></div><button type="button" class="student-dialog-close" data-record-dialog-close aria-label="Close">×</button></header>
            <div class="student-dialog-body"><dl class="room-details-grid"><div><dt>Payment ID</dt><dd id="payment-detail-id"></dd></div><div><dt>Billing month</dt><dd id="payment-detail-month"></dd></div><div><dt>Payment date</dt><dd id="payment-detail-date"></dd></div><div><dt>Method</dt><dd id="payment-detail-method"></dd></div><div><dt>Reference number</dt><dd id="payment-detail-reference"></dd></div><div><dt>Amount</dt><dd id="payment-detail-amount"></dd></div><div><dt>Status</dt><dd id="payment-detail-status"></dd></div><div><dt>Source</dt><dd id="payment-detail-source"></dd></div><div class="student-span-two"><dt>Administrator note</dt><dd id="payment-detail-reason"></dd></div></dl></div>
            <footer class="student-dialog-footer">
                <a class="room-button room-button-secondary" data-payment-receipt target="_blank" rel="noopener" hidden>View Receipt</a>
                <button type="button" class="room-button room-button-secondary" data-record-dialog-close>Close</button>
            </footer>
        </section>
    </dialog>

</div>
<script type="module" src="payments.js?v=<?= filemtime(__DIR__ . '/payments.js') ?>"></script>
<?php render_student_footer(); ?>
