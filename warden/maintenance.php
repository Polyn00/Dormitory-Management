<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../partials/icons.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/maintenance.php';
require_once __DIR__ . '/../models/room.php';

require_login('admin');

$connection = Database::connect();
$today = (string) $connection->query('SELECT CURDATE()')->fetchColumn();
$dateLabel = static fn(string $date): string => (new DateTimeImmutable($date))->format('M j, Y');
if (empty($_SESSION['maintenance_csrf_token'])) {
    $_SESSION['maintenance_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['maintenance_csrf_token'];
$flash = $_SESSION['maintenance_flash'] ?? null;
unset($_SESSION['maintenance_flash']);

$readString = static function (array $source, string $key): string {
    return isset($source[$key]) && is_string($source[$key]) ? trim($source[$key]) : '';
};
$parseId = static function ($value): int {
    if (!is_string($value) && !is_int($value)) {
        return 0;
    }

    $id = filter_var($value, FILTER_VALIDATE_INT);
    return $id !== false && $id > 0 ? (int) $id : 0;
};

$requestedAction = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? $readString($_POST, 'action')
    : $readString($_GET, 'action');
$panelAction = $requestedAction === 'update-status'
    ? 'status'
    : (in_array($requestedAction, ['view', 'status'], true) ? $requestedAction : '');
$maintenanceId = 0;
$selectedRequest = null;
$errors = [];
$submittedStatus = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $maintenanceId = $parseId($_POST['maintenance_id'] ?? 0);
    $submittedToken = $readString($_POST, 'csrf_token');

    if (!hash_equals($csrfToken, $submittedToken)) {
        $errors[] = 'Your session token has expired. Reload the page and try again.';
    } elseif ($requestedAction === 'update-status') {
        $submittedStatus = $readString($_POST, 'maintenance_status');

        if ($maintenanceId < 1) {
            $errors[] = 'The maintenance request to update could not be identified.';
        }
        if (!in_array($submittedStatus, MaintenanceRequest::statuses(), true)) {
            $errors[] = 'Select a valid maintenance status.';
        }

        if ($errors === []) {
            try {
                MaintenanceRequest::updateStatus($connection, $maintenanceId, $submittedStatus,
                    $readString($_POST, 'scheduled_date'), $readString($_POST, 'completed_date'),
                    $readString($_POST, 'admin_remarks'));
                $_SESSION['maintenance_flash'] = [
                    'type' => 'success',
                    'message' => 'Maintenance request updated.',
                ];
                header('Location: maintenance.php?action=view&id=' . $maintenanceId, true, 303);
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Maintenance status update database error: ' . $exception->getMessage());
                $errors[] = 'The maintenance request status could not be updated because of a database error.';
            }
        }
    } else {
        $errors[] = 'The requested maintenance action is invalid.';
    }
}

if ($panelAction !== '') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        $maintenanceId = $parseId($_GET['id'] ?? 0);
    }

    if ($maintenanceId > 0) {
        $selectedRequest = MaintenanceRequest::find($connection, $maintenanceId);
    }

    if ($selectedRequest === null) {
        if ($errors === []) {
            $errors[] = 'The requested maintenance record could not be found.';
        }
        $panelAction = '';
    } elseif ($submittedStatus === '') {
        $submittedStatus = $selectedRequest['maintenance_status'];
    }
}

$search = $readString($_GET, 'search');
$statusFilter = $readString($_GET, 'status');
if (!in_array($statusFilter, MaintenanceRequest::statuses(), true)) {
    $statusFilter = '';
}

$maintenanceStats = MaintenanceRequest::getStats($connection);
$rooms = Room::getRooms($connection);
$roomFilter = $parseId($_GET['room_id'] ?? 0);
if (!in_array($roomFilter, array_map('intval', array_column($rooms, 'room_id')), true)) {
    $roomFilter = 0;
}
$requests = MaintenanceRequest::getRequests($connection, $search, $statusFilter, $roomFilter);
$statCards = [
    ['label' => 'Total Requests', 'value' => $maintenanceStats['total_requests'], 'icon' => 'maintenance', 'tone' => 'sky'],
    ['label' => 'Pending Requests', 'value' => $maintenanceStats['pending_requests'], 'icon' => 'requests', 'tone' => 'lime'],
    ['label' => 'In Progress Requests', 'value' => $maintenanceStats['in_progress_requests'], 'icon' => 'maintenance', 'tone' => 'lavender'],
    ['label' => 'Completed Requests', 'value' => $maintenanceStats['completed_requests'], 'icon' => 'check', 'tone' => 'mint'],
];
$pageTitle = 'Maintenance Requests';
$pageSubtitle = 'Track room maintenance issues and update their status.';
$activePage = 'maintenance';

