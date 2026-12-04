<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/student.php';
require_once __DIR__ . '/../models/registration_email.php';
require_once __DIR__ . '/_helpers.php';

$connection = Database::connect();
$roomIdValue = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['room_id'] ?? '')
    : ($_GET['room_id'] ?? '');
$roomId = auth_read_room_id($connection, $roomIdValue);
$roomWasProvided = (is_string($roomIdValue) || is_int($roomIdValue))
    && trim((string) $roomIdValue) !== '';
$csrfToken = auth_csrf_token();
$errors = [];
$registration = [
    'full_name' => '',
    'email_address' => '',
    'contact_number' => '',
    'username' => '',
];
$flash = $_SESSION['auth_flash'] ?? null;
unset($_SESSION['auth_flash']);

if (!empty($_SESSION['user_id']) && in_array($_SESSION['role'] ?? '', ['admin', 'student'], true)) {
    $destination = $_SESSION['role'] === 'admin'
        ? '../warden/dashboard.php'
        : auth_room_return_url($connection, $roomId);
    header('Location: ' . $destination, true, 303);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (array_keys($registration) as $field) {
        $registration[$field] = isset($_POST[$field]) && is_string($_POST[$field])
            ? trim($_POST[$field])
            : '';
    }
    $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
    $confirmPassword = isset($_POST['confirm_password']) && is_string($_POST['confirm_password'])
        ? $_POST['confirm_password']
        : '';

    if (!auth_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Reload the page and try again.';
    } else {
        if ($roomWasProvided && $roomId === 0) {
            $errors[] = 'The selected room no longer exists. Browse rooms and choose again before registering.';
        }
        $nameLength = preg_match_all('/./us', $registration['full_name']);
        if ($registration['full_name'] === '' || $nameLength === false || $nameLength > 100
            || preg_match('/[\x00-\x1F\x7F]/', $registration['full_name'])) {
            $errors[] = 'Enter a valid full name no longer than 100 characters.';
        }
        if (!Student::isValidEmailAddress($registration['email_address'])
            || $registration['email_address'] === '') {
            $errors[] = 'Enter a valid email address.';
        }
        if (!Student::isValidContactNumber($registration['contact_number'])) {
            $errors[] = 'Enter a contact number with at least 7 digits and no more than 20 characters.';
        }
        if (!Student::isValidUsername($registration['username'])) {
            $errors[] = 'Username must be 3-50 characters using letters, numbers, dots, underscores, or hyphens.';
        }
        if (strlen($password) < 12 || strlen($password) > 72) {
            $errors[] = 'Password must be 12-72 bytes long.';
        }
        if ($password !== $confirmPassword) {
            $errors[] = 'The password confirmation does not match.';
        }
    }

    if ($errors === []) {
        try {
            Student::registerPublicRenter(
                $connection,
                $registration['full_name'],
                $registration['email_address'],
                $registration['contact_number'],
                $registration['username'],
                $password,
                $roomId
            );
            $emailSent = RegistrationEmail::sendSubmission(
                $registration['email_address'],
                $registration['full_name'],
                $roomId
            );
            $_SESSION['auth_flash'] = [
                'email_sent' => $emailSent,
            ];
            header('Location: signup.php' . ($roomId > 0 ? '?room_id=' . $roomId : ''), true, 303);
            exit;
        } catch (DomainException $exception) {
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Public renter registration database error: ' . $exception->getMessage());
            $errors[] = 'Registration could not be completed because of a database error. Please try again later.';
        } catch (RuntimeException $exception) {
            error_log('Public renter registration password hashing error: ' . $exception->getMessage());
            $errors[] = 'The password could not be secured. No account was created.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign up | DormEase</title>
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
    <section class="panel" aria-labelledby="sign-up-title">
        <div class="panel-content">
            <h1 id="sign-up-title">Create your account</h1>
            <?php if (is_array($flash)): ?>
                <div class="auth-notice registration-confirmation" role="status">
                    <h2>Registration submitted successfully.</h2>
                    <p><strong>Account access: Active. Identity verification: Pending.</strong></p>
                    <p>You can sign in now. The dormitory administrator will review your identity before approving any booking. Registration does not reserve, assign, or guarantee a room.</p>
                </div>
                <p class="auth-notice <?= !empty($flash['email_sent']) ? '' : 'auth-notice-warning' ?>" role="status">
                    <?= !empty($flash['email_sent'])
                        ? 'The registration confirmation was accepted by the email transport for delivery to your registered email address.'
                        : 'The registration confirmation email could not be sent. You can still sign in; email delivery requires administrator configuration.' ?>
                </p>
                <a class="btn auth-button-link" href="login.php<?= htmlspecialchars(auth_room_query($roomId), ENT_QUOTES, 'UTF-8') ?>">Sign in</a>
            <?php else: ?>
                <?php foreach ($errors as $error): ?>
                    <p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endforeach; ?>
                <form class="form" method="post" autocomplete="on">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <?php if ($roomId > 0): ?><input type="hidden" name="room_id" value="<?= $roomId ?>"><?php endif; ?>
                    <label for="full-name">Full name</label>
                    <input id="full-name" name="full_name" type="text" maxlength="100" autocomplete="name" value="<?= htmlspecialchars($registration['full_name'], ENT_QUOTES, 'UTF-8') ?>" required>
                    <label for="email-address">Email address</label>
                    <input id="email-address" name="email_address" type="email" maxlength="254" autocomplete="email" value="<?= htmlspecialchars($registration['email_address'], ENT_QUOTES, 'UTF-8') ?>" required>
                    <label for="contact-number">Contact number</label>
                    <input id="contact-number" name="contact_number" type="tel" maxlength="20" autocomplete="tel" value="<?= htmlspecialchars($registration['contact_number'], ENT_QUOTES, 'UTF-8') ?>" required>
                    <label for="username">Username</label>
                    <input id="username" name="username" type="text" minlength="3" maxlength="50" autocomplete="username" value="<?= htmlspecialchars($registration['username'], ENT_QUOTES, 'UTF-8') ?>" required>
                    <label for="password">Password <span class="field-hint">(12-72 characters, 72-byte maximum)</span></label>
                    <div class="pw">
                        <input id="password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
                        <button type="button" class="eye" data-password-toggle="password" aria-label="Show password">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/>
                            </svg>
                        </button>
                    </div>
                    <label for="confirm-password">Confirm password</label>
                    <div class="pw">
                        <input id="confirm-password" name="confirm_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
                        <button type="button" class="eye" data-password-toggle="confirm-password" aria-label="Show confirmation password">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/>
                            </svg>
                        </button>
                    </div>
                    <p class="form-note">You can sign in after registration. The administrator must verify your identity before approving a booking. Registration does not reserve or assign a room.</p>
                    <button type="submit" class="btn">Create account</button>
                </form>
                <p class="auth-switch">Already have an account? <a href="login.php<?= htmlspecialchars(auth_room_query($roomId), ENT_QUOTES, 'UTF-8') ?>">Sign in</a></p>
            <?php endif; ?>
            <a class="home-link" href="../index.php">Back to Home</a>
        </div>
    </section>
</main>
<script>
document.querySelectorAll('[data-password-toggle]').forEach((button) => {
    button.addEventListener('click', () => {
        const password = document.getElementById(button.dataset.passwordToggle);
        const show = password.type === 'password';
        password.type = show ? 'text' : 'password';
        button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    });
});
</script>
</body>
</html>
