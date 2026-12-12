<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/room.php';
require_once __DIR__ . '/../models/booking.php';
require_once __DIR__ . '/../models/room_photo.php';
require_once __DIR__ . '/_helpers.php';

$connection = Database::connect();
$inStudentPortal = false;
$isSignedInStudent = ($_SESSION['role'] ?? '') === 'student' && !empty($_SESSION['user_id']);
$settings = SystemSettings::getDormitorySettings($connection);
$currentDate = Booking::currentDate($connection);
$roomId = filter_var($_GET['room'] ?? $_GET['room_id'] ?? null, FILTER_VALIDATE_INT);
$selectedRoom = null;
if ($roomId !== false && $roomId !== null && $roomId > 0) {
    $selectedRoom = Room::find($connection, (int) $roomId);
}
$errors = [];
$success = $_SESSION['public_booking_success'] ?? '';
unset($_SESSION['public_booking_success']);

if (empty($_SESSION['public_booking_csrf'])) {
    $_SESSION['public_booking_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['public_booking_csrf'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isSignedInStudent) require_login('student');
    $postedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    $roomInput = isset($_POST['room_id']) && is_string($_POST['room_id']) ? $_POST['room_id'] : '';
    $occupancy = isset($_POST['occupancy_type']) && is_string($_POST['occupancy_type']) ? $_POST['occupancy_type'] : '';
    $checkIn = isset($_POST['check_in_date']) && is_string($_POST['check_in_date']) ? trim($_POST['check_in_date']) : '';
    $postedRoomId = filter_var($roomInput, FILTER_VALIDATE_INT);
    $selectedRoom = $postedRoomId !== false && $postedRoomId > 0
        ? Room::find($connection, (int) $postedRoomId)
        : null;
    $validCheckIn = str_contains($checkIn, "\0") ? false : DateTimeImmutable::createFromFormat('!Y-m-d', $checkIn);
    $checkInErrors = DateTimeImmutable::getLastErrors();

    if (!hash_equals($csrfToken, $postedToken)) {
        $errors[] = 'Your session token has expired. Reload the page and try again.';
    } elseif (($_SESSION['role'] ?? '') !== 'student' || empty($_SESSION['user_id'])) {
        $errors[] = 'Sign in with an active student account before submitting a booking request.';
    } elseif ($selectedRoom === null) {
        $errors[] = 'Select a room that is still listed in the dormitory.';
    } elseif (!in_array($occupancy, Room::occupancyTypes(), true)) {
        $errors[] = 'Choose Private Room or Shared Room occupancy.';
    } elseif ($validCheckIn === false
        || ($checkInErrors !== false && ($checkInErrors['warning_count'] > 0 || $checkInErrors['error_count'] > 0))
        || $validCheckIn->format('Y-m-d') !== $checkIn
        || $checkIn < $currentDate) {
        $errors[] = 'Enter a valid move-in date that is today or later.';
    } else {
        try {
            Booking::createForStudent($connection, (int) $_SESSION['user_id'], [
                'room_id' => (int) $selectedRoom['room_id'],
                'occupancy_type' => $occupancy,
                'check_in_date' => $checkIn,
                'check_out_date' => $_POST['check_out_date'] ?? null,
            ]);
            $_SESSION['public_booking_success'] = 'Your request was submitted for administrator approval. It is not a confirmed room assignment.';
            header('Location: rooms.php?room=' . (int) $selectedRoom['room_id'], true, 303);
            exit;
        } catch (DomainException $exception) {
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Public room booking request database error: ' . $exception->getMessage());
            $errors[] = 'Your request could not be submitted because of a database error. Please try again later.';
        }
    }
}

$publicAssetPrefix = '../public/';
$publicPagePrefix = '';
$publicLoginHref = '../access/login.php';
$publicHomeHref = '../index.php';
$publicContactSettings = $settings;
$publicPageTitle = $selectedRoom === null ? 'Explore Rooms | DormEase' : 'Room ' . $selectedRoom['room_number'] . ' | DormEase';
$activePublicPage = 'rooms';
include __DIR__ . '/../partials/public-header.php';
?>
<main class="public-page">
<section class="public-page-hero">
    <span class="section-eyebrow">EXPLORE THE ACCOMMODATION</span>
    <h1><?= $selectedRoom === null ? 'Rooms &amp; Accommodation' : 'Room ' . public_escape($selectedRoom['room_number']) ?></h1>
    <p>Review current room information and live availability before requesting a booking.</p>
</section>

<?php if ($errors): ?>
    <div class="public-notice error" role="alert">
        <?php foreach ($errors as $error): ?><p><?= public_escape($error) ?></p><?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if ($success !== ''): ?><div class="public-notice success" role="status"><?= public_escape($success) ?></div><?php endif; ?>

<?php include __DIR__ . '/../partials/room-exploration.php'; ?>
</main>
<?php include __DIR__ . '/../partials/public-footer.php'; ?>
