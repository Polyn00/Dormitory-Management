<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../partials/password-field.php';
require_once __DIR__ . '/_helpers.php';

require_login('student', true);
$connection = Database::connect();
$userId = (int) $_SESSION['user_id'];
$query = $connection->prepare("SELECT password_hash, password_change_required FROM users WHERE user_id = ? AND role = 'student' AND is_active = 1");
$query->execute([$userId]);
$account = $query->fetch();
if (!$account || !hash_equals(hash('sha256', $account['password_hash']), $_SESSION['student_password_fingerprint'] ?? '')) {
    header('Location: logout.php', true, 303);
    exit;
}
if ((int) $account['password_change_required'] !== 1) {
    header('Location: ../students/dashboard.php', true, 303);
    exit;
}

$csrfToken = auth_csrf_token();
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
    $confirmation = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
    if (!auth_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'Your session expired. Reload and try again.';
    } elseif (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
        $error = 'Use a password between 12 and 72 bytes.';
    } elseif (!hash_equals($password, $confirmation)) {
        $error = 'New password and confirmation do not match.';
    } elseif (password_verify($password, $account['password_hash'])) {
        $error = 'Choose a password different from your temporary password.';
    } else {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        if ($hash !== false) {
            $update = $connection->prepare("UPDATE users SET password_hash = ?, password_change_required = 0
                WHERE user_id = ? AND role = 'student' AND is_active = 1 AND password_change_required = 1 AND password_hash = ?");
            $update->execute([$hash, $userId, $account['password_hash']]);
            if ($update->rowCount() === 1) {
                session_regenerate_id(true);
                $_SESSION['student_password_fingerprint'] = hash('sha256', $hash);
                unset($_SESSION['auth_csrf_token']);
                header('Location: ../students/dashboard.php', true, 303);
                exit;
            }
        }
        $error = 'Your password could not be updated. Sign in again or contact the administrator.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Change temporary password | DormEase</title>
    <link rel="stylesheet" href="../public/css/login.css?v=<?= filemtime(__DIR__ . '/../public/css/login.css') ?>">
    <?php include __DIR__ . '/../partials/password-assets.php'; ?>
</head>
<body>
<main class="login-card">
    <div class="hero">
        <div class="brand">
            <svg viewBox="0 0 48 48" aria-hidden="true">
                <path d="M6 22 24 7l18 15v18H6z" fill="none" stroke="currentColor" stroke-width="3" stroke-linejoin="round"/>
                <path d="M19 42V27h10v15" fill="none" stroke="currentColor" stroke-width="3"/>
            </svg>
        </div>
    </div>
    <section class="panel" aria-labelledby="change-password-title">
        <div class="panel-content">
            <h1 id="change-password-title">Change Password</h1>
            <p class="auth-intro">Set a new password to continue to your student dashboard.</p>
            <?php if ($error !== ''): ?><p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <form class="form" method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <?php render_password_field('required-password', 'new_password', 'New password', 'Enter a new password', 'new-password'); ?>
                <?php render_password_field('required-confirm', 'confirm_password', 'Confirm new password', 'Re-enter your new password', 'new-password', 'required-password'); ?>
                <button type="submit" class="btn">Change Password</button>
            </form>
            <p class="auth-switch"><a href="logout.php">Sign out</a></p>
        </div>
    </section>
</main>
</body>
</html>
