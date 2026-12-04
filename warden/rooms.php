<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/room.php';
require_once __DIR__ . '/../models/room_photo.php';
require_once __DIR__ . '/../partials/icons.php';

require_login('admin');

$connection = Database::connect();
if (empty($_SESSION['room_csrf_token'])) {
    $_SESSION['room_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['room_csrf_token'];
$addToken = $_SESSION['room_add_token'] ??= bin2hex(random_bytes(32));
$flash = $_SESSION['room_flash'] ?? null;
unset($_SESSION['room_flash']);

$validActions = ['add', 'edit', 'view', 'delete'];
$panelAction = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? (isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '')
    : (isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '');
if (!in_array($panelAction, $validActions, true)) {
    $panelAction = '';
}

$roomId = 0;
$selectedRoom = null;
$occupants = [];
$references = ['bookings' => 0, 'maintenance' => 0];
$errors = [];
$parseRoomId = static function ($value): int {
    if (!is_string($value) && !is_int($value)) {
        return 0;
    }

    $roomIdValue = filter_var($value, FILTER_VALIDATE_INT);
    return $roomIdValue !== false && $roomIdValue > 0 ? (int) $roomIdValue : 0;
};
$formRoom = [
    'room_number' => '',
    'capacity' => '',
    'monthly_rent' => '',
    'status' => 'Available',
    'description' => '',
    'amenities' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : '';

    if (!hash_equals($csrfToken, $submittedToken)) {
        $errors[] = 'Your session token has expired. Reload the page and try again.';
    } elseif ($panelAction === 'add' || $panelAction === 'edit') {
        $roomNumber = is_string($_POST['room_number'] ?? null) ? trim($_POST['room_number']) : '';
        if ($panelAction === 'add'
            && (!is_string($_POST['add_token'] ?? null) || !hash_equals($addToken, $_POST['add_token']))) {
            $errors[] = 'This Add Room form was already used or has expired. Review the refreshed form before submitting.';
        }
        $capacityInput = '2';
        $rentInput = isset($_POST['monthly_rent']) && is_string($_POST['monthly_rent'])
            ? trim($_POST['monthly_rent'])
            : '';
        $statusInput = isset($_POST['status']) && is_string($_POST['status'])
            ? $_POST['status']
            : '';
        $descriptionInput = isset($_POST['description']) && is_string($_POST['description'])
            ? trim($_POST['description'])
            : '';
        $amenitiesInput = isset($_POST['amenities']) && is_string($_POST['amenities'])
            ? trim($_POST['amenities'])
            : '';
        $roomId = $parseRoomId($_POST['room_id'] ?? 0);
        if ($panelAction === 'edit' && $roomId > 0) {
            $capacityQuery = $connection->prepare('SELECT capacity FROM rooms WHERE room_id = :room_id');
            $capacityQuery->execute(['room_id' => $roomId]);
            $storedCapacity = $capacityQuery->fetchColumn();
            if ($storedCapacity === false) {
                $errors[] = 'The room to edit could not be identified.';
            } else {
                $capacityInput = (string) $storedCapacity;
            }
        }
        $formRoom = [
            'room_number' => $roomNumber,
            'capacity' => $capacityInput,
            'monthly_rent' => $rentInput,
            'status' => $statusInput,
            'description' => $descriptionInput,
            'amenities' => $amenitiesInput,
        ];

        if ($roomNumber === '') {
            $errors[] = 'Room number is required.';
        } elseif (($roomNumberLength = preg_match_all('/./u', $roomNumber)) === false || $roomNumberLength > 20) {
            $errors[] = 'Room number must be 20 characters or fewer.';
        } elseif (preg_match('/[\x00-\x1F\x7F]/', $roomNumber) === 1) {
            $errors[] = 'Room number cannot contain control characters.';
        }

        if ($panelAction === 'add' && $capacityInput !== '2') {
            $errors[] = 'New rooms use the standard capacity of two bed spaces.';
        } elseif (!ctype_digit($capacityInput) || (int) $capacityInput < 1 || (int) $capacityInput > 2) {
            $errors[] = 'The stored room capacity is outside the supported range and must be reviewed.';
        }

        if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $rentInput)) {
            $errors[] = 'Monthly rent must be a non-negative amount with up to two decimal places.';
        }

        if (!in_array($statusInput, ['Available', 'Maintenance'], true)) {
            $errors[] = 'Select a valid room status.';
        }

        foreach (['description' => 1500, 'amenities' => 2500] as $field => $maxLength) {
            $length = preg_match_all('/./us', $formRoom[$field]);
            if ($length === false || $length > $maxLength
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $formRoom[$field]) === 1) {
                $errors[] = ucfirst($field) . ' must be at most ' . number_format($maxLength)
                    . ' characters and contain no prohibited control characters.';
            }
        }

        if ($panelAction === 'edit' && $roomId < 1) {
            $errors[] = 'The room to edit could not be identified.';
        }

        if ($errors === []) {
            $roomData = [
                'room_number' => $roomNumber,
                'capacity' => (int) $capacityInput,
                'monthly_rent' => number_format((float) $rentInput, 2, '.', ''),
                'status' => $statusInput,
                'description' => $descriptionInput,
                'amenities' => $amenitiesInput,
            ];

            $roomDetailsSaved = false;
            try {
                if ($panelAction === 'add') {
                    Room::create($connection, $roomData);
                    $createdRoomNumber = $roomNumber;
                    unset($_SESSION['room_add_token']);
                    $_SESSION['room_flash'] = [
                        'type' => 'success',
                        'message' => 'Room ' . $createdRoomNumber . ' added successfully.',
                    ];
                } else {
                    Room::update($connection, $roomId, $roomData);
                    $roomDetailsSaved = true;
                    $photoUpload = $_FILES['room_photos'] ?? [];
                    if (!is_array($photoUpload)) {
                        throw new DomainException('The selected room photo upload could not be verified.');
                    }
                    $uploadedPrimary = $_POST['uploaded_primary'] ?? null;
                    if ($uploadedPrimary !== null && $uploadedPrimary !== '1') {
                        throw new DomainException('The uploaded cover photo selection is invalid.');
                    }
                    RoomPhoto::manage(
                        $connection,
                        $roomId,
                        $photoUpload,
                        $_POST['remove_photo_ids'] ?? [],
                        $_POST['cover_photo_id'] ?? null,
                        $uploadedPrimary === '1'
                    );
                    $_SESSION['room_flash'] = ['type' => 'success', 'message' => 'Room updated successfully.'];
                }

                header('Location: rooms.php', true, 303);
                exit;
            } catch (DomainException $exception) {
                $errors[] = $roomDetailsSaved
                    ? 'Room details were saved, but photo management could not be completed: ' . $exception->getMessage()
                    : $exception->getMessage();
            } catch (PDOException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                    $errors[] = 'That room number is already in use.';
                } else {
                    error_log('Room management database error: ' . $exception->getMessage());
                    $errors[] = $roomDetailsSaved
                        ? 'Room details were saved, but the photo gallery could not be updated because of a database error.'
                        : 'The room could not be saved because of a database error.';
                }
            } catch (RuntimeException $exception) {
                error_log('Room photo storage error: ' . $exception->getMessage());
                $errors[] = 'Room details were saved, but the photo files could not be stored.';
            }
        }
    } elseif ($panelAction === 'delete') {
        $roomId = $parseRoomId($_POST['room_id'] ?? 0);

        if ($roomId < 1) {
            $errors[] = 'The room to delete could not be identified.';
        } elseif (($_POST['confirm_delete'] ?? '') !== 'yes') {
            $errors[] = 'Confirm the deletion before continuing.';
        } else {
            try {
                $result = Room::deleteSafely($connection, $roomId);
                $_SESSION['room_flash'] = [
                    'type' => $result['success'] ? 'success' : 'error',
                    'message' => $result['message'],
                ];
                header(
                    $result['success']
                        ? 'Location: rooms.php'
                        : 'Location: rooms.php?action=view&id=' . $roomId
                );
                exit;
            } catch (PDOException $exception) {
                error_log('Room deletion database error: ' . $exception->getMessage());
                $errors[] = 'The room could not be deleted because of a database error.';
            }
        }
    } else {
        $errors[] = 'The requested room action is invalid.';
    }
}

