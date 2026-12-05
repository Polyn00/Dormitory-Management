<?php
require_once __DIR__ . '/_bootstrap.php';

$requestToken = $_SESSION['student_maintenance_submission'] ??= bin2hex(random_bytes(32));
$flash = $portalFlash;
$form = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (['category', 'priority', 'title', 'description'] as $key) {
        $form[$key] = is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
    }
    $postedToken = is_string($_POST['submission_token'] ?? null) ? $_POST['submission_token'] : '';
    if (!hash_equals($portalCsrf, is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '')
        || !hash_equals($requestToken, $postedToken)) {
        $flash = ['type' => 'error', 'message' => 'This request expired or could not be verified. Please try again.'];
    } else {
        $requestToken = $_SESSION['student_maintenance_submission'] = bin2hex(random_bytes(32));
        try {
            MaintenanceRequest::createForStudent($connection, $portalUserId, $form, $_FILES['photo'] ?? null);
            $_SESSION['student_portal_flash'] = ['type' => 'success', 'message' => 'Your maintenance request was submitted.'];
            header('Location: maintenance.php', true, 303);
            exit;
        } catch (DomainException $exception) {
            $flash = ['type' => 'error', 'message' => $exception->getMessage()];
        } catch (RuntimeException $exception) {
            error_log('Student maintenance submission failed: ' . $exception->getMessage());
            $flash = ['type' => 'error', 'message' => 'Your request could not be saved. Please try again.'];
        }
    }
}
$eligibility = MaintenanceRequest::studentEligibility($connection, $portalUserId);
$canSubmit = $eligibility['issues'] === [];
$resident = $eligibility['resident'];
$stayEnded = $resident !== null && (in_array($resident['residency_status'], ['Moved Out', 'Inactive'], true)
    || ($resident['move_out_date'] !== null && $resident['move_out_date'] <= $resident['today']));
$assignedRoom = !$stayEnded && ($resident['room_id'] ?? null) !== null ? $resident['room_number'] : null;
$eligibilityMessage = match (true) {
    $resident === null => 'Ask the dormitory administrator to verify the student record linked to your account.',
    in_array($resident['registration_status'], ['Pending', 'Rejected'], true) => $eligibility['issues'][0],
    $stayEnded => 'Your stay has ended. You can still view your past maintenance requests.',
    $assignedRoom === null => 'You can submit a request once the administrator confirms your room and actual move-in.',
    default => $eligibility['issues'][0] ?? '',
};
if (!$canSubmit && ($flash['message'] ?? '') === implode(' ', $eligibility['issues'])) {
    $flash = null;
}
$requests = MaintenanceRequest::getForStudentUser($connection, $portalUserId);
$statusCounts = array_count_values(array_filter(array_column($requests, 'maintenance_status'), 'is_string'));
$summaryCards = [
    'Pending' => ['clipboard', 'amber'],
    'In Progress' => ['maintenance', 'sky'],
    'Completed' => ['check', 'mint'],
];
$detailId = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$detail = $detailId ? MaintenanceRequest::findForStudentUser($connection, $portalUserId, $detailId) : null;
if ($detailId && !$detail) http_response_code(404);

