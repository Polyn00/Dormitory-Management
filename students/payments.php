<?php
require_once __DIR__ . '/_bootstrap.php';

$month = isset($_GET['billing_month']) && is_string($_GET['billing_month'])
    ? trim($_GET['billing_month'])
    : Payment::currentBillingMonth($connection);
if (Payment::normalizeBillingMonth($month) === null) $month = Payment::currentBillingMonth($connection);
$currentDate = Payment::currentDate($connection);
$hasActualMoveIn = $portalStudent !== null
    && is_string($portalStudent['move_in_date'] ?? null)
    && $portalStudent['move_in_date'] <= $currentDate;
$portalCanBill = $portalIsActiveResident && $hasActualMoveIn;

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'monthly_summary') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!$portalStudent || Payment::normalizeBillingMonth($month) === null) {
        http_response_code(400);
        echo json_encode(['error' => 'A valid student and billing month are required.']);
        exit;
    }
    if (!$portalCanBill) {
        http_response_code(403);
        echo json_encode(['error' => 'Monthly payments are available after the actual move-in date and rental agreement are confirmed.']);
        exit;
    }
    echo json_encode(Payment::getMonthlySummary($connection, (int) $portalStudent['student_id'], $month), JSON_THROW_ON_ERROR);
    exit;
}

$flash = $portalFlash;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
    $postedSubmission = is_string($_POST['submission_token'] ?? null) ? $_POST['submission_token'] : '';
    $expectedSubmission = $_SESSION['student_payment_submission_token'] ?? '';
    unset($_SESSION['student_payment_submission_token']);
    $selectedMonth = is_string($_POST['billing_month'] ?? null) ? trim($_POST['billing_month']) : '';

    if (!hash_equals($portalCsrf, $token) || !is_string($expectedSubmission) || $expectedSubmission === ''
        || !hash_equals($expectedSubmission, $postedSubmission) || !$portalStudent) {
        $flash = ['type' => 'error', 'message' => 'This payment form has expired or could not be verified. Reload and review your balance before trying again.'];
    } else {
        $paymentDate = is_string($_POST['payment_date'] ?? null) ? trim($_POST['payment_date']) : '';
        $amount = is_string($_POST['amount'] ?? null) ? trim($_POST['amount']) : '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $paymentDate);
        $dateErrors = DateTimeImmutable::getLastErrors();
        if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount) || (float) $amount <= 0) {
            $flash = ['type' => 'error', 'message' => 'Enter a valid payment amount.'];
        } elseif (!$date || ($dateErrors !== false && ($dateErrors['warning_count'] || $dateErrors['error_count']))
            || $date->format('Y-m-d') !== $paymentDate || $paymentDate > Payment::currentDate($connection)) {
            $flash = ['type' => 'error', 'message' => 'Enter a valid payment date no later than today.'];
        } else {
            try {
                Payment::createStudentSubmission($connection, $portalUserId, [
                    'amount' => number_format((float) $amount, 2, '.', ''),
                    'payment_date' => $paymentDate,
                    'billing_month' => $selectedMonth,
                    'payment_method' => is_string($_POST['payment_method'] ?? null) ? $_POST['payment_method'] : '',
                    'reference_number' => is_string($_POST['reference_number'] ?? null) ? trim($_POST['reference_number']) : '',
                ]);
                $flash = ['type' => 'success', 'message' => 'Payment submitted for administrator verification. It will not reduce your balance until approved.'];
            } catch (DomainException $exception) {
                $flash = ['type' => 'error', 'message' => $exception->getMessage()];
            } catch (PDOException $exception) {
                error_log('Student payment submission database error: ' . $exception->getMessage());
                $flash = ['type' => 'error', 'message' => 'The payment could not be submitted due to a database error.'];
            }
        }
    }
    $_SESSION['student_portal_flash'] = $flash;
    $redirectMonth = Payment::normalizeBillingMonth($selectedMonth) !== null ? substr($selectedMonth, 0, 7) : $month;
    header('Location: payments.php?billing_month=' . rawurlencode($redirectMonth)
        . ($flash['type'] === 'error' ? '&show_form=1' : ''), true, 303);
    exit;
}

