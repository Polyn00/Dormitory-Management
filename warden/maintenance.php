<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../partials/icons.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/maintenance.php';

require_login('admin');

$connection = Database::connect();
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
                MaintenanceRequest::updateStatus($connection, $maintenanceId, $submittedStatus);
                $_SESSION['maintenance_flash'] = [
                    'type' => 'success',
                    'message' => 'Maintenance request status updated successfully.',
                ];
                header('Location: maintenance.php');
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
$requests = MaintenanceRequest::getRequests($connection, $search, $statusFilter);
$statCards = [
    ['label' => 'Total Requests', 'value' => $maintenanceStats['total_requests'], 'icon' => 'maintenance', 'tone' => 'sky'],
    ['label' => 'Pending Requests', 'value' => $maintenanceStats['pending_requests'], 'icon' => 'requests', 'tone' => 'lime'],
    ['label' => 'In Progress Requests', 'value' => $maintenanceStats['in_progress_requests'], 'icon' => 'maintenance', 'tone' => 'lavender'],
    ['label' => 'Resolved / Completed Requests', 'value' => $maintenanceStats['completed_requests'], 'icon' => 'check', 'tone' => 'mint'],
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

    <?php foreach ($errors as $error): ?>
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

    <p class="room-schema-note maintenance-schema-note">
        Requests are linked to rooms, not individual students. Names shown are students currently assigned to each room; requester identity and priority are not stored in the database.
    </p>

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
                    <div><dt>Room Number</dt><dd><?= htmlspecialchars($selectedRequest['room_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Students Currently Assigned to Room</dt><dd><?= htmlspecialchars($selectedRequest['room_student_names'] !== '' ? $selectedRequest['room_student_names'] : '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Submitted By</dt><dd><?= htmlspecialchars($selectedRequest['submitted_by_student'] ?? 'Legacy room request (owner not recorded)', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Issue Category</dt><dd><?= htmlspecialchars($selectedRequest['issue_category'] ?? 'Not recorded (legacy)', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Issue Title</dt><dd><?= htmlspecialchars($selectedRequest['issue_title'] ?? 'Not recorded (legacy)', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Date Submitted</dt><dd><?= htmlspecialchars($selectedRequest['request_date'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Status</dt><dd><span class="maintenance-status <?= htmlspecialchars(strtolower(str_replace(' ', '-', (string) ($selectedRequest['maintenance_status'] ?? ''))), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($selectedRequest['maintenance_status'] ?? 'Not set', ENT_QUOTES, 'UTF-8') ?></span></dd></div>
                    <div class="maintenance-detail-description"><dt>Issue Description</dt><dd><?= nl2br(htmlspecialchars($selectedRequest['issue_description'], ENT_QUOTES, 'UTF-8')) ?></dd></div>
                </dl>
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
            <button class="room-button room-button-secondary" type="submit"><?= icon('search') ?><span>Filter</span></button>
            <?php if ($search !== '' || $statusFilter !== ''): ?>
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
                        <th>Issue Description</th>
                        <th>Date Submitted</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($requests === []): ?>
                        <tr><td class="empty" colspan="7">No maintenance requests match your filters.</td></tr>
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
                                <td><?= $request['issue_title'] ? '<strong>' . htmlspecialchars($request['issue_title'], ENT_QUOTES, 'UTF-8') . '</strong><br>' : '' ?><?= htmlspecialchars($request['issue_category'] ?? 'Legacy request', ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($request['issue_description'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($request['request_date'], ENT_QUOTES, 'UTF-8') ?></td>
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
