<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../models/student_profile_image.php';

$errors = [];
$editing = false;
$submitted = [];
$privateImageDirectory = __DIR__ . '/../storage/private/student_profiles';
$profile = null;
if ($portalStudent) {
    $query = $connection->prepare('SELECT s.*,u.username,u.email_address AS account_email,u.role AS account_role,u.is_active
        FROM students s INNER JOIN users u ON u.user_id=s.user_id AND u.role=\'student\'
        WHERE u.user_id=:uid AND s.student_id=:sid');
    $query->execute(['uid' => $portalUserId, 'sid' => $portalStudent['student_id']]);
    $records = $query->fetchAll();
    if (count($records) === 1) $profile = $records[0];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $editing = true;
    if (!hash_equals($portalCsrf, is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '')) {
        $errors[] = 'Your session expired. Reload and try again.';
    } elseif (!$profile) {
        $errors[] = 'Your student record needs administrator review.';
    } else {
        $submitted = $_POST;
        $picturePath = null;
        $removePicture = ($_POST['photo_action'] ?? '') === 'remove';
        try {
            if (!$removePicture && isset($_FILES['profile_picture']) && ($_FILES['profile_picture']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $picturePath = StudentProfileImage::storeUploaded($_FILES['profile_picture'], $privateImageDirectory);
            }
            $oldPicture = Student::updateOwnProfile(
                $connection,
                $portalUserId,
                (int) $profile['student_id'],
                $_POST,
                $picturePath,
                $removePicture
            );
            if ($oldPicture !== null && $oldPicture !== $picturePath) StudentProfileImage::delete($oldPicture, $privateImageDirectory);
            $_SESSION['student_portal_flash'] = ['type' => 'success', 'message' => 'Your profile information was saved.'];
            header('Location: profile.php', true, 303);
            exit;
        } catch (Throwable $exception) {
            if ($picturePath !== null) StudentProfileImage::delete($picturePath, $privateImageDirectory);
            $errors[] = $exception instanceof DomainException ? $exception->getMessage() : 'Your profile could not be saved. Please try again.';
            if (!$exception instanceof DomainException) error_log('Student profile update failed: ' . $exception->getMessage());
        }
    }
}

$view = $profile ?? [];
foreach (['full_name' => 'student_name', 'gender' => 'gender', 'date_of_birth' => 'date_of_birth',
    'contact_number' => 'contact_number', 'email_address' => 'email_address', 'home_address' => 'home_address',
    'school_name' => 'school_name', 'course_program' => 'course_program', 'year_level' => 'year_level',
    'emergency_contact_person' => 'emergency_contact_person', 'emergency_contact_relationship' => 'emergency_contact_relationship',
    'emergency_contact_number' => 'emergency_contact_number'] as $field => $column) {
    if (array_key_exists($field, $submitted)) $view[$column] = (string) $submitted[$field];
}
$fullName = (string) ($view['student_name'] ?? 'Student');
$initials = '';
foreach (array_slice(preg_split('/\s+/', trim($fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 2) as $part) $initials .= strtoupper(substr($part, 0, 1));
$profileImageUrl = !empty($profile['profile_picture_path']) ? 'profile_image.php?student_id=' . (int) $profile['student_id'] : '';
$display = static fn($value): string => ($value === null || trim((string) $value) === '') ? 'Not provided' : (string) $value;
render_student_header('My Profile', 'Review and update your student profile information.', 'student-profile', $portalMenu);
?>
<div class="student-portal-content student-profile-page">
    <?php if ($portalFlash): ?><div class="room-notice <?= $esc($portalFlash['type']) ?>" role="status"><?= $esc($portalFlash['message']) ?></div><?php endif; ?>
    <?php foreach ($errors as $error): ?><div class="room-notice error" role="alert"><?= $esc($error) ?></div><?php endforeach; ?>
    <?php if (!$profile): ?>
        <section class="panel"><p>Your linked student profile needs administrator review.</p></section>
    <?php else: ?>
        <form method="post" enctype="multipart/form-data" class="panel student-profile-card<?= $editing ? ' is-editing' : '' ?>" id="studentProfileForm">
            <input type="hidden" name="csrf_token" value="<?= $esc($portalCsrf) ?>">
            <input type="hidden" name="photo_action" id="photoAction" value="">
            <header class="student-profile-card-header">
                <div class="student-profile-identity">
                    <div class="student-profile-avatar-wrap">
                        <div class="student-profile-avatar" id="profileAvatar" data-original-src="<?= $esc($profileImageUrl) ?>">
                            <?php if ($profileImageUrl !== ''): ?><img src="<?= $esc($profileImageUrl) ?>" alt="Profile picture of <?= $esc($fullName) ?>"><?php else: ?><span><?= $esc($initials ?: 'S') ?></span><?php endif; ?>
                        </div>
                        <button class="student-profile-camera" type="button" id="chooseProfilePicture" aria-label="Change profile picture" title="Change profile picture">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h3l1.5-2h7L17 7h3v12H4z"/><circle cx="12" cy="13" r="3.5"/></svg>
                        </button>
                    </div>
                    <div class="student-profile-title"><span class="student-profile-card-label">Profile Information</span><h2><?= $esc($fullName) ?></h2><p>Student ID #<?= (int) $profile['student_id'] ?> <span aria-hidden="true">·</span> <?= $profile['is_active'] ? 'Account active' : 'Account inactive' ?></p></div>
                </div>
                <button class="room-button room-button-primary profile-edit-button" type="button" id="editProfileButton">Edit Profile</button>
                <input type="file" id="profilePictureInput" name="profile_picture" accept="image/jpeg,image/png,image/webp" hidden>
            </header>
            <div class="student-profile-sections">
                <section class="student-profile-section">
                    <h3><?= icon('accounts') ?>Personal Information</h3>
                    <div class="student-profile-grid">
                        <?php foreach ([['full_name','Full name','student_name','text',100],['gender','Gender','gender','select',0],['date_of_birth','Date of birth','date_of_birth','date',0],['contact_number','Contact number','contact_number','tel',20],['email_address','Email address','email_address','email',254],['home_address','Home address','home_address','textarea',500]] as [$field,$label,$column,$type,$max]): ?>
                        <div class="student-profile-field<?= $field === 'home_address' ? ' profile-field-wide' : '' ?>">
                            <span class="profile-field-label"><?= $esc($label) ?></span>
                            <span class="profile-read-value"><?= $esc($field === 'date_of_birth' ? $dateLabel($view[$column] ?? null) : $display($view[$column] ?? null)) ?></span>
                            <label class="profile-edit-value" for="profile_<?= $esc($field) ?>"><span class="visually-hidden"><?= $esc($label) ?></span>
                                <?php if ($type === 'select'): ?><select name="<?= $esc($field) ?>" id="profile_<?= $esc($field) ?>"><option value="">Select gender</option><?php foreach (['Female','Male','Non-binary','Prefer not to say'] as $option): ?><option value="<?= $esc($option) ?>" <?= ($view[$column] ?? '') === $option ? 'selected' : '' ?>><?= $esc($option) ?></option><?php endforeach; ?></select>
                                <?php elseif ($type === 'textarea'): ?><textarea name="<?= $esc($field) ?>" id="profile_<?= $esc($field) ?>" maxlength="<?= $max ?>" rows="2"><?= $esc($view[$column] ?? '') ?></textarea>
                                <?php else: ?><input type="<?= $type ?>" name="<?= $esc($field) ?>" id="profile_<?= $esc($field) ?>" value="<?= $esc($view[$column] ?? '') ?>" <?= $max ? 'maxlength="' . $max . '"' : '' ?> <?= $field === 'date_of_birth' ? 'max="' . date('Y-m-d') . '"' : '' ?>><?php endif; ?>
                            </label>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </section>
                <section class="student-profile-section">
                    <h3><?= icon('bookings') ?>Academic Information</h3>
                    <div class="student-profile-grid">
                        <?php foreach ([['school_name','School / University',200],['course_program','Course / Program',200]] as [$field,$label,$max]): ?><div class="student-profile-field"><span class="profile-field-label"><?= $esc($label) ?></span><span class="profile-read-value"><?= $esc($display($view[$field] ?? null)) ?></span><label class="profile-edit-value" for="profile_<?= $esc($field) ?>"><span class="visually-hidden"><?= $esc($label) ?></span><input type="text" id="profile_<?= $esc($field) ?>" name="<?= $esc($field) ?>" maxlength="<?= $max ?>" value="<?= $esc($view[$field] ?? '') ?>"></label></div><?php endforeach; ?>
                        <div class="student-profile-field"><span class="profile-field-label">Year level</span><span class="profile-read-value"><?= $esc($display($view['year_level'] ?? null)) ?></span><label class="profile-edit-value" for="profile_year_level"><span class="visually-hidden">Year level</span><select id="profile_year_level" name="year_level"><option value="">Select year level</option><?php $levels = Student::profileYearLevels(); if (!empty($view['year_level']) && !in_array((string) $view['year_level'], $levels, true)) $levels[] = (string) $view['year_level']; foreach ($levels as $level): ?><option value="<?= $esc($level) ?>" <?= ($view['year_level'] ?? '') === $level ? 'selected' : '' ?>><?= $esc($level) ?></option><?php endforeach; ?></select></label></div>
                    </div>
                </section>
                <section class="student-profile-section">
                    <h3><?= icon('requests') ?>Emergency Contact</h3>
                    <div class="student-profile-grid">
                        <div class="student-profile-field"><span class="profile-field-label">Contact person</span><span class="profile-read-value"><?= $esc($display($view['emergency_contact_person'] ?? null)) ?></span><label class="profile-edit-value" for="profile_emergency_contact_person"><span class="visually-hidden">Contact person</span><input type="text" name="emergency_contact_person" id="profile_emergency_contact_person" maxlength="150" value="<?= $esc($view['emergency_contact_person'] ?? '') ?>"></label></div>
                        <div class="student-profile-field"><span class="profile-field-label">Relationship</span><span class="profile-read-value"><?= $esc($display($view['emergency_contact_relationship'] ?? null)) ?></span><label class="profile-edit-value" for="profile_emergency_contact_relationship"><span class="visually-hidden">Relationship</span><select name="emergency_contact_relationship" id="profile_emergency_contact_relationship"><option value="">Select relationship</option><?php $relations = Student::profileRelationships(); if (!empty($view['emergency_contact_relationship']) && !in_array((string) $view['emergency_contact_relationship'], $relations, true)) $relations[] = (string) $view['emergency_contact_relationship']; foreach ($relations as $relation): ?><option value="<?= $esc($relation) ?>" <?= ($view['emergency_contact_relationship'] ?? '') === $relation ? 'selected' : '' ?>><?= $esc($relation) ?></option><?php endforeach; ?></select></label></div>
                        <div class="student-profile-field"><span class="profile-field-label">Contact number</span><span class="profile-read-value"><?= $esc($display($view['emergency_contact_number'] ?? null)) ?></span><label class="profile-edit-value" for="profile_emergency_contact_number"><span class="visually-hidden">Contact number</span><input type="tel" name="emergency_contact_number" id="profile_emergency_contact_number" maxlength="30" value="<?= $esc($view['emergency_contact_number'] ?? '') ?>"></label></div>
                    </div>
                </section>
                <section class="student-profile-section">
                    <h3><?= icon('accounts') ?>Account Information</h3>
                    <div class="student-profile-grid account-profile-grid">
                        <div class="student-profile-field"><span class="profile-field-label">Username</span><span class="profile-read-value"><?= $esc($profile['username']) ?></span></div>
                        <div class="student-profile-field"><span class="profile-field-label">Account email</span><span class="profile-read-value"><?= $esc($display($profile['account_email'])) ?></span></div>
                        <div class="student-profile-field"><span class="profile-field-label">Account role</span><span class="profile-read-value"><?= $esc(ucfirst($profile['account_role'])) ?></span></div>
                        <div class="student-profile-field"><span class="profile-field-label">Account status</span><span class="profile-read-value"><?= $profile['is_active'] ? 'Active' : 'Inactive' ?></span></div>
                    </div>
                </section>
            </div>
            <div class="student-profile-edit-footer">
                <button class="profile-remove-picture" type="button" id="removeProfilePicture" <?= empty($profile['profile_picture_path']) ? 'hidden' : '' ?>>Remove picture</button>
                <div class="student-profile-edit-actions"><button class="room-button room-button-secondary" type="button" id="cancelProfileEdit">Cancel</button><button class="room-button room-button-primary" type="submit">Save Changes</button></div>
            </div>
        </form>
    <?php endif; ?>
</div>
<script>
(() => {
    const form = document.getElementById('studentProfileForm');
    if (!form) return;
    const edit = document.getElementById('editProfileButton');
    const cancel = document.getElementById('cancelProfileEdit');
    const picker = document.getElementById('profilePictureInput');
    const camera = document.getElementById('chooseProfilePicture');
    const avatar = document.getElementById('profileAvatar');
    const photoAction = document.getElementById('photoAction');
    const toggle = (enabled) => { form.classList.toggle('is-editing', enabled); form.querySelectorAll('.profile-edit-value input, .profile-edit-value select, .profile-edit-value textarea').forEach((input) => input.toggleAttribute('disabled', !enabled)); if (enabled) form.querySelector('.profile-edit-value input, .profile-edit-value select, .profile-edit-value textarea')?.focus(); };
    if (edit) edit.addEventListener('click', () => toggle(true));
    if (camera) camera.addEventListener('click', () => { toggle(true); picker?.click(); });
    const removePicture = document.getElementById('removeProfilePicture');
    if (picker) picker.addEventListener('change', () => { const file = picker.files?.[0]; if (!file) return; if (!['image/jpeg','image/png','image/webp'].includes(file.type) || file.size > 2097152) { alert('Choose a JPG, PNG, or WebP image no larger than 2 MB.'); picker.value = ''; return; } photoAction.value = ''; if (removePicture) removePicture.hidden = false; const reader = new FileReader(); reader.onload = () => { avatar.innerHTML = ''; const image = document.createElement('img'); image.alt = 'Profile picture preview'; image.src = reader.result; avatar.appendChild(image); }; reader.readAsDataURL(file); });
    removePicture?.addEventListener('click', () => { const hadSavedPicture = avatar.dataset.originalSrc !== ''; photoAction.value = hadSavedPicture ? 'remove' : ''; picker.value = ''; avatar.innerHTML = '<span><?= $esc($initials ?: 'S') ?></span>'; removePicture.hidden = true; });
    if (cancel) cancel.addEventListener('click', () => window.location.reload());
    if (!form.classList.contains('is-editing')) toggle(false);
})();
</script>
<?php render_student_footer(); ?>
