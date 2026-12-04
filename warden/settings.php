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
$isOfficialSocialUrl = static function (string $url, array $allowedHosts): bool {
    $parts = parse_url($url);
    return filter_var($url, FILTER_VALIDATE_URL) !== false
        && is_array($parts)
        && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
        && in_array(strtolower((string) ($parts['host'] ?? '')), $allowedHosts, true)
        && !isset($parts['user'])
        && !isset($parts['pass'])
        && !isset($parts['port']);
};

$errors = [];
$submittedAction = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? $readString($_POST, 'action')
    : '';
$administratorId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
$administratorId = $administratorId === false ? 0 : (int) $administratorId;
$administrator = SystemSettings::getAdministrator($connection, $administratorId);
$dormitorySettings = SystemSettings::getDormitorySettings($connection);
$legacySocialUrl = trim((string) ($dormitorySettings['facebook_messenger_url'] ?? ''));
$legacySocialHost = strtolower((string) (parse_url($legacySocialUrl, PHP_URL_HOST) ?: ''));
$facebookHosts = ['facebook.com', 'www.facebook.com'];
$messengerHosts = ['m.me', 'messenger.com', 'www.messenger.com', 'facebook.com', 'www.facebook.com'];
$administratorForm = [
    'full_name' => $administrator['full_name'] ?? '',
    'username' => $administrator['username'] ?? '',
    'email_address' => $administrator['email_address'] ?? '',
];
$dormitoryForm = [
    'dormitory_name' => $dormitorySettings['dormitory_name'],
    'contact_person' => $dormitorySettings['contact_person'] ?? '',
    'address' => (string) ($dormitorySettings['address'] ?? ''),
    'contact_number' => $dormitorySettings['contact_number'] ?? '',
    'email_address' => $dormitorySettings['email_address'] ?? '',
    'facebook_page_url' => trim((string) ($dormitorySettings['facebook_page_url'] ?? '')) !== ''
        ? $dormitorySettings['facebook_page_url']
        : (in_array($legacySocialHost, $facebookHosts, true) ? $legacySocialUrl : ''),
    'messenger_url' => trim((string) ($dormitorySettings['messenger_url'] ?? '')) !== ''
        ? $dormitorySettings['messenger_url']
        : (in_array($legacySocialHost, $messengerHosts, true)
            && !in_array($legacySocialHost, $facebookHosts, true) ? $legacySocialUrl : ''),
    'visiting_hours' => $dormitorySettings['visiting_hours'] ?? '',
    'description' => $dormitorySettings['description'] ?? '',
];
$dormitoryView = $dormitoryForm;
$administratorView = $administratorForm;
$confirmSettingsSave = (bool) $dormitorySettings['confirm_settings_save'];
$dormitoryEditMode = $readString($_GET, 'edit') === 'dormitory'
    || $submittedAction === 'save-dormitory';
$administratorEditMode = $readString($_GET, 'edit') === 'administrator'
    || $submittedAction === 'save-administrator';
