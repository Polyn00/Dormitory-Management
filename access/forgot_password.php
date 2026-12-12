<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../models/system_settings.php';
require_once __DIR__ . '/_helpers.php';

$connection = Database::connect();
$roomId = auth_read_room_id($connection, $_GET['room_id'] ?? '');
$settings = SystemSettings::getDormitorySettings($connection);
$email = trim((string) ($settings['email_address'] ?? ''));
$phone = trim((string) ($settings['contact_number'] ?? ''));
$dialNumber = preg_replace('/[^0-9+]/', '', $phone);
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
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
            <p class="auth-intro">Don't worry! Our dormitory administrator can help you recover access to your account.</p>
            <section class="auth-notice" aria-labelledby="recovery-contact-title">
                <h2 id="recovery-contact-title">Dormitory contact information</h2>
                <p>Official email: <?php if (filter_var($email, FILTER_VALIDATE_EMAIL)): ?>
                    <a href="mailto:<?= $escape($email) ?>"><?= $escape($email) ?></a>
                <?php else: ?>Not configured<?php endif; ?></p>
                <?php if ($dialNumber !== ''): ?>
                    <p>Contact number: <a href="tel:<?= $escape($dialNumber) ?>"><?= $escape($phone) ?></a></p>
                <?php endif; ?>
                <p>The administrator must verify your identity before resetting your password.</p>
            </section>
            <a class="btn auth-button-link" href="../public/contact.php">Contact Administrator</a>
            <p class="auth-switch"><a href="login.php<?= $escape(auth_room_query($roomId)) ?>">Back to Sign in</a></p>
            <a class="home-link" href="../index.php">Back to home</a>
        </div>
    </section>
</main>
</body>
</html>
