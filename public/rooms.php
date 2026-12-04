<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/room.php';
require_once __DIR__ . '/../models/booking.php';
require_once __DIR__ . '/../models/room_photo.php';
require_once __DIR__ . '/_helpers.php';

$connection = Database::connect();
$settings = SystemSettings::getDormitorySettings($connection);
$rooms = Room::getRooms($connection);
$photosByRoom = RoomPhoto::getForRooms($connection, array_column($rooms, 'room_id'));
$currentDate = Booking::currentDate($connection);
$roomId = filter_var($_GET['room'] ?? $_GET['room_id'] ?? null, FILTER_VALIDATE_INT);
$selectedRoom = null;
if ($roomId !== false && $roomId !== null && $roomId > 0) {
    $selectedRoom = Room::find($connection, (int) $roomId);
}
$selectedRoomPhotos = $selectedRoom === null
    ? []
    : RoomPhoto::getForRoom($connection, (int) $selectedRoom['room_id']);
$errors = [];
$success = $_SESSION['public_booking_success'] ?? '';
unset($_SESSION['public_booking_success']);

if (empty($_SESSION['public_booking_csrf'])) {
    $_SESSION['public_booking_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['public_booking_csrf'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    $roomInput = isset($_POST['room_id']) && is_string($_POST['room_id']) ? $_POST['room_id'] : '';
    $occupancy = isset($_POST['occupancy_type']) && is_string($_POST['occupancy_type']) ? $_POST['occupancy_type'] : '';
    $checkIn = isset($_POST['check_in_date']) && is_string($_POST['check_in_date']) ? trim($_POST['check_in_date']) : '';
    $checkOut = isset($_POST['check_out_date']) && is_string($_POST['check_out_date']) ? trim($_POST['check_out_date']) : '';
    $postedRoomId = filter_var($roomInput, FILTER_VALIDATE_INT);
    $selectedRoom = $postedRoomId !== false && $postedRoomId > 0
        ? Room::find($connection, (int) $postedRoomId)
        : null;
    $validCheckIn = DateTimeImmutable::createFromFormat('!Y-m-d', $checkIn);
    $validCheckOut = $checkOut === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $checkOut);
    $checkInErrors = DateTimeImmutable::getLastErrors();
    $checkOutErrors = $checkOut === '' ? false : DateTimeImmutable::getLastErrors();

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
    } elseif ($checkOut !== ''
        && ($validCheckOut === false
            || ($checkOutErrors !== false && ($checkOutErrors['warning_count'] > 0 || $checkOutErrors['error_count'] > 0))
            || $validCheckOut->format('Y-m-d') !== $checkOut
            || $checkOut <= $checkIn)) {
        $errors[] = 'Move-out date must be a valid date after move-in.';
    } else {
        try {
            Booking::createForStudent($connection, (int) $_SESSION['user_id'], [
                'room_id' => (int) $selectedRoom['room_id'],
                'occupancy_type' => $occupancy,
                'check_in_date' => $checkIn,
                'check_out_date' => $checkOut === '' ? null : $checkOut,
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

<?php if ($selectedRoom !== null): ?>
    <?php
    $roomStatus = (string) $selectedRoom['effective_status'];
    $canRequestRoom = $roomStatus === 'Available' && (int) $selectedRoom['available_beds'] > 0;
    $requestHref = '../access/login.php?room_id=' . (int) $selectedRoom['room_id'];
    $roomCapacity = (int) $selectedRoom['capacity'];
    $roomDescription = trim((string) ($selectedRoom['description'] ?? ''));
    $roomAmenities = array_values(array_filter(
        array_map('trim', preg_split('/\R/u', (string) ($selectedRoom['amenities'] ?? '')) ?: []),
        static fn(string $amenity): bool => $amenity !== ''
    ));
    $galleryPhotos = [];
    foreach ($selectedRoomPhotos as $photo) {
        $galleryPhotos[] = [
            'src' => 'room_photo.php?photo_id=' . (int) $photo['photo_id'],
            'alt' => 'Room ' . $selectedRoom['room_number'] . ' photograph',
            'illustrative' => false,
        ];
    }
    if ($galleryPhotos === []) {
        $galleryPhotos[] = [
            'src' => '../public/images/service-accommodation.jpg',
            'alt' => 'Illustrative student accommodation photograph',
            'illustrative' => true,
        ];
    }
    $coverPhotoId = 0;
    foreach ($selectedRoomPhotos as $photo) {
        if ((int) $photo['is_primary'] === 1) {
            $coverPhotoId = (int) $photo['photo_id'];
            break;
        }
    }
    ?>
    <section class="room-detail-layout" aria-label="Room details">
        <div class="room-photo-gallery" data-room-gallery>
            <button class="room-gallery-main" type="button" data-gallery-open aria-label="Enlarge room photograph">
                <img src="<?= public_escape($galleryPhotos[0]['src']) ?>" alt="<?= public_escape($galleryPhotos[0]['alt']) ?>" data-gallery-main-image>
                <?php if ($galleryPhotos[0]['illustrative']): ?><span class="image-disclosure">Illustrative photo</span><?php endif; ?>
                <span class="gallery-enlarge-label"><?= public_contact_icon('zoom') ?> Enlarge photo</span>
            </button>
            <div class="room-gallery-thumbnails" role="group" aria-label="Room photographs">
                <?php foreach ($galleryPhotos as $index => $photo): ?>
                    <button
                        class="room-gallery-thumbnail<?= $index === 0 ? ' active' : '' ?>"
                        type="button"
                        data-gallery-thumbnail
                        data-src="<?= public_escape($photo['src']) ?>"
                        data-alt="<?= public_escape($photo['alt']) ?>"
                        data-illustrative="<?= $photo['illustrative'] ? 'true' : 'false' ?>"
                        aria-label="Show room photo <?= $index + 1 ?><?= $photo['illustrative'] ? ', illustrative' : '' ?>"
                        aria-pressed="<?= $index === 0 ? 'true' : 'false' ?>">
                        <img src="<?= public_escape($photo['src']) ?>" alt="" loading="lazy">
                    </button>
                <?php endforeach; ?>
            </div>
            <dialog class="room-gallery-lightbox" data-gallery-lightbox aria-label="Enlarged room photograph">
                <button class="room-gallery-close" type="button" data-gallery-close aria-label="Close enlarged photograph">×</button>
                <img src="<?= public_escape($galleryPhotos[0]['src']) ?>" alt="<?= public_escape($galleryPhotos[0]['alt']) ?>" data-gallery-lightbox-image>
            </dialog>
        </div>
        <div class="room-detail-content">
            <span class="availability-badge status-<?= public_escape(strtolower($roomStatus)) ?>"><?= public_escape($roomStatus) ?></span>
            <h2>Room <?= public_escape($selectedRoom['room_number']) ?></h2>
            <?php if ($roomDescription !== ''): ?><p class="room-detail-description"><?= nl2br(public_escape($roomDescription)) ?></p><?php endif; ?>
            <dl class="room-specs">
                <div><dt>Capacity</dt><dd><?= $roomCapacity ?> <?= $roomCapacity === 1 ? 'bed' : 'beds' ?></dd></div>
                <div><dt>Available beds</dt><dd><?= (int) $selectedRoom['available_beds'] ?> <?= (int) $selectedRoom['available_beds'] === 1 ? 'bed' : 'beds' ?></dd></div>
                <div><dt>Monthly room rate</dt><dd>₱<?= number_format((float) $selectedRoom['monthly_rent'], 2) ?></dd></div>
                <div><dt>Single Occupancy Rate</dt><dd>₱<?= number_format((float) $selectedRoom['monthly_rent'], 2) ?> / month</dd></div>
                <div><dt>Shared Occupancy Rate</dt><dd>₱<?= number_format((float) Room::calculateStudentRent((string) $selectedRoom['monthly_rent'], 'Shared Room'), 2) ?> / person / month</dd></div>
                <div><dt>Availability status</dt><dd><?= public_escape($roomStatus) ?></dd></div>
            </dl>
            <?php if ($roomAmenities !== []): ?>
                <section class="room-amenities" aria-labelledby="room-amenities-title">
                    <h3 id="room-amenities-title">Facilities &amp; Amenities</h3>
                    <ul><?php foreach ($roomAmenities as $amenity): ?><li><?= public_escape($amenity) ?></li><?php endforeach; ?></ul>
                </section>
            <?php endif; ?>
            <?php if ($canRequestRoom): ?>
                <?php if (($_SESSION['role'] ?? '') === 'student' && !empty($_SESSION['user_id'])): ?>
                    <form class="booking-request-form" method="post" action="rooms.php?room=<?= (int) $selectedRoom['room_id'] ?>#request-booking" id="request-booking">
                        <h3>Request this room</h3>
                        <p class="form-note">Private occupancy reserves the entire room; shared occupancy reserves one bed space.</p>
                        <input type="hidden" name="csrf_token" value="<?= public_escape($csrfToken) ?>">
                        <input type="hidden" name="room_id" value="<?= (int) $selectedRoom['room_id'] ?>">
                        <label class="public-field">
                            <span>Occupancy type</span>
                            <select name="occupancy_type" required>
                                <option value="">Choose occupancy</option>
                                <option value="Private Room"<?= ($_POST['occupancy_type'] ?? '') === 'Private Room' ? ' selected' : '' ?>>Single Occupancy — full room rate</option>
                                <option value="Shared Room"<?= ($_POST['occupancy_type'] ?? '') === 'Shared Room' ? ' selected' : '' ?>>Shared Occupancy — half the room rate per person</option>
                            </select>
                        </label>
                        <div class="booking-date-fields">
                            <label class="public-field"><span>Move-in date</span><input type="date" name="check_in_date" min="<?= public_escape($currentDate) ?>" value="<?= public_escape($_POST['check_in_date'] ?? '') ?>" required></label>
                            <label class="public-field"><span>Move-out date <small>(optional)</small></span><input type="date" name="check_out_date" min="<?= public_escape($currentDate) ?>" value="<?= public_escape($_POST['check_out_date'] ?? '') ?>"></label>
                        </div>
                        <button class="button" type="submit">Submit Booking Request</button>
                        <p class="form-note">Your request is pending until an administrator approves it.</p>
                    </form>
                <?php else: ?>
                    <a class="button room-request-button" href="<?= public_escape($requestHref) ?>">Sign in to Request Booking</a>
                <?php endif; ?>
            <?php else: ?>
                <p class="room-unavailable-note">This room is <?= $roomStatus === 'Maintenance' ? 'under maintenance' : public_escape(strtolower($roomStatus)) ?> and cannot be booked at this time.</p>
            <?php endif; ?>
            <a class="text-link" href="rooms.php">← Back to all rooms</a>
        </div>
    </section>
    <?php public_render_contact_section($settings); ?>
<?php else: ?>
    <section class="room-list" aria-label="Dormitory rooms">
        <?php if (!$rooms): ?>
            <p class="public-notice">No rooms are currently listed. Please check back later or contact the dormitory.</p>
        <?php endif; ?>
        <?php foreach ($rooms as $room): ?>
            <?php
            $roomStatus = (string) $room['effective_status'];
            $canRequestRoom = $roomStatus === 'Available' && (int) $room['available_beds'] > 0;
            $roomCapacity = (int) $room['capacity'];
            $coverPhoto = $photosByRoom[(int) $room['room_id']][0] ?? null;
            $coverPhotoIsIllustrative = $coverPhoto === null;
            $coverPhotoSrc = $coverPhotoIsIllustrative
                ? '../public/images/service-accommodation.jpg'
                : 'room_photo.php?photo_id=' . (int) $coverPhoto['photo_id'];
            $roomDescription = trim((string) ($room['description'] ?? ''));
            ?>
            <article class="public-room-card">
                <a class="public-room-card-main" href="rooms.php?room=<?= (int) $room['room_id'] ?>" aria-label="View Room <?= public_escape($room['room_number']) ?>">
                    <div class="public-room-photo">
                        <img src="<?= public_escape($coverPhotoSrc) ?>" alt="<?= $coverPhotoIsIllustrative ? 'Illustrative student accommodation photograph' : 'Room ' . public_escape($room['room_number']) . ' cover photograph' ?>" loading="lazy">
                        <span class="availability-badge status-<?= public_escape(strtolower($roomStatus)) ?>"><?= public_escape($roomStatus) ?></span>
                        <?php if ($coverPhotoIsIllustrative): ?><span class="image-disclosure">Illustrative photo</span><?php endif; ?>
                    </div>
                    <div class="public-room-card-content">
                        <h2>Room <?= public_escape($room['room_number']) ?></h2>
                        <p><?= $roomCapacity ?> <?= $roomCapacity === 1 ? 'bed' : 'beds' ?> · <?= (int) $room['available_beds'] ?> <?= (int) $room['available_beds'] === 1 ? 'bed' : 'beds' ?> available</p>
                        <?php if ($roomDescription !== ''): ?><p class="room-list-description"><?= public_escape($roomDescription) ?></p><?php endif; ?>
                        <p class="room-list-rent">₱<?= number_format((float) $room['monthly_rent'], 2) ?> <span>/ room / month</span></p>
                        <p class="room-list-occupancy">Single Occupancy: ₱<?= number_format((float) $room['monthly_rent'], 2) ?> / month · Shared Occupancy: ₱<?= number_format((float) Room::calculateStudentRent((string) $room['monthly_rent'], 'Shared Room'), 2) ?> / person / month</p>
                    </div>
                </a>
                <div class="public-room-card-actions">
                    <a class="text-link" href="rooms.php?room=<?= (int) $room['room_id'] ?>">View Room <span aria-hidden="true">→</span></a>
                    <?php if ($canRequestRoom): ?>
                        <?php if (($_SESSION['role'] ?? '') === 'student' && !empty($_SESSION['user_id'])): ?>
                            <a class="button" href="rooms.php?room=<?= (int) $room['room_id'] ?>#request-booking">Request Booking</a>
                        <?php else: ?>
                            <a class="button" href="../access/login.php?room_id=<?= (int) $room['room_id'] ?>">Request Booking</a>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </section>
    <?php public_render_contact_section($settings); ?>
<?php endif; ?>
</main>
<script>
document.querySelectorAll('[data-room-gallery]').forEach((gallery) => {
    const mainImage = gallery.querySelector('[data-gallery-main-image]');
    const lightbox = gallery.querySelector('[data-gallery-lightbox]');
    const lightboxImage = gallery.querySelector('[data-gallery-lightbox-image]');
    const thumbnails = gallery.querySelectorAll('[data-gallery-thumbnail]');

    thumbnails.forEach((thumbnail) => {
        thumbnail.addEventListener('click', () => {
            mainImage.src = thumbnail.dataset.src;
            mainImage.alt = thumbnail.dataset.alt;
            lightboxImage.src = thumbnail.dataset.src;
            lightboxImage.alt = thumbnail.dataset.alt;
            gallery.querySelectorAll('.image-disclosure').forEach((label) => label.remove());
            if (thumbnail.dataset.illustrative === 'true') {
                const label = document.createElement('span');
                label.className = 'image-disclosure';
                label.textContent = 'Illustrative photo';
                gallery.querySelector('.room-gallery-main').append(label);
            }
            thumbnails.forEach((item) => {
                const active = item === thumbnail;
                item.classList.toggle('active', active);
                item.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
        });
    });

    gallery.querySelector('[data-gallery-open]').addEventListener('click', () => lightbox.showModal());
    gallery.querySelector('[data-gallery-close]').addEventListener('click', () => lightbox.close());
    lightbox.addEventListener('click', (event) => {
        if (event.target === lightbox) lightbox.close();
    });
});
</script>
<?php include __DIR__ . '/../partials/public-footer.php'; ?>
