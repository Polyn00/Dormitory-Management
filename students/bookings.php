<?php
require_once __DIR__ . '/_bootstrap.php';

$bookings = $portalStudent
    ? Booking::getForStudentUser($connection, $portalUserId)
    : [];
$assignmentState = $portalStudent
    ? Student::getCurrentRoomAssignmentState($connection, (int) $portalStudent['student_id'])
    : ['conflicts' => []];
render_student_header('My Bookings', 'Review your room requests and approved reservations.', 'student-bookings', $portalMenu);
?>
<div class="student-portal-content">
    <?php if ($portalFlash): ?>
        <div class="room-notice <?= $esc($portalFlash['type']) ?>" role="status"><?= $esc($portalFlash['message']) ?></div>
    <?php endif; ?>
    <?php if (!$portalStudent): ?>
        <section class="panel">
            <div class="panel-head">
                <div>
                    <h2>Booking History</h2>
                    <p>Your booking information is unavailable until your student account link is reviewed.</p>
                </div>
                <a class="room-button room-button-primary" href="rooms.php">Explore Available Rooms</a>
            </div>
        </section>
    <?php else: ?>
        <?php if ($assignmentState['conflicts']): ?>
            <section class="student-assignment-note" role="status">
                <strong>Room Assignment Under Review</strong>
                <p>Booking history below shows the recorded booking details. Contact dormitory management to resolve the room record.</p>
            </section>
        <?php endif; ?>
        <section class="panel room-list-panel">
            <div class="panel-head">
                <div>
                    <h2>Booking History</h2>
                    <p><?= count($bookings) ?> booking record(s). An approved booking is a reservation, not confirmation of move-in.</p>
                </div>
                <a class="room-button room-button-primary" href="rooms.php">Explore Available Rooms</a>
            </div>
            <div class="table-container">
                <table class="room-table student-history-table">
                    <thead>
                        <tr><th>Booking</th><th>Room</th><th>Occupancy and Rent</th><th>Booking Date</th><th>Scheduled Move-in</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$bookings): ?>
                        <tr><td class="empty" colspan="6">No booking records are available for your account.</td></tr>
                    <?php else: foreach ($bookings as $booking): ?>
                        <?php $status = (string) $booking['effective_status']; ?>
                        <tr id="booking-<?= (int) $booking['booking_id'] ?>" class="notification-record-target">
                            <td>#<?= (int) $booking['booking_id'] ?></td>
                            <td><?= $esc($booking['room_number'] ?? 'Room #' . $booking['room_id']) ?></td>
                            <td><?= $esc(match ($booking['occupancy_type']) {
                                'Private Room' => 'Single Occupancy', 'Shared Room' => 'Shared Occupancy', default => 'Not recorded',
                            }) ?>
                                <?php if ($booking['student_monthly_rent'] !== null): ?>
                                    <small class="booking-subtext"><?= $money($booking['student_monthly_rent']) ?> / month</small>
                                <?php endif; ?>
                            </td>
                            <td><?= $esc($dateLabel($booking['booking_date'])) ?></td>
                            <td><?= $esc($dateLabel($booking['check_in_date'] ?? $booking['booking_date'])) ?>
                                <?php if ($booking['actual_check_in_date'] !== null): ?><small class="booking-subtext">Actual <?= $esc($dateLabel($booking['actual_check_in_date'])) ?></small><?php endif; ?>
                            </td>
                            <td><span class="student-residency-badge status-<?= $esc(strtolower(str_replace(' ', '-', $status))) ?>"><?= $esc($status) ?></span>
                                <?php if (Booking::canConfirmActualMoveIn($booking)): ?>
                                    <small class="booking-subtext">Corrected · Awaiting actual move-in</small>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</div>
<?php render_student_footer(); ?>