if ($panelAction === 'edit' || $panelAction === 'view' || $panelAction === 'delete') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        $roomId = $parseRoomId($_GET['id'] ?? 0);
    }

    if ($roomId > 0) {
        $selectedRoom = Room::find($connection, $roomId);
    }

    if ($selectedRoom === null) {
        $errors[] = 'The requested room could not be found.';
        $panelAction = '';
    } elseif ($panelAction === 'edit' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        $formRoom = [
            'room_number' => $selectedRoom['room_number'],
            'capacity' => (string) $selectedRoom['capacity'],
            'monthly_rent' => (string) $selectedRoom['monthly_rent'],
            'status' => $selectedRoom['stored_status'] === 'Maintenance' ? 'Maintenance' : 'Available',
            'description' => (string) ($selectedRoom['description'] ?? ''),
            'amenities' => (string) ($selectedRoom['amenities'] ?? ''),
        ];
    } elseif ($panelAction === 'view' || $panelAction === 'delete') {
        $occupants = Room::getOccupants($connection, $selectedRoom['room_number']);
        $references = Room::getReferenceCounts($connection, $roomId);
    }
}

$roomPhotosForForm = $panelAction === 'edit' && $selectedRoom !== null
    ? RoomPhoto::getForRoom($connection, (int) $selectedRoom['room_id'])
    : [];

