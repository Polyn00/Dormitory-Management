<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../partials/icons.php';
require_once __DIR__ . '/../partials/password-field.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/system_settings.php';
require_once __DIR__ . '/../models/payment_configuration.php';
require_once __DIR__ . '/../models/room.php';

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
$paymentConfiguration = PaymentConfiguration::get($connection);
$escape = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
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
$settingsBaselines = [
    'dormitory-information' => $dormitoryForm,
    'administrator-account' => $administratorForm,
    'payment-configuration' => array_intersect_key($paymentConfiguration, array_flip(PaymentConfiguration::FIELDS)),
];
$settingsActive = [
    'save-dormitory' => 'dormitory-information',
    'save-administrator' => 'administrator-account',
    'save-payment-configuration' => 'payment-configuration',
    'change-password' => 'administrator-account',
][$submittedAction] ?? '';
$dormitoryEditMode = $readString($_GET, 'edit') === 'dormitory'
    || $submittedAction === 'save-dormitory';
$administratorEditMode = $readString($_GET, 'edit') === 'administrator'
    || $submittedAction === 'save-administrator';
$passwordDialogOpen = $submittedAction === 'change-password';
$passwordErrors = [];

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
            $passwordErrors['current'] = 'Current password is required.';
        }
        if (strlen($newPassword) < 12 || strlen($newPassword) > 72) {
            $passwordErrors['new'] = 'New password must be between 12 and 72 bytes long.';
        }
        if (!hash_equals($newPassword, $confirmPassword)) {
            $passwordErrors['confirm'] = 'New password and confirmation do not match.';
        }
        if ($currentPassword !== '' && hash_equals($currentPassword, $newPassword)) {
            $passwordErrors['new'] = 'Choose a new password different from the current password.';
        }

        if ($passwordErrors === []) {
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
                $passwordErrors['current'] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Administrator password update database error: ' . $exception->getMessage());
                $errors[] = 'The password could not be changed because of a database error.';
            }
        }
    } elseif ($submittedAction === 'save-payment-configuration') {
        $fields = [];
        foreach (PaymentConfiguration::FIELDS as $field) {
            $fields[$field] = $readString($_POST, $field);
        }
        $paymentConfiguration = array_replace($paymentConfiguration, $fields);
        try {
            PaymentConfiguration::save($connection, $fields, $_FILES['gcash_qr'] ?? [], $readString($_POST, 'remove_qr') === '1');
            $_SESSION['settings_flash'] = ['type' => 'success', 'message' => 'Payment configuration saved.'];
            header('Location: settings.php#payment-configuration', true, 303);
            exit;
        } catch (DomainException $exception) {
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Payment configuration database error: ' . $exception->getMessage());
            $errors[] = 'Payment configuration could not be saved.';
        }
    } else {
        $errors[] = 'The requested settings action is invalid.';
    }
}

$dormitorySettings = SystemSettings::getDormitorySettings($connection);
$confirmSettingsSave = (bool) $dormitorySettings['confirm_settings_save'];
$capacityQuery = $connection->prepare('SELECT room_number, capacity FROM rooms WHERE capacity NOT IN (?, ?) ORDER BY room_number');
$capacityQuery->execute(Room::SUPPORTED_CAPACITIES);
$roomWarnings = array_map(static fn(array $room): string =>
    'Room ' . $room['room_number'] . ' has an unsupported capacity of ' . $room['capacity'] . '.', $capacityQuery->fetchAll());
foreach (Room::getOccupancyIssues($connection) as $issue) {
    if (in_array($issue['type'], ['Invalid room reference', 'Over-capacity room', 'Overlapping booking records',
        'Booking occupancy requires review', 'Room occupancy conflict'], true)) {
        $roomWarnings[] = $issue['details'];
    }
}
$pageTitle = 'Settings';
$pageSubtitle = 'Manage dormitory information, administrator details, room settings, and payments.';
$activePage = 'settings';

include __DIR__ . '/../partials/header.php';
?>

