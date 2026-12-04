<?php
require_once __DIR__ . '/_bootstrap.php';

$bookings = $portalStudent
    ? Student::getBookings($connection, (int) $portalStudent['student_id'])
    : [];
$assignmentState = $portalStudent
    ? Student::getCurrentRoomAssignmentState($connection, (int) $portalStudent['student_id'])
    : ['conflicts' => []];
render_student_header('My Bookings', 'Review your room requests and approved reservations.', 'student-bookings', $portalMenu);
?>
<div class="student-portal-content">
    <?php if (!$portalStudent): ?>
        <section class="panel"><p>Your booking information is unavailable until your student account link is reviewed.</p></section>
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
                <a class="room-button room-button-primary" href="../public/rooms.php">Explore Available Rooms</a>
            </div>
            <div class="table-container">
                <table class="room-table student-history-table">
                    <thead>
                        <tr><th>Booking</th><th>Room</th><th>Occupancy</th><th>Booking Date</th><th>Scheduled Move-in</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$bookings): ?>
                        <tr><td class="empty" colspan="6">No booking records are available for your account.</td></tr>
                    <?php else: foreach ($bookings as $booking): ?>
                        <?php $status = (string) $booking['booking_status']; ?>
                        <tr>
                            <td>#<?= (int) $booking['booking_id'] ?></td>
                            <td><?= $esc($booking['room_number'] ?? 'Room #' . $booking['room_id']) ?></td>
                            <td><?= $esc($booking['occupancy_type'] ?? 'Not recorded') ?></td>
                            <td><?= $esc($dateLabel($booking['booking_date'])) ?></td>
                            <td><?= $esc($dateLabel($booking['check_in_date'] ?? $booking['booking_date'])) ?></td>
                            <td><span class="student-residency-badge status-<?= $esc(strtolower(str_replace(' ', '-', $status))) ?>"><?= $esc($status) ?></span></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</div>
<?php render_student_footer(); ?>
