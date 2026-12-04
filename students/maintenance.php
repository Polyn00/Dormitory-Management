<?php
require_once __DIR__ . '/_bootstrap.php';

$requestToken = $_SESSION['student_maintenance_submission'] ?? '';
if (!is_string($requestToken) || $requestToken === '') {
    $requestToken = bin2hex(random_bytes(32));
    $_SESSION['student_maintenance_submission'] = $requestToken;
}

$flash = $portalFlash;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = is_string($_POST['submission_token'] ?? null) ? $_POST['submission_token'] : '';
    unset($_SESSION['student_maintenance_submission']);
    if (!hash_equals($portalCsrf, is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '')
        || !hash_equals($requestToken, $postedToken) || !$portalStudent) {
        $flash = ['type' => 'error', 'message' => 'This request has expired or could not be verified. Reload the page and try again.'];
    } else {
        try {
            MaintenanceRequest::createForStudent($connection, $portalUserId, [
                'category' => is_string($_POST['category'] ?? null) ? $_POST['category'] : '',
                'title' => is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '',
                'description' => is_string($_POST['description'] ?? null) ? trim($_POST['description']) : '',
            ]);
            $flash = ['type' => 'success', 'message' => 'Your maintenance request was submitted.'];
        } catch (DomainException $exception) {
            $flash = ['type' => 'error', 'message' => $exception->getMessage()];
        } catch (PDOException $exception) {
            error_log('Student maintenance submission database error: ' . $exception->getMessage());
            $flash = ['type' => 'error', 'message' => 'Your request could not be submitted due to a database error.'];
        }
    }
    $_SESSION['student_portal_flash'] = $flash;
    header('Location: maintenance.php' . (($flash['type'] ?? '') === 'error' ? '?show_form=1' : ''), true, 303);
    exit;
}

$requests = $portalStudent ? MaintenanceRequest::getForStudentUser($connection, $portalUserId) : [];
render_student_header(
    'Maintenance Requests',
    'Submit an issue for your room and follow its progress.',
    'student-maintenance',
    $portalMenu
);
?>
<div class="student-portal-content">
    <?php if ($flash): ?>
        <div class="room-notice <?= $esc($flash['type']) ?>" role="status"><?= $esc($flash['message']) ?></div>
    <?php endif; ?>
    <?php if (!$portalStudent): ?>
        <section class="panel"><p>Your student account link needs administrator review.</p></section>
    <?php else: ?>
        <section class="panel">
            <div class="panel-head">
                <div><h2>My Requests</h2><p>Your submitted requests and current statuses.</p></div>
                <?php if ($portalIsActiveResident): ?>
                    <button class="room-button room-button-primary" type="button" id="maintenance-open">Submit Request</button>
                <?php endif; ?>
            </div>
            <?php if (!$portalIsActiveResident): ?>
                <p class="room-notice">Maintenance requests are available after identity verification, room assignment, and move-in confirmation.</p>
            <?php endif; ?>
            <div class="table-container">
                <table class="room-table student-history-table">
                    <thead><tr><th>Request</th><th>Room</th><th>Category</th><th>Title / Description</th><th>Date</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php if (!$requests): ?>
                        <tr><td colspan="6" class="empty">You have not submitted any maintenance requests.</td></tr>
                    <?php else: foreach ($requests as $request): ?>
                        <tr>
                            <td>#<?= (int) $request['maintenance_id'] ?></td>
                            <td><?= $esc($request['room_number'] ?? 'Room unavailable') ?></td>
                            <td><?= $esc($request['issue_category'] ?? 'Legacy request') ?></td>
                            <td><strong><?= $esc($request['issue_title'] ?? '') ?></strong><br><?= nl2br($esc($request['issue_description'])) ?></td>
                            <td><?= $esc($dateLabel($request['request_date'])) ?></td>
                            <td><span class="student-residency-badge status-<?= strtolower(str_replace(' ', '-', (string) $request['maintenance_status'])) ?>"><?= $esc($request['maintenance_status']) ?></span></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php if ($portalIsActiveResident): ?>
            <dialog class="record-dialog student-portal-dialog" id="maintenance-request-dialog" data-open-on-load="false" aria-labelledby="maintenance-title">
                <form method="post" class="student-dialog-form">
                    <header class="student-dialog-header">
                        <div><h2 id="maintenance-title">Submit Maintenance Request</h2><p>Describe the issue so the dorm team can review it.</p></div>
                        <button type="button" class="student-dialog-close" data-record-dialog-close aria-label="Close">×</button>
                    </header>
                    <div class="student-dialog-body">
                        <input type="hidden" name="csrf_token" value="<?= $esc($portalCsrf) ?>">
                        <input type="hidden" name="submission_token" value="<?= $esc($requestToken) ?>">
                        <div class="student-form-grid">
                            <label class="room-field"><span>Assigned room</span><input value="<?= $esc($portalStudent['room_number'] ?? 'Needs administrator review') ?>" readonly></label>
                            <label class="room-field"><span>Issue category</span><select name="category" required><option value="">Choose category</option><?php foreach (['Electrical', 'Plumbing', 'Furniture', 'Internet', 'Door or Lock', 'Other'] as $category): ?><option><?= $esc($category) ?></option><?php endforeach; ?></select></label>
                            <label class="room-field student-span-two"><span>Issue title</span><input name="title" maxlength="150" minlength="3" required></label>
                            <label class="room-field student-span-two"><span>Description</span><textarea name="description" rows="5" maxlength="5000" minlength="10" required></textarea></label>
                        </div>
                        <p class="room-muted">Photo attachments are not supported by the current application.</p>
                    </div>
                    <footer class="student-dialog-footer">
                        <button type="button" class="room-button room-button-secondary" data-record-dialog-close>Cancel</button>
                        <button class="room-button room-button-primary" type="submit">Submit Request</button>
                    </footer>
                </form>
            </dialog>
        <?php endif; ?>
    <?php endif; ?>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const dialog = document.getElementById('maintenance-request-dialog');
    const openButton = document.getElementById('maintenance-open');
    if (openButton && dialog) openButton.addEventListener('click', () => dialog.showModal());
    if (dialog && new URLSearchParams(location.search).get('show_form') === '1') dialog.showModal();
});
</script>
<?php render_student_footer(); ?>