<div class="rooms-page settings-page" data-settings-page data-settings-active="<?= $escape($settingsActive) ?>"
     data-settings-baselines="<?= $escape(json_encode($settingsBaselines, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) ?>"
     data-confirm-password-save="<?= $confirmSettingsSave ? 'true' : 'false' ?>">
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

    <div class="settings-navigation" hidden>
        <div class="settings-tabs" role="tablist" aria-label="Settings sections">
        <button class="settings-tab" id="settings-tab-dormitory" type="button" role="tab" aria-controls="dormitory-information" data-settings-tab="dormitory-information">Dormitory Information</button>
        <button class="settings-tab" id="settings-tab-administrator" type="button" role="tab" aria-controls="administrator-account" data-settings-tab="administrator-account">Administrator Account</button>
        <button class="settings-tab" id="settings-tab-rooms" type="button" role="tab" aria-controls="room-settings" data-settings-tab="room-settings">Room Settings</button>
        <button class="settings-tab" id="settings-tab-payments" type="button" role="tab" aria-controls="payment-configuration" data-settings-tab="payment-configuration">Payment Configuration</button>
        </div>
        <button class="room-button room-button-primary settings-save" type="button" data-settings-save disabled>
            <?= icon('check', 16) ?><span>Save Changes</span>
        </button>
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
                    <a class="room-button room-button-secondary" data-settings-edit href="settings.php?edit=dormitory#dormitory-information">Edit Information</a>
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
                    <a class="room-button room-button-secondary" data-settings-edit href="settings.php?edit=administrator#administrator-account">Edit Profile</a>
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
        </form>

        <div class="settings-subsection" id="administrator-password">
            <div>
                <h3>Change Password</h3>
                <p>Password fields remain hidden until you choose to change your password.</p>
            </div>
            <button class="room-button room-button-secondary" type="button" data-dialog-trigger="admin-password-dialog">Change Password</button>
        </div>
        <dialog class="record-dialog settings-password-dialog administrator-password-dialog" id="admin-password-dialog"
            data-open-on-load="<?= $passwordDialogOpen && ($errors !== [] || $passwordErrors !== []) ? 'true' : 'false' ?>"
            aria-labelledby="admin-password-dialog-title">
            <section class="panel room-context-panel">
                <header class="password-dialog-heading">
                    <h2 id="admin-password-dialog-title"><?= icon('lock', 19) ?><span>Change Password</span></h2>
                    <button class="room-icon-button password-dialog-close" type="button" data-record-dialog-close aria-label="Close password dialog"><?= icon('reject', 17) ?></button>
                </header>
                <?php if ($passwordDialogOpen): ?>
                    <?php foreach ($errors as $error): ?>
                        <div class="room-notice error" role="alert"><?= $escape($error) ?></div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <form method="post" action="settings.php#administrator-password" class="room-form password-form" data-settings-password-form autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                    <input type="hidden" name="action" value="change-password">
                    <?php render_password_field('current-password', 'current_password', 'Current Password', 'Enter your current password', 'current-password', '', $passwordErrors['current'] ?? ''); ?>
                    <?php render_password_field('new-password', 'new_password', 'New Password', 'Enter a new password', 'new-password', '', $passwordErrors['new'] ?? ''); ?>
                    <?php render_password_field('confirm-password', 'confirm_password', 'Confirm New Password', 'Re-enter your new password', 'new-password', 'new-password', $passwordErrors['confirm'] ?? ''); ?>
                    <div class="room-form-actions password-dialog-actions">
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
                <p>Capacity and rental rules for room assignments and bookings.</p>
            </div>
        </div>
        <dl class="room-policy-grid">
            <div><dt>Room Capacity</dt><dd>1–2 bed spaces per room</dd></div>
            <div><dt>Maximum Residents</dt><dd>Based on room capacity</dd></div>
            <div><dt>Single-bed Rooms</dt><dd>Private occupancy only</dd></div>
            <div><dt>Double-bed Rooms</dt><dd>Private or shared occupancy</dd></div>
            <div><dt>Private Occupancy</dt><dd>100% of the monthly room rent</dd></div>
            <div><dt>Shared Occupancy</dt><dd>50% of the full monthly room rent per student</dd></div>
        </dl>
        <?php if ($roomWarnings !== []): ?>
            <div class="room-notice error" role="status">
                <strong>Room conflicts to review</strong>
                <ul><?php foreach ($roomWarnings as $warning): ?><li><?= $escape($warning) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>
        <div class="room-form settings-form">
            <label class="room-field">
                <span>Monthly Rental Due Date</span>
                <input class="rental-due-date" type="text" value="1st of every month" aria-describedby="rental-due-date-help" readonly>
                <small id="rental-due-date-help">First-month rent is prorated from the actual move-in date, including the day of arrival, and is due when move-in is confirmed. Advance and overdue payments are accepted.</small>
            </label>
        </div>
        <div class="room-availability-rules">
            <h3>Room Availability Rules</h3>
            <dl>
                <div><dt>Available</dt><dd>At least one bed is available for assignment.</dd></div>
                <div><dt>Full</dt><dd>All bed spaces are occupied or reserved. Private occupancy reserves the entire room.</dd></div>
                <div><dt>Maintenance</dt><dd>The room is temporarily unavailable for assignment.</dd></div>
            </dl>
        </div>
    </section>
    <section class="panel room-context-panel settings-section" id="payment-configuration">
        <div class="settings-section-heading">
            <div class="settings-section-icon"><?= icon('payments') ?></div>
            <div class="settings-section-copy">
                <h2>Payment Configuration</h2>
                <p>Manage the payment details students see in My Payments.</p>
            </div>
        </div>
        <form method="post" action="settings.php#payment-configuration" enctype="multipart/form-data" class="room-form settings-form" data-settings-form>
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="action" value="save-payment-configuration">
            <div class="room-form-grid">
                <label class="room-field"><span>Official GCash account name</span><input name="gcash_account_name" maxlength="150" value="<?= $escape($paymentConfiguration['gcash_account_name']) ?>"></label>
                <label class="room-field"><span>Official GCash mobile number</span><input type="tel" name="gcash_account_number" maxlength="15" value="<?= $escape($paymentConfiguration['gcash_account_number']) ?>"></label>
                <label class="room-field"><span>Cash payment instructions</span><textarea name="cash_instructions" rows="4" maxlength="1000"><?= $escape($paymentConfiguration['cash_instructions']) ?></textarea></label>
                <label class="room-field"><span>GCash payment instructions</span><textarea name="gcash_instructions" rows="4" maxlength="1000"><?= $escape($paymentConfiguration['gcash_instructions']) ?></textarea></label>
            </div>
            <div class="settings-qr" data-qr-editor data-max-bytes="<?= StudentProfileImage::MAX_BYTES ?>">
                <div>
                    <strong>Official GCash QR code</strong>
                    <p class="room-muted">Optional · JPG, PNG, or WebP · up to 2 MB</p>
                </div>
                <div class="settings-qr-media">
                    <button class="room-photo-add settings-qr-upload" type="button" data-qr-add <?= $paymentConfiguration['has_qr'] ? 'hidden' : '' ?>>
                        <?= icon('add', 22) ?><span>Upload QR</span>
                    </button>
                    <div class="room-admin-photo-card settings-qr-preview" data-qr-preview <?= $paymentConfiguration['has_qr'] ? '' : 'hidden' ?>>
                        <img <?= $paymentConfiguration['has_qr'] ? 'src="../students/payment_image.php?kind=qr"' : '' ?> alt="Official GCash QR code preview">
                        <details class="room-photo-menu">
                            <summary aria-label="GCash QR code actions"><?= icon('more', 16) ?></summary>
                            <div class="room-photo-options">
                                <button type="button" data-qr-replace>Replace QR</button>
                                <button type="button" data-qr-remove>Remove QR</button>
                            </div>
                        </details>
                    </div>
                </div>
                <input type="file" accept="image/jpeg,image/png,image/webp" data-qr-picker hidden>
                <input type="file" name="gcash_qr" data-qr-file hidden>
                <input type="checkbox" name="remove_qr" value="1" data-qr-removal hidden>
                <p class="room-muted settings-qr-status" data-qr-status role="status"></p>
            </div>
            <?php if ($paymentConfiguration['has_qr']): ?>
                <p class="room-muted">Changing the account number clears the current QR code unless you upload its replacement.</p>
            <?php endif; ?>
        </form>
    </section>
    <dialog class="record-dialog settings-password-dialog" data-settings-confirm aria-labelledby="settings-confirm-title">
        <section class="panel room-context-panel">
            <h2 id="settings-confirm-title">Save Changes?</h2>
            <p data-settings-confirm-message></p>
            <form method="dialog" class="room-form-actions settings-form-actions">
                <button class="room-button room-button-secondary" type="submit" value="cancel" autofocus>Cancel</button>
                <button class="room-button room-button-primary" type="submit" value="save"><?= icon('check', 16) ?><span>Save Changes</span></button>
            </form>
        </section>
    </dialog>
</div>
<script src="../public/js/settings-qr.js?v=<?= filemtime(__DIR__ . '/../public/js/settings-qr.js') ?>" defer></script>

<?php include __DIR__ . '/../partials/footer.php'; ?>
