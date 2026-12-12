<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../partials/password-field.php';

$error = '';
$passwordErrors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
    $new = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
    $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
    if (!hash_equals($portalCsrf, is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '')) {
        $error = 'Your session expired. Reload and try again.';
    }
    if (strlen($new) < 12 || strlen($new) > 72) {
        $passwordErrors['new'] = 'Use a password between 12 and 72 bytes.';
    }
    if (!hash_equals($new, $confirm)) {
        $passwordErrors['confirm'] = 'New password and confirmation do not match.';
    }
    if ($error === '' && $passwordErrors === []) {
        $query = $connection->prepare("SELECT password_hash FROM users WHERE user_id=:id AND role='student' AND is_active=1");
        $query->execute(['id' => $portalUserId]);
        $hash = $query->fetchColumn();
        if (!is_string($hash) || !password_verify($current, $hash)) {
            $passwordErrors['current'] = 'Current password is incorrect.';
        } else {
            $newHash = password_hash($new, PASSWORD_DEFAULT);
            $update = $connection->prepare(
                "UPDATE users SET password_hash=:hash WHERE user_id=:id AND role='student' AND is_active=1 AND password_hash=:previous"
            );
            $update->execute(['hash' => $newHash, 'id' => $portalUserId, 'previous' => $hash]);
            if ($update->rowCount() === 1) {
                session_regenerate_id(true);
                $_SESSION['student_password_fingerprint'] = hash('sha256', $newHash);
                $_SESSION['student_portal_flash'] = ['type' => 'success', 'message' => 'Your password has been changed.'];
                header('Location: settings.php', true, 303);
                exit;
            }
            $error = 'Your account changed while this form was open. Sign in again to continue.';
        }
    }
}
render_student_header('Settings', 'Manage your student account security.', 'student-settings', $portalMenu);
?>
<div class="student-portal-content student-settings-content">
    <?php if ($portalFlash): ?><div class="room-notice <?= $esc($portalFlash['type']) ?>" role="status"><?= $esc($portalFlash['message']) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="room-notice error" role="alert"><?= $esc($error) ?></div><?php endif; ?>
    <section class="panel student-settings-panel" aria-labelledby="student-password-heading">
        <header class="student-password-header">
            <span class="settings-section-icon"><?= icon('lock', 19) ?></span>
            <div>
                <h2 id="student-password-heading">Change Password</h2>
                <p>Keep your account safe and secure.</p>
            </div>
        </header>
        <form method="post" class="room-form student-settings-form password-form">
            <input type="hidden" name="csrf_token" value="<?= $esc($portalCsrf) ?>">
            <?php render_password_field('student-current-password', 'current_password', 'Current Password', 'Enter your current password', 'current-password', '', $passwordErrors['current'] ?? ''); ?>
            <?php render_password_field('student-new-password', 'new_password', 'New Password', 'Enter a new password', 'new-password', '', $passwordErrors['new'] ?? ''); ?>
            <?php render_password_field('student-confirm-password', 'confirm_password', 'Confirm New Password', 'Re-enter your new password', 'new-password', 'student-new-password', $passwordErrors['confirm'] ?? ''); ?>
            <div class="student-password-actions">
                <button class="room-button room-button-secondary" type="reset">Clear</button>
                <button class="room-button room-button-primary" type="submit"><?= icon('check') ?><span>Change Password</span></button>
            </div>
        </form>
    </section>
</div>
<?php render_student_footer(); ?>
