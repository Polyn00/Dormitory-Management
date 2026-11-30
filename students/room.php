<?php
require_once __DIR__ . '/_bootstrap.php';

$room = null;
$assignmentState = ['under_review' => false, 'approved_bookings' => [], 'conflicts' => []];
$assignedBooking = null;
if ($portalStudent) {
    $assignmentState = Student::getCurrentRoomAssignmentState($connection, (int) $portalStudent['student_id']);
    if ($portalStudent['room_number'] !== null) {
        $query = $connection->prepare('SELECT room_id,room_number,capacity,monthly_rent,status FROM rooms WHERE room_number=:room');
        $query->execute(['room' => $portalStudent['room_number']]);
        $room = $query->fetch() ?: null;
    }
    foreach ($assignmentState['approved_bookings'] as $booking) {
        if ((string) $booking['room_number'] === (string) $portalStudent['room_number']) {
            $assignedBooking = $booking;
            break;
        }
    }
}
$roomUnderReview = $assignmentState['under_review'];
$checkin = $portalStudent['move_in_date'] ?? ($assignedBooking['check_in_date'] ?? null);
$checkout = $portalStudent['move_out_date'] ?? ($assignedBooking['check_out_date'] ?? null);
render_student_header('My Room', 'View your confirmed room assignment and rental agreement.', 'student-room', $portalMenu);
?>
<div class="student-portal-content">
    <?php if (!$portalStudent): ?>
        <section class="panel"><p>Your account is not linked to one active student record.</p></section>
    <?php else: ?>
        <?php if ($roomUnderReview): ?>
            <section class="student-assignment-note" role="status" aria-labelledby="room-pending-title">
                <strong id="room-pending-title">Room Assignment Pending Confirmation</strong>
                <p>Please contact your dormitory administrator to confirm your room assignment.</p>
            </section>
        <?php endif; ?>
        <section class="panel student-information-panel">
            <div class="panel-head"><div><h2>Room Assignment</h2><p>Room, occupancy, and rental details confirmed by your administrator.</p></div></div>
            <dl class="room-details-grid">
                <div><dt>Assigned room</dt><dd><?= $esc($roomUnderReview ? 'Pending confirmation' : ($portalStudent['room_number'] ?? 'Not assigned')) ?></dd></div>
                <div><dt>Bed capacity</dt><dd><?= $esc($roomUnderReview ? 'Pending confirmation' : ($room ? (string) (int) $room['capacity'] : 'Not assigned')) ?></dd></div>
                <div><dt>Occupancy type</dt><dd><?= $esc($roomUnderReview ? 'Pending confirmation' : ($portalStudent['occupancy_type'] ?? 'Pending confirmation')) ?></dd></div>
                <div><dt>Agreed monthly rent</dt><dd><?= $esc($roomUnderReview || $portalStudent['agreed_monthly_rent'] === null ? 'Pending confirmation' : $money($portalStudent['agreed_monthly_rent'])) ?></dd></div>
                <div><dt>Check-in date</dt><dd><?= $esc($roomUnderReview ? 'Pending confirmation' : $dateLabel($checkin)) ?></dd></div>
                <div><dt>Expected check-out</dt><dd><?= $esc($roomUnderReview ? 'Pending confirmation' : $dateLabel($checkout)) ?></dd></div>
                <div><dt>Residency status</dt><dd><span class="student-residency-badge <?= $portalStudent['residency_status'] ? 'status-' . strtolower($portalStudent['residency_status']) : 'needs-review' ?>"><?= $esc($portalStudent['residency_status'] ?? 'Pending confirmation') ?></span></dd></div>
                <div><dt>Room status</dt><dd><?= $esc($roomUnderReview ? 'Pending confirmation' : ($room['status'] ?? 'Not assigned')) ?></dd></div>
            </dl>
        </section>
    <?php endif; ?>
</div>
<?php render_student_footer(); ?>
