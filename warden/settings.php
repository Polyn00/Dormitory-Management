<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../partials/icons.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/system_settings.php';

require_login('admin');

$connection = Database::connect();
if (empty($_SESSION['settings_csrf_token'])) {
    $_SESSION['settings_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['settings_csrf_token'];
$flash = $_SESSION['settings_flash'] ?? null;
unset($_SESSION['settings_flash']);

$readString = static function (array $source, string $key): string {
    return isset($source[$key]) && is_string($source[$key]) ? trim($source[$key]) : '';
};
$fieldLength = static function (string $value): int|false {
    return preg_match_all('/./us', $value);
};
$hasControlCharacters = static function (string $value): bool {
    return preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1;
};

$errors = [];
$submittedAction = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? $readString($_POST, 'action')
    : '';
$administratorId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
$administratorId = $administratorId === false ? 0 : (int) $administratorId;
$administrator = SystemSettings::getAdministrator($connection, $administratorId);
$dormitorySettings = SystemSettings::getDormitorySettings($connection);
$administratorForm = [
    'full_name' => $administrator['full_name'] ?? '',
    'username' => $administrator['username'] ?? '',
    'email_address' => $administrator['email_address'] ?? '',
];
$dormitoryForm = [
    'dormitory_name' => $dormitorySettings['dormitory_name'],
    'address' => $dormitorySettings['address'],
    'contact_number' => $dormitorySettings['contact_number'] ?? '',
    'email_address' => $dormitorySettings['email_address'] ?? '',
    'description' => $dormitorySettings['description'] ?? '',
];
$confirmSettingsSave = (bool) $dormitorySettings['confirm_settings_save'];

if ($administrator === null) {
    http_response_code(403);
    exit('The active administrator account could not be identified.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $readString($_POST, 'csrf_token');
    if (!hash_equals($csrfToken, $submittedToken)) {
        $errors[] = 'Your session token has expired. Reload the page and try again.';
    } elseif ($submittedAction === 'save-dormitory') {
        foreach (array_keys($dormitoryForm) as $field) {
            $dormitoryForm[$field] = $readString($_POST, $field);
        }

        $nameLength = $fieldLength($dormitoryForm['dormitory_name']);
        if ($dormitoryForm['dormitory_name'] === '') {
            $errors[] = 'Dormitory name is required.';
        } elseif ($nameLength === false || $nameLength > 150) {
            $errors[] = 'Dormitory name must be 150 characters or fewer.';
        } elseif ($hasControlCharacters($dormitoryForm['dormitory_name'])) {
            $errors[] = 'Dormitory name cannot contain control characters.';
        }

        $addressLength = $fieldLength($dormitoryForm['address']);
        if ($dormitoryForm['address'] === '') {
            $errors[] = 'Address is required.';
        } elseif ($addressLength === false || $addressLength > 255) {
            $errors[] = 'Address must be 255 characters or fewer.';
        } elseif ($hasControlCharacters($dormitoryForm['address'])) {
            $errors[] = 'Address cannot contain control characters.';
        }

        foreach (['contact_number' => 30, 'email_address' => 254] as $field => $maxLength) {
            $length = $fieldLength($dormitoryForm[$field]);
            if ($length === false || $length > $maxLength || $hasControlCharacters($dormitoryForm[$field])) {
                $errors[] = ucfirst(str_replace('_', ' ', $field)) . ' is invalid or too long.';
            }
        }
        if ($dormitoryForm['email_address'] !== ''
            && filter_var($dormitoryForm['email_address'], FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Enter a valid dormitory email address.';
        }

        $descriptionLength = $fieldLength($dormitoryForm['description']);
        if ($descriptionLength === false
            || $descriptionLength > 5000
            || $hasControlCharacters($dormitoryForm['description'])) {
            $errors[] = 'Description must be at most 5,000 characters and contain no prohibited control characters.';
        }

        if ($errors === []) {
            try {
                SystemSettings::saveDormitorySettings($connection, $dormitoryForm);
                $_SESSION['settings_flash'] = [
                    'type' => 'success',
                    'message' => 'Dormitory information saved successfully.',
                ];
                header('Location: settings.php#dormitory-information', true, 303);
                exit;
            } catch (PDOException $exception) {
                error_log('Dormitory settings database error: ' . $exception->getMessage());
                $errors[] = 'Dormitory information could not be saved because of a database error.';
            }
        }
    } elseif ($submittedAction === 'save-administrator') {
        foreach (array_keys($administratorForm) as $field) {
            $administratorForm[$field] = $readString($_POST, $field);
        }

        $nameLength = $fieldLength($administratorForm['full_name']);
        if ($administratorForm['full_name'] === '') {
            $errors[] = 'Administrator name is required.';
        } elseif ($nameLength === false || $nameLength > 100 || $hasControlCharacters($administratorForm['full_name'])) {
            $errors[] = 'Administrator name must be at most 100 characters and contain no control characters.';
        }

        $usernameLength = $fieldLength($administratorForm['username']);
        if ($administratorForm['username'] === '') {
            $errors[] = 'Username is required.';
        } elseif ($usernameLength === false || $usernameLength > 50 || $hasControlCharacters($administratorForm['username'])) {
            $errors[] = 'Username must be at most 50 characters and contain no control characters.';
        }

        $emailLength = $fieldLength($administratorForm['email_address']);
        if ($emailLength === false || $emailLength > 254 || $hasControlCharacters($administratorForm['email_address'])) {
            $errors[] = 'Administrator email address is invalid or too long.';
        } elseif ($administratorForm['email_address'] !== ''
            && filter_var($administratorForm['email_address'], FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Enter a valid administrator email address.';
        }

        if ($errors === []) {
            try {
                SystemSettings::updateAdministrator(
                    $connection,
                    $administratorId,
                    $administratorForm['full_name'],
                    $administratorForm['username'],
                    $administratorForm['email_address'] === '' ? null : $administratorForm['email_address']
                );
                $_SESSION['settings_flash'] = [
                    'type' => 'success',
                    'message' => 'Administrator account information saved successfully.',
                ];
                header('Location: settings.php#administrator-account', true, 303);
                exit;
            } catch (PDOException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                    $duplicateKey = (string) ($exception->errorInfo[2] ?? '');
                    $errors[] = strpos($duplicateKey, 'uq_users_email_address') !== false
                        ? 'That administrator email address is already in use.'
                        : 'That username is already in use.';
                } else {
                    error_log('Administrator profile database error: ' . $exception->getMessage());
                    $errors[] = 'Administrator information could not be saved because of a database error.';
                }
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            }
        }
    } elseif ($submittedAction === 'change-password') {
        $currentPassword = isset($_POST['current_password']) && is_string($_POST['current_password'])
            ? $_POST['current_password']
            : '';
        $newPassword = isset($_POST['new_password']) && is_string($_POST['new_password'])
            ? $_POST['new_password']
            : '';
        $confirmPassword = isset($_POST['confirm_password']) && is_string($_POST['confirm_password'])
            ? $_POST['confirm_password']
            : '';

        if ($currentPassword === '') {
            $errors[] = 'Current password is required.';
        }
        if (strlen($newPassword) < 12 || strlen($newPassword) > 72) {
            $errors[] = 'New password must be between 12 and 72 bytes long.';
        }
        if (!hash_equals($newPassword, $confirmPassword)) {
            $errors[] = 'New password and confirmation do not match.';
        }
        if ($currentPassword !== '' && hash_equals($currentPassword, $newPassword)) {
            $errors[] = 'Choose a new password different from the current password.';
        }

        if ($errors === []) {
            try {
                SystemSettings::changeAdministratorPassword(
                    $connection,
                    $administratorId,
                    $currentPassword,
                    $newPassword
                );
                $_SESSION['settings_flash'] = [
                    'type' => 'success',
                    'message' => 'Administrator password changed successfully.',
                ];
                header('Location: settings.php#administrator-password', true, 303);
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Administrator password update database error: ' . $exception->getMessage());
                $errors[] = 'The password could not be changed because of a database error.';
            }
        }
    } elseif ($submittedAction === 'save-preferences') {
        $confirmSettingsSave = $readString($_POST, 'confirm_settings_save') === '1';

        try {
            SystemSettings::savePreferences($connection, $confirmSettingsSave);
            $_SESSION['settings_flash'] = [
                'type' => 'success',
                'message' => 'System preferences saved successfully.',
            ];
            header('Location: settings.php#system-preferences', true, 303);
            exit;
        } catch (PDOException $exception) {
            error_log('System preferences database error: ' . $exception->getMessage());
            $errors[] = 'System preferences could not be saved because of a database error.';
        }
    } else {
        $errors[] = 'The requested settings action is invalid.';
    }
}

$dormitorySettings = SystemSettings::getDormitorySettings($connection);
$confirmSettingsSave = (bool) $dormitorySettings['confirm_settings_save'];
$pageTitle = 'Settings';
$pageSubtitle = 'Manage dormitory information and administrator preferences.';
$activePage = 'settings';

include __DIR__ . '/../partials/header.php';
?>

<div class="rooms-page settings-page" data-confirm-settings-save="<?= $confirmSettingsSave ? 'true' : 'false' ?>">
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

    <section class="panel room-context-panel settings-section" id="dormitory-information">
        <div class="settings-section-heading">
            <div class="settings-section-icon"><?= icon('rooms') ?></div>
            <div>
                <h2>Dormitory Information</h2>
                <p>Manage the contact and identifying information used by this local DormEase installation.</p>
            </div>
        </div>
        <?php if ($dormitoryForm['dormitory_name'] === ''): ?>
            <p class="room-muted">No dormitory details have been saved yet. Enter the actual dormitory information to configure this section.</p>
        <?php endif; ?>
        <form method="post" action="settings.php#dormitory-information" class="room-form settings-form" data-settings-form>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="save-dormitory">
            <div class="room-form-grid settings-form-grid">
                <label class="room-field" for="dormitory-name">
                    <span>Dormitory Name</span>
                    <input id="dormitory-name" name="dormitory_name" type="text" maxlength="150" required value="<?= htmlspecialchars($dormitoryForm['dormitory_name'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <label class="room-field" for="dormitory-address">
                    <span>Address</span>
                    <input id="dormitory-address" name="address" type="text" maxlength="255" required value="<?= htmlspecialchars($dormitoryForm['address'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <label class="room-field" for="dormitory-contact">
                    <span>Contact Number</span>
                    <input id="dormitory-contact" name="contact_number" type="tel" maxlength="30" value="<?= htmlspecialchars($dormitoryForm['contact_number'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <label class="room-field" for="dormitory-email">
                    <span>Email Address</span>
                    <input id="dormitory-email" name="email_address" type="email" maxlength="254" value="<?= htmlspecialchars($dormitoryForm['email_address'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <label class="room-field settings-full-width" for="dormitory-description">
                    <span>Description</span>
                    <textarea id="dormitory-description" name="description" rows="4" maxlength="5000"><?= htmlspecialchars($dormitoryForm['description'], ENT_QUOTES, 'UTF-8') ?></textarea>
                </label>
            </div>
            <div class="room-form-actions settings-form-actions">
                <button class="room-button room-button-primary" type="submit"><?= icon('check') ?><span>Save Changes</span></button>
                <a class="room-button room-button-secondary" href="settings.php#dormitory-information">Cancel</a>
            </div>
        </form>
    </section>

    <section class="panel room-context-panel settings-section" id="administrator-account">
        <div class="settings-section-heading">
            <div class="settings-section-icon"><?= icon('accounts') ?></div>
            <div>
                <h2>Administrator Account</h2>
                <p>Update your administrator profile. Passwords are never displayed.</p>
            </div>
        </div>
        <?php if (($administratorForm['full_name'] ?? '') === '' || ($administratorForm['email_address'] ?? '') === ''): ?>
            <p class="room-muted">Name and email details were not available in the previous account schema; any missing values must be entered by the administrator.</p>
        <?php endif; ?>
        <form method="post" action="settings.php#administrator-account" class="room-form settings-form" data-settings-form>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="save-administrator">
            <div class="room-form-grid settings-form-grid">
                <label class="room-field" for="administrator-name">
                    <span>Administrator Name</span>
                    <input id="administrator-name" name="full_name" type="text" maxlength="100" required value="<?= htmlspecialchars($administratorForm['full_name'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <label class="room-field" for="administrator-username">
                    <span>Username</span>
                    <input id="administrator-username" name="username" type="text" maxlength="50" autocomplete="username" required value="<?= htmlspecialchars($administratorForm['username'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <label class="room-field" for="administrator-email">
                    <span>Email Address</span>
                    <input id="administrator-email" name="email_address" type="email" maxlength="254" autocomplete="email" value="<?= htmlspecialchars($administratorForm['email_address'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
            </div>
            <div class="room-form-actions settings-form-actions">
                <button class="room-button room-button-primary" type="submit"><?= icon('check') ?><span>Save Changes</span></button>
                <a class="room-button room-button-secondary" href="settings.php#administrator-account">Cancel</a>
            </div>
        </form>

        <div class="settings-subsection" id="administrator-password">
            <div>
                <h3>Change Password</h3>
                <p>Enter your current password and confirm a new password of at least 12 characters.</p>
            </div>
            <form method="post" action="settings.php#administrator-password" class="room-form settings-form" data-settings-form autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="change-password">
                <div class="room-form-grid settings-form-grid">
                    <label class="room-field" for="current-password">
                        <span>Current Password</span>
                        <input id="current-password" name="current_password" type="password" autocomplete="current-password" required>
                    </label>
                    <label class="room-field" for="new-password">
                        <span>New Password</span>
                        <input id="new-password" name="new_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
                    </label>
                    <label class="room-field" for="confirm-password">
                        <span>Confirm New Password</span>
                        <input id="confirm-password" name="confirm_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
                    </label>
                </div>
                <div class="room-form-actions settings-form-actions">
                    <button class="room-button room-button-primary" type="submit"><?= icon('check') ?><span>Change Password</span></button>
                    <a class="room-button room-button-secondary" href="settings.php#administrator-password">Cancel</a>
                </div>
            </form>
        </div>
    </section>

    <section class="panel room-context-panel settings-section" id="room-settings">
        <div class="settings-section-heading">
            <div class="settings-section-icon"><?= icon('beds') ?></div>
            <div>
                <h2>Room Settings</h2>
                <p>Room capacity and occupancy rules are managed by the existing room and booking modules.</p>
            </div>
        </div>
        <dl class="settings-information-grid">
            <div>
                <dt>Default Room Capacity</dt>
                <dd>Not configured; each room stores its own capacity.</dd>
            </div>
            <div>
                <dt>Availability and Occupancy</dt>
                <dd>Availability is calculated using each room’s capacity, assigned students, approved bookings, and maintenance status.</dd>
            </div>
        </dl>
        <p class="room-muted">These rules are read-only here to avoid overriding room capacities, student assignments, or bookings.</p>
    </section>

    <section class="panel room-context-panel settings-section" id="system-preferences">
        <div class="settings-section-heading">
            <div class="settings-section-icon"><?= icon('settings') ?></div>
            <div>
                <h2>System Preferences</h2>
                <p>Preferences for this offline, local DormEase installation.</p>
            </div>
        </div>
        <form method="post" action="settings.php#system-preferences" class="room-form settings-form" data-settings-form>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="save-preferences">
            <label class="settings-checkbox-field">
                <input type="hidden" name="confirm_settings_save" value="0">
                <input type="checkbox" name="confirm_settings_save" value="1" <?= $confirmSettingsSave ? 'checked' : '' ?>>
                <span>
                    <strong>Confirm before saving Settings changes</strong>
                    <small>Ask before saving Settings changes; existing action confirmations in other modules remain unchanged.</small>
                </span>
            </label>
            <div class="room-form-actions settings-form-actions">
                <button class="room-button room-button-primary" type="submit"><?= icon('check') ?><span>Save Changes</span></button>
                <a class="room-button room-button-secondary" href="settings.php#system-preferences">Cancel</a>
            </div>
        </form>
        <dl class="settings-information-grid">
            <div>
                <dt>Notifications</dt>
                <dd>Notification delivery is not available in the current system.</dd>
            </div>
            <div>
                <dt>Application Version</dt>
                <dd>No application version is defined in the current project.</dd>
            </div>
            <div>
                <dt>Installation</dt>
                <dd>Local PHP and MySQL installation; no external service is required.</dd>
            </div>
        </dl>
    </section>
</div>

<?php include __DIR__ . '/../partials/footer.php'; ?>
