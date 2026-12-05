<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/system_settings.php';
require_once __DIR__ . '/_helpers.php';

$connection = Database::connect();
$roomIdValue = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['room_id'] ?? '')
    : ($_GET['room_id'] ?? '');
$roomId = auth_read_room_id($connection, $roomIdValue);
$csrfToken = auth_csrf_token();
$emailAddress = '';
$error = '';
$instructionsShown = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $emailAddress = isset($_POST['email_address']) && is_string($_POST['email_address'])
        ? trim($_POST['email_address'])
        : '';
    if (!auth_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif (filter_var($emailAddress, FILTER_VALIDATE_EMAIL) === false || strlen($emailAddress) > 254) {
        $error = 'Enter a valid registered email address.';
    } else {
        $instructionsShown = true;
    }
}

$contactSettings = SystemSettings::getDormitorySettings($connection);
$safePhone = preg_replace('/[^0-9+]/', '', (string) ($contactSettings['contact_number'] ?? ''));
$contactEmail = trim((string) ($contactSettings['email_address'] ?? ''));
$facebookUrl = trim((string) ($contactSettings['facebook_page_url'] ?? ''));
$messengerUrl = trim((string) ($contactSettings['messenger_url'] ?? ''));
$isSafeFacebookUrl = filter_var($facebookUrl, FILTER_VALIDATE_URL) !== false
    && strtolower((string) parse_url($facebookUrl, PHP_URL_SCHEME)) === 'https';
$isSafeMessengerUrl = filter_var($messengerUrl, FILTER_VALIDATE_URL) !== false
    && strtolower((string) parse_url($messengerUrl, PHP_URL_SCHEME)) === 'https';
$hasConfiguredContact = $safePhone !== '' || filter_var($contactEmail, FILTER_VALIDATE_EMAIL) !== false
    || $isSafeFacebookUrl || $isSafeMessengerUrl;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Forgot password | DormEase</title>
    <link rel="stylesheet" href="../public/css/login.css?v=<?= filemtime(__DIR__ . '/../public/css/login.css') ?>">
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
    <section class="panel" aria-labelledby="forgot-password-title">
        <div class="panel-content">
            <h1 id="forgot-password-title">Forgot password?</h1>
            <p class="auth-intro">Enter the email address on your account to view the available recovery steps.</p>
            <?php if ($error !== ''): ?><p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <?php if ($instructionsShown): ?>
                <div class="auth-notice" role="status">
                    <strong>No reset email was sent.</strong> Email delivery and self-service password recovery are not configured. Your email address was not stored or sent. For your security, this page does not confirm whether an account exists.
                </div>
                <p class="form-note">Contact the dormitory administrator and provide your registered email address. The administrator must verify your identity and use <strong>Warden → Student Records → Reset Password</strong> to set a temporary password. After signing in, change it in your student account settings.</p>
                <?php if ($hasConfiguredContact): ?>
                    <div class="recovery-contacts" aria-label="Official dormitory contact information">
                        <?php if ($safePhone !== ''): ?><a href="tel:<?= htmlspecialchars($safePhone, ENT_QUOTES, 'UTF-8') ?>">Call <?= htmlspecialchars((string) $contactSettings['contact_number'], ENT_QUOTES, 'UTF-8') ?></a><?php endif; ?>
                        <?php if (filter_var($contactEmail, FILTER_VALIDATE_EMAIL) !== false): ?><a href="mailto:<?= htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8') ?></a><?php endif; ?>
                        <?php if ($isSafeFacebookUrl): ?><a href="<?= htmlspecialchars($facebookUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer">Facebook page</a><?php endif; ?>
                        <?php if ($isSafeMessengerUrl): ?><a href="<?= htmlspecialchars($messengerUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer">Message us</a><?php endif; ?>
                    </div>
                <?php else: ?>
                    <p class="auth-notice">No official public contact method is configured. Please contact the dormitory administrator through your usual official channel.</p>
                <?php endif; ?>
            <?php else: ?>
                <form class="form" method="post" autocomplete="on">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <?php if ($roomId > 0): ?><input type="hidden" name="room_id" value="<?= $roomId ?>"><?php endif; ?>
                    <label for="email-address">Registered email address</label>
                    <input id="email-address" name="email_address" type="email" maxlength="254" autocomplete="email" value="<?= htmlspecialchars($emailAddress, ENT_QUOTES, 'UTF-8') ?>" required>
                    <button type="submit" class="btn">Show recovery instructions</button>
                </form>
            <?php endif; ?>
            <p class="auth-switch"><a href="login.php<?= htmlspecialchars(auth_room_query($roomId), ENT_QUOTES, 'UTF-8') ?>">Back to sign in</a></p>
            <a class="home-link" href="../index.php">Back to home</a>
        </div>
    </section>
</main>
</body>
</html>