$search = isset($_GET['search']) && is_string($_GET['search'])
    ? trim($_GET['search'])
    : '';
$statusFilter = isset($_GET['status']) && is_string($_GET['status'])
    ? $_GET['status']
    : '';
if (!in_array($statusFilter, Room::statuses(), true)) {
    $statusFilter = '';
}

$roomStats = Room::getStats($connection);
$rooms = Room::getRooms($connection, $search, $statusFilter);
$pageTitle = 'Room Management';
$pageSubtitle = 'Manage dormitory rooms, bed capacity, and room availability.';
$activePage = 'rooms';

include __DIR__ . '/../partials/header.php';
?>

<div class="rooms-page">
    <?php if (is_array($flash)): ?>
        <div class="room-notice <?= $flash['type'] === 'success' ? 'success' : 'error' ?>" role="status">
            <?= htmlspecialchars($flash['message'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($panelAction !== 'add'): ?>
        <?php foreach ($errors as $error): ?>
            <div class="room-notice error" role="alert">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

    <section class="cards room-stats" aria-label="Room statistics">
        <?php
        $roomStatCards = [
            ['label' => 'Total Rooms', 'value' => $roomStats['total_rooms'], 'icon' => 'rooms', 'tone' => 'sky'],
            ['label' => 'Available Rooms', 'value' => $roomStats['available_rooms'], 'icon' => 'check', 'tone' => 'lime'],
            ['label' => 'Full Rooms', 'value' => $roomStats['full_rooms'], 'icon' => 'beds', 'tone' => 'lavender'],
            ['label' => 'Under Maintenance', 'value' => $roomStats['maintenance_rooms'], 'icon' => 'maintenance', 'tone' => 'mint'],
        ];
        ?>
        <?php foreach ($roomStatCards as $stat): ?>
            <?php
            $cardStatus = match ($stat['label']) {
                'Available Rooms' => 'Available',
                'Full Rooms' => 'Full',
                'Under Maintenance' => 'Maintenance',
                default => '',
            };
            $cardQuery = [];
            if ($cardStatus !== '') {
                if ($search !== '') $cardQuery['search'] = $search;
                $cardQuery['status'] = $cardStatus;
            }
            $cardHref = 'rooms.php' . ($cardQuery === [] ? '' : '?' . http_build_query($cardQuery));
            $cardSelected = $statusFilter === $cardStatus;
            ?>
            <a class="card room-stat-card <?= htmlspecialchars($stat['tone'], ENT_QUOTES, 'UTF-8') ?><?= $cardSelected ? ' selected' : '' ?>" href="<?= htmlspecialchars($cardHref, ENT_QUOTES, 'UTF-8') ?>" <?= $cardSelected ? 'aria-current="page"' : '' ?>>
                <div class="card-icon"><?= icon($stat['icon']) ?></div>
                <div class="card-info">
                    <p><?= htmlspecialchars($stat['label'], ENT_QUOTES, 'UTF-8') ?></p>
                    <h2><?= number_format((int) $stat['value']) ?></h2>
                </div>
            </a>
        <?php endforeach; ?>
    </section>

    <?php if ($panelAction === 'add' || $panelAction === 'edit'): ?>
        <dialog class="record-dialog" data-open-on-load="true" aria-labelledby="room-form-title">
        <section class="panel room-context-panel">
            <div class="panel-head">
                <div>
                    <h2 id="room-form-title"><?= $panelAction === 'add' ? 'Add Room' : 'Edit Room' ?></h2>
                    <p>Enter the room details stored in DormEase.</p>
                </div>
                <?php if ($panelAction === 'edit'): ?>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Cancel</button>
                <?php else: ?>
                    <button class="room-icon-button" type="button" data-record-dialog-close aria-label="Close Add Room" title="Close">
                        <?= icon('reject', 16) ?>
                    </button>
                <?php endif; ?>
            </div>

            <?php if ($panelAction === 'add'): ?>
                <?php foreach ($errors as $error): ?>
                    <div class="room-notice error" role="alert">
                        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <form method="post" action="rooms.php" class="room-form"<?= $panelAction === 'edit' ? ' enctype="multipart/form-data"' : '' ?>>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="<?= htmlspecialchars($panelAction, ENT_QUOTES, 'UTF-8') ?>">
                <?php if ($panelAction === 'edit'): ?>
                    <input type="hidden" name="room_id" value="<?= (int) $roomId ?>">
                <?php else: ?>
                    <input type="hidden" name="add_token" value="<?= htmlspecialchars($addToken, ENT_QUOTES, 'UTF-8') ?>">
                <?php endif; ?>

                <div class="room-form-grid">
                    <div class="room-field">
                        <label for="room-number">Room Number</label>
                        <input
                            id="room-number"
                            name="room_number"
                            type="text"
                            maxlength="20"
                            placeholder="e.g. 101"
                            autocomplete="off"
                            required
                            autofocus
                            value="<?= htmlspecialchars((string) $formRoom['room_number'], ENT_QUOTES, 'UTF-8') ?>">
                    </div>

                    <div class="room-field">
                        <label for="room-capacity">Bed Capacity</label>
                        <?php $displayCapacity = $panelAction === 'add' ? 2 : (int) $formRoom['capacity']; ?>
                        <input id="room-capacity" type="text" value="<?= $displayCapacity ?> <?= $displayCapacity === 1 ? 'bed space' : 'bed spaces' ?>" readonly>
                        <input type="hidden" name="capacity" value="<?= $displayCapacity ?>">
                    </div>

                    <div class="room-field">
                        <label for="room-rent">Monthly Room Rent</label>
                        <input
                            id="room-rent"
                            name="monthly_rent"
                            type="number"
                            min="0"
                            max="99999999.99"
                            step="0.01"
                            inputmode="decimal"
                            required
                            value="<?= htmlspecialchars((string) $formRoom['monthly_rent'], ENT_QUOTES, 'UTF-8') ?>">
                    </div>

                    <div class="room-field">
                        <label for="room-status">Room Status</label>
                        <select id="room-status" name="status" required>
                            <?php foreach (['Available', 'Maintenance'] as $status): ?>
                                <option
                                    value="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>"
                                    <?= $formRoom['status'] === $status ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <label class="room-field room-public-text-field" for="room-description">
                        <span>Public Room Description</span>
                        <textarea id="room-description" name="description" rows="3" maxlength="1500" placeholder="Describe this room using confirmed details"><?= htmlspecialchars((string) $formRoom['description'], ENT_QUOTES, 'UTF-8') ?></textarea>
                    </label>
                    <label class="room-field room-public-text-field" for="room-amenities">
                        <span>Facilities &amp; Amenities</span>
                        <textarea id="room-amenities" name="amenities" rows="3" maxlength="2500" placeholder="Enter one configured facility or amenity per line"><?= htmlspecialchars((string) $formRoom['amenities'], ENT_QUOTES, 'UTF-8') ?></textarea>
                    </label>
                </div>

                <?php if ($panelAction === 'edit'): ?>
                    <section class="room-photo-management" aria-labelledby="room-photos-title">
                        <div>
                            <h3 id="room-photos-title">Room Photos</h3>
                            <p>Upload up to <?= RoomPhoto::MAX_PHOTOS_PER_ROOM ?> JPG, PNG, or WebP photos (maximum 2 MB each). The chosen cover appears on the public room listing.</p>
                        </div>
                        <?php if ($roomPhotosForForm): ?>
                            <div class="room-admin-photo-grid">
                                <?php foreach ($roomPhotosForForm as $index => $photo): ?>
                                    <div class="room-admin-photo-card">
                                        <img src="../public/room_photo.php?photo_id=<?= (int) $photo['photo_id'] ?>" alt="Room photo <?= $index + 1 ?>">
                                        <label>
                                            <input type="radio" name="cover_photo_id" value="<?= (int) $photo['photo_id'] ?>" <?= (int) $photo['is_primary'] === 1 ? 'checked' : '' ?>>
                                            <span><?= (int) $photo['is_primary'] === 1 ? 'Current cover' : 'Set as cover' ?></span>
                                        </label>
                                        <label class="room-photo-remove">
                                            <input type="checkbox" name="remove_photo_ids[]" value="<?= (int) $photo['photo_id'] ?>">
                                            <span>Remove photo</span>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <p class="room-muted">No room-specific photographs have been uploaded.</p>
                        <?php endif; ?>
                        <label class="settings-checkbox-field room-upload-cover-option">
                            <input type="radio" name="cover_photo_id" value="">
                            <span><strong>Clear the cover when removing all photos</strong></span>
                        </label>
                        <label class="room-field room-photo-upload-field">
                            <span>Add photographs</span>
                            <input type="file" name="room_photos[]" accept="image/jpeg,image/png,image/webp" multiple data-room-photo-upload data-remaining="<?= max(0, RoomPhoto::MAX_PHOTOS_PER_ROOM - count($roomPhotosForForm)) ?>">
                        </label>
                        <div class="room-admin-photo-grid room-photo-upload-preview" data-room-photo-preview role="group" aria-label="Selected photo previews" aria-live="polite" hidden></div>
                        <p class="room-photo-upload-status" data-room-photo-status role="status" aria-live="polite"></p>
                        <label class="settings-checkbox-field room-upload-cover-option">
                            <input type="checkbox" name="uploaded_primary" value="1">
                            <span><strong>Use the first uploaded photo as the cover</strong></span>
                        </label>
                        <p class="room-muted">Select photos to remove and upload replacements in the same save. Images are stored outside the public web directory and served as validated images.</p>
                    </section>
                <?php endif; ?>

                <div class="room-form-actions room-modal-actions">
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Cancel</button>
                    <button class="room-button room-button-primary" type="submit">
                        <?= icon('add') ?>
                        <span><?= $panelAction === 'add' ? 'Save Room' : 'Save Changes' ?></span>
                    </button>
                </div>
            </form>
        </section>
        </dialog>
    <?php elseif ($panelAction === 'view' && $selectedRoom !== null): ?>
        <dialog class="record-dialog" data-open-on-load="true" aria-labelledby="room-view-title">
        <section class="panel room-context-panel">
            <div class="panel-head">
                <div>
                    <h2 id="room-view-title">Room <?= htmlspecialchars($selectedRoom['room_number'], ENT_QUOTES, 'UTF-8') ?></h2>
                    <p>Room details and current occupancy.</p>
                </div>
                <div class="room-header-actions">
                    <a class="room-button room-button-secondary" href="rooms.php?action=edit&amp;id=<?= $roomId ?>">
                        <?= icon('edit') ?><span>Edit</span>
                    </a>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                </div>
            </div>

            <dl class="room-details-grid">
                <div><dt>Room Number</dt><dd><?= htmlspecialchars($selectedRoom['room_number'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                <div><dt>Capacity</dt><dd><?= number_format((int) $selectedRoom['capacity']) ?> beds</dd></div>
                <div><dt>Occupied Beds</dt><dd><?= number_format((int) $selectedRoom['occupied_beds']) ?></dd></div>
                <div><dt>Reserved Beds</dt><dd><?= number_format((int) $selectedRoom['reserved_beds']) ?></dd></div>
                <div><dt>Available Beds</dt><dd><?= number_format((int) $selectedRoom['available_beds']) ?></dd></div>
                <div><dt>Monthly Room Rent</dt><dd>₱<?= number_format((float) $selectedRoom['monthly_rent'], 2) ?></dd></div>
                <div><dt>Room Status</dt><dd><?= htmlspecialchars($selectedRoom['effective_status'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                <?php if (trim((string) ($selectedRoom['description'] ?? '')) !== ''): ?>
                    <div class="room-detail-wide"><dt>Public Description</dt><dd><?= nl2br(htmlspecialchars($selectedRoom['description'], ENT_QUOTES, 'UTF-8')) ?></dd></div>
                <?php endif; ?>
                <?php if (trim((string) ($selectedRoom['amenities'] ?? '')) !== ''): ?>
                    <div class="room-detail-wide"><dt>Facilities &amp; Amenities</dt><dd><?= nl2br(htmlspecialchars($selectedRoom['amenities'], ENT_QUOTES, 'UTF-8')) ?></dd></div>
                <?php endif; ?>
                <div><dt>Booking Records</dt><dd><?= number_format($references['bookings']) ?></dd></div>
                <div><dt>Maintenance Records</dt><dd><?= number_format($references['maintenance']) ?></dd></div>
            </dl>

            <h3 class="room-subheading">Current Occupants</h3>
            <?php if ($occupants === []): ?>
                <p class="room-muted">No students are assigned to this room.</p>
            <?php else: ?>
                <div class="table-container">
                    <table class="room-table room-occupants-table">
                        <thead>
                            <tr><th>Student</th><th>Contact Number</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($occupants as $occupant): ?>
                                <tr>
                                    <td><?= htmlspecialchars($occupant['student_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($occupant['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        </dialog>
    <?php elseif ($panelAction === 'delete' && $selectedRoom !== null): ?>
        <?php $canDelete = $occupants === [] && $references['bookings'] === 0 && $references['maintenance'] === 0; ?>
        <dialog class="record-dialog" data-open-on-load="true" aria-labelledby="room-delete-title">
        <section class="panel room-context-panel room-delete-panel">
            <div class="panel-head">
                <div>
                    <h2 id="room-delete-title">Delete Room <?= htmlspecialchars($selectedRoom['room_number'], ENT_QUOTES, 'UTF-8') ?>?</h2>
                    <p>This action cannot be undone.</p>
                </div>
                <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
            </div>

            <?php if ($canDelete): ?>
                <p>Confirm that you want to permanently delete this room.</p>
                <form method="post" action="rooms.php" class="room-form-actions">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="room_id" value="<?= $roomId ?>">
                    <input type="hidden" name="confirm_delete" value="yes">
                    <button class="room-button room-button-danger" type="submit">
                        <?= icon('delete') ?><span>Confirm Delete</span>
                    </button>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Cancel</button>
                </form>
            <?php else: ?>
                <p class="room-notice error">
                    This room has <?= count($occupants) ?> assigned student(s), <?= $references['bookings'] ?> booking record(s),
                    and <?= $references['maintenance'] ?> maintenance record(s). Remove those references before deleting the room.
                </p>
                <a class="room-button room-button-secondary" href="rooms.php?action=view&amp;id=<?= $roomId ?>">Back to Room Details</a>
            <?php endif; ?>
        </section>
        </dialog>
    <?php endif; ?>

    <section class="panel room-list-panel">
        <div class="panel-head room-list-heading">
            <div>
                <h2>Room Records</h2>
                <p><?= number_format(count($rooms)) ?> room(s) shown</p>
            </div>
        </div>

        <form method="get" action="rooms.php" class="room-filter-form">
            <label class="room-field room-search-field" for="room-search">
                <span>Search by room number</span>
                <input
                    id="room-search"
                    name="search"
                    type="search"
                    value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"
                    placeholder="e.g. 101">
            </label>

            <label class="room-field" for="status-filter">
                <span>Room status</span>
                <select id="status-filter" name="status">
                    <option value="">All statuses</option>
                    <?php foreach (Room::statuses() as $status): ?>
                        <option value="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>" <?= $statusFilter === $status ? 'selected' : '' ?>>
                            <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <button class="room-button room-button-secondary" type="submit">
                <?= icon('search') ?><span>Filter</span>
            </button>
            <?php if ($search !== '' || $statusFilter !== ''): ?>
                <a class="room-button room-button-secondary" href="rooms.php">Clear</a>
            <?php endif; ?>
        </form>

        <div class="table-container">
            <table class="room-table">
                <thead>
                    <tr>
                        <th>Room Number</th>
                        <th>Capacity</th>
                        <th>Occupancy Type</th>
                        <th>Actual Occupants</th>
                        <th>Reserved Beds</th>
                        <th>Available Beds</th>
                        <th>Monthly Room Rental</th>
                        <th>Room Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($rooms === []): ?>
                        <tr>
                            <td class="empty" colspan="9">No rooms match your search.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rooms as $room): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($room['room_number'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td><?= number_format(min(2, (int) $room['capacity'])) ?> bed spaces</td>
                                <td><span class="room-occupancy-type"><?= htmlspecialchars($room['occupancy_type'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td><?= number_format((int) $room['actual_occupants']) ?></td>
                                <td><?= number_format((int) $room['reserved_beds']) ?></td>
                                <td>
                                    <?= number_format((int) $room['available_beds']) ?>
                                    <?php if ((int) $room['occupied_beds'] + (int) $room['reserved_beds'] > min(2, (int) $room['capacity'])): ?>
                                        <div class="room-muted">Over capacity</div>
                                    <?php endif; ?>
                                </td>
                                <td>₱<?= number_format((float) $room['monthly_rent'], 2) ?><small class="room-muted">Full room rate</small></td>
                                <td>
                                    <span class="room-status <?= strtolower($room['effective_status']) ?>">
                                        <?= htmlspecialchars($room['effective_status'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                                <td>
                                    <button
                                        class="room-icon-button record-actions-trigger"
                                        type="button"
                                        aria-label="Actions for room <?= htmlspecialchars($room['room_number'], ENT_QUOTES, 'UTF-8') ?>"
                                        aria-haspopup="menu"
                                        aria-expanded="false"
                                        aria-controls="record-action-menu"
                                        data-url-view="rooms.php?action=view&amp;id=<?= (int) $room['room_id'] ?>"
                                        data-url-edit="rooms.php?action=edit&amp;id=<?= (int) $room['room_id'] ?>"
                                        data-url-delete="rooms.php?action=delete&amp;id=<?= (int) $room['room_id'] ?>"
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

        <div class="record-action-menu" id="record-action-menu" role="menu" aria-label="Room actions" hidden>
            <a href="#" role="menuitem" data-record-action="view">
                <?= icon('view', 16) ?><span>View Details</span>
            </a>
            <a href="#" role="menuitem" data-record-action="edit">
                <?= icon('edit', 16) ?><span>Edit Room &amp; Photos</span>
            </a>
            <a class="danger" href="#" role="menuitem" data-record-action="delete">
                <?= icon('delete', 16) ?><span>Delete Room</span>
            </a>
        </div>
    </section>

    <?php $occupancyIssues = Room::getOccupancyIssues($connection); ?>
    <details class="panel room-list-panel admin-review-accordion occupancy-review-panel" data-review-table>
        <summary class="admin-review-summary">
            <span><strong id="occupancy-review-title">Legacy Occupancy &amp; Conflict Review</strong><small>Conflicts are preserved and remain excluded from safe room availability.</small></span>
            <span class="admin-review-count"><?= number_format(count($occupancyIssues)) ?> unresolved</span>
        </summary>
        <div class="admin-review-content">
        <?php if ($occupancyIssues === []): ?>
            <p class="room-muted">No room assignment conflicts were detected.</p>
        <?php else: ?>
            <div class="admin-review-controls">
                <label class="room-field"><span>Search room or issue</span><input type="search" data-review-search placeholder="Room number or issue"></label>
                <label class="room-field"><span>Issue type</span><select data-review-filter><option value="">All issue types</option><?php foreach (array_unique(array_column($occupancyIssues, 'type')) as $issueType): ?><option value="<?= htmlspecialchars((string) $issueType, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $issueType, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
                <div class="admin-review-pagination"><button type="button" class="room-button room-button-secondary" data-review-prev>Previous</button><span data-review-page></span><button type="button" class="room-button room-button-secondary" data-review-next>Next</button></div>
            </div>
            <div class="table-container"><table class="room-table admin-compact-table"><thead><tr><th>Issue type</th><th>Room</th><th>Summary</th><th>Review</th></tr></thead><tbody>
                <?php foreach ($occupancyIssues as $issue): ?>
                    <?php $issueDetails = (string) $issue['details']; ?>
                    <tr data-issue-type="<?= htmlspecialchars((string) $issue['type'], ENT_QUOTES, 'UTF-8') ?>">
                        <td><span class="room-review-badge"><?= htmlspecialchars($issue['type'], ENT_QUOTES, 'UTF-8') ?></span></td>
                        <td><?= htmlspecialchars((string) ($issue['room_number'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars(mb_strlen($issueDetails) > 90 ? mb_substr($issueDetails, 0, 90) . '…' : $issueDetails, ENT_QUOTES, 'UTF-8') ?></td>
                        <td><button type="button" class="admin-review-detail-button" data-review-details="<?= htmlspecialchars($issueDetails, ENT_QUOTES, 'UTF-8') ?>" data-review-title="Occupancy conflict details">View Details</button></td>
                    </tr>
                <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
        </div>
    </details>
    <dialog class="record-dialog admin-review-details-dialog" id="admin-review-details-dialog" aria-labelledby="admin-review-details-title">
        <section class="panel room-context-panel">
            <div class="panel-head"><h2 id="admin-review-details-title" data-review-detail-title>Record details</h2><button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button></div>
            <p class="admin-review-detail-copy" data-review-detail-copy></p>
        </section>
    </dialog>
</div>

<script>
const roomPhotoInput = document.querySelector('[data-room-photo-upload]');
const roomPhotoPreview = document.querySelector('[data-room-photo-preview]');
const roomPhotoStatus = document.querySelector('[data-room-photo-status]');
if (roomPhotoInput && roomPhotoPreview && roomPhotoStatus) {
    let previewUrls = [];
    roomPhotoInput.addEventListener('change', () => {
        previewUrls.forEach((url) => URL.revokeObjectURL(url));
        previewUrls = [];
        roomPhotoPreview.replaceChildren();
        const files = Array.from(roomPhotoInput.files || []);
        roomPhotoPreview.hidden = files.length === 0;
        files.forEach((file, index) => {
            const card = document.createElement('div');
            card.className = 'room-admin-photo-card room-upload-preview-card';
            const image = document.createElement('img');
            image.alt = `Preview of selected room photo ${index + 1}`;
            if (['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
                const url = URL.createObjectURL(file);
                previewUrls.push(url);
                image.src = url;
                card.append(image);
            } else {
                const unsupported = document.createElement('span');
                unsupported.className = 'room-photo-preview-unavailable';
                unsupported.textContent = 'Preview unavailable: unsupported file type';
                card.append(unsupported);
            }
            const name = document.createElement('span');
            name.className = 'room-photo-preview-name';
            name.textContent = file.name;
            card.append(name);
            roomPhotoPreview.append(card);
        });
        if (files.length > Number(roomPhotoInput.dataset.remaining)) {
            roomPhotoStatus.textContent = `Only ${roomPhotoInput.dataset.remaining} additional photo${roomPhotoInput.dataset.remaining === '1' ? '' : 's'} can be added to this room.`;
        } else if (files.some((file) => file.size > 2097152)) {
            roomPhotoStatus.textContent = 'Each photo must be 2 MB or smaller.';
        } else if (files.some((file) => !['image/jpeg', 'image/png', 'image/webp'].includes(file.type))) {
            roomPhotoStatus.textContent = 'Use JPG, PNG, or WebP photographs.';
        } else {
            roomPhotoStatus.textContent = `${files.length} photo${files.length === 1 ? '' : 's'} ready to save.`;
        }
    });
    window.addEventListener('pagehide', () => previewUrls.forEach((url) => URL.revokeObjectURL(url)));
}
</script>

<?php include __DIR__ . '/../partials/footer.php'; ?>