$paymentSubmissionToken = $_SESSION['student_payment_submission_token'] ?? '';
if (!is_string($paymentSubmissionToken) || $paymentSubmissionToken === '') {
    $paymentSubmissionToken = bin2hex(random_bytes(32));
    $_SESSION['student_payment_submission_token'] = $paymentSubmissionToken;
}
$summary = $portalStudent && $portalCanBill
    ? Payment::getMonthlySummary($connection, (int) $portalStudent['student_id'], $month)
    : null;
$payments = $portalStudent ? Payment::getStudentPaymentsForUser($connection, $portalUserId) : [];
$sum = $summary ?? [];
$billingDueDate = $portalCanBill
    ? Payment::getBillingDueDate($connection, (int) $portalStudent['student_id'], $month)
    : null;
$billingMonthDate = DateTimeImmutable::createFromFormat(
    '!Y-m-d',
    Payment::normalizeBillingMonth($month) ?? Payment::normalizeBillingMonth(Payment::currentBillingMonth($connection)),
    new DateTimeZone('Asia/Manila')
);
$billingPeriodLabel = $billingMonthDate ? $billingMonthDate->format('F Y') : $month;
$assignmentPending = (bool) ($sum['room_assignment_pending'] ?? false);
$notBilledPeriod = ($sum['payment_status'] ?? null) === 'Not billed';
$rentDisplay = $notBilledPeriod ? 'Not billed' : $money($sum['monthly_rent'] ?? null);
$balanceDisplay = $notBilledPeriod ? 'Not billed' : $money($sum['remaining_balance'] ?? null);
$rentConfirmed = ($sum['monthly_rent'] ?? null) !== null;
$canSubmitPayment = $portalCanBill && $rentConfirmed && !$assignmentPending
    && $billingDueDate !== null
    && ($sum['available_for_new_payment'] ?? null) !== null
    && (float) $sum['available_for_new_payment'] > 0;
$paymentStatus = (string) ($sum['payment_status'] ?? 'Rental pending');
if ($assignmentPending) $paymentStatus = 'Room under review';
elseif ($paymentStatus === 'Needs Agreement Review') $paymentStatus = 'Rental pending';
elseif ($paymentStatus === 'No assigned room') $paymentStatus = 'Not assigned';
$paymentStatusClass = strtolower(str_replace(' ', '-', $paymentStatus));

