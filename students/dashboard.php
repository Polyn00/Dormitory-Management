<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../models/room.php';

$month = isset($_GET['billing_month']) && is_string($_GET['billing_month'])
    ? trim($_GET['billing_month'])
    : Payment::currentBillingMonth($connection);
if (Payment::normalizeBillingMonth($month) === null) {
    $month = Payment::currentBillingMonth($connection);
}

$billingStudentId = (int) ($portalStudent['student_id'] ?? 0);
$billingIssue = Payment::getBillingEligibilityIssue($connection, $billingStudentId, $month);
$summary = $billingIssue === null
    ? Payment::getMonthlySummary($connection, $billingStudentId, $month)
    : null;
$billingDueDate = $summary['billing_due_date'] ?? null;
$bookingRecords = $portalStudent
    ? Booking::getForStudentUser($connection, $portalUserId)
    : [];
$latestBooking = $bookingRecords[0] ?? null;
$assignmentState = $portalStudent
    ? Student::getCurrentRoomAssignmentState($connection, (int) $portalStudent['student_id'])
    : ['under_review' => false, 'approved_bookings' => [], 'reservation_booking' => null, 'conflicts' => []];
$reservationBooking = $assignmentState['reservation_booking'] ?? null;
$roomUnderReview = $assignmentState['under_review'];
$roomNumber = $roomUnderReview
    ? null
    : ($portalStudent['room_number'] ?? ($reservationBooking['room_number'] ?? null));

$portalRoom = null;
if ($portalStudent && $roomNumber !== null) {
    $roomQuery = $connection->prepare(
        'SELECT room_id, room_number, capacity FROM rooms WHERE room_number = :room_number'
    );
    $roomQuery->execute(['room_number' => $roomNumber]);
    $portalRoom = $roomQuery->fetch() ?: null;
}
$scheduledMoveInDate = $roomUnderReview
    ? null
    : ($reservationBooking['check_in_date'] ?? ($portalStudent['move_in_date'] ?? null));
$actualMoveInDate = $portalIsActiveResident || in_array($portalStudent['residency_status'] ?? null, ['Moved Out', 'Inactive'], true)
    ? ($portalStudent['move_in_date'] ?? null)
    : null;
$rawResidencyStatus = $portalStudent['residency_status'] ?? null;
$residencyStatus = Student::residencyLabel($rawResidencyStatus);
if ($rawResidencyStatus === null && $reservationBooking !== null) {
    $residencyStatus = 'Reserved';
}
$identityStatus = $portalStudent['identity_verification_status'] ?? null;
$identityStatusLabel = match ($identityStatus) {
    'Pending' => 'Pending',
    'Approved' => 'Verified',
    'Rejected' => 'Rejected',
    default => 'Not recorded',
};
$latestBookingStatus = $latestBooking === null
    ? 'No booking'
    : (string) $latestBooking['effective_status'];
$roomAssignmentStatus = $roomUnderReview
    ? 'Under review'
    : (!empty($portalStudent['room_number'])
        ? 'Assigned'
        : ($reservationBooking !== null ? 'Reserved — awaiting move-in' : 'Not yet assigned'));
$occupancyType = $portalStudent['occupancy_type'] ?? ($reservationBooking['occupancy_type'] ?? null);
$maintenanceRequests = $portalStudent
    ? MaintenanceRequest::getForStudentUser($connection, $portalUserId)
    : [];
