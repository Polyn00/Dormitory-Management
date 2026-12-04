<?php
require_once __DIR__ . '/_bootstrap.php';

$assignmentState = $portalStudent
    ? Student::getCurrentRoomAssignmentState($connection, (int) $portalStudent['student_id'])
    : ['under_review' => false, 'approved_bookings' => [], 'reservation_booking' => null, 'conflicts' => []];
$reservationBooking = $assignmentState['reservation_booking'] ?? null;
$roomUnderReview = $assignmentState['under_review'];
$roomNumber = $roomUnderReview
    ? null
    : ($portalStudent['room_number'] ?? ($reservationBooking['room_number'] ?? null));
$room = null;
if ($portalStudent && $roomNumber !== null) {
    $query = $connection->prepare('SELECT room_id,room_number,capacity,monthly_rent FROM rooms WHERE room_number=:room');
    $query->execute(['room' => $roomNumber]);
    $room = $query->fetch() ?: null;
}
$bookingRecords = $portalStudent ? Booking::getForStudentUser($connection, $portalUserId) : [];
$latestBooking = $bookingRecords[0] ?? null;
$bookingStatus = $reservationBooking !== null
    ? 'Approved'
    : ($latestBooking['effective_status'] ?? 'No booking');
$rawResidencyStatus = $portalStudent['residency_status'] ?? null;
$residencyStatus = Student::residencyLabel($rawResidencyStatus);
if ($rawResidencyStatus === null && $reservationBooking !== null) $residencyStatus = 'Reserved';
$isFormerResident = in_array($rawResidencyStatus, ['Moved Out', 'Inactive'], true);
$actualMoveInDate = $portalIsActiveResident || $isFormerResident
    ? ($portalStudent['move_in_date'] ?? null)
    : null;
$scheduledMoveInDate = $reservationBooking['check_in_date'] ?? ($portalStudent['move_in_date'] ?? null);
$occupancyType = $portalStudent['occupancy_type'] ?? ($reservationBooking['occupancy_type'] ?? null);
$roomMonthlyRent = $portalStudent['agreed_room_rent'] ?? ($reservationBooking['room_monthly_rent'] ?? ($room['monthly_rent'] ?? null));
$studentMonthlyRent = $portalStudent['agreed_monthly_rent'] ?? ($reservationBooking['student_monthly_rent'] ?? null);

render_student_header('My Room', 'View your room reservation, confirmed assignment, and residency status.', 'student-room', $portalMenu);
?>
<div class="student-portal-content">
    <?php if (!$portalStudent): ?>
        <section class="panel"><p>Your account is not linked to one active student record.</p></section>
    <?php else: ?>
        <?php if ($roomUnderReview): ?>
            <section class="student-assignment-note" role="status">
                <strong>Room Details Under Review</strong>
                <p>Your profile and approved booking do not agree. Dormitory management must resolve the record before the room can be treated as assigned.</p>
            </section>
        <?php endif; ?>
        <section class="panel student-information-panel">
            <div class="panel-head">
                <div>
                    <h2><?= $reservationBooking !== null && empty($portalStudent['room_number']) ? 'Approved Room Reservation' : 'Room Assignment' ?></h2>
                    <p>An approved booking reserves the scheduled stay; it does not confirm move-in or active residency.</p>
                </div>
            </div>
            <dl class="room-details-grid">
                <div><dt>Room number</dt><dd><?= $esc($roomUnderReview ? 'Under review' : ($roomNumber ?? 'Not assigned')) ?></dd></div>
                <div><dt>Booking status</dt><dd><?= $esc($roomUnderReview ? 'Under review' : $bookingStatus) ?></dd></div>
                <div><dt>Bed capacity</dt><dd><?= $esc($roomUnderReview ? 'Under review' : ($room ? (string) (int) $room['capacity'] : 'Not assigned')) ?></dd></div>
                <div><dt>Occupancy type</dt><dd><?= $esc($roomUnderReview ? 'Under review' : ($occupancyType ?? 'Not finalized')) ?></dd></div>
                <div><dt>Full room monthly rate</dt><dd><?= $roomMonthlyRent === null ? 'Not finalized' : $money($roomMonthlyRent) ?></dd></div>
                <div><dt>Your monthly rental rate</dt><dd><?= $studentMonthlyRent === null ? 'Not finalized' : $money($studentMonthlyRent) ?></dd></div>
                <div><dt>Scheduled move-in</dt><dd><?= $esc($roomUnderReview ? 'Under review' : $dateLabel($scheduledMoveInDate)) ?></dd></div>
                <div><dt>Actual move-in</dt><dd><?= $esc($roomUnderReview ? 'Under review' : $dateLabel($actualMoveInDate)) ?></dd></div>
                <div><dt>Residency status</dt><dd><span class="student-residency-badge <?= $rawResidencyStatus ? 'status-' . strtolower(str_replace(' ', '-', $rawResidencyStatus)) : ($reservationBooking !== null ? 'status-reserved' : 'needs-review') ?>"><?= $esc($residencyStatus) ?></span></dd></div>
            </dl>
            <?php if (!$roomUnderReview && $roomNumber === null): ?>
                <a class="room-button room-button-primary" href="../public/rooms.php">Explore Available Rooms</a>
            <?php elseif (!$roomUnderReview && $reservationBooking !== null && empty($portalStudent['room_number'])): ?>
                <a class="room-button room-button-secondary" href="bookings.php">View Booking</a>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>
<?php render_student_footer(); ?>
