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

$rooms = Booking::getRooms($connection);
$roomIds = array_map('strval', array_column($rooms, 'room_id'));
$supportsRejected = Booking::supportsRejectedStatus($connection);
$currentDate = Booking::currentDate($connection);
$errors = [];
$validActions = ['view', 'approve', 'reject', 'release', 'review', 'move-in', 'reschedule', 'date-review'];
$panelAction = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? (isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '')
    : (isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '');
$retiredEdit = $panelAction === 'edit';
if ($retiredEdit) {
    http_response_code(410);
    $errors[] = 'Edit Booking has been removed. Use the actions available for the booking’s current status.';
}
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
$parseDate = [DormDate::class, 'parse'];

$identityClass = static fn(string $status): string => match ($status) {
    'Verified' => 'approved',
    'Rejected', 'Account disabled' => 'rejected',
    default => 'pending',
};
$identityReviewUrl = static fn(int $id): string => 'students.php?review_for_booking=' . $id . '#pending-registrations-title';
$bookingId = 0;
$selectedBooking = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$retiredEdit) {
    $bookingId = $parseId($_POST['booking_id'] ?? 0);
    $submittedToken = $readString($_POST, 'csrf_token');
    if (!hash_equals($csrfToken, $submittedToken)) {
        $errors[] = 'Your session token has expired. Reload the page and try again.';
    } elseif (in_array($panelAction, ['review', 'move-in', 'reschedule', 'date-review'], true)) {
        try {
            if ($panelAction === 'review') {
                Booking::correctOccupancy($connection, $bookingId, (int) $_SESSION['user_id'],
                    $readString($_POST, 'occupancy_type'), $readString($_POST, 'correction_reason'),
                    $readString($_POST, 'discussed') === 'yes', $readString($_POST, 'agreement_snapshot'));
                $message = 'Occupancy corrected. The reservation is ready for actual move-in review.';
            } elseif ($panelAction === 'reschedule') {
                Booking::reschedule($connection, $bookingId, (int) $_SESSION['user_id'],
                    $readString($_POST, 'scheduled_date'), $readString($_POST, 'reschedule_reason'),
                    $readString($_POST, 'previous_date'));
                $message = 'Move-in rescheduled and the student notified.';
            } elseif ($panelAction === 'date-review') {
                Booking::recordHistoricalDateReview($connection, $bookingId, (int) $_SESSION['user_id'],
                    $readString($_POST, 'proposed_actual_date'), $readString($_POST, 'date_review_note'));
                $message = 'Historical date review recorded in the booking history.';
            } else {
                if ($readString($_POST, 'confirm_action') !== 'yes') {
                    throw new DomainException('Confirm that the student has actually moved into the requested room.');
                }
                Booking::confirmActualMoveIn($connection, $bookingId, (int) $_SESSION['user_id'],
                    $readString($_POST, 'effective_date'), $readString($_POST, 'agreement_snapshot'));
                $message = 'Actual move-in confirmed and room assignment updated.';
            }
            $_SESSION['booking_flash'] = ['type' => 'success', 'message' => $message];
            header('Location: bookings.php?action=view&id=' . $bookingId, true, 303);
            exit;
        } catch (DomainException $exception) {
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Booking occupancy workflow: ' . $exception->getMessage());
            $errors[] = 'The booking could not be updated. Reload the booking and try again.';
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
    } elseif (($panelAction === 'approve' && $selectedBooking['stored_status'] !== 'Pending')
        || ($panelAction === 'reject'
            && (!$supportsRejected || $selectedBooking['stored_status'] !== 'Pending'))
        || ($panelAction === 'release' && !Booking::canReleaseReservation($selectedBooking))
        || ($panelAction === 'review' && !Booking::requiresOccupancyReview($selectedBooking))
        || ($panelAction === 'reschedule' && !Booking::canReschedule($selectedBooking))
        || ($panelAction === 'date-review' && $selectedBooking['stored_status'] !== 'Approved')
        || ($panelAction === 'move-in' && !Booking::canConfirmActualMoveIn($selectedBooking))) {
        $errors[] = $panelAction === 'reject' && !$supportsRejected
            ? 'The Rejected status is not available until the database migration is applied.'
            : 'This action is not available for the booking’s current status.';
        $panelAction = '';
    } elseif ($panelAction === 'approve' && $selectedBooking['identity_status'] !== 'Verified') {
        $panelAction = 'view';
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
    if ($bookingDateFilterInput !== '') $errors[] = 'Enter a valid booking date to filter the records.';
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

    <?php foreach (in_array($panelAction, ['review', 'move-in', 'reschedule', 'date-review'], true) ? [] : $errors as $error): ?>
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
                            <h2 id="booking-view-title">Booking Details · #<?= (int) $selectedBooking['booking_id'] ?></h2>
                            <p>Booking details, student information, and room request.</p>
                        </div>
                        <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                    </div>
                    <dl class="room-details-grid booking-details-grid">
                        <div><dt>Student</dt><dd><?= htmlspecialchars($studentName, ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Contact Number</dt><dd><?= htmlspecialchars($selectedBooking['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Identity Verification</dt><dd><span class="booking-status <?= $identityClass($selectedBooking['identity_status']) ?>"><?= htmlspecialchars($selectedBooking['identity_status']) ?></span></dd></div>
                        <div><dt>Requested Room</dt><dd><?= htmlspecialchars($roomNumber, ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Currently Assigned Room</dt><dd><?= htmlspecialchars($selectedBooking['assigned_room_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Booking Date</dt><dd><?= htmlspecialchars($selectedBooking['booking_date'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Scheduled Move-in</dt><dd><?= htmlspecialchars($selectedBooking['check_in_date'] ?? $selectedBooking['booking_date'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Actual Move-in Date</dt><dd><?= htmlspecialchars($selectedBooking['actual_check_in_date'] ?? 'Not recorded') ?></dd></div>
                        <div><dt>Legacy Expected Move-out</dt><dd><?= htmlspecialchars($selectedBooking['check_out_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Actual Move-out Date</dt><dd><?= htmlspecialchars($selectedBooking['actual_check_out_date'] ?? 'Not recorded') ?></dd></div>
                        <div><dt>Room Capacity</dt><dd><?= number_format((int) $selectedBooking['room_capacity']) ?> beds</dd></div>
                        <div><dt>Occupancy Type</dt><dd><?= htmlspecialchars($selectedBooking['occupancy_type'] ?? 'Needs review', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Full Room Rate</dt><dd>₱<?= number_format((float) ($selectedBooking['room_monthly_rent'] ?? $selectedBooking['monthly_rent']), 2) ?></dd></div>
                        <div><dt>Student Monthly Rent</dt><dd><?= $selectedBooking['student_monthly_rent'] === null ? 'Needs agreement review' : '₱' . number_format((float) $selectedBooking['student_monthly_rent'], 2) ?></dd></div>
                        <div><dt>Booking Status</dt><dd><span class="booking-status <?= htmlspecialchars($bookingStatusClass, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($selectedBooking['effective_status'], ENT_QUOTES, 'UTF-8') ?></span></dd></div>
                    </dl>
                    <?php foreach (Booking::occupancyReviews($connection, $bookingId) as $review): ?>
                        <div class="room-notice">
                            <strong>Occupancy correction · <?= htmlspecialchars($review['reviewed_at']) ?> · <?= htmlspecialchars($review['username'] ?? ('Admin #' . $review['changed_by'])) ?></strong>
                            <p><?= htmlspecialchars($review['original_occupancy'] ?? 'Unrecorded occupancy') ?> (<?= $review['original_student_rent'] !== null ? '₱' . number_format((float) $review['original_student_rent'], 2) : 'Rent unrecorded' ?>)
                                → <?= htmlspecialchars($review['revised_occupancy']) ?> (₱<?= number_format((float) $review['revised_student_rent'], 2) ?> per month).</p>
                            <p><?= htmlspecialchars($review['correction_reason']) ?></p>
                            <?php if ($review['actual_move_in'] !== null): ?><p>Actual move-in confirmed for <?= htmlspecialchars($review['actual_move_in']) ?>.</p><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <?php foreach (Booking::historicalDateReviews($connection, $bookingId) as $dateReview): ?>
                        <div class="room-notice">
                            <strong>Historical date review · <?= htmlspecialchars($dateReview['reviewed_at']) ?> · <?= htmlspecialchars($dateReview['username'] ?? ('Admin #' . $dateReview['reviewed_by'])) ?></strong>
                            <p>Recorded actual move-in <?= htmlspecialchars($dateReview['recorded_actual_date'] ?? 'none') ?>. Reported date <?= htmlspecialchars($dateReview['proposed_actual_date']) ?>.</p>
                            <p><?= htmlspecialchars($dateReview['review_note']) ?></p>
                        </div>
                    <?php endforeach; ?>
                    <?php foreach (Booking::scheduleHistory($connection, $bookingId) as $change): ?>
                        <div class="room-notice">
                            <strong>Schedule changed · <?= htmlspecialchars($change['changed_at']) ?> · <?= htmlspecialchars($change['username'] ?? ('Admin #' . $change['changed_by'])) ?></strong>
                            <p><?= htmlspecialchars($change['previous_check_in_date'] ?? $selectedBooking['booking_date']) ?> → <?= htmlspecialchars($change['revised_check_in_date']) ?></p>
                            <p><?= htmlspecialchars($change['reason']) ?></p>
                        </div>
                    <?php endforeach; ?>
                    <?php if (Booking::requiresOccupancyReview($selectedBooking)): ?>
                        <p class="room-notice error" role="status">Occupancy review required. The recorded agreement is incomplete or incompatible with the room capacity.</p>
                    <?php elseif (Booking::canConfirmActualMoveIn($selectedBooking)): ?>
                        <p class="room-notice" role="status">Confirm the actual move-in or transfer after the student arrives.</p>
                    <?php endif; ?>
                    <?php if ($selectedBooking['stored_status'] === 'Pending'): ?>
                        <div class="room-form-actions booking-detail-actions">
                            <?php if ($selectedBooking['identity_status'] === 'Verified'): ?>
                                <a class="room-button room-button-primary" href="bookings.php?action=approve&amp;id=<?= $bookingId ?>">Approve Booking</a>
                            <?php else: ?>
                                <a class="room-button room-button-primary" href="<?= htmlspecialchars($identityReviewUrl($bookingId)) ?>">Review Student Identity</a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php if (Booking::canReschedule($selectedBooking)): ?>
                        <div class="room-form-actions">
                            <a class="room-button room-button-secondary" href="bookings.php?action=reschedule&amp;id=<?= $bookingId ?>">Reschedule Move-in</a>
                        </div>
                    <?php endif; ?>
                    <?php if (Booking::canReleaseReservation($selectedBooking)): ?>
                        <div class="room-form-actions booking-detail-actions">
                            <?php if (Booking::requiresOccupancyReview($selectedBooking)): ?>
                                <a class="room-button room-button-primary" href="bookings.php?action=review&amp;id=<?= $bookingId ?>">Review Occupancy</a>
                            <?php elseif (Booking::canConfirmActualMoveIn($selectedBooking)): ?>
                                <a class="room-button room-button-primary" href="bookings.php?action=move-in&amp;id=<?= $bookingId ?>">Confirm Actual Move-in</a>
                            <?php endif; ?>
                            <a class="room-button room-button-danger" href="bookings.php?action=release&amp;id=<?= (int) $selectedBooking['booking_id'] ?>">
                                <?= icon('delete') ?><span>Release Reservation</span>
                            </a>
                        </div>
                    <?php endif; ?>
                    <?php if ($selectedBooking['stored_status'] === 'Approved'): ?>
                        <div class="room-form-actions"><a class="room-button room-button-secondary" href="bookings.php?action=date-review&amp;id=<?= $bookingId ?>">Review Historical Date</a></div>
                    <?php endif; ?>
                </section>
            </dialog>
        <?php elseif (in_array($panelAction, ['review', 'move-in', 'reschedule', 'date-review'], true)): ?>
            <?php include __DIR__ . '/../partials/booking-occupancy-review.php'; ?>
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
                        <th>Actual Move-out</th>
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
                                if ($booking['identity_status'] === 'Verified') {
                                    $rowActions['approve'] = 'bookings.php?action=approve&id=' . (int) $booking['booking_id'];
                                } else {
                                    $rowActions['identity'] = $identityReviewUrl((int) $booking['booking_id']);
                                }
                                if ($supportsRejected) {
                                    $rowActions['reject'] = 'bookings.php?action=reject&id=' . (int) $booking['booking_id'];
                                }

                            }
                            if (Booking::requiresOccupancyReview($booking)) {
                                $rowActions['review'] = 'bookings.php?action=review&id=' . (int) $booking['booking_id'];
                            } elseif (Booking::canConfirmActualMoveIn($booking)) {
                                $rowActions['move-in'] = 'bookings.php?action=move-in&id=' . (int) $booking['booking_id'];
                            }
                            if (Booking::canReschedule($booking)) {
                                $rowActions['reschedule'] = 'bookings.php?action=reschedule&id=' . (int) $booking['booking_id'];
                            }
                            ?>
                            <tr>
                                <td><strong>#<?= (int) $booking['booking_id'] ?></strong></td>
                                <td>
                                    <strong><?= htmlspecialchars($booking['student_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <small class="booking-subtext"><?= htmlspecialchars($booking['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></small>
                                    <span class="booking-status <?= $identityClass($booking['identity_status']) ?>"><?= htmlspecialchars($booking['identity_status']) ?></span>
                                </td>
                                <td><?= htmlspecialchars($booking['room_number'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($booking['occupancy_type'] ?? 'Needs review', ENT_QUOTES, 'UTF-8') ?><small class="booking-subtext"><?= $booking['student_monthly_rent'] === null ? 'Rent not reviewed' : '₱' . number_format((float) $booking['student_monthly_rent'], 2) . ' / month' ?></small>
                                    <?php if (Booking::requiresOccupancyReview($booking)): ?><small class="booking-subtext"><strong>Occupancy review required</strong></small><?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($booking['booking_date'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($booking['check_in_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($booking['actual_check_out_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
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
            <a href="#" role="menuitem" data-record-action="view"><?= icon('view', 16) ?><span>View Booking Details</span></a>
            <a href="#" role="menuitem" data-record-action="identity"><?= icon('view', 16) ?><span>Review Student Identity</span></a>
            <a href="#" role="menuitem" data-record-action="approve"><?= icon('check', 16) ?><span>Approve Booking</span></a>
            <a class="danger" href="#" role="menuitem" data-record-action="reject"><?= icon('reject', 16) ?><span>Reject Booking</span></a>
            <a href="#" role="menuitem" data-record-action="review"><?= icon('edit', 16) ?><span>Review Occupancy</span></a>
            <a href="#" role="menuitem" data-record-action="move-in"><?= icon('check', 16) ?><span>Confirm Actual Move-in</span></a>
            <a href="#" role="menuitem" data-record-action="reschedule"><?= icon('edit', 16) ?><span>Reschedule Move-in</span></a>
        </div>
    </section>
</div>

<?php include __DIR__ . '/../partials/footer.php'; ?>