$openMaintenanceCount = count(array_filter(
    $maintenanceRequests,
    static fn(array $request): bool => in_array($request['maintenance_status'], ['Pending', 'In Progress'], true)
));
$latestMaintenance = $maintenanceRequests[0] ?? null;
$paymentSummary = $summary ?? [
    'monthly_rent' => null,
    'total_paid' => '0.00',
    'remaining_balance' => null,
    'available_for_new_payment' => null,
    'payment_status' => $portalIsActiveResident ? 'Needs Agreement Review' : 'Not applicable',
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
    $portalStudent ? 'Welcome back, ' . $firstName . '!' : 'Student Dashboard',
    '',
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
        <?php if ($identityStatus === 'Rejected'): ?>
            <div class="room-notice error" role="status">
                Identity verification was rejected. <?= $esc($portalStudent['identity_rejection_reason'] ?? 'Contact the dormitory administrator for assistance.') ?>
            </div>
        <?php elseif ($identityStatus === 'Pending'): ?>
            <div class="room-notice" role="status">Your identity verification is pending administrator review. You can browse rooms and submit booking requests while you wait.</div>
        <?php endif; ?>

        <?php if ($roomUnderReview): ?>
            <p class="student-assignment-note" role="status">Your room assignment is under review.</p>
        <?php endif; ?>

        <section class="cards student-summary-cards" aria-label="Student summary">
            <article class="card mint">
                <div class="card-icon"><?= icon('check') ?></div>
                <div class="card-info"><p>Identity Verification</p><h2><?= $esc($identityStatusLabel) ?></h2></div>
            </article>
            <article class="card lavender">
                <div class="card-icon"><?= icon('bookings') ?></div>
                <div class="card-info"><p>Booking Status</p><h2><?= $esc($latestBookingStatus) ?></h2></div>
            </article>
            <article class="card sky">
                <div class="card-icon"><?= icon('rooms') ?></div>
                <div class="card-info"><p>Room Assignment</p><h2><?= $esc($roomAssignmentStatus) ?></h2></div>
            </article>
            <article class="card lime">
                <div class="card-icon"><?= icon('check') ?></div>
                <div class="card-info"><p>Residency Status</p><h2><?= $esc($residencyStatus) ?></h2></div>
            </article>
        </section>

        <section class="student-dashboard-grid">
            <article class="panel student-dashboard-panel">
                <div class="student-dashboard-panel-heading"><h2><?= $reservationBooking !== null && empty($portalStudent['room_number']) ? 'Room Reservation' : 'Room Assignment' ?></h2></div>
                <dl class="student-dashboard-details">
                    <div><dt>Room Number</dt><dd><?= $esc($roomUnderReview ? 'Under review' : ($roomNumber ?? 'Not assigned')) ?></dd></div>
                    <div><dt>Bed Capacity</dt><dd><?= $roomUnderReview ? 'Under review' : ($portalRoom ? (int) $portalRoom['capacity'] : 'Not assigned') ?></dd></div>
                    <div><dt>Occupancy Type</dt><dd><?= $esc($roomUnderReview ? 'Under review' : ($occupancyType ?? 'Not finalized')) ?></dd></div>
                    <div><dt>Booking Status</dt><dd><?= $esc($reservationBooking !== null ? 'Approved' : $latestBookingStatus) ?></dd></div>
                    <div><dt>Scheduled Move-in</dt><dd><?= $esc($roomUnderReview ? 'Under review' : $dateLabel($scheduledMoveInDate)) ?></dd></div>
                    <div><dt>Actual Move-in</dt><dd><?= $esc($roomUnderReview ? 'Under review' : $dateLabel($actualMoveInDate)) ?></dd></div>
                    <div><dt>Residency Status</dt><dd><?= $esc($residencyStatus) ?></dd></div>
                </dl>
                <?php if ($roomNumber !== null && !$roomUnderReview): ?>
                    <a class="room-button room-button-secondary student-dashboard-action" href="room.php">View Room</a>
                <?php else: ?>
                    <a class="room-button room-button-primary student-dashboard-action" href="rooms.php">Explore Available Rooms</a>
                <?php endif; ?>
            </article>

            <article class="panel student-dashboard-panel">
                <div class="student-dashboard-panel-heading"><h2>Monthly Payment Overview</h2></div>
                <?php if (!$portalIsActiveResident): ?>
                    <dl class="student-dashboard-details student-payment-details">
                        <div><dt>Monthly balance</dt><dd>Not applicable</dd></div>
                    </dl>
                    <p class="student-payment-unavailable">Monthly billing becomes available after identity verification, room assignment, and move-in confirmation.</p>
                <?php else: ?>
                    <form method="get" action="dashboard.php" class="student-month-picker">
                        <label class="room-field" for="dashboard-billing-month">
                            <span>Billing Month</span>
                            <input id="dashboard-billing-month" type="month" name="billing_month" value="<?= $esc($month) ?>" required>
                        </label>
                        <button class="room-button room-button-secondary" type="submit">View</button>
                    </form>
                    <dl class="student-dashboard-details student-payment-details">
                        <div><dt><?= !empty($paymentSummary['is_prorated']) ? 'Prorated First-Month Rent' : 'Monthly Rent' ?></dt><dd><?= $paymentSummary['monthly_rent'] !== null ? $money($paymentSummary['monthly_rent']) : 'Not finalized' ?></dd></div>
                        <div><dt>Verified Payments</dt><dd><?= $money($paymentSummary['total_paid']) ?></dd></div>
                        <div><dt>Remaining Balance</dt><dd><?= $rentConfirmed ? $money($paymentSummary['remaining_balance']) : 'Not finalized' ?></dd></div>
                        <div><dt>Payment Due Date</dt><dd><?= $billingDueDate ? $esc($dateLabel($billingDueDate)) : 'Not available' ?></dd></div>
                        <div><dt>Payment Status</dt><dd><span class="payment-status student-dashboard-payment-status <?= $esc($paymentStatusClass) ?>"><?= $esc($paymentStatus) ?></span></dd></div>
                    </dl>
                    <?php if ($canSubmitPayment): ?>
                        <a class="room-button room-button-primary student-dashboard-action" href="payments.php?billing_month=<?= rawurlencode(substr($month, 0, 7)) ?>">Submit Payment</a>
                    <?php else: ?>
                        <p class="student-payment-unavailable"><?= $esc($billingIssue ?? 'No payable balance for this month.') ?></p>
                        <button class="room-button room-button-primary student-dashboard-action" type="button" disabled>Submit Payment</button>
                    <?php endif; ?>
                <?php endif; ?>
            </article>

            <article class="panel student-dashboard-panel student-dashboard-maintenance">
                <div class="student-dashboard-panel-heading"><h2>Maintenance Requests</h2></div>
                <dl class="student-dashboard-details">
                    <div><dt>Open requests</dt><dd><?= $openMaintenanceCount ?></dd></div>
                    <div><dt>Latest request</dt><dd><?= $latestMaintenance ? '#' . (int) $latestMaintenance['maintenance_id'] . ' · ' . $latestMaintenance['maintenance_status'] : 'None yet' ?></dd></div>
                </dl>
                <?php if ($portalIsActiveResident): ?>
                    <a class="room-button room-button-secondary student-dashboard-action" href="maintenance.php">View Maintenance Requests</a>
                <?php else: ?>
                    <p class="student-payment-unavailable">Request submission is available after your move-in is confirmed.</p>
                    <a class="room-button room-button-secondary student-dashboard-action" href="maintenance.php">View Maintenance</a>
                <?php endif; ?>
            </article>
        </section>
    <?php endif; ?>
</div>
<?php render_student_footer(); ?>