$passwordDialogOpen = $submittedAction === 'change-password';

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

        $contactPersonLength = $fieldLength($dormitoryForm['contact_person']);
        if ($contactPersonLength === false || $contactPersonLength > 150
            || $hasControlCharacters($dormitoryForm['contact_person'])) {
            $errors[] = 'Owner or contact person must be at most 150 characters and contain no control characters.';
        }

        $addressLength = $fieldLength($dormitoryForm['address']);
        if ($addressLength === false || $addressLength > 500) {
            $errors[] = 'Address must be 500 characters or fewer.';
        } elseif ($hasControlCharacters($dormitoryForm['address'])) {
            $errors[] = 'Address cannot contain control characters.';
        }

        foreach (['contact_number' => 30, 'email_address' => 254] as $field => $maxLength) {
            $length = $fieldLength($dormitoryForm[$field]);
            if ($length === false || $length > $maxLength || $hasControlCharacters($dormitoryForm[$field])) {
                $errors[] = ucfirst(str_replace('_', ' ', $field)) . ' is invalid or too long.';
            }
        }
        if ($dormitoryForm['contact_number'] !== ''
            && (preg_match('/\A\+?[0-9().\-\s]+\z/uD', $dormitoryForm['contact_number']) !== 1
                || preg_match('/[0-9]/', $dormitoryForm['contact_number']) !== 1)) {
            $errors[] = 'Enter a valid contact number.';
        }
        if ($dormitoryForm['email_address'] !== ''
            && filter_var($dormitoryForm['email_address'], FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Enter a valid dormitory email address.';
        }

        foreach ([
            'facebook_page_url' => [$facebookHosts, 'Use a valid HTTPS Facebook page URL.'],
            'messenger_url' => [$messengerHosts, 'Use a valid HTTPS Facebook or Messenger URL.'],
        ] as $field => [$allowedHosts, $errorMessage]) {
            $url = $dormitoryForm[$field];
            $length = $fieldLength($url);
            if ($length === false || $length > 500 || $hasControlCharacters($url)) {
                $errors[] = ucfirst(str_replace('_', ' ', $field)) . ' is invalid or too long.';
            } elseif ($url !== '' && !$isOfficialSocialUrl($url, $allowedHosts)) {
                $errors[] = $errorMessage;
            }
        }

        $visitingHoursLength = $fieldLength($dormitoryForm['visiting_hours']);
        if ($visitingHoursLength === false || $visitingHoursLength > 255
            || $hasControlCharacters($dormitoryForm['visiting_hours'])) {
            $errors[] = 'Visiting hours must be 255 characters or fewer and contain no prohibited control characters.';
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
$nonstandardCapacityRooms = $connection->query(
    'SELECT room_number, capacity FROM rooms WHERE capacity <> 2 ORDER BY room_number'
)->fetchAll();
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

    <div class="settings-tabs" role="tablist" aria-label="Settings sections" hidden>
        <button class="settings-tab" id="settings-tab-dormitory" type="button" role="tab" aria-controls="dormitory-information" data-settings-tab="dormitory-information">Dormitory Information</button>
        <button class="settings-tab" id="settings-tab-administrator" type="button" role="tab" aria-controls="administrator-account" data-settings-tab="administrator-account">Administrator Account</button>
        <button class="settings-tab" id="settings-tab-rooms" type="button" role="tab" aria-controls="room-settings" data-settings-tab="room-settings">Room Settings</button>
        <button class="settings-tab" id="settings-tab-preferences" type="button" role="tab" aria-controls="system-preferences" data-settings-tab="system-preferences">System Preferences</button>
    </div>

    <section class="panel room-context-panel settings-section" id="dormitory-information">
        <div class="settings-section-heading">
            <div class="settings-section-icon"><?= icon('rooms') ?></div>
            <div class="settings-section-copy">
                <h2>Dormitory Information</h2>
                <p>Public contact details shown to DormEase visitors.</p>
            </div>
            <div class="settings-section-actions">
                <?php if (!$dormitoryEditMode): ?>
                    <a class="room-button room-button-secondary" href="settings.php?edit=dormitory#dormitory-information">Edit Information</a>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($dormitoryView['contact_number'] === ''
            && $dormitoryView['email_address'] === ''
            && $dormitoryView['facebook_page_url'] === ''
            && $dormitoryView['messenger_url'] === ''): ?>
            <p class="room-muted">No public contact method is configured yet. Add verified details to help visitors reach the dormitory.</p>
        <?php endif; ?>
        <dl class="settings-information-grid settings-readonly" <?= $dormitoryEditMode ? 'hidden' : '' ?>>
            <?php foreach ([
                'Dormitory Name' => 'dormitory_name',
                'Owner or Contact Person' => 'contact_person',
                'Complete Dormitory Address' => 'address',
                'Contact Number' => 'contact_number',
                'Email Address' => 'email_address',
                'Facebook Page' => 'facebook_page_url',
                'Messenger' => 'messenger_url',
                'Visiting Hours' => 'visiting_hours',
                'Description' => 'description',
            ] as $label => $field): ?>
                <div>
                    <dt><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></dt>
                    <dd>
                        <?php if (in_array($field, ['facebook_page_url', 'messenger_url'], true)
                            && trim((string) $dormitoryView[$field]) !== ''
                            && $isOfficialSocialUrl(
                                (string) $dormitoryView[$field],
                                $field === 'facebook_page_url' ? $facebookHosts : $messengerHosts
                            )): ?>
                            <a href="<?= htmlspecialchars($dormitoryView[$field], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars($dormitoryView[$field], ENT_QUOTES, 'UTF-8') ?></a>
                        <?php else: ?>
                            <?= htmlspecialchars(trim((string) $dormitoryView[$field]) !== '' ? $dormitoryView[$field] : 'Not provided', ENT_QUOTES, 'UTF-8') ?>
                        <?php endif; ?>
                    </dd>
                </div>
            <?php endforeach; ?>
        </dl>
        <form method="post" action="settings.php#dormitory-information" class="room-form settings-form settings-edit-form" data-settings-form <?= $dormitoryEditMode ? '' : 'hidden' ?>>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="save-dormitory">
            <div class="room-form-grid settings-form-grid">
                <label class="room-field" for="dormitory-name">
                    <span>Dormitory Name</span>
                    <input id="dormitory-name" name="dormitory_name" type="text" maxlength="150" required value="<?= htmlspecialchars($dormitoryForm['dormitory_name'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <div class="settings-full-width settings-public-contact-heading">
                    <h3>Public Contact Information</h3>
                    <p>Enter verified owner/contact and visiting details. Visitors can use the configured phone, email, Facebook, or Messenger links.</p>
                </div>
                <label class="room-field" for="dormitory-contact-person">
                    <span>Owner or Contact Person</span>
                    <input id="dormitory-contact-person" name="contact_person" type="text" maxlength="150" value="<?= htmlspecialchars($dormitoryForm['contact_person'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <label class="room-field" for="dormitory-address">
                    <span>Complete Dormitory Address</span>
                    <input id="dormitory-address" name="address" type="text" maxlength="500" value="<?= htmlspecialchars($dormitoryForm['address'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <label class="room-field" for="dormitory-contact">
                    <span>Contact Number</span>
                    <input id="dormitory-contact" name="contact_number" type="tel" maxlength="30" value="<?= htmlspecialchars($dormitoryForm['contact_number'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <label class="room-field" for="dormitory-email">
                    <span>Email Address</span>
                    <input id="dormitory-email" name="email_address" type="email" maxlength="254" value="<?= htmlspecialchars($dormitoryForm['email_address'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <label class="room-field" for="dormitory-facebook-page">
                    <span>Facebook Page URL</span>
                    <input id="dormitory-facebook-page" name="facebook_page_url" type="url" maxlength="500" placeholder="https://facebook.com/your-page" value="<?= htmlspecialchars($dormitoryForm['facebook_page_url'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <label class="room-field" for="dormitory-messenger">
                    <span>Messenger URL</span>
                    <input id="dormitory-messenger" name="messenger_url" type="url" maxlength="500" placeholder="https://m.me/your-page" value="<?= htmlspecialchars($dormitoryForm['messenger_url'], ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <label class="room-field" for="dormitory-visiting-hours">
                    <span>Visiting Hours</span>
                    <input id="dormitory-visiting-hours" name="visiting_hours" type="text" maxlength="255" placeholder="Enter confirmed days and hours" value="<?= htmlspecialchars($dormitoryForm['visiting_hours'], ENT_QUOTES, 'UTF-8') ?>">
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
            <div class="settings-section-copy">
                <h2>Administrator Account</h2>
                <p>Profile details are read-only until you choose to edit them.</p>
            </div>
            <div class="settings-section-actions">
                <?php if (!$administratorEditMode): ?>
                    <a class="room-button room-button-secondary" href="settings.php?edit=administrator#administrator-account">Edit Profile</a>
                <?php endif; ?>
            </div>
        </div>
        <dl class="settings-information-grid settings-readonly" <?= $administratorEditMode ? 'hidden' : '' ?>>
            <div><dt>Administrator Name</dt><dd><?= htmlspecialchars($administratorView['full_name'] !== '' ? $administratorView['full_name'] : 'Not provided', ENT_QUOTES, 'UTF-8') ?></dd></div>
            <div><dt>Username</dt><dd><?= htmlspecialchars($administratorView['username'], ENT_QUOTES, 'UTF-8') ?></dd></div>
            <div><dt>Email Address</dt><dd><?= htmlspecialchars($administratorView['email_address'] !== '' ? $administratorView['email_address'] : 'Not provided', ENT_QUOTES, 'UTF-8') ?></dd></div>
        </dl>
        <form method="post" action="settings.php#administrator-account" class="room-form settings-form settings-edit-form" data-settings-form <?= $administratorEditMode ? '' : 'hidden' ?>>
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
                <button class="room-button room-button-primary" type="submit"><?= icon('check') ?><span>Update Profile</span></button>
                <a class="room-button room-button-secondary" href="settings.php#administrator-account">Cancel</a>
            </div>
        </form>

        <div class="settings-subsection" id="administrator-password">
            <div>
                <h3>Change Password</h3>
                <p>Password fields remain hidden until you choose to change your password.</p>
            </div>
            <button class="room-button room-button-secondary" type="button" data-dialog-trigger="admin-password-dialog">Change Password</button>
        </div>
        <dialog class="record-dialog settings-password-dialog" id="admin-password-dialog" data-open-on-load="<?= $passwordDialogOpen && $errors !== [] ? 'true' : 'false' ?>" aria-labelledby="admin-password-dialog-title">
            <section class="panel room-context-panel">
                <div class="settings-section-heading">
                    <div class="settings-section-icon"><?= icon('accounts') ?></div>
                    <div class="settings-section-copy">
                        <h2 id="admin-password-dialog-title">Change Administrator Password</h2>
                        <p>Confirm your current password and choose a new password of at least 12 characters.</p>
                    </div>
                </div>
                <?php if ($passwordDialogOpen && $errors !== []): ?>
                    <?php foreach ($errors as $error): ?>
                        <div class="room-notice error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
                    <?php endforeach; ?>
                <?php endif; ?>
            <form method="post" action="settings.php#administrator-password" class="room-form settings-form" data-settings-form autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="change-password">
                <div class="room-form-grid settings-form-grid">
                    <label class="room-field" for="current-password">
                        <span>Current Password</span>
                        <div class="settings-password-input"><input id="current-password" name="current_password" type="password" autocomplete="current-password" required><button type="button" data-password-toggle="current-password" aria-pressed="false">Show</button></div>
                    </label>
                    <label class="room-field" for="new-password">
                        <span>New Password</span>
                        <div class="settings-password-input"><input id="new-password" name="new_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required><button type="button" data-password-toggle="new-password" aria-pressed="false">Show</button></div>
                    </label>
                    <label class="room-field" for="confirm-password">
                        <span>Confirm New Password</span>
                        <div class="settings-password-input"><input id="confirm-password" name="confirm_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required><button type="button" data-password-toggle="confirm-password" aria-pressed="false">Show</button></div>
                    </label>
                </div>
                <div class="room-form-actions settings-form-actions settings-password-actions">
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Cancel</button>
                    <button class="room-button room-button-primary" type="submit"><?= icon('check') ?><span>Change Password</span></button>
                </div>
            </form>
            </section>
        </dialog>
    </section>

    <section class="panel room-context-panel settings-section" id="room-settings">
        <div class="settings-section-heading">
            <div class="settings-section-icon"><?= icon('beds') ?></div>
            <div>
                <h2>Room Settings</h2>
                <p>Standard capacity and rental rules used for room assignments and bookings.</p>
            </div>
        </div>
        <dl class="room-policy-grid">
            <div><dt>Standard Room Capacity</dt><dd>2 beds per room</dd></div>
            <div><dt>Bed Configuration</dt><dd>1 double-deck bed</dd></div>
            <div><dt>Maximum Residents</dt><dd>2 students per room</dd></div>
            <div><dt>Private Occupancy</dt><dd>100% of the monthly room rent</dd></div>
            <div><dt>Shared Occupancy</dt><dd>50% of the full monthly room rent per student</dd></div>
        </dl>
        <?php if ($nonstandardCapacityRooms === []): ?>
            <p class="room-muted">All current rooms use the standard two-bed capacity.</p>
        <?php else: ?>
            <div class="room-notice error" role="status">
                <strong>Capacity review required.</strong> Existing nonstandard room capacities are preserved:
                <?= implode(', ', array_map(static fn(array $room): string => 'Room ' . $room['room_number'] . ' (' . $room['capacity'] . ' beds)', $nonstandardCapacityRooms)) ?>.
            </div>
        <?php endif; ?>
        <div class="room-availability-rules">
            <h3>Room Availability Rules</h3>
            <dl>
                <div><dt>Available</dt><dd>At least one bed is available for assignment.</dd></div>
                <div><dt>Full</dt><dd>All assignable beds are occupied or reserved; private occupancy reserves both beds.</dd></div>
                <div><dt>Maintenance</dt><dd>The room is temporarily unavailable for assignment.</dd></div>
            </dl>
        </div>
    </section>
    <section class="panel room-context-panel settings-section" id="system-preferences">
        <div class="settings-section-heading">
            <div class="settings-section-icon"><?= icon('settings') ?></div>
            <div>
                <h2>System Preferences</h2>
                <p>Choose whether DormEase confirms before saving preference changes.</p>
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
                    <small>Ask for confirmation before saving changes on this Settings page.</small>
                </span>
            </label>
            <div class="room-form-actions settings-form-actions">
                <button class="room-button room-button-primary" type="submit"><?= icon('check') ?><span>Save Preferences</span></button>
                <a class="room-button room-button-secondary" href="settings.php#system-preferences">Cancel</a>
            </div>
        </form>

    </section>
</div>

<?php include __DIR__ . '/../partials/footer.php'; ?>
