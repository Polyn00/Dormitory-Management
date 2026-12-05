<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../public/_helpers.php';

$inStudentPortal = true;
$isSignedInStudent = true;
$csrfToken = $portalCsrf;
$currentDate = Booking::currentDate($connection);
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$roomId = filter_var($isPost ? ($_POST['room_id'] ?? null) : ($_GET['room'] ?? null), FILTER_VALIDATE_INT);
$selectedRoom = $roomId > 0 ? Room::find($connection, $roomId) : null;
$bookingEligibilityMessage = null;
if ($portalStudent === null) {
    $bookingEligibilityMessage = 'A linked student record is required to request a room.';
} elseif ($portalStudent['identity_verification_status'] !== 'Approved') {
    $bookingEligibilityMessage = 'Contact dormitory management to verify your identity before requesting a room.';
}

$error = null;
if ($isPost) {
    $postedToken = $_POST['csrf_token'] ?? null;
    $checkIn = is_string($_POST['check_in_date'] ?? null) ? trim($_POST['check_in_date']) : '';
    if (!is_string($postedToken) || !hash_equals($csrfToken, $postedToken)) {
        http_response_code(403);
        $error = 'Your session token has expired. Reload the page and try again.';
    } else {
        try {
            Booking::createForStudent($connection, $portalUserId, [
                'room_id' => $roomId,
                'occupancy_type' => $_POST['occupancy_type'] ?? null,
                'check_in_date' => $checkIn,
                'check_out_date' => $_POST['check_out_date'] ?? null,
            ]);
            $_SESSION['student_portal_flash'] = [
                'type' => 'success',
                'message' => 'Your booking request was submitted and is pending administrator review.',
            ];
            header('Location: bookings.php', true, 303);
            exit;
        } catch (DomainException $exception) {
            $error = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Student room booking request database error: ' . $exception->getMessage());
            $error = 'Your booking request could not be submitted. Please try again later.';
        }
    }
} elseif (isset($_GET['room']) && $selectedRoom === null) {
    http_response_code(404);
    $error = 'The requested room is no longer listed.';
}

$title = $selectedRoom === null ? 'Explore Rooms' : 'Room ' . $selectedRoom['room_number'];
render_student_header($title, 'Review room rates, amenities, and live availability.', 'student-bookings', $portalMenu, true);
?>
<div class="student-portal-content student-room-exploration">
    <div><a class="room-button" href="bookings.php">← Back to My Bookings</a></div>
    <?php if ($error !== null): ?>
        <div class="room-notice error" role="alert"><?= $esc($error) ?></div>
    <?php endif; ?>
    <?php include __DIR__ . '/../partials/room-exploration.php'; ?>
</div>
<?php render_student_footer(); ?>
