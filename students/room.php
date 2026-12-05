<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../public/_helpers.php';

$assignmentState = $portalStudent
    ? Student::getCurrentRoomAssignmentState($connection, (int) $portalStudent['student_id'])
    : ['under_review' => false, 'approved_bookings' => [], 'reservation_booking' => null, 'conflicts' => []];
$reservationBooking = $assignmentState['reservation_booking'] ?? null;
$reviewedReservation = null;
foreach ($assignmentState['approved_bookings'] as $approvedBooking) {
    if (!empty($approvedBooking['reviewed_reservation'])) {
        $reviewedReservation = $approvedBooking;
        break;
    }
}
$roomUnderReview = $assignmentState['under_review'];
$roomNumber = $roomUnderReview
    ? null
    : ($portalStudent['room_number'] ?? ($reservationBooking['room_number'] ?? null));
$room = null;
if ($portalStudent && $roomNumber !== null) {
    $query = $connection->prepare('SELECT room_id FROM rooms WHERE room_number = :room');
    $query->execute(['room' => $roomNumber]);
    $roomId = $query->fetchColumn();
    if ($roomId !== false) {
        $room = Room::find($connection, (int) $roomId);
    }
}
$galleryPhotos = $room ? RoomPhoto::displayGallery($room, RoomPhoto::getForRoom($connection, (int) $room['room_id'])) : [];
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
$moveInBillMonth = $actualMoveInDate === null ? null : substr($actualMoveInDate, 0, 7);
$moveInBill = !$roomUnderReview && $moveInBillMonth !== null
    ? Payment::getMonthlySummary($connection, (int) $portalStudent['student_id'], $moveInBillMonth)
    : null;
$scheduledMoveInDate = $reservationBooking['check_in_date'] ?? ($portalStudent['move_in_date'] ?? null);
$occupancyType = $portalStudent['occupancy_type'] ?? ($reservationBooking['occupancy_type'] ?? null);
$roomMonthlyRent = $room['monthly_rent'] ?? null;
$agreedRoomRent = $portalStudent['agreed_room_rent'] ?? ($reservationBooking['room_monthly_rent'] ?? null);
$studentMonthlyRent = $portalStudent['agreed_monthly_rent'] ?? ($reservationBooking['student_monthly_rent'] ?? null);
$occupancyLabel = match ($occupancyType) {
    'Private Room' => 'Single Occupancy',
    'Shared Room' => $room && (int) $room['capacity'] === 1 ? 'Agreement under review' : 'Shared Occupancy',
    default => 'Not finalized',
};

render_student_header('My Room', 'View your room reservation, confirmed assignment, and residency status.', 'student-room', $portalMenu, $room !== null);
?>
<div class="student-portal-content">
    <?php if (!$portalStudent): ?>
        <section class="panel"><p>Your account is not linked to one active student record.</p></section>
    <?php else: ?>
        <?php if ($reviewedReservation !== null): ?>
            <section class="student-assignment-note" role="status">
                <strong>Room <?= $esc($reviewedReservation['room_number']) ?> reserved</strong>
                <p>The agreement has been corrected. Dormitory management will update your assignment after confirming your actual move-in.</p>
                <a href="bookings.php#booking-<?= (int) $reviewedReservation['booking_id'] ?>">View corrected booking</a>
            </section>
        <?php endif; ?>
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
                    <?php if (!$roomUnderReview && $actualMoveInDate === null && $reservationBooking !== null): ?>
                        <p>Your reservation is in place. Dormitory management will confirm your actual move-in when you arrive.</p>
                    <?php endif; ?>
                </div>
            </div>
            <div<?= $room ? ' class="room-detail-layout"' : '' ?>>
            <?php if ($galleryPhotos) include __DIR__ . '/../partials/room-gallery.php'; ?>
            <dl class="room-details-grid">
                <div><dt>Room number</dt><dd><?= $esc($roomUnderReview ? 'Under review' : ($roomNumber ?? 'Not assigned')) ?></dd></div>
                <div><dt>Booking status</dt><dd><?= $esc($roomUnderReview ? 'Under review' : $bookingStatus) ?></dd></div>
                <div><dt>Bed capacity</dt><dd><?= $esc($roomUnderReview ? 'Under review' : ($room ? (int) $room['capacity'] . ((int) $room['capacity'] === 1 ? ' bed' : ' beds') : 'Not assigned')) ?></dd></div>
                <?php if ($room): ?>
                    <div><dt>Availability status</dt><dd><?= $esc($room['effective_status']) ?></dd></div>
                    <div><dt>Available beds</dt><dd><?= (int) $room['available_beds'] ?></dd></div>
                <?php endif; ?>
                <div><dt>Occupancy type</dt><dd><?= $esc($roomUnderReview ? 'Under review' : $occupancyLabel) ?></dd></div>
                <div><dt>Full room monthly rate</dt><dd><?= $roomMonthlyRent === null ? 'Not finalized' : $money($roomMonthlyRent) ?></dd></div>
                <?php if ($agreedRoomRent !== null && $agreedRoomRent !== $roomMonthlyRent): ?>
                    <div><dt>Agreed full room monthly rate</dt><dd><?= $money($agreedRoomRent) ?></dd></div>
                <?php endif; ?>
                <div><dt>Your monthly rental rate</dt><dd><?= $studentMonthlyRent === null ? 'Not finalized' : $money($studentMonthlyRent) ?></dd></div>
                <?php if (!empty($moveInBill['is_prorated'])): ?>
                    <div><dt>Prorated first-month rent</dt><dd><a href="payments.php?billing_month=<?= $esc($moveInBillMonth) ?>"><?= $money($moveInBill['monthly_rent']) ?></a></dd></div>
                <?php endif; ?>
                <div><dt>Scheduled move-in</dt><dd><?= $esc($roomUnderReview ? 'Under review' : $dateLabel($scheduledMoveInDate)) ?></dd></div>
                <div><dt>Actual move-in</dt><dd><?= $esc($roomUnderReview ? 'Under review' : $dateLabel($actualMoveInDate)) ?></dd></div>
                <?php if ($isFormerResident && !$roomUnderReview): ?>
                    <div><dt>Actual move-out</dt><dd><?= $esc($dateLabel($portalStudent['move_out_date'] ?? null)) ?></dd></div>
                <?php endif; ?>
                <div><dt>Residency status</dt><dd><span class="student-residency-badge <?= $rawResidencyStatus ? 'status-' . strtolower(str_replace(' ', '-', $rawResidencyStatus)) : ($reservationBooking !== null ? 'status-reserved' : 'needs-review') ?>"><?= $esc($residencyStatus) ?></span></dd></div>
            </dl>
            </div>
            <?php if (!$roomUnderReview && $roomNumber === null): ?>
                <a class="room-button room-button-primary" href="rooms.php">Explore Available Rooms</a>
            <?php elseif (!$roomUnderReview && $reservationBooking !== null && empty($portalStudent['room_number'])): ?>
                <a class="room-button room-button-secondary" href="bookings.php">View Booking</a>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>
<?php render_student_footer(); ?>
