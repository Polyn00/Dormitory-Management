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
    'capacity' => '2',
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
        $capacityInput = is_string($_POST['capacity'] ?? null) ? $_POST['capacity'] : '';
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

        if (!in_array(filter_var($capacityInput, FILTER_VALIDATE_INT), Room::SUPPORTED_CAPACITIES, true)) {
            $errors[] = $panelAction === 'add' ? 'Choose one or two bed spaces for the new room.'
                : 'The stored room capacity is outside the supported range and must be reviewed.';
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
                    $photoUpload = $_FILES['room_photos'] ?? [];
                    if (!is_array($photoUpload)) {
                        throw new DomainException('The selected room photo upload could not be verified.');
                    }
                    RoomPhoto::manage(
                        $connection,
                        $roomId,
                        $roomData,
                        $photoUpload,
                        $_POST['remove_photo_ids'] ?? [],
                        $_POST['cover_photo_id'] ?? null,
                        $_POST['cover_upload_index'] ?? null,
                        $_POST['replace_photo_ids'] ?? []
                    );
                    $_SESSION['room_flash'] = ['type' => 'success', 'message' => 'Room updated successfully.'];
                }

                header('Location: rooms.php', true, 303);
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                    $errors[] = 'That room number is already in use.';
                } else {
                    error_log('Room management database error: ' . $exception->getMessage());
                    $errors[] = 'The room could not be saved because of a database error.';
                }
            } catch (RuntimeException $exception) {
                error_log('Room photo storage error: ' . $exception->getMessage());
                $errors[] = 'The room and photos could not be saved. Please try again.';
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
$capacityLabel = static fn(int $capacity): string => $capacity === 1 ? '1 bed space' : $capacity . ' bed spaces';
$supportedOccupancy = static fn(int $capacity): string => $capacity === 1 ? 'Single Occupancy' : 'Single or Shared Occupancy';
$currentArrangement = static fn(string $type): ?string => match ($type) {
    'Private Room' => 'Private agreement',
    'Shared Room' => 'Shared agreement',
    'Legacy review' => 'Legacy arrangement under review',
    'Conflict' => 'Conflicting arrangements',
    default => null,
};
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
                        <?php if ($panelAction === 'add'): ?>
                            <select id="room-capacity" name="capacity" required>
                                <?php foreach (Room::SUPPORTED_CAPACITIES as $capacity): ?>
                                    <option value="<?= $capacity ?>" <?= (int) $formRoom['capacity'] === $capacity ? 'selected' : '' ?>><?= $capacity ?> <?= $capacity === 1 ? 'bed space' : 'bed spaces' ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <?php $displayCapacity = (int) $formRoom['capacity']; ?>
                            <input id="room-capacity" type="text" value="<?= $displayCapacity ?> <?= $displayCapacity === 1 ? 'bed space' : 'bed spaces' ?>" readonly>
                        <?php endif; ?>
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
                    <?php $illustration = RoomPhoto::displayGallery($selectedRoom, [])[0]; ?>
                    <section class="room-photo-management" aria-labelledby="room-photos-title"
                        data-room-photos data-max="<?= RoomPhoto::MAX_PHOTOS_PER_ROOM ?>" data-max-bytes="<?= StudentProfileImage::MAX_BYTES ?>">
                        <div>
                            <h3 id="room-photos-title">Room Photos</h3>
                            <p>Up to <?= RoomPhoto::MAX_PHOTOS_PER_ROOM ?> JPG, PNG, or WebP photos ? 2 MB each</p>
                        </div>
                        <div class="room-admin-photo-grid" data-photo-grid>
                            <?php foreach ($roomPhotosForForm as $index => $photo): ?>
                                <div class="room-admin-photo-card" data-photo-id="<?= (int) $photo['photo_id'] ?>" data-cover="<?= (int) $photo['is_primary'] ?>">
                                    <img src="<?= htmlspecialchars(RoomPhoto::url($photo), ENT_QUOTES, 'UTF-8') ?>" alt="Room photo <?= $index + 1 ?>">
                                </div>
                            <?php endforeach; ?>
                            <div class="room-admin-photo-card" data-photo-fallback <?= $roomPhotosForForm ? 'hidden' : '' ?>>
                                <img src="<?= htmlspecialchars($illustration['src'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($illustration['alt'], ENT_QUOTES, 'UTF-8') ?>">
                                <span class="room-photo-tag">Illustrative</span>
                            </div>
                            <button class="room-photo-add" type="button" aria-label="Add room photos" data-photo-add hidden><?= icon('add', 24) ?></button>
                        </div>
                        <input type="file" accept="image/jpeg,image/png,image/webp" data-photo-picker hidden>
                        <input type="file" name="room_photos[]" data-photo-files multiple hidden>
                        <div data-photo-fields hidden></div>
                        <p class="room-photo-upload-status" data-photo-status role="status"></p>
                        <template data-photo-actions>
                            <details class="room-photo-menu">
                                <summary aria-label="Photo actions"><?= icon('more', 16) ?></summary>
                                <div class="room-photo-options">
                                    <button type="button" data-action="cover">Set as Cover</button>
                                    <button type="button" data-action="replace">Replace Photo</button>
                                    <button type="button" data-action="remove">Remove Photo</button>
                                </div>
                            </details>
                        </template>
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
                <div><dt>Capacity</dt><dd><?= $capacityLabel((int) $selectedRoom['capacity']) ?></dd></div>
                <div><dt>Supported Occupancy</dt><dd><?= $supportedOccupancy((int) $selectedRoom['capacity']) ?></dd></div>
                <?php if ($arrangement = $currentArrangement($selectedRoom['occupancy_type'])): ?>
                    <div><dt>Current Arrangement</dt><dd><?= $arrangement ?></dd></div>
                <?php endif; ?>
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
                        <th>Confirmed Reserved Beds</th>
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
                                <td><?= $capacityLabel((int) $room['capacity']) ?></td>
                                <td>
                                    <strong><?= $supportedOccupancy((int) $room['capacity']) ?></strong>
                                    <?php if ($arrangement = $currentArrangement($room['occupancy_type'])): ?>
                                        <small class="room-cell-support"><?= $arrangement ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?= number_format((int) $room['actual_occupants']) ?></td>
                                <td><?= number_format((int) $room['reserved_beds']) ?></td>
                                <td>
                                    <?= number_format((int) $room['available_beds']) ?>
                                    <?php if ((int) $room['occupied_beds'] + (int) $room['reserved_beds'] > min(2, (int) $room['capacity'])): ?>
                                        <div class="room-muted">Over capacity</div>
                                    <?php endif; ?>
                                </td>
                                <td><strong class="room-rental-amount">₱<?= number_format((float) $room['monthly_rent'], 2) ?></strong><small class="room-cell-support">Full room rate</small></td>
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
            <span><strong id="occupancy-review-title">Legacy Occupancy &amp; Conflict Review</strong><small>Review legacy assignments and booking conflicts before changing room records.</small></span>
            <span class="admin-review-count"><?= number_format(count($occupancyIssues)) ?> unresolved</span>
            <?php include __DIR__ . '/../partials/admin-review-toggle.php'; ?>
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

<?php if ($panelAction === 'edit'): ?>
<script src="../public/js/room-photos.js?v=<?= filemtime(__DIR__ . '/../public/js/room-photos.js') ?>" defer></script>
<?php endif; ?>

<?php include __DIR__ . '/../partials/footer.php'; ?>
