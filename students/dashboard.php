<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../models/room.php';

$month = isset($_GET['billing_month']) && is_string($_GET['billing_month'])
    ? trim($_GET['billing_month'])
    : Payment::currentBillingMonth($connection);
if (Payment::normalizeBillingMonth($month) === null) {
    $month = Payment::currentBillingMonth($connection);
}

$summary = $portalStudent
    ? Payment::getMonthlySummary($connection, (int) $portalStudent['student_id'], $month)
    : null;
$assignmentState = $portalStudent
    ? Student::getCurrentRoomAssignmentState($connection, (int) $portalStudent['student_id'])
    : ['under_review' => false, 'approved_bookings' => [], 'conflicts' => []];
$currentApprovedBooking = null;
foreach ($assignmentState['approved_bookings'] as $approvedBooking) {
    if ((string) $approvedBooking['room_number'] === (string) ($portalStudent['room_number'] ?? '')) {
        $currentApprovedBooking = $approvedBooking;
        break;
    }
}

$portalRoom = null;
if ($portalStudent && $portalStudent['room_number']) {
    $roomQuery = $connection->prepare(
        'SELECT room_id, room_number, capacity FROM rooms WHERE room_number = :room_number'
    );
    $roomQuery->execute(['room_number' => $portalStudent['room_number']]);
    $portalRoom = $roomQuery->fetch() ?: null;
}
$roomUnderReview = $assignmentState['under_review'];

$checkinDate = $roomUnderReview
    ? null
    : ($portalStudent['move_in_date'] ?? ($currentApprovedBooking['check_in_date'] ?? ($currentApprovedBooking['booking_date'] ?? null)));
$checkoutDate = $roomUnderReview
    ? null
    : ($portalStudent['move_out_date'] ?? ($currentApprovedBooking['check_out_date'] ?? null));
$residencyStatus = $portalStudent['residency_status'] ?? null;
$occupancyType = $portalStudent['occupancy_type'] ?? null;
$paymentSummary = $summary ?? [
    'monthly_rent' => null,
    'total_paid' => '0.00',
    'remaining_balance' => null,
    'available_for_new_payment' => null,
    'payment_status' => 'Needs Agreement Review',
];
$rentConfirmed = $paymentSummary['monthly_rent'] !== null;
$canSubmitPayment = $rentConfirmed
    && !($paymentSummary['room_assignment_pending'] ?? false)
    && $paymentSummary['available_for_new_payment'] !== null
    && (float) $paymentSummary['available_for_new_payment'] > 0;
$paymentStatus = (string) $paymentSummary['payment_status'];
if ($paymentStatus === 'Needs Agreement Review') {
    $paymentStatus = 'Under review';
} elseif ($paymentStatus === 'No assigned room') {
    $paymentStatus = 'Not assigned';
}
$paymentStatusClass = strtolower(str_replace(' ', '-', $paymentStatus));

$name = (string) ($portalStudent['student_name'] ?? 'Student');
$firstName = preg_split('/\s+/', trim($name))[0] ?: 'Student';