render_student_header('My Payments', 'Review your monthly balance and payment history.', 'student-payments', $portalMenu);
?>
<div class="student-portal-content student-payments-page">
    <?php if ($flash): ?><div class="room-notice <?= $esc($flash['type']) ?>" role="status"><?= $esc($flash['message']) ?></div><?php endif; ?>
    <?php if (!$portalStudent): ?>
        <section class="panel"><p>Your payment information is unavailable until your student account link is reviewed.</p></section>
    <?php else: ?>
        <?php if (!$portalCanBill): ?>
            <section class="panel" role="status">
                <h2>Monthly balance: Not applicable</h2>
                <p>Monthly rental payments become available after identity verification, a confirmed room and rental agreement, and an actual move-in date. Your existing payment history remains available below.</p>
            </section>
        <?php else: ?>
        <section class="cards student-summary-cards student-payment-stats" aria-label="Payment summary">
            <article class="card mint"><div class="card-icon"><?= icon('payments') ?></div><div class="card-info"><p>Your Monthly Rent</p><h2><?= $esc($rentDisplay) ?></h2></div></article>
            <article class="card sky"><div class="card-icon"><?= icon('check') ?></div><div class="card-info"><p>Verified Payments</p><h2><?= $money($sum['total_paid'] ?? '0') ?></h2></div></article>
            <article class="card lavender"><div class="card-icon"><?= icon('payments') ?></div><div class="card-info"><p>Remaining Balance</p><h2><?= $esc($balanceDisplay) ?></h2></div></article>
            <article class="card lime"><div class="card-icon"><?= icon('requests') ?></div><div class="card-info"><p>Pending Payments</p><h2><?= count(array_filter($payments, static fn(array $payment): bool => $payment['payment_status'] === 'Pending')) ?></h2></div></article>
        </section>

        <section class="panel student-information-panel">
            <div class="panel-head">
                <div><h2>Monthly Balance</h2><p>Only payments verified as Paid reduce the official balance.</p></div>
                <form method="get" class="student-month-picker"><label class="room-field"><span>Billing month</span><input type="month" name="billing_month" value="<?= $esc($month) ?>"></label><button class="room-button room-button-secondary" type="submit">View</button></form>
            </div>
            <dl class="room-details-grid">
                <div><dt>Billing period</dt><dd><?= $esc($billingPeriodLabel) ?></dd></div>
                <div><dt>Occupancy type</dt><dd><?= $esc($assignmentPending ? 'Pending confirmation' : ($sum['occupancy_type'] ?? 'Pending confirmation')) ?></dd></div>
                <div><dt>Full room rate</dt><dd><?= $money($sum['room_monthly_rent'] ?? null) ?></dd></div>
                <div><dt>Your monthly rental rate</dt><dd><?= $esc($rentDisplay) ?></dd></div>
                <div><dt>Total amount due</dt><dd><?= $esc($rentDisplay) ?></dd></div>
                <div><dt>Amount paid</dt><dd><?= $money($sum['total_paid'] ?? '0') ?></dd></div>
                <div><dt>Remaining balance</dt><dd><?= $esc($balanceDisplay) ?></dd></div>
                <div><dt>Payment due date</dt><dd><?= $esc($billingDueDate ? $dateLabel($billingDueDate) : 'Not available for this billing period') ?></dd></div>
                <div><dt>Payment status</dt><dd><span class="payment-status student-dashboard-payment-status <?= $esc($paymentStatusClass) ?>"><?= $esc($paymentStatus) ?></span></dd></div>
            </dl>
            <?php if ($notBilledPeriod): ?>
                <aside class="student-assignment-note payment-pending-note" role="status"><strong>No rent is billed for this period</strong><p>A billing period before your confirmed move-in date is not charged.</p></aside>
            <?php elseif (!$rentConfirmed || $assignmentPending): ?>
                <aside class="student-assignment-note payment-pending-note" role="status"><strong>Rental Agreement Pending</strong><p>Payment submission will be available once your rental agreement is confirmed.</p></aside>
            <?php endif; ?>
            <div class="student-form-actions"><button class="room-button room-button-primary" type="button" data-payment-add-trigger <?= !$canSubmitPayment ? 'disabled' : '' ?>>Submit Payment</button></div>
        </section>

        <section class="panel student-payment-instructions" aria-labelledby="payment-instructions-title">
            <div class="panel-head"><div><h2 id="payment-instructions-title">Payment Instructions</h2></div></div>
            <div class="student-payment-instruction-grid">
                <article class="student-payment-instruction">
                    <div class="student-payment-instruction-icon"><?= icon('payments') ?></div>
                    <div><h3>Cash Payment</h3><p>Pay directly to the dormitory administrator and keep your receipt for verification.</p></div>
                </article>
                <article class="student-payment-instruction">
                    <div class="student-payment-instruction-icon"><?= icon('check') ?></div>
                    <div><h3>GCash Payment</h3><p>Request the official GCash details from the administrator and provide your transaction receipt.</p></div>
                </article>
            </div>
            <p class="student-payment-instruction-footer">All payments are subject to administrator verification.</p>
        </section>
        <?php endif; ?>

        <section class="panel room-list-panel">
            <div class="panel-head"><div><h2>Payment History</h2><p><?= count($payments) ?> payment record(s)</p></div></div>
            <div class="table-container"><table class="room-table student-history-table">
                <thead><tr><th>Payment ID</th><th>Billing month</th><th>Payment date</th><th>Method</th><th>Amount</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                    <?php if (!$payments): ?><tr><td class="empty" colspan="7">No payment records are available.</td></tr>
                    <?php else: foreach ($payments as $payment): ?>
                    <tr>
                        <td>#<?= (int) $payment['payment_id'] ?></td>
                        <td><?= $payment['billing_month'] ? $esc(substr($payment['billing_month'], 0, 7)) : 'Unassigned · administrator review' ?></td>
                        <td><?= $esc($dateLabel($payment['payment_date'])) ?></td>
                        <td><?= $esc($payment['payment_method'] ?? 'Not recorded') ?><?= $payment['reference_number'] ? ' · Ref ' . $esc($payment['reference_number']) : '' ?></td>
                        <td><?= $money($payment['amount']) ?></td>
                        <td><span class="payment-status <?= strtolower($payment['payment_status']) ?>"><?= $esc($payment['payment_status']) ?></span></td>
                        <td><button type="button" class="room-button room-button-secondary student-payment-details-trigger" data-payment-details="<?= $esc(json_encode(['id' => (int) $payment['payment_id'], 'month' => $payment['billing_month'] ? substr($payment['billing_month'], 0, 7) : 'Unassigned · administrator review', 'date' => $dateLabel($payment['payment_date']), 'method' => $payment['payment_method'] ?? 'Not recorded', 'reference' => $payment['reference_number'] ?? 'Not provided', 'amount' => $money($payment['amount']), 'status' => $payment['payment_status'], 'reason' => $payment['rejection_reason'] ?? 'None', 'source' => $payment['payment_source'] ?? 'Historical / unknown'], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>">View Details</button></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table></div>
        </section>

        <dialog class="record-dialog student-portal-dialog" id="student-payment-details-dialog" data-open-on-load="false" aria-labelledby="payment-details-title">
            <section class="student-dialog-form">
                <header class="student-dialog-header"><div><h2 id="payment-details-title">Payment Details</h2><p>Recorded submission information.</p></div><button type="button" class="student-dialog-close" data-record-dialog-close aria-label="Close">×</button></header>
                <div class="student-dialog-body"><dl class="room-details-grid"><div><dt>Payment ID</dt><dd id="payment-detail-id"></dd></div><div><dt>Billing month</dt><dd id="payment-detail-month"></dd></div><div><dt>Payment date</dt><dd id="payment-detail-date"></dd></div><div><dt>Method</dt><dd id="payment-detail-method"></dd></div><div><dt>Reference number</dt><dd id="payment-detail-reference"></dd></div><div><dt>Amount</dt><dd id="payment-detail-amount"></dd></div><div><dt>Status</dt><dd id="payment-detail-status"></dd></div><div><dt>Source</dt><dd id="payment-detail-source"></dd></div><div class="student-span-two"><dt>Administrator note</dt><dd id="payment-detail-reason"></dd></div></dl></div>
                <footer class="student-dialog-footer"><button type="button" class="room-button room-button-secondary" data-record-dialog-close>Close</button></footer>
            </section>
        </dialog>

        <dialog class="record-dialog student-portal-dialog" id="payment-add-dialog" data-open-on-load="false" aria-labelledby="student-payment-title">
            <form method="post" action="payments.php" id="student-payment-form" class="student-dialog-form">
                <header class="student-dialog-header"><div><h2 id="student-payment-title">Submit Payment</h2><p>Payment details are sent to the administrator for review.</p></div><button type="button" class="student-dialog-close" data-record-dialog-close aria-label="Close">×</button></header>
                <div class="student-dialog-body">
                    <input type="hidden" name="csrf_token" value="<?= $esc($portalCsrf) ?>"><input type="hidden" name="submission_token" value="<?= $esc($paymentSubmissionToken) ?>">
                    <div class="student-form-grid">
                        <label class="room-field"><span>Billing month</span><input id="student-payment-billing-month" name="billing_month" type="month" value="<?= $esc(substr($month, 0, 7)) ?>" required></label>
                        <label class="room-field"><span>Monthly rent</span><input id="student-payment-monthly-rent" readonly value="<?= $money($sum['monthly_rent'] ?? null) ?>"></label>
                        <label class="room-field"><span>Remaining balance</span><input id="student-payment-balance" readonly value="<?= $money($sum['remaining_balance'] ?? null) ?>"></label>
                        <label class="room-field"><span>Amount paid</span><input type="number" name="amount" min="0.01" max="<?= $esc($sum['available_for_new_payment'] ?? '0') ?>" step="0.01" required></label>
                        <label class="room-field"><span>Payment date</span><input type="date" name="payment_date" max="<?= $esc(Payment::currentDate($connection)) ?>" value="<?= $esc(Payment::currentDate($connection)) ?>" required></label>
                        <label class="room-field"><span>Payment method</span><select id="student-payment-method" name="payment_method" required><option>Cash</option><option>GCash</option></select></label>
                        <label class="room-field student-span-two" id="gcash-reference-field" hidden><span>GCash reference number</span><input name="reference_number" maxlength="100" minlength="6"></label>
                    </div>
                    <p class="room-muted">Only verified payments reduce your official balance.</p>
                </div>
                <footer class="student-dialog-footer"><button type="button" class="room-button room-button-secondary" data-record-dialog-close>Cancel</button><button class="room-button room-button-primary" type="submit" <?= !$canSubmitPayment ? 'disabled' : '' ?>>Submit Payment</button></footer>
            </form>
        </dialog>
    <?php endif; ?>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const addDialog = document.getElementById('payment-add-dialog');
    const method = document.getElementById('student-payment-method');
    const referenceField = document.getElementById('gcash-reference-field');
    const detailDialog = document.getElementById('student-payment-details-dialog');
    const canSubmitInitial = <?= $canSubmitPayment ? 'true' : 'false' ?>;
    if (method && referenceField) method.addEventListener('change', () => {
        referenceField.hidden = method.value !== 'GCash';
        referenceField.querySelector('input').required = method.value === 'GCash';
    });
    if (new URLSearchParams(location.search).get('show_form') === '1' && addDialog && canSubmitInitial) addDialog.showModal();
    document.querySelectorAll('[data-payment-details]').forEach((button) => button.addEventListener('click', () => {
        const details = JSON.parse(button.dataset.paymentDetails);
        for (const [key, value] of Object.entries(details)) {
            const node = document.getElementById('payment-detail-' + key);
            if (node) node.textContent = value;
        }
        if (detailDialog && !detailDialog.open) detailDialog.showModal();
    }));
    const monthInput = document.getElementById('student-payment-billing-month');
    if (monthInput) monthInput.addEventListener('change', async () => {
        const url = new URL(location.href); url.search = '';
        url.searchParams.set('action', 'monthly_summary'); url.searchParams.set('billing_month', monthInput.value);
        try {
            const response = await fetch(url, {headers: {Accept: 'application/json'}, cache: 'no-store'});
            const summary = await response.json();
            if (!response.ok) throw new Error('Unable to load the balance.');
            const currency = (value) => value === null ? 'Pending' : '₱' + Number(value).toFixed(2);
            document.getElementById('student-payment-monthly-rent').value = currency(summary.monthly_rent);
            document.getElementById('student-payment-balance').value = currency(summary.remaining_balance);
            const amount = document.querySelector('#student-payment-form input[name="amount"]');
            amount.max = summary.available_for_new_payment || '0';
            const enabled = summary.monthly_rent !== null && !summary.room_assignment_pending && Number(summary.available_for_new_payment) > 0;
            document.querySelectorAll('[data-payment-add-trigger], #student-payment-form button[type="submit"]').forEach((button) => { button.disabled = !enabled; });
        } catch {
            document.getElementById('student-payment-monthly-rent').value = 'Unavailable';
            document.querySelectorAll('[data-payment-add-trigger], #student-payment-form button[type="submit"]').forEach((button) => { button.disabled = true; });
        }
    });
});
</script>
<?php render_student_footer(); ?>
