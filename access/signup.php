<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/student.php';
require_once __DIR__ . '/../models/registration_email.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/../partials/student-education.php';
require_once __DIR__ . '/../partials/password-field.php';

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
$education = [];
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
    $education = StudentEducation::values($_POST);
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
                array_intersect_key($_POST, array_flip(StudentEducation::FIELDS)),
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
    <?php include __DIR__ . '/../partials/password-assets.php'; ?>
    <script defer src="../public/js/education-fields.js?v=<?= filemtime(__DIR__ . '/../public/js/education-fields.js') ?>"></script>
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
                    <p>You can sign in now. The dormitory administrator will review your identity before you can submit a booking request. Registration does not reserve, assign, or guarantee a room.</p>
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
                    <?php render_student_education_fields($education); ?>
                    <?php render_password_field('password', 'password', 'Password', 'Enter a password', 'new-password'); ?>
                    <?php render_password_field('confirm-password', 'confirm_password', 'Confirm password', 'Re-enter your password', 'new-password', 'password'); ?>
                    <p class="form-note">You can sign in after registration. The administrator must verify your identity before you can submit a booking request. Registration does not reserve or assign a room.</p>
                    <button type="submit" class="btn">Create account</button>
                </form>
                <p class="auth-switch">Already have an account? <a href="login.php<?= htmlspecialchars(auth_room_query($roomId), ENT_QUOTES, 'UTF-8') ?>">Sign in</a></p>
            <?php endif; ?>
            <a class="home-link" href="../index.php">Back to Home</a>
        </div>
    </section>
</main>
</body>
</html>