render_student_header(
    'Student Dashboard',
    'Your room, residency, and current billing at a glance.',
    'student-dashboard',
    $portalMenu
);
?>
<div class="student-portal-content student-dashboard-content">
    <?php if (is_array($portalFlash)): ?>
        <div class="room-notice <?= $esc($portalFlash['type'] ?? 'success') ?>" role="status">
            <?= $esc($portalFlash['message'] ?? '') ?>
        </div>
    <?php endif; ?>

    <?php if (!$portalStudent): ?>
        <section class="panel student-empty-state">
            <div class="student-icon-bubble"><?= icon('accounts') ?></div>
            <h2>Student account needs review</h2>
            <p>This login is not linked to exactly one active student record. Contact the administrator to review the account link.</p>
        </section>
    <?php else: ?>
        <section class="student-welcome">
            <div>
                <span class="student-eyebrow">STUDENT PORTAL</span>
                <h2>Welcome back, <?= $esc($firstName) ?></h2>
                <p>Your current dormitory overview.</p>
            </div>
        </section>

        <?php if ($roomUnderReview): ?>
            <p class="student-assignment-note" role="status">Your room assignment is under review.</p>
        <?php endif; ?>

        <section class="cards student-summary-cards" aria-label="Student summary">
            <article class="card sky">
                <div class="card-icon"><?= icon('rooms') ?></div>
                <div class="card-info"><p>Assigned Room</p><h2><?= $esc($roomUnderReview ? 'Under review' : ($portalStudent['room_number'] ?? 'Not assigned')) ?></h2></div>
            </article>
            <article class="card mint">
                <div class="card-icon"><?= icon('payments') ?></div>
                <div class="card-info"><p>Monthly Rent</p><h2><?= $rentConfirmed ? $money($paymentSummary['monthly_rent']) : 'Not finalized' ?></h2></div>
            </article>
            <article class="card lavender">
                <div class="card-icon"><?= icon('payments') ?></div>
                <div class="card-info"><p>Remaining Balance</p><h2><?= $rentConfirmed ? $money($paymentSummary['remaining_balance']) : 'Not finalized' ?></h2></div>
            </article>
            <article class="card lime">
                <div class="card-icon"><?= icon('check') ?></div>
                <div class="card-info"><p>Residency Status</p><h2><?= $esc($residencyStatus ?? 'Under review') ?></h2></div>
            </article>
        </section>

        <section class="student-dashboard-grid">
            <article class="panel student-dashboard-panel">
                <div class="student-dashboard-panel-heading"><h2>Current Room</h2></div>
                <dl class="student-dashboard-details">
                    <div><dt>Room Number</dt><dd><?= $esc($roomUnderReview ? 'Under review' : ($portalStudent['room_number'] ?? 'Not assigned')) ?></dd></div>
                    <div><dt>Bed Capacity</dt><dd><?= $roomUnderReview ? 'Under review' : ($portalRoom ? (int) $portalRoom['capacity'] : 'Not assigned') ?></dd></div>
                    <div><dt>Occupancy Type</dt><dd><?= $esc($roomUnderReview ? 'Under review' : ($occupancyType ?? 'Not finalized')) ?></dd></div>
                    <div><dt>Check-in Date</dt><dd><?= $esc($roomUnderReview ? 'Under review' : $dateLabel($checkinDate)) ?></dd></div>
                    <div><dt>Expected Check-out Date</dt><dd><?= $esc($roomUnderReview ? 'Under review' : $dateLabel($checkoutDate)) ?></dd></div>
                    <div><dt>Residency Status</dt><dd><?= $esc($residencyStatus ?? 'Under review') ?></dd></div>
                </dl>
                <a class="room-button room-button-secondary student-dashboard-action" href="room.php">View Room</a>
            </article>

            <article class="panel student-dashboard-panel">
                <div class="student-dashboard-panel-heading"><h2>Monthly Payment Overview</h2></div>
                <form method="get" action="dashboard.php" class="student-month-picker">
                    <label class="room-field" for="dashboard-billing-month">
                        <span>Billing Month</span>
                        <input id="dashboard-billing-month" type="month" name="billing_month" value="<?= $esc($month) ?>" required>
                    </label>
                    <button class="room-button room-button-secondary" type="submit">View</button>
                </form>
                <dl class="student-dashboard-details student-payment-details">
                    <div><dt>Agreed Monthly Rent</dt><dd><?= $rentConfirmed ? $money($paymentSummary['monthly_rent']) : 'Not finalized' ?></dd></div>
                    <div><dt>Verified Payments</dt><dd><?= $money($paymentSummary['total_paid']) ?></dd></div>
                    <div><dt>Remaining Balance</dt><dd><?= $rentConfirmed ? $money($paymentSummary['remaining_balance']) : 'Not finalized' ?></dd></div>
                    <div><dt>Payment Status</dt><dd><span class="payment-status student-dashboard-payment-status <?= $esc($paymentStatusClass) ?>"><?= $esc($paymentStatus) ?></span></dd></div>
                </dl>
                <?php if ($canSubmitPayment): ?>
                <a class="room-button room-button-primary student-dashboard-action" href="payments.php?billing_month=<?= rawurlencode(substr($month, 0, 7)) ?>">Submit Payment</a>
                <?php else: ?>
                    <p class="student-payment-unavailable">
                        <?= $rentConfirmed ? 'No payable balance for this month.' : 'Payment submission is unavailable until your rental agreement is finalized.' ?>
                    </p>
                    <button class="room-button room-button-primary student-dashboard-action" type="button" disabled>Submit Payment</button>
                <?php endif; ?>
            </article>
        </section>
    <?php endif; ?>
</div>
<?php render_student_footer(); ?>
