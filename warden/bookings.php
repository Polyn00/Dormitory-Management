<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../partials/icons.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/booking.php';

require_login('admin');

$connection = Database::connect();
if (empty($_SESSION['booking_csrf_token'])) {
    $_SESSION['booking_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['booking_csrf_token'];
$flash = $_SESSION['booking_flash'] ?? null;
unset($_SESSION['booking_flash']);

$students = Booking::getStudents($connection);
$rooms = Booking::getRooms($connection);
$studentIds = array_map('strval', array_column($students, 'student_id'));
$roomIds = array_map('strval', array_column($rooms, 'room_id'));
$supportsRejected = Booking::supportsRejectedStatus($connection);
$currentDate = Booking::currentDate($connection);
$errors = [];
$validActions = ['view', 'edit', 'approve', 'reject', 'release'];
$panelAction = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? (isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '')
    : (isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '');
if (!in_array($panelAction, $validActions, true)) {
    $panelAction = '';
}

$parseId = static function ($value): int {
    if (!is_string($value) && !is_int($value)) {
        return 0;
    }

    $id = filter_var($value, FILTER_VALIDATE_INT);
    return $id !== false && $id > 0 ? (int) $id : 0;
};
$readString = static function (array $source, string $key): string {
    return isset($source[$key]) && is_string($source[$key]) ? trim($source[$key]) : '';
};
$parseDate = static function (string $value): ?string {
    if ($value === '') {
        return null;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if ($date === false
        || ($dateErrors !== false
            && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $date->format('Y-m-d') !== $value) {
        return null;
    }

    return $value;
};

$bookingId = 0;
$selectedBooking = null;
$formBooking = [
    'student_id' => '',
    'room_id' => '',
    'occupancy_type' => '',
    'booking_date' => $currentDate,
    'check_in_date' => '',
    'check_out_date' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $readString($_POST, 'csrf_token');
    if (!hash_equals($csrfToken, $submittedToken)) {
        $errors[] = 'Your session token has expired. Reload the page and try again.';
    } elseif ($panelAction === 'edit') {
        $bookingId = $parseId($_POST['booking_id'] ?? 0);
        $studentId = $parseId($_POST['student_id'] ?? 0);
        $roomId = $parseId($_POST['room_id'] ?? 0);
        $occupancyType = $readString($_POST, 'occupancy_type');
        $bookingDateInput = $readString($_POST, 'booking_date');
        $checkInInput = $readString($_POST, 'check_in_date');
        $checkOutInput = $readString($_POST, 'check_out_date');
        $bookingDate = $parseDate($bookingDateInput);
        $checkInDate = $parseDate($checkInInput);
        $checkOutDate = $parseDate($checkOutInput);
        $formBooking = [
            'student_id' => (string) $studentId,
            'room_id' => (string) $roomId,
            'occupancy_type' => $occupancyType,
            'booking_date' => $bookingDateInput,
            'check_in_date' => $checkInInput,
            'check_out_date' => $checkOutInput,
        ];

        if ($bookingId < 1) {
            $errors[] = 'The booking to edit could not be identified.';
        }
        if (!in_array((string) $studentId, $studentIds, true)) {
            $errors[] = 'Select an existing student.';
        }
        if (!in_array((string) $roomId, $roomIds, true)) {
            $errors[] = 'Select an existing room.';
        }
        if (!in_array($occupancyType, Room::occupancyTypes(), true)) {
            $errors[] = 'Select Private Room or Shared Room.';
        }
        if ($bookingDate === null || $bookingDate > $currentDate) {
            $errors[] = 'Booking date must be a valid date no later than today.';
        }
        if ($checkInInput !== '' && $checkInDate === null) {
            $errors[] = 'Enter a valid move-in date.';
        }
        if ($checkOutInput !== '' && $checkOutDate === null) {
            $errors[] = 'Enter a valid move-out date.';
        }
        if ($checkInDate !== null && $bookingDate !== null && $checkInDate < $bookingDate) {
            $errors[] = 'Move-in date cannot be before the booking date.';
        }
        $dateStart = $checkInDate ?? $bookingDate;
        if ($checkOutDate !== null && $dateStart !== null && $checkOutDate <= $dateStart) {
            $errors[] = 'Move-out date must be after the move-in date.';
        }

        if ($errors === []) {
            try {
                Booking::update($connection, $bookingId, [
                    'student_id' => $studentId,
                    'room_id' => $roomId,
                    'occupancy_type' => $occupancyType,
                    'booking_date' => $bookingDate,
                    'check_in_date' => $checkInDate,
                    'check_out_date' => $checkOutDate,
                ]);
                $_SESSION['booking_flash'] = [
                    'type' => 'success',
                    'message' => 'Booking details updated successfully.',
                ];
                header('Location: bookings.php');
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Booking update database error: ' . $exception->getMessage());
                $errors[] = 'The booking could not be updated because of a database error.';
            }
        }
    } elseif (in_array($panelAction, ['approve', 'reject', 'release'], true)) {
        $bookingId = $parseId($_POST['booking_id'] ?? 0);
        if ($bookingId < 1) {
            $errors[] = 'The booking to update could not be identified.';
        } elseif ($readString($_POST, 'confirm_action') !== 'yes') {
            $errors[] = 'Confirm the requested booking action before continuing.';
        } else {
            try {
                if ($panelAction === 'approve') {
                    Booking::approve($connection, $bookingId);
                } elseif ($panelAction === 'reject') {
                    Booking::reject($connection, $bookingId);
                } else {
                    Booking::releaseApprovedReservation($connection, $bookingId);
                }

                $successMessage = [
                    'approve' => 'Booking approved successfully.',
                    'reject' => 'Booking rejected.',
                    'release' => 'Approved reservation released. The booking record remains in history.',
                ];
                $_SESSION['booking_flash'] = [
                    'type' => 'success',
                    'message' => $successMessage[$panelAction],
                ];
                header('Location: bookings.php');
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Booking status update database error: ' . $exception->getMessage());
                $errors[] = 'The booking status could not be updated because of a database error.';
            }
        }
    } else {
        $errors[] = 'The requested booking action is invalid.';
    }
}

if ($panelAction !== '') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        $bookingId = $parseId($_GET['id'] ?? 0);
    }

    if ($bookingId > 0) {
        $selectedBooking = Booking::find($connection, $bookingId);
    }

    if ($selectedBooking === null) {
        $errors[] = 'The requested booking could not be found.';
        $panelAction = '';
    } elseif (($panelAction === 'edit' && !Booking::canEdit($selectedBooking))
        || ($panelAction === 'approve' && $selectedBooking['stored_status'] !== 'Pending')
        || ($panelAction === 'reject'
            && (!$supportsRejected || $selectedBooking['stored_status'] !== 'Pending'))
        || ($panelAction === 'release' && !Booking::canReleaseReservation($selectedBooking))) {
        $errors[] = $panelAction === 'reject' && !$supportsRejected
            ? 'The Rejected status is not available until the database migration is applied.'
            : 'This action is not available for the booking’s current status.';
        $panelAction = '';
    } elseif ($panelAction === 'edit' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        $formBooking = [
            'student_id' => (string) $selectedBooking['student_id'],
            'room_id' => (string) $selectedBooking['room_id'],
            'occupancy_type' => (string) ($selectedBooking['occupancy_type'] ?? ''),
            'booking_date' => $selectedBooking['booking_date'],
            'check_in_date' => $selectedBooking['check_in_date'] ?? '',
            'check_out_date' => $selectedBooking['check_out_date'] ?? '',
        ];
    }
}

$search = $readString($_GET, 'search');
$statusFilter = $readString($_GET, 'status');
if (!in_array($statusFilter, Booking::statuses(), true)
    || ($statusFilter === 'Rejected' && !$supportsRejected)) {
    $statusFilter = '';
}
$roomFilter = $parseId($_GET['room_id'] ?? 0);
if ($roomFilter > 0 && !in_array((string) $roomFilter, $roomIds, true)) {
    $roomFilter = 0;
}
$bookingDateFilterInput = $readString($_GET, 'booking_date');
$bookingDateFilter = $parseDate($bookingDateFilterInput);
if ($bookingDateFilter === null) {
    $bookingDateFilterInput = '';
}

$bookingStats = Booking::getStats($connection);
$bookings = Booking::getBookings($connection, [
    'search' => $search,
    'status' => $statusFilter,
    'room_id' => $roomFilter,
    'booking_date' => $bookingDateFilter,
]);

$pageTitle = 'Booking Management';
$pageSubtitle = 'Manage student booking requests, room reservations, and booking status.';
$activePage = 'bookings';
$extraCss = 'dashboard.css';

include __DIR__ . '/../partials/header.php';
?>

<div class="rooms-page bookings-page">
    <?php if (is_array($flash)): ?>
        <div class="room-notice <?= $flash['type'] === 'success' ? 'success' : 'error' ?>" role="status">
            <?= htmlspecialchars($flash['message'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if (!$supportsRejected): ?>
        <div class="room-notice" role="status">
            Rejection is disabled until the database migration is applied. Pending, Approved, and Cancelled bookings remain available.
        </div>
    <?php endif; ?>

    <?php foreach ($errors as $error): ?>
        <div class="room-notice error" role="alert">
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endforeach; ?>

    <section class="area-cards">
        <div class="cards room-stats booking-stats">
            <div class="card sky">
                <div class="card-icon"><?= icon('bookings') ?></div>
                <div class="card-info"><p>Total Bookings</p><h2><?= number_format((int) $bookingStats['total_bookings']) ?></h2></div>
            </div>
            <div class="card lime">
                <div class="card-icon"><?= icon('requests') ?></div>
                <div class="card-info"><p>Pending Requests</p><h2><?= number_format((int) $bookingStats['pending_requests']) ?></h2></div>
            </div>
            <div class="card lavender">
                <div class="card-icon"><?= icon('check') ?></div>
                <div class="card-info"><p>Approved Bookings</p><h2><?= number_format((int) $bookingStats['approved_bookings']) ?></h2></div>
            </div>
            <div class="card amber">
                <div class="card-icon"><?= icon('reject') ?></div>
                <div class="card-info"><p>Rejected Bookings</p><h2><?= number_format((int) $bookingStats['rejected_bookings']) ?></h2></div>
            </div>
        </div>
    </section>

    <?php if ($panelAction !== '' && $selectedBooking !== null): ?>
        <?php
        $bookingStatusClass = strtolower((string) $selectedBooking['effective_status']);
        $studentName = (string) $selectedBooking['student_name'];
        $roomNumber = (string) $selectedBooking['room_number'];
        ?>

        <?php if ($panelAction === 'view'): ?>
            <dialog class="record-dialog" data-open-on-load="true" aria-labelledby="booking-view-title">
                <section class="panel room-context-panel booking-dialog-panel">
                    <div class="panel-head">
                        <div>
                            <h2 id="booking-view-title">Booking #<?= (int) $selectedBooking['booking_id'] ?></h2>
                            <p>Booking details, student information, and room request.</p>
                        </div>
                        <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                    </div>
                    <dl class="room-details-grid booking-details-grid">
                        <div><dt>Student</dt><dd><?= htmlspecialchars($studentName, ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Contact Number</dt><dd><?= htmlspecialchars($selectedBooking['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Requested Room</dt><dd><?= htmlspecialchars($roomNumber, ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Currently Assigned Room</dt><dd><?= htmlspecialchars($selectedBooking['assigned_room_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Booking Date</dt><dd><?= htmlspecialchars($selectedBooking['booking_date'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Move-in Date</dt><dd><?= htmlspecialchars($selectedBooking['check_in_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Move-out Date</dt><dd><?= htmlspecialchars($selectedBooking['check_out_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Room Capacity</dt><dd><?= number_format((int) $selectedBooking['room_capacity']) ?> beds</dd></div>
                        <div><dt>Occupancy Type</dt><dd><?= htmlspecialchars($selectedBooking['occupancy_type'] ?? 'Needs review', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Full Room Rate</dt><dd>₱<?= number_format((float) ($selectedBooking['room_monthly_rent'] ?? $selectedBooking['monthly_rent']), 2) ?></dd></div>
                        <div><dt>Student Monthly Rent</dt><dd><?= $selectedBooking['student_monthly_rent'] === null ? 'Needs agreement review' : '₱' . number_format((float) $selectedBooking['student_monthly_rent'], 2) ?></dd></div>
                        <div><dt>Booking Status</dt><dd><span class="booking-status <?= htmlspecialchars($bookingStatusClass, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($selectedBooking['effective_status'], ENT_QUOTES, 'UTF-8') ?></span></dd></div>
                    </dl>
                    <?php if (Booking::canReleaseReservation($selectedBooking)): ?>
                        <div class="room-form-actions booking-detail-actions">
                            <a class="room-button room-button-danger" href="bookings.php?action=release&amp;id=<?= (int) $selectedBooking['booking_id'] ?>">
                                <?= icon('delete') ?><span>Release Reservation</span>
                            </a>
                        </div>
                    <?php endif; ?>
                </section>
            </dialog>
        <?php elseif ($panelAction === 'edit'): ?>
            <dialog class="record-dialog" data-open-on-load="true" aria-labelledby="booking-edit-title">
                <section class="panel room-context-panel booking-dialog-panel">
                    <div class="panel-head">
                        <div>
                            <h2 id="booking-edit-title">Edit Booking #<?= (int) $selectedBooking['booking_id'] ?></h2>
                            <p>Update the student, room, and booking dates.</p>
                        </div>
                        <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                    </div>
                    <form method="post" action="bookings.php" class="room-form">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="edit">
                        <input type="hidden" name="booking_id" value="<?= (int) $selectedBooking['booking_id'] ?>">
                        <div class="room-form-grid booking-form-grid">
                            <label class="room-field" for="booking-student">
                                <span>Student</span>
                                <select id="booking-student" name="student_id" required>
                                    <?php foreach ($students as $student): ?>
                                        <option value="<?= (int) $student['student_id'] ?>" <?= $formBooking['student_id'] === (string) $student['student_id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($student['student_name'], ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="room-field" for="booking-room">
                                <span>Requested Room</span>
                                <select id="booking-room" name="room_id" required>
                                    <?php foreach ($rooms as $room): ?>
                                        <?php
                                        $currentBookingBeds = $selectedBooking !== null && (int) $selectedBooking['room_id'] === (int) $room['room_id']
                                            ? (($selectedBooking['occupancy_type'] ?? '') === 'Private Room' ? 2 : 1)
                                            : 0;
                                        $availableForEdit = (int) $room['available_beds'] + $currentBookingBeds;
                                        ?>
                                        <option value="<?= (int) $room['room_id'] ?>" data-room-rent="<?= htmlspecialchars((string) $room['monthly_rent'], ENT_QUOTES, 'UTF-8') ?>" data-room-status="<?= htmlspecialchars($room['effective_status'], ENT_QUOTES, 'UTF-8') ?>" data-shared-beds="<?= min(2, $availableForEdit) ?>" data-private-beds="<?= $availableForEdit >= 2 ? '2' : '0' ?>" <?= $formBooking['room_id'] === (string) $room['room_id'] ? 'selected' : '' ?>>
                                            Room <?= htmlspecialchars($room['room_number'], ENT_QUOTES, 'UTF-8') ?> · <?= min(2, (int) $room['capacity']) ?> beds · <?= htmlspecialchars($room['effective_status'], ENT_QUOTES, 'UTF-8') ?> · ₱<?= number_format((float) $room['monthly_rent'], 2) ?> full room rate
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="room-field" for="booking-occupancy-type">
                                <span>Occupancy Type</span>
                                <select id="booking-occupancy-type" name="occupancy_type" required>
                                    <option value="">Select occupancy type</option>
                                    <?php foreach (Room::occupancyTypes() as $occupancyType): ?>
                                        <option value="<?= htmlspecialchars($occupancyType, ENT_QUOTES, 'UTF-8') ?>" <?= $formBooking['occupancy_type'] === $occupancyType ? 'selected' : '' ?>><?= htmlspecialchars($occupancyType, ENT_QUOTES, 'UTF-8') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <p class="room-muted booking-rent-preview" id="booking-rent-preview" aria-live="polite">Choose an occupancy type and room to calculate this student’s monthly rent.</p>
                            <label class="room-field" for="booking-date">
                                <span>Booking Date</span>
                                <input id="booking-date" name="booking_date" type="date" max="<?= htmlspecialchars($currentDate, ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($formBooking['booking_date'], ENT_QUOTES, 'UTF-8') ?>" required>
                            </label>
                            <label class="room-field" for="booking-check-in">
                                <span>Requested Move-in</span>
                                <input id="booking-check-in" name="check_in_date" type="date" value="<?= htmlspecialchars($formBooking['check_in_date'], ENT_QUOTES, 'UTF-8') ?>">
                            </label>
                            <label class="room-field" for="booking-check-out">
                                <span>Requested Move-out</span>
                                <input id="booking-check-out" name="check_out_date" type="date" value="<?= htmlspecialchars($formBooking['check_out_date'], ENT_QUOTES, 'UTF-8') ?>">
                            </label>
                        </div>
                        <div class="room-form-actions">
                            <button class="room-button room-button-primary" type="submit"><?= icon('edit') ?><span>Save Booking</span></button>
                        </div>
                    </form>
                </section>
            </dialog>
        <?php else: ?>
            <?php
            $confirmHeading = [
                'approve' => 'Approve Booking?',
                'reject' => 'Reject Booking?',
                'release' => 'Release Approved Reservation?',
            ][$panelAction];
            $confirmMessage = [
                'approve' => 'The system will recheck date conflicts and room capacity before approval.',
                'reject' => 'This request will be marked Rejected. It can no longer be approved.',
                'release' => 'Confirm that the customer no longer plans to proceed. The reservation will be released, and the booking will remain in history as Cancelled.',
            ][$panelAction];
            ?>
            <dialog class="record-dialog" data-open-on-load="true" aria-labelledby="booking-confirm-title">
                <section class="panel room-context-panel booking-dialog-panel booking-confirm-panel">
                    <div class="panel-head">
                        <div>
                            <h2 id="booking-confirm-title"><?= htmlspecialchars($confirmHeading, ENT_QUOTES, 'UTF-8') ?></h2>
                            <p>Booking #<?= (int) $selectedBooking['booking_id'] ?> · <?= htmlspecialchars($studentName, ENT_QUOTES, 'UTF-8') ?> · Room <?= htmlspecialchars($roomNumber, ENT_QUOTES, 'UTF-8') ?></p>
                        </div>
                        <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                    </div>
                    <p><?= htmlspecialchars($confirmMessage, ENT_QUOTES, 'UTF-8') ?></p>
                    <form method="post" action="bookings.php" class="room-form-actions">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="<?= htmlspecialchars($panelAction, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="booking_id" value="<?= (int) $selectedBooking['booking_id'] ?>">
                        <?php if ($panelAction === 'release'): ?>
                            <label class="booking-release-confirm"><input type="checkbox" name="confirm_action" value="yes" required><span>I confirmed the customer has withdrawn this reservation.</span></label>
                        <?php else: ?>
                            <input type="hidden" name="confirm_action" value="yes">
                        <?php endif; ?>
                        <button class="room-button <?= $panelAction === 'approve' ? 'room-button-primary' : 'room-button-danger' ?>" type="submit">
                            <?= icon($panelAction === 'approve' ? 'check' : ($panelAction === 'reject' ? 'reject' : 'delete')) ?>
                            <span><?= $panelAction === 'release' ? 'Release Reservation' : htmlspecialchars(ucfirst($panelAction) . ' Booking', ENT_QUOTES, 'UTF-8') ?></span>
                        </button>
                        <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Keep Booking</button>
                    </form>
                </section>
            </dialog>
        <?php endif; ?>
    <?php endif; ?>

    <section class="panel room-list-panel">
        <div class="panel-head room-list-heading">
            <div>
                <h2>Booking Records</h2>
                <p><?= number_format(count($bookings)) ?> booking(s) shown</p>
            </div>
        </div>

        <form method="get" action="bookings.php" class="room-filter-form booking-filter-form">
            <label class="room-field room-search-field" for="booking-search">
                <span>Search student or booking ID</span>
                <input id="booking-search" name="search" type="search" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" placeholder="Student name or ID">
            </label>
            <label class="room-field" for="booking-status-filter">
                <span>Booking status</span>
                <select id="booking-status-filter" name="status">
                    <option value="">All statuses</option>
                    <?php foreach (Booking::statuses() as $status): ?>
                        <?php if ($status !== 'Rejected' || $supportsRejected): ?>
                            <option value="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>" <?= $statusFilter === $status ? 'selected' : '' ?>>
                                <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="room-field" for="booking-room-filter">
                <span>Room</span>
                <select id="booking-room-filter" name="room_id">
                    <option value="">All rooms</option>
                    <?php foreach ($rooms as $room): ?>
                        <option value="<?= (int) $room['room_id'] ?>" <?= $roomFilter === (int) $room['room_id'] ? 'selected' : '' ?>>
                            Room <?= htmlspecialchars($room['room_number'], ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="room-field" for="booking-date-filter">
                <span>Booking date</span>
                <input id="booking-date-filter" name="booking_date" type="date" value="<?= htmlspecialchars($bookingDateFilterInput, ENT_QUOTES, 'UTF-8') ?>">
            </label>
            <button class="room-button room-button-secondary" type="submit"><?= icon('search') ?><span>Filter</span></button>
            <?php if ($search !== '' || $statusFilter !== '' || $roomFilter > 0 || $bookingDateFilterInput !== ''): ?>
                <a class="room-button room-button-secondary" href="bookings.php">Clear</a>
            <?php endif; ?>
        </form>

        <div class="table-container">
            <table class="room-table booking-table">
                <thead>
                    <tr>
                        <th>Booking ID</th>
                        <th>Student</th>
                        <th>Room</th>
                        <th>Occupancy / Rent</th>
                        <th>Booking Date</th>
                        <th>Move-in</th>
                        <th>Move-out</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($bookings === []): ?>
                        <tr><td class="empty" colspan="9">No bookings match your filters.</td></tr>
                    <?php else: ?>
                        <?php foreach ($bookings as $booking): ?>
                            <?php
                            $rowStatus = (string) $booking['effective_status'];
                            $rowStatusClass = strtolower($rowStatus);
                            $rowActions = [
                                'view' => 'bookings.php?action=view&id=' . (int) $booking['booking_id'],
                            ];
                            if ($booking['stored_status'] === 'Pending') {
                                $rowActions['approve'] = 'bookings.php?action=approve&id=' . (int) $booking['booking_id'];
                                if ($supportsRejected) {
                                    $rowActions['reject'] = 'bookings.php?action=reject&id=' . (int) $booking['booking_id'];
                                }
                                $rowActions['edit'] = 'bookings.php?action=edit&id=' . (int) $booking['booking_id'];
                            } elseif ($booking['stored_status'] === 'Approved' && $rowStatus === 'Approved') {
                                $rowActions['edit'] = 'bookings.php?action=edit&id=' . (int) $booking['booking_id'];
                            }
                            ?>
                            <tr>
                                <td><strong>#<?= (int) $booking['booking_id'] ?></strong></td>
                                <td>
                                    <strong><?= htmlspecialchars($booking['student_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <small class="booking-subtext"><?= htmlspecialchars($booking['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></small>
                                </td>
                                <td><?= htmlspecialchars($booking['room_number'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($booking['occupancy_type'] ?? 'Needs review', ENT_QUOTES, 'UTF-8') ?><small class="booking-subtext"><?= $booking['student_monthly_rent'] === null ? 'Rent not reviewed' : '₱' . number_format((float) $booking['student_monthly_rent'], 2) . ' / month' ?></small></td>
                                <td><?= htmlspecialchars($booking['booking_date'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($booking['check_in_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($booking['check_out_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><span class="booking-status <?= htmlspecialchars($rowStatusClass, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($rowStatus, ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td>
                                    <button
                                        class="room-icon-button record-actions-trigger"
                                        type="button"
                                        aria-label="Actions for booking #<?= (int) $booking['booking_id'] ?>"
                                        aria-haspopup="menu"
                                        aria-expanded="false"
                                        aria-controls="record-action-menu"
                                        <?php foreach ($rowActions as $action => $url): ?>
                                            data-url-<?= htmlspecialchars($action, ENT_QUOTES, 'UTF-8') ?>="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>"
                                        <?php endforeach; ?>
                                        title="Actions">
                                        <?= icon('more', 16) ?>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="record-action-menu" id="record-action-menu" role="menu" aria-label="Booking actions" hidden>
            <a href="#" role="menuitem" data-record-action="view"><?= icon('view', 16) ?><span>View Details</span></a>
            <a href="#" role="menuitem" data-record-action="approve"><?= icon('check', 16) ?><span>Approve</span></a>
            <a class="danger" href="#" role="menuitem" data-record-action="reject"><?= icon('reject', 16) ?><span>Reject</span></a>
            <a href="#" role="menuitem" data-record-action="edit"><?= icon('edit', 16) ?><span>Edit</span></a>
        </div>
    </section>
</div>

<?php include __DIR__ . '/../partials/footer.php'; ?>