include __DIR__ . '/../partials/header.php';
?>

<div class="rooms-page maintenance-page">
    <?php if (is_array($flash)): ?>
        <div class="room-notice <?= $flash['type'] === 'success' ? 'success' : 'error' ?>" role="status">
            <?= htmlspecialchars($flash['message'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php foreach ($panelAction === 'status' ? [] : $errors as $error): ?>
        <div class="room-notice error" role="alert">
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endforeach; ?>

    <section class="cards room-stats maintenance-stats" aria-label="Maintenance request statistics">
        <?php foreach ($statCards as $stat): ?>
            <article class="card <?= htmlspecialchars($stat['tone'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="card-icon"><?= icon($stat['icon']) ?></div>
                <div class="card-info">
                    <p><?= htmlspecialchars($stat['label'], ENT_QUOTES, 'UTF-8') ?></p>
                    <h2><?= number_format((int) $stat['value']) ?></h2>
                </div>
            </article>
        <?php endforeach; ?>
    </section>

    <?php if ($panelAction === 'view' && $selectedRequest !== null): ?>
        <dialog class="record-dialog" data-open-on-load="true" aria-labelledby="maintenance-view-title">
            <section class="panel room-context-panel">
                <div class="panel-head">
                    <div>
                        <h2 id="maintenance-view-title">Maintenance Request #<?= (int) $selectedRequest['maintenance_id'] ?></h2>
                        <p>Request details from the existing maintenance record.</p>
                    </div>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                </div>
                <dl class="room-details-grid">
                    <div><dt>Request ID</dt><dd>#<?= (int) $selectedRequest['maintenance_id'] ?></dd></div>
                    <div><dt>Room on Request</dt><dd><?= htmlspecialchars($selectedRequest['room_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Students Currently Assigned to Room</dt><dd><?= htmlspecialchars($selectedRequest['room_student_names'] !== '' ? $selectedRequest['room_student_names'] : '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Submitted By</dt><dd><?= htmlspecialchars($selectedRequest['submitted_by_student'] ?? 'Legacy room request (owner not recorded)', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Student Contact</dt><dd><?= htmlspecialchars($selectedRequest['student_contact'] ?? 'Not recorded') ?></dd></div>
                    <div><dt>Current Assigned Room</dt><dd><?= htmlspecialchars($selectedRequest['current_room_number'] ?? 'Not recorded') ?></dd></div>
                    <div><dt>Issue Category</dt><dd><?= htmlspecialchars($selectedRequest['issue_category'] ?? 'Not recorded (legacy)', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Issue Title</dt><dd><?= htmlspecialchars($selectedRequest['issue_title'] ?? 'Not recorded (legacy)', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Priority</dt><dd><?= htmlspecialchars($selectedRequest['priority'] ?? 'Not recorded') ?></dd></div>
                    <div><dt>Date Submitted</dt><dd><?= $dateLabel($selectedRequest['request_date']) ?></dd></div>
                    <div><dt>Scheduled date</dt><dd><?= $selectedRequest['scheduled_date'] ? $dateLabel($selectedRequest['scheduled_date']) : 'Not scheduled' ?></dd></div>
                    <div><dt>Actual completion</dt><dd><?= $selectedRequest['completed_date'] ? $dateLabel($selectedRequest['completed_date']) : 'Not recorded' ?></dd></div>
                    <div><dt>Status</dt><dd><span class="maintenance-status <?= htmlspecialchars(strtolower(str_replace(' ', '-', (string) ($selectedRequest['maintenance_status'] ?? ''))), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($selectedRequest['maintenance_status'] ?? 'Not set', ENT_QUOTES, 'UTF-8') ?></span></dd></div>
                    <div class="maintenance-detail-description"><dt>Issue Description</dt><dd><?= nl2br(htmlspecialchars($selectedRequest['issue_description'], ENT_QUOTES, 'UTF-8')) ?></dd></div>
                    <?php if ($selectedRequest['admin_remarks']): ?>
                        <div class="maintenance-detail-description"><dt>Administrator Remarks</dt><dd><?= nl2br(htmlspecialchars($selectedRequest['admin_remarks'])) ?></dd></div>
                    <?php endif; ?>
                </dl>
                <?php if ($selectedRequest['photo_filename']): ?>
                    <img class="maintenance-photo" src="../access/maintenance-photo.php?id=<?= (int) $selectedRequest['maintenance_id'] ?>" alt="Photo attached to this request">
                <?php endif; ?>
                <div class="room-form-actions"><a class="room-button room-button-primary" href="maintenance.php?action=status&amp;id=<?= $maintenanceId ?>">Update Request</a></div>
            </section>
        </dialog>
    <?php elseif ($panelAction === 'status' && $selectedRequest !== null): ?>
        <dialog class="record-dialog" data-open-on-load="true" aria-labelledby="maintenance-status-title">
            <section class="panel room-context-panel">
                <div class="panel-head">
                    <div>
                        <h2 id="maintenance-status-title">Update Request #<?= (int) $selectedRequest['maintenance_id'] ?></h2>
                        <p>Room <?= htmlspecialchars($selectedRequest['room_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($selectedRequest['request_date'], ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                </div>
                <p class="room-muted"><?= htmlspecialchars($selectedRequest['issue_description'], ENT_QUOTES, 'UTF-8') ?></p>
                <?php foreach ($errors as $error): ?>
                    <p class="room-notice error" role="alert"><?= htmlspecialchars($error) ?></p>
                <?php endforeach; ?>
                <form method="post" action="maintenance.php" class="room-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="update-status">
                    <input type="hidden" name="maintenance_id" value="<?= (int) $selectedRequest['maintenance_id'] ?>">
                    <label class="room-field" for="maintenance-status">
                        <span>Request Status</span>
                        <select id="maintenance-status" name="maintenance_status" required>
                            <option value="" disabled <?= $submittedStatus === '' ? 'selected' : '' ?>>Select a status</option>
                            <?php foreach (MaintenanceRequest::statuses() as $status): ?>
                                <option value="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>" <?= $submittedStatus === $status ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="room-field">
                        <span>Scheduled date</span>
                        <input type="date" name="scheduled_date" data-relative-min="0" min="<?= $today ?>" data-status-source="maintenance-status"
                            data-date-status="Pending|In Progress" value="<?= htmlspecialchars($readString($_POST, 'scheduled_date') ?: (($selectedRequest['scheduled_date'] ?? '') >= $today ? $selectedRequest['scheduled_date'] : '')) ?>">
                        <?php if ($selectedRequest['scheduled_date'] !== null): ?><small>Recorded schedule <?= htmlspecialchars($selectedRequest['scheduled_date']) ?></small><?php endif; ?>
                    </label>
                    <label class="room-field">
                        <span>Actual completion date</span>
                        <input type="date" name="completed_date" data-relative-max="0" min="<?= htmlspecialchars(substr($selectedRequest['request_date'], 0, 10)) ?>" max="<?= $today ?>"
                            data-status-source="maintenance-status" data-date-status="Completed"
                            value="<?= htmlspecialchars($readString($_POST, 'completed_date') ?: ($selectedRequest['completed_date'] ?? '')) ?>">
                        <small>For a new completion, leave blank to record today.</small>
                    </label>
                    <label class="room-field">
                        <span>Remarks for the student</span>
                        <textarea name="admin_remarks" maxlength="2000" rows="3"><?= htmlspecialchars($_SERVER['REQUEST_METHOD'] === 'POST' ? $readString($_POST, 'admin_remarks') : ($selectedRequest['admin_remarks'] ?? '')) ?></textarea>
                    </label>
                    <div class="room-form-actions">
                        <button class="room-button room-button-primary" type="submit"><?= icon('check') ?><span>Save Status</span></button>
                        <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Cancel</button>
                    </div>
                </form>
            </section>
        </dialog>
    <?php endif; ?>

    <section class="panel room-list-panel">
        <div class="panel-head room-list-heading">
            <div>
                <h2>Maintenance Records</h2>
                <p><?= number_format(count($requests)) ?> request(s) shown</p>
            </div>
        </div>

        <form method="get" action="maintenance.php" class="room-filter-form">
            <label class="room-field room-search-field" for="maintenance-search">
                <span>Search by student name or request ID</span>
                <input id="maintenance-search" name="search" type="search" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" placeholder="Student name or request ID">
            </label>
            <label class="room-field" for="maintenance-status-filter">
                <span>Status</span>
                <select id="maintenance-status-filter" name="status">
                    <option value="">All statuses</option>
                    <?php foreach (MaintenanceRequest::statuses() as $status): ?>
                        <option value="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>" <?= $statusFilter === $status ? 'selected' : '' ?>>
                            <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="room-field" for="maintenance-room-filter">
                <span>Room</span>
                <select id="maintenance-room-filter" name="room_id">
                    <option value="">All rooms</option>
                    <?php foreach ($rooms as $room): ?>
                        <option value="<?= (int) $room['room_id'] ?>" <?= $roomFilter === (int) $room['room_id'] ? 'selected' : '' ?>>
                            Room <?= htmlspecialchars($room['room_number'], ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="room-button room-button-secondary" type="submit"><?= icon('search') ?><span>Filter</span></button>
            <?php if ($search !== '' || $statusFilter !== '' || $roomFilter > 0): ?>
                <a class="room-button room-button-secondary" href="maintenance.php">Clear Filters</a>
            <?php endif; ?>
        </form>

        <div class="table-container">
            <table class="room-table maintenance-table">
                <thead>
                    <tr>
                        <th>Request ID</th>
                        <th>Submitted By / Room Students</th>
                        <th>Room Number</th>
                        <th>Issue</th>
                        <th>Priority</th>
                        <th>Date Submitted</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($requests === []): ?>
                        <tr><td class="empty" colspan="8"><?= (int) $maintenanceStats['total_requests'] === 0
                            ? 'No maintenance requests yet.' : 'No maintenance requests match your filters.' ?></td></tr>
                    <?php else: ?>
                        <?php foreach ($requests as $request): ?>
                            <?php
                            $requestStatus = (string) ($request['maintenance_status'] ?? '');
                            $requestStatusClass = strtolower(str_replace(' ', '-', $requestStatus));
                            ?>
                            <tr>
                                <td><strong>#<?= (int) $request['maintenance_id'] ?></strong></td>
                                <td><?= htmlspecialchars($request['submitted_by_student'] ?? ($request['room_student_names'] !== '' ? $request['room_student_names'] . ' (room history)' : 'Owner not recorded'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($request['room_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><strong><?= htmlspecialchars($request['issue_title'] ?? 'Untitled request') ?></strong><small class="booking-subtext"><?= htmlspecialchars($request['issue_category'] ?? 'Legacy request') ?></small></td>
                                <td><?= htmlspecialchars($request['priority'] ?? 'Not recorded') ?></td>
                                <td><?= $dateLabel($request['request_date']) ?></td>
                                <td><span class="maintenance-status <?= htmlspecialchars($requestStatusClass, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($requestStatus !== '' ? $requestStatus : 'Not set', ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td>
                                    <button
                                        class="room-icon-button record-actions-trigger"
                                        type="button"
                                        aria-label="Actions for maintenance request #<?= (int) $request['maintenance_id'] ?>"
                                        aria-haspopup="menu"
                                        aria-expanded="false"
                                        aria-controls="record-action-menu"
                                        data-url-view="maintenance.php?action=view&amp;id=<?= (int) $request['maintenance_id'] ?>"
                                        data-url-status="maintenance.php?action=status&amp;id=<?= (int) $request['maintenance_id'] ?>"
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

        <div class="record-action-menu" id="record-action-menu" role="menu" aria-label="Maintenance request actions" hidden>
            <a href="#" role="menuitem" data-record-action="view"><?= icon('view', 16) ?><span>View Details</span></a>
            <a href="#" role="menuitem" data-record-action="status"><?= icon('edit', 16) ?><span>Update Status</span></a>
        </div>
    </section>
</div>

<?php include __DIR__ . '/../partials/footer.php'; ?>