render_student_header('Maintenance Requests', '', 'student-maintenance', $portalMenu);
?>
<div class="student-portal-content student-maintenance-page">
    <?php if ($flash): ?><p class="room-notice <?= $esc($flash['type']) ?>" role="status"><?= $esc($flash['message']) ?></p><?php endif; ?>
    <?php if ($detailId && !$detail): ?><p class="room-notice" role="status">This request is unavailable.</p><?php endif; ?>

    <section class="cards student-maintenance-stats" aria-label="Maintenance request summary">
        <?php foreach ($summaryCards as $status => [$symbol, $tone]): ?>
            <article class="card <?= $tone ?>">
                <span class="card-icon"><?= icon($symbol, 20) ?></span>
                <div class="card-info"><p><?= $esc($status) ?></p><strong><?= number_format($statusCounts[$status] ?? 0) ?></strong></div>
            </article>
        <?php endforeach; ?>
    </section>

    <section class="panel student-maintenance-panel">
        <div class="panel-head"><h2>Submit Maintenance Request</h2></div>
        <?php if (!$canSubmit): ?>
            <p class="room-notice" id="maintenance-eligibility" role="status"><?= $esc($eligibilityMessage) ?></p>
        <?php endif; ?>
        <form method="post" action="maintenance.php" enctype="multipart/form-data" class="room-form">
            <input type="hidden" name="csrf_token" value="<?= $esc($portalCsrf) ?>">
            <input type="hidden" name="submission_token" value="<?= $esc($requestToken) ?>">
            <fieldset class="maintenance-fields" <?= $canSubmit ? '' : 'disabled aria-describedby="maintenance-eligibility"' ?>>
                <div class="student-form-grid">
                    <label class="room-field"><span>Assigned room</span><input value="<?= $esc($assignedRoom ?? 'Not assigned') ?>" readonly></label>
                    <label class="room-field"><span>Category</span><select name="category" required>
                        <option value="">Select a category</option>
                        <?php foreach (MaintenanceRequest::categories() as $category): ?>
                            <option <?= ($form['category'] ?? '') === $category ? 'selected' : '' ?>><?= $esc($category) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label class="room-field"><span>Issue title</span><input name="title" maxlength="150" minlength="3" placeholder="e.g. Bathroom tap is leaking" value="<?= $esc($form['title'] ?? '') ?>" required></label>
                    <label class="room-field"><span>Priority</span><select name="priority" required>
                        <?php foreach (MaintenanceRequest::priorities() as $priority): ?>
                            <option <?= ($form['priority'] ?? 'Normal') === $priority ? 'selected' : '' ?>><?= $esc($priority) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label class="room-field student-span-two"><span>Description</span><textarea name="description" rows="2" maxlength="5000" minlength="10" placeholder="Describe the issue, where it is, and when it started." required><?= $esc($form['description'] ?? '') ?></textarea></label>
                </div>
                <div class="maintenance-form-footer">
                    <div class="maintenance-upload" data-maintenance-upload data-max-bytes="<?= StudentProfileImage::MAX_BYTES ?>">
                        <div class="maintenance-upload-media">
                            <input class="maintenance-upload-input" id="maintenance-upload-photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp" aria-describedby="maintenance-photo-help maintenance-photo-status">
                            <label class="room-photo-add maintenance-upload-tile" for="maintenance-upload-photo">
                                <?= icon('add', 20) ?><span>Upload Photo</span>
                            </label>
                            <div class="room-admin-photo-card" data-maintenance-preview hidden>
                                <img alt="Selected maintenance photo">
                                <details class="room-photo-menu">
                                    <summary aria-label="Photo actions"><?= icon('more', 16) ?></summary>
                                    <div class="room-photo-options">
                                        <button type="button" data-photo-replace>Replace Photo</button>
                                        <button type="button" data-photo-remove>Remove Photo</button>
                                    </div>
                                </details>
                            </div>
                        </div>
                        <small id="maintenance-photo-help">Optional · JPG, PNG, or WebP · 2 MB max</small>
                        <p class="room-muted maintenance-upload-status" id="maintenance-photo-status" role="status"></p>
                    </div>
                    <div class="room-form-actions">
                        <a href="maintenance.php" class="room-button room-button-secondary">Clear</a>
                        <button class="room-button room-button-primary" type="submit">Submit Request</button>
                    </div>
                </div>
            </fieldset>
        </form>
    </section>

    <section class="panel student-maintenance-panel">
        <div class="panel-head"><h2>My Requests</h2><span class="room-muted"><?= number_format(count($requests)) ?> <?= count($requests) === 1 ? 'request' : 'requests' ?></span></div>
        <?php if (!$requests): ?>
            <div class="maintenance-empty">
                <?= icon('clipboard', 24) ?>
                <p class="room-muted">No maintenance requests yet.</p>
            </div>
        <?php else: ?>
            <div class="table-container">
                <table class="room-table student-history-table">
                    <thead><tr><th>Request ID</th><th>Room</th><th>Category</th><th>Issue title</th><th>Priority</th><th>Submitted</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php foreach ($requests as $request): $id = (int) $request['maintenance_id']; ?>
                        <tr id="maintenance-<?= $id ?>" class="notification-record-target">
                            <td>#<?= $id ?></td>
                            <td><?= $esc($request['room_number'] ?? 'Unavailable') ?></td>
                            <td><?= $esc($request['issue_category'] ?? 'Not recorded') ?></td>
                            <td><?= $esc($request['issue_title'] ?? 'Untitled request') ?></td>
                            <td><?= $esc($request['priority'] ?? 'Not recorded') ?></td>
                            <td><?= $esc($dateLabel($request['request_date'])) ?></td>
                            <td><span class="maintenance-status <?= $esc(strtolower(str_replace(' ', '-', $request['maintenance_status'] ?? ''))) ?>"><?= $esc($request['maintenance_status'] ?? 'Not recorded') ?></span></td>
                            <td><a class="room-button room-button-secondary" href="maintenance.php?id=<?= $id ?>#maintenance-<?= $id ?>">View Details</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>
<?php if ($detail): ?>
    <dialog class="record-dialog student-portal-dialog" data-open-on-load="true" aria-labelledby="maintenance-detail-title">
        <section class="panel room-context-panel">
            <div class="panel-head">
                <h2 id="maintenance-detail-title">Request #<?= (int) $detail['maintenance_id'] ?></h2>
                <a class="room-button room-button-secondary" href="maintenance.php">Close</a>
            </div>
            <dl class="room-details-grid">
                <div><dt>Room</dt><dd><?= $esc($detail['room_number'] ?? 'Unavailable') ?></dd></div>
                <div><dt>Category</dt><dd><?= $esc($detail['issue_category'] ?? 'Not recorded') ?></dd></div>
                <div><dt>Priority</dt><dd><?= $esc($detail['priority'] ?? 'Not recorded') ?></dd></div>
                <div><dt>Status</dt><dd><?= $esc($detail['maintenance_status'] ?? 'Not recorded') ?></dd></div>
                <div><dt>Submitted</dt><dd><?= $esc($dateLabel($detail['request_date'])) ?></dd></div>
                <?php if ($detail['scheduled_date']): ?><div><dt>Scheduled</dt><dd><?= $esc($dateLabel($detail['scheduled_date'])) ?></dd></div><?php endif; ?>
                <?php if ($detail['completed_date']): ?><div><dt>Completed</dt><dd><?= $esc($dateLabel($detail['completed_date'])) ?></dd></div><?php endif; ?>
                <div class="maintenance-detail-description"><dt><?= $esc($detail['issue_title'] ?? 'Issue description') ?></dt><dd><?= nl2br($esc($detail['issue_description'])) ?></dd></div>
                <?php if ($detail['admin_remarks']): ?><div class="maintenance-detail-description"><dt>Administrator remarks</dt><dd><?= nl2br($esc($detail['admin_remarks'])) ?></dd></div><?php endif; ?>
            </dl>
            <?php if ($detail['photo_filename']): ?>
                <img class="maintenance-photo" src="../access/maintenance-photo.php?id=<?= (int) $detail['maintenance_id'] ?>" alt="Photo attached to this request">
            <?php endif; ?>
        </section>
    </dialog>
<?php endif; ?>
<script defer src="../public/js/maintenance-photo-upload.js?v=<?= filemtime(__DIR__ . '/../public/js/maintenance-photo-upload.js') ?>"></script>
<?php render_student_footer(); ?>
