<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../partials/icons.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/student.php';

require_login('admin');

$connection = Database::connect();
if (empty($_SESSION['student_csrf_token'])) {
    $_SESSION['student_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['student_csrf_token'];
$flash = $_SESSION['student_flash'] ?? null;
unset($_SESSION['student_flash']);

$errors = [];
$readString = static function (array $source, string $key): string {
    return isset($source[$key]) && is_string($source[$key]) ? trim($source[$key]) : '';
};
$readPassword = static function (array $source, string $key): string {
    return isset($source[$key]) && is_string($source[$key]) ? $source[$key] : '';
};
$parseStudentId = static function ($value): int {
    if (!is_string($value) && !is_int($value)) {
        return 0;
    }

    $studentId = filter_var($value, FILTER_VALIDATE_INT);
    return $studentId !== false && $studentId > 0 ? (int) $studentId : 0;
};
$formStudent = ['student_name' => '', 'contact_number' => ''];
$formAccount = ['username' => '', 'email_address' => ''];
$formSubmitted = false;
$replaceAdminLinkConfirmed = false;
$reviewFormSubmitted = false;
$reviewOutcome = 'Needs Further Review';
$reviewConfirmed = false;
$studentId = 0;
$otherStudentId = 0;
$selectedStudent = null;
$reviewComparison = null;
$references = [
    'bookings' => 0,
    'payments' => 0,
    'student_accounts' => 0,
    'identity_reviews' => 0,
    'pending_identity_reviews' => 0,
];
$bookingHistory = [];
$paymentHistory = [];
$reviewLowBookings = [];
$reviewHighBookings = [];
$reviewLowPayments = [];
$reviewHighPayments = [];

$requestedAction = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? $readString($_POST, 'action')
    : $readString($_GET, 'action');
$panelAction = $requestedAction === 'save-review'
    ? 'review'
    : (in_array($requestedAction, [
        'view',
        'edit',
        'delete',
        'review',
        'create-account',
        'account-status',
        'reset-password',
    ], true)
    ? $requestedAction
    : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $readString($_POST, 'csrf_token');
    if (!hash_equals($csrfToken, $submittedToken)) {
        $errors[] = 'Your session token has expired. Reload the page and try again.';
    } elseif ($requestedAction === 'save-review') {
        $studentId = $parseStudentId($_POST['student_id_low'] ?? 0);
        $otherStudentId = $parseStudentId($_POST['student_id_high'] ?? 0);
        $reviewOutcome = $readString($_POST, 'review_status');
        $reviewConfirmed = $readString($_POST, 'review_confirmed') === 'yes';
        $reviewFormSubmitted = true;

        if ($studentId < 1 || $otherStudentId <= $studentId) {
            $errors[] = 'The student identity pair could not be identified.';
        }
        if (!in_array($reviewOutcome, Student::identityReviewStatuses(), true)) {
            $errors[] = 'Select a valid identity review outcome.';
        }
        if (!$reviewConfirmed) {
            $errors[] = 'Confirm that you reviewed the available profile and history information.';
        }

        $adminId = $parseStudentId($_SESSION['user_id'] ?? 0);
        if ($adminId < 1) {
            $errors[] = 'The reviewing administrator could not be identified.';
        }

        if ($errors === []) {
            try {
                Student::saveIdentityReview(
                    $connection,
                    $studentId,
                    $otherStudentId,
                    $reviewOutcome,
                    $adminId
                );
                $_SESSION['student_flash'] = [
                    'type' => 'success',
                    'message' => 'Identity review outcome saved. Student, booking, and payment records were not changed.',
                ];
                header(
                    'Location: students.php?action=review&id=' . $studentId . '&other_id=' . $otherStudentId,
                    true,
                    303
                );
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Student identity review database error: ' . $exception->getMessage());
                $errors[] = 'The identity review outcome could not be saved because of a database error.';
            }
        }
    } elseif ($panelAction === 'create-account') {
        $studentId = $parseStudentId($_POST['student_id'] ?? 0);
        $username = $readString($_POST, 'username');
        $emailAddress = $readString($_POST, 'email_address');
        $temporaryPassword = $readPassword($_POST, 'temporary_password');
        $confirmPassword = $readPassword($_POST, 'confirm_password');
        $replaceAdminLinkConfirmed = $readString($_POST, 'replace_admin_link') === 'yes';
        $formAccount['username'] = $username;
        $formAccount['email_address'] = $emailAddress;

        if (!Student::isValidUsername($username)) {
            $errors[] = 'Username must be 3-50 characters using letters, numbers, dots, underscores, or hyphens.';
        }
        if (!Student::isValidEmailAddress($emailAddress === '' ? null : $emailAddress)) {
            $errors[] = 'Enter a valid email address no longer than 254 characters.';
        }
        if (strlen($temporaryPassword) < 12 || strlen($temporaryPassword) > 72) {
            $errors[] = 'Temporary passwords must be 12-72 bytes long.';
        }
        if ($temporaryPassword !== $confirmPassword) {
            $errors[] = 'The password confirmation does not match.';
        }
        if ($studentId < 1) {
            $errors[] = 'Select an existing student record before creating an account.';
        }

        if ($errors === []) {
            try {
                Student::createStudentAccount(
                    $connection,
                    $studentId,
                    $username,
                    $temporaryPassword,
                    $replaceAdminLinkConfirmed,
                    $emailAddress === '' ? null : $emailAddress
                );
                $_SESSION['student_flash'] = [
                    'type' => 'success',
                    'message' => 'Student account created and linked. Share the temporary password securely; it is not displayed or stored in plain text.',
                ];
                header(
                    'Location: students.php?action=account-status&id=' . $studentId,
                    true,
                    303
                );
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Student account creation database error: ' . $exception->getMessage());
                $errors[] = 'The student account could not be created because of a database error.';
            } catch (RuntimeException $exception) {
                error_log('Student account password hashing error: ' . $exception->getMessage());
                $errors[] = 'The temporary password could not be secured. No account was created.';
            }
        }
    } elseif ($panelAction === 'reset-password') {
        $studentId = $parseStudentId($_POST['student_id'] ?? 0);
        $temporaryPassword = $readPassword($_POST, 'temporary_password');
        $confirmPassword = $readPassword($_POST, 'confirm_password');

        if (strlen($temporaryPassword) < 12 || strlen($temporaryPassword) > 72) {
            $errors[] = 'Temporary passwords must be 12-72 bytes long.';
        }
        if ($temporaryPassword !== $confirmPassword) {
            $errors[] = 'The password confirmation does not match.';
        }
        if ($studentId < 1) {
            $errors[] = 'The student account to reset could not be identified.';
        }

        if ($errors === []) {
            try {
                Student::resetStudentPassword($connection, $studentId, $temporaryPassword);
                $_SESSION['student_flash'] = [
                    'type' => 'success',
                    'message' => 'Student password reset. Share the temporary password securely; it is not displayed or stored in plain text.',
                ];
                header(
                    'Location: students.php?action=account-status&id=' . $studentId,
                    true,
                    303
                );
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Student password reset database error: ' . $exception->getMessage());
                $errors[] = 'The student password could not be reset because of a database error.';
            } catch (RuntimeException $exception) {
                error_log('Student password hashing error: ' . $exception->getMessage());
                $errors[] = 'The temporary password could not be secured. No password was changed.';
            }
        }
    } elseif ($panelAction === 'edit') {
        $studentId = $parseStudentId($_POST['student_id'] ?? 0);
        $studentName = $readString($_POST, 'student_name');
        $contactNumber = $readString($_POST, 'contact_number');
        $formStudent = [
            'student_name' => $studentName,
            'contact_number' => $contactNumber,
        ];
        $formSubmitted = true;

        $nameLength = preg_match_all('/./us', $studentName);
        if ($studentName === '') {
            $errors[] = 'Student name is required.';
        } elseif ($nameLength === false || $nameLength > 100) {
            $errors[] = 'Student name must be 100 characters or fewer.';
        } elseif (preg_match('/[\x00-\x1F\x7F]/', $studentName) === 1) {
            $errors[] = 'Student name cannot contain control characters.';
        }

        $contactLength = preg_match_all('/./us', $contactNumber);
        if ($contactLength === false || $contactLength > 20) {
            $errors[] = 'Contact number must be 20 characters or fewer.';
        } elseif (preg_match('/[\x00-\x1F\x7F]/', $contactNumber) === 1) {
            $errors[] = 'Contact number cannot contain control characters.';
        }

        if ($studentId < 1) {
            $errors[] = 'The student record to edit could not be identified.';
        }

        if ($errors === []) {
            try {
                Student::update(
                    $connection,
                    $studentId,
                    $studentName,
                    $contactNumber === '' ? null : $contactNumber
                );
                $_SESSION['student_flash'] = [
                    'type' => 'success',
                    'message' => 'Student profile updated. Booking and payment records were not changed.',
                ];
                header('Location: students.php', true, 303);
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Student profile update database error: ' . $exception->getMessage());
                $errors[] = 'The student profile could not be updated because of a database error.';
            }
        }
    } elseif ($panelAction === 'delete') {
        $studentId = $parseStudentId($_POST['student_id'] ?? 0);
        if ($studentId < 1) {
            $errors[] = 'The student record to delete could not be identified.';
        } elseif ($readString($_POST, 'confirm_delete') !== 'yes') {
            $errors[] = 'Confirm the deletion before continuing.';
        } else {
            try {
                $result = Student::deleteSafely($connection, $studentId);
                $_SESSION['student_flash'] = [
                    'type' => $result['success'] ? 'success' : 'error',
                    'message' => $result['message'],
                ];
                header(
                    $result['success']
                        ? 'Location: students.php'
                        : 'Location: students.php?action=delete&id=' . $studentId,
                    true,
                    303
                );
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Student deletion database error: ' . $exception->getMessage());
                $errors[] = 'The student could not be deleted because a related record exists or a database error occurred.';
            }
        }
    } else {
        $errors[] = 'The requested student action is invalid.';
    }
}

if ($panelAction !== '') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        $studentId = $parseStudentId($_GET['id'] ?? 0);
        if ($panelAction === 'review') {
            $otherStudentId = $parseStudentId($_GET['other_id'] ?? 0);
        }
    } elseif ($panelAction === 'review' && $requestedAction === 'save-review') {
        $studentId = $parseStudentId($_POST['student_id_low'] ?? 0);
        $otherStudentId = $parseStudentId($_POST['student_id_high'] ?? 0);
    } else {
        $studentId = $parseStudentId($_POST['student_id'] ?? 0);
    }

    if ($panelAction === 'review') {
        if ($studentId > 0 && $otherStudentId > $studentId) {
            $reviewComparison = Student::findIdentityReview($connection, $studentId, $otherStudentId);
        }

        if ($reviewComparison === null) {
            $errors[] = 'The requested student identity review could not be found.';
            $panelAction = '';
        } else {
            $reviewLowBookings = Student::getBookings($connection, $studentId);
            $reviewHighBookings = Student::getBookings($connection, $otherStudentId);
            $reviewLowPayments = Student::getPayments($connection, $studentId);
            $reviewHighPayments = Student::getPayments($connection, $otherStudentId);
            if (!$reviewFormSubmitted) {
                $reviewOutcome = $reviewComparison['review_status'];
            }
        }
    } elseif ($studentId > 0) {
        $selectedStudent = Student::find($connection, $studentId);
    }

    if ($panelAction !== 'review' && $selectedStudent === null) {
        $errors[] = 'The requested student could not be found.';
        $panelAction = '';
    } elseif ($panelAction !== 'review') {
        $references = Student::getReferenceCounts($connection, $studentId);
        if ($panelAction === 'edit' && $references['pending_identity_reviews'] > 0) {
            $errors[] = 'This profile is read-only while identity verification is required.';
            $panelAction = '';
        } elseif ($panelAction === 'view') {
            $bookingHistory = Student::getBookings($connection, $studentId);
            $paymentHistory = Student::getPayments($connection, $studentId);
        } elseif ($panelAction === 'edit' && !$formSubmitted) {
            $formStudent = [
                'student_name' => $selectedStudent['student_name'],
                'contact_number' => $selectedStudent['contact_number'] ?? '',
            ];
        }
    }
}

$search = $readString($_GET, 'search');
$studentStats = Student::getStats($connection);
$identityReviews = Student::getIdentityReviews($connection);
$identityReviewByStudent = [];
foreach ($identityReviews as $identityReview) {
    $lowId = (int) $identityReview['student_id_low'];
    $highId = (int) $identityReview['student_id_high'];
    $identityReviewByStudent[$lowId] = [
        'student_id_low' => $lowId,
        'student_id_high' => $highId,
        'review_status' => $identityReview['review_status'],
    ];
    $identityReviewByStudent[$highId] = [
        'student_id_low' => $lowId,
        'student_id_high' => $highId,
        'review_status' => $identityReview['review_status'],
    ];
}
$identityStatusClasses = [
    'Needs Further Review' => 'required',
    'Confirmed Same Person' => 'same',
    'Confirmed Different People' => 'different',
];
$students = Student::getStudents($connection, $search);
$pageTitle = 'Student Records';
$pageSubtitle = 'Review student profiles, contact information, and related history.';
$activePage = 'students';

include __DIR__ . '/../partials/header.php';
?>

<div class="rooms-page students-page">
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

    <section class="cards student-record-stats" aria-label="Student statistics">
        <article class="card sky">
            <div class="card-icon"><?= icon('students') ?></div>
            <div class="card-info">
                <p>Total Students</p>
                <h2><?= number_format((int) $studentStats['total_students']) ?></h2>
            </div>
        </article>
        <article class="card lime">
            <div class="card-icon"><?= icon('check') ?></div>
            <div class="card-info">
                <p>Active Students</p>
                <h2 class="student-stat-unavailable">Not tracked</h2>
            </div>
        </article>
        <article class="card lavender">
            <div class="card-icon"><?= icon('students') ?></div>
            <div class="card-info">
                <p>Inactive Students</p>
                <h2 class="student-stat-unavailable">Not tracked</h2>
            </div>
        </article>
        <article class="card mint">
            <div class="card-icon"><?= icon('bookings') ?></div>
            <div class="card-info">
                <p>Students with Bookings</p>
                <h2><?= number_format((int) $studentStats['students_with_bookings']) ?></h2>
            </div>
        </article>
    </section>

    <div class="room-notice student-schema-note" role="status">
        Student status is not stored in the current database, so Active/Inactive values and status filtering are unavailable.
    </div>

    <?php if ($panelAction === 'review' && $reviewComparison !== null): ?>
        <?php
        $reviewProfiles = [
            [
                'id' => (int) $reviewComparison['student_id_low'],
                'name' => $reviewComparison['low_student_name'],
                'user_id' => $reviewComparison['low_user_id'],
                'contact' => $reviewComparison['low_contact_number'],
                'room' => $reviewComparison['low_room_number'],
                'username' => $reviewComparison['low_username'],
                'user_role' => $reviewComparison['low_user_role'],
                'user_active' => $reviewComparison['low_user_active'],
                'bookings' => $reviewLowBookings,
                'payments' => $reviewLowPayments,
            ],
            [
                'id' => (int) $reviewComparison['student_id_high'],
                'name' => $reviewComparison['high_student_name'],
                'user_id' => $reviewComparison['high_user_id'],
                'contact' => $reviewComparison['high_contact_number'],
                'room' => $reviewComparison['high_room_number'],
                'username' => $reviewComparison['high_username'],
                'user_role' => $reviewComparison['high_user_role'],
                'user_active' => $reviewComparison['high_user_active'],
                'bookings' => $reviewHighBookings,
                'payments' => $reviewHighPayments,
            ],
        ];
        ?>
        <dialog class="record-dialog" aria-labelledby="student-identity-review-title">
            <section class="panel room-context-panel student-identity-review-panel">
                <div class="panel-head">
                    <div>
                        <h2 id="student-identity-review-title">Identity Review: <?= htmlspecialchars($reviewProfiles[0]['name'], ENT_QUOTES, 'UTF-8') ?></h2>
                        <p>Compare the available information for student #<?= $reviewProfiles[0]['id'] ?> and #<?= $reviewProfiles[1]['id'] ?>.</p>
                    </div>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                </div>

                <p class="room-notice student-review-caution">
                    Matching names, contact details, and room assignments do not prove identity. The current schema has no date of birth,
                    email, or identity-document fields. If the available information is insufficient, select “Needs Further Review.”
                    Recording an outcome will not merge, delete, deactivate, or reassign either student or any booking or payment record.
                </p>

                <div class="student-review-comparison">
                    <?php foreach ($reviewProfiles as $profile): ?>
                        <article class="student-review-profile">
                            <h3>Student #<?= $profile['id'] ?> — <?= htmlspecialchars($profile['name'], ENT_QUOTES, 'UTF-8') ?></h3>
                            <dl class="student-review-fields">
                                <div><dt>Student ID</dt><dd>#<?= $profile['id'] ?></dd></div>
                                <div><dt>Full Name</dt><dd><?= htmlspecialchars($profile['name'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                                <div><dt>Contact Information</dt><dd><?= htmlspecialchars($profile['contact'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                                <div><dt>Room Assignment</dt><dd><?= htmlspecialchars($profile['room'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                                <div>
                                    <dt>Linked Account</dt>
                                    <dd>
                                        <?php if ($profile['user_id'] === null): ?>
                                            None
                                        <?php else: ?>
                                            #<?= (int) $profile['user_id'] ?>
                                            <?= $profile['username'] === null ? '' : ' · ' . htmlspecialchars($profile['username'], ENT_QUOTES, 'UTF-8') ?>
                                            <?= $profile['user_role'] === null ? '' : ' (' . htmlspecialchars($profile['user_role'], ENT_QUOTES, 'UTF-8') . ')' ?>
                                            <?= $profile['user_active'] === null ? '' : ((int) $profile['user_active'] === 1 ? ' · Active' : ' · Inactive') ?>
                                        <?php endif; ?>
                                    </dd>
                                </div>
                            </dl>

                            <h4 class="student-review-history-heading">Booking History</h4>
                            <?php if ($profile['bookings'] === []): ?>
                                <p class="room-muted">No booking records.</p>
                            <?php else: ?>
                                <div class="table-container">
                                    <table class="room-table student-review-history-table">
                                        <thead><tr><th>ID</th><th>Room</th><th>Dates</th><th>Status</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($profile['bookings'] as $booking): ?>
                                                <tr>
                                                    <td>#<?= (int) $booking['booking_id'] ?></td>
                                                    <td><?= htmlspecialchars($booking['room_number'] ?? ('Room #' . (int) $booking['room_id']), ENT_QUOTES, 'UTF-8') ?></td>
                                                    <td>
                                                        <?= htmlspecialchars($booking['booking_date'], ENT_QUOTES, 'UTF-8') ?>
                                                        <?php if ($booking['check_in_date'] !== null || $booking['check_out_date'] !== null): ?>
                                                            <br><?= htmlspecialchars($booking['check_in_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?>
                                                            – <?= htmlspecialchars($booking['check_out_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><?= htmlspecialchars($booking['booking_status'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>

                            <h4 class="student-review-history-heading">Payment History</h4>
                            <?php if ($profile['payments'] === []): ?>
                                <p class="room-muted">No payment records.</p>
                            <?php else: ?>
                                <div class="table-container">
                                    <table class="room-table student-review-history-table">
                                        <thead><tr><th>ID</th><th>Billing Month</th><th>Amount</th><th>Date</th><th>Method / Status</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($profile['payments'] as $payment): ?>
                                                <tr>
                                                    <td>#<?= (int) $payment['payment_id'] ?></td>
                                                    <td><?= $payment['billing_month'] === null ? 'Unassigned' : htmlspecialchars(substr($payment['billing_month'], 0, 7), ENT_QUOTES, 'UTF-8') ?></td>
                                                    <td>₱<?= number_format((float) $payment['amount'], 2) ?></td>
                                                    <td><?= htmlspecialchars($payment['payment_date'], ENT_QUOTES, 'UTF-8') ?></td>
                                                    <td>
                                                        <?= htmlspecialchars($payment['payment_method'] ?? '—', ENT_QUOTES, 'UTF-8') ?>
                                                        <br><?= htmlspecialchars($payment['payment_status'] ?? '—', ENT_QUOTES, 'UTF-8') ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>

                <?php if ($reviewComparison['reviewed_at'] !== null): ?>
                    <p class="room-muted">
                        Last reviewed by
                        <?= htmlspecialchars($reviewComparison['reviewer_username'] ?? ('user #' . (int) $reviewComparison['reviewed_by']), ENT_QUOTES, 'UTF-8') ?>
                        on <?= htmlspecialchars($reviewComparison['reviewed_at'], ENT_QUOTES, 'UTF-8') ?>.
                        Current outcome: <?= htmlspecialchars($reviewComparison['review_status'], ENT_QUOTES, 'UTF-8') ?>.
                    </p>
                <?php else: ?>
                    <p class="room-muted">Current outcome: Needs Further Review. No administrator decision has been recorded.</p>
                <?php endif; ?>

                <form method="post" action="students.php" class="room-form student-review-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save-review">
                    <input type="hidden" name="student_id_low" value="<?= (int) $reviewComparison['student_id_low'] ?>">
                    <input type="hidden" name="student_id_high" value="<?= (int) $reviewComparison['student_id_high'] ?>">

                    <label class="room-field" for="identity-review-outcome">
                        <span>Review Outcome</span>
                        <select
                            id="identity-review-outcome"
                            name="review_status"
                            data-identity-review-outcome
                            disabled
                            required>
                            <?php foreach (Student::identityReviewStatuses() as $status): ?>
                                <option value="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>" <?= $reviewOutcome === $status ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <p class="room-muted">
                        Only confirm the same or different person when supported by sufficient verification. If the stored details and history are all that is available, retain “Needs Further Review.”
                    </p>

                    <label class="student-review-confirm">
                        <input
                            type="checkbox"
                            name="review_confirmed"
                            value="yes"
                            data-identity-review-confirm
                            <?= $reviewConfirmed ? 'checked' : '' ?>
                            required>
                        <span>I reviewed both profiles and their available booking and payment history before choosing an outcome.</span>
                    </label>

                    <div class="room-form-actions">
                        <button class="room-button room-button-primary" type="submit" data-identity-review-submit disabled>
                            <?= icon('check') ?><span>Save Review Outcome</span>
                        </button>
                    </div>
                </form>
            </section>
        </dialog>
    <?php elseif ($panelAction === 'create-account' && $selectedStudent !== null): ?>
        <?php
        $linkedUserId = $selectedStudent['user_id'] === null ? null : (int) $selectedStudent['user_id'];
        $linkedUserRole = $selectedStudent['account_role'] ?? null;
        $linkedStudentCount = (int) ($selectedStudent['account_student_count'] ?? 0);
        $hasAdministratorLink = $linkedUserId !== null && $linkedUserRole === 'admin';
        $canCreateAccount = $linkedUserId === null
            || ($hasAdministratorLink && $linkedStudentCount === 1);
        ?>
        <dialog class="record-dialog" aria-labelledby="student-account-create-title">
            <section class="panel room-context-panel">
                <div class="panel-head">
                    <div>
                        <h2 id="student-account-create-title">Create Student Account</h2>
                        <p>Student #<?= (int) $selectedStudent['student_id'] ?> — <?= htmlspecialchars($selectedStudent['student_name'], ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                </div>

                <?php if ($hasAdministratorLink): ?>
                    <p class="room-notice error">
                        This student profile is currently linked to an admin account. Creating a student account will replace only this profile's link; the administrator account itself will not be changed.
                    </p>
                <?php endif; ?>

                <?php if (!$canCreateAccount): ?>
                    <p class="room-notice error">
                        This student already has an account or has an invalid/shared account link. View Account Status for details; no account or link was changed.
                    </p>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                <?php else: ?>
                    <p class="room-muted">The account will use the Student role and be linked only to this student record. Passwords are stored as secure hashes.</p>
                    <form method="post" action="students.php" class="room-form">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="create-account">
                        <input type="hidden" name="student_id" value="<?= (int) $selectedStudent['student_id'] ?>">

                        <div class="room-form-grid">
                            <label class="room-field" for="student-account-username">
                                <span>Username</span>
                                <input
                                    id="student-account-username"
                                    name="username"
                                    type="text"
                                    minlength="3"
                                    maxlength="50"
                                    pattern="[A-Za-z0-9._-]{3,50}"
                                    autocomplete="off"
                                    value="<?= htmlspecialchars($formAccount['username'], ENT_QUOTES, 'UTF-8') ?>"
                                    required>
                            </label>
                            <label class="room-field" for="student-account-email">
                                <span>Email Address (optional)</span>
                                <input
                                    id="student-account-email"
                                    name="email_address"
                                    type="email"
                                    maxlength="254"
                                    autocomplete="email"
                                    value="<?= htmlspecialchars($formAccount['email_address'], ENT_QUOTES, 'UTF-8') ?>">
                                <small class="room-muted">Can also be used to sign in.</small>
                            </label>
                            <label class="room-field" for="student-account-password">
                                <span>Temporary Password</span>
                                <input
                                    id="student-account-password"
                                    name="temporary_password"
                                    type="password"
                                    minlength="12"
                                    maxlength="72"
                                    autocomplete="new-password"
                                    required>
                            </label>
                            <label class="room-field" for="student-account-confirm-password">
                                <span>Confirm Temporary Password</span>
                                <input
                                    id="student-account-confirm-password"
                                    name="confirm_password"
                                    type="password"
                                    minlength="12"
                                    maxlength="72"
                                    autocomplete="new-password"
                                    required>
                            </label>
                        </div>

                        <?php if ($hasAdministratorLink): ?>
                            <label class="student-account-link-confirm">
                                <input
                                    type="checkbox"
                                    name="replace_admin_link"
                                    value="yes"
                                    <?= $replaceAdminLinkConfirmed ? 'checked' : '' ?>
                                    required>
                                <span>I confirm that only this student's link to the admin account will be replaced by the new student account.</span>
                            </label>
                        <?php endif; ?>

                        <div class="room-form-actions">
                            <button class="room-button room-button-primary" type="submit">
                                <?= icon('accounts') ?><span>Create Account</span>
                            </button>
                            <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Cancel</button>
                        </div>
                    </form>
                <?php endif; ?>
            </section>
        </dialog>
    <?php elseif ($panelAction === 'account-status' && $selectedStudent !== null): ?>
        <?php
        $linkedUserId = $selectedStudent['user_id'] === null ? null : (int) $selectedStudent['user_id'];
        $linkedUserRole = $selectedStudent['account_role'] ?? null;
        $linkedStudentCount = (int) ($selectedStudent['account_student_count'] ?? 0);
        ?>
        <dialog class="record-dialog" aria-labelledby="student-account-status-title">
            <section class="panel room-context-panel">
                <div class="panel-head">
                    <div>
                        <h2 id="student-account-status-title">Student Account Status</h2>
                        <p>Student #<?= (int) $selectedStudent['student_id'] ?> — <?= htmlspecialchars($selectedStudent['student_name'], ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                </div>

                <?php if ($linkedUserId === null): ?>
                    <p class="room-notice">This student does not have a linked account.</p>
                <?php elseif ($linkedUserRole === 'admin'): ?>
                    <p class="room-notice error">This profile currently points to an administrator account. It is not a student login and must not be used for student access.</p>
                <?php elseif ($linkedUserRole !== 'student'): ?>
                    <p class="room-notice error">The linked account role is invalid. No account actions are available.</p>
                <?php elseif ($linkedStudentCount !== 1): ?>
                    <p class="room-notice error">This account is linked to multiple student records. Account actions are blocked to prevent sharing access across profiles.</p>
                <?php else: ?>
                    <p class="room-notice <?= (int) $selectedStudent['account_is_active'] === 1 ? 'success' : 'error' ?>">
                        Student account <?= (int) $selectedStudent['account_is_active'] === 1 ? 'is active.' : 'is inactive.' ?>
                    </p>
                <?php endif; ?>

                <dl class="room-details-grid">
                    <div><dt>Student ID</dt><dd>#<?= (int) $selectedStudent['student_id'] ?></dd></div>
                    <div><dt>Username</dt><dd><?= htmlspecialchars($selectedStudent['account_username'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Role</dt><dd><?= htmlspecialchars($linkedUserRole ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Linked Student Records</dt><dd><?= number_format($linkedStudentCount) ?></dd></div>
                    <div><dt>Account Created</dt><dd><?= htmlspecialchars($selectedStudent['account_created_at'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                </dl>

                <div class="room-form-actions">
                    <?php if ($linkedUserId === null || ($linkedUserRole === 'admin' && $linkedStudentCount === 1)): ?>
                        <a class="room-button room-button-primary" href="students.php?action=create-account&amp;id=<?= (int) $selectedStudent['student_id'] ?>">
                            <?= icon('accounts') ?><span>Create Account</span>
                        </a>
                    <?php elseif ($linkedUserRole === 'student' && $linkedStudentCount === 1): ?>
                        <a class="room-button room-button-primary" href="students.php?action=reset-password&amp;id=<?= (int) $selectedStudent['student_id'] ?>">
                            <?= icon('edit') ?><span>Reset Password</span>
                        </a>
                    <?php endif; ?>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                </div>
            </section>
        </dialog>
    <?php elseif ($panelAction === 'reset-password' && $selectedStudent !== null): ?>
        <?php
        $linkedUserId = $selectedStudent['user_id'] === null ? null : (int) $selectedStudent['user_id'];
        $linkedUserRole = $selectedStudent['account_role'] ?? null;
        $linkedStudentCount = (int) ($selectedStudent['account_student_count'] ?? 0);
        $canResetPassword = $linkedUserId !== null
            && $linkedUserRole === 'student'
            && $linkedStudentCount === 1;
        ?>
        <dialog class="record-dialog" aria-labelledby="student-password-reset-title">
            <section class="panel room-context-panel">
                <div class="panel-head">
                    <div>
                        <h2 id="student-password-reset-title">Reset Student Password</h2>
                        <p>Student #<?= (int) $selectedStudent['student_id'] ?> — <?= htmlspecialchars($selectedStudent['student_name'], ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                </div>

                <?php if (!$canResetPassword): ?>
                    <p class="room-notice error">Password reset is available only for a student account linked to exactly one student record. No password was changed.</p>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                <?php else: ?>
                    <p class="room-muted">Enter a new temporary password. The current password will not be displayed, and the account will not be reactivated if it is inactive.</p>
                    <form method="post" action="students.php" class="room-form">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="reset-password">
                        <input type="hidden" name="student_id" value="<?= (int) $selectedStudent['student_id'] ?>">

                        <div class="room-form-grid">
                            <label class="room-field" for="student-reset-password">
                                <span>New Temporary Password</span>
                                <input
                                    id="student-reset-password"
                                    name="temporary_password"
                                    type="password"
                                    minlength="12"
                                    maxlength="72"
                                    autocomplete="new-password"
                                    required>
                            </label>
                            <label class="room-field" for="student-reset-confirm-password">
                                <span>Confirm New Password</span>
                                <input
                                    id="student-reset-confirm-password"
                                    name="confirm_password"
                                    type="password"
                                    minlength="12"
                                    maxlength="72"
                                    autocomplete="new-password"
                                    required>
                            </label>
                        </div>

                        <div class="room-form-actions">
                            <button class="room-button room-button-primary" type="submit">
                                <?= icon('check') ?><span>Reset Password</span>
                            </button>
                            <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Cancel</button>
                        </div>
                    </form>
                <?php endif; ?>
            </section>
        </dialog>
    <?php elseif ($panelAction === 'edit' && $selectedStudent !== null): ?>
        <dialog class="record-dialog" aria-labelledby="student-edit-title">
            <section class="panel room-context-panel">
                <div class="panel-head">
                    <div>
                        <h2 id="student-edit-title">Edit Student #<?= (int) $selectedStudent['student_id'] ?></h2>
                        <p>Only the student name and contact number are editable here.</p>
                    </div>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                </div>

                <p class="room-schema-note">
                    Student ID and room assignment are read-only here. Booking and payment records will not be changed.
                </p>

                <form method="post" action="students.php" class="room-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="edit">
                    <input type="hidden" name="student_id" value="<?= (int) $selectedStudent['student_id'] ?>">

                    <div class="room-form-grid">
                        <label class="room-field" for="student-name">
                            <span>Full Name</span>
                            <input
                                id="student-name"
                                name="student_name"
                                type="text"
                                maxlength="100"
                                value="<?= htmlspecialchars($formStudent['student_name'], ENT_QUOTES, 'UTF-8') ?>"
                                required>
                        </label>
                        <label class="room-field" for="student-contact">
                            <span>Contact Number</span>
                            <input
                                id="student-contact"
                                name="contact_number"
                                type="text"
                                maxlength="20"
                                value="<?= htmlspecialchars((string) $formStudent['contact_number'], ENT_QUOTES, 'UTF-8') ?>">
                        </label>
                    </div>

                    <div class="room-form-actions">
                        <button class="room-button room-button-primary" type="submit">
                            <?= icon('check') ?><span>Save Student Profile</span>
                        </button>
                        <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Cancel</button>
                    </div>
                </form>
            </section>
        </dialog>
    <?php elseif ($panelAction === 'view' && $selectedStudent !== null): ?>
        <dialog class="record-dialog" aria-labelledby="student-view-title">
            <section class="panel room-context-panel">
                <div class="panel-head">
                    <div>
                        <h2 id="student-view-title"><?= htmlspecialchars($selectedStudent['student_name'], ENT_QUOTES, 'UTF-8') ?></h2>
                        <p>Student profile and read-only booking and payment history.</p>
                    </div>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                </div>

                <dl class="room-details-grid">
                    <div><dt>Student ID</dt><dd>#<?= (int) $selectedStudent['student_id'] ?></dd></div>
                    <div><dt>Contact Number</dt><dd><?= htmlspecialchars($selectedStudent['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Assigned Room</dt><dd><?= htmlspecialchars($selectedStudent['room_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Linked User ID</dt><dd><?= $selectedStudent['user_id'] === null ? '—' : '#' . (int) $selectedStudent['user_id'] ?></dd></div>
                    <div><dt>Student Status</dt><dd>Not stored</dd></div>
                    <div><dt>Booking Records</dt><dd><?= number_format($references['bookings']) ?></dd></div>
                    <div><dt>Payment Records</dt><dd><?= number_format($references['payments']) ?></dd></div>
                </dl>

                <h3 class="room-subheading">Booking History</h3>
                <?php if ($bookingHistory === []): ?>
                    <p class="room-muted">No booking records are associated with this student.</p>
                <?php else: ?>
                    <div class="table-container">
                        <table class="room-table student-history-table">
                            <thead><tr><th>Booking ID</th><th>Room</th><th>Booking Date</th><th>Check-in</th><th>Check-out</th><th>Status</th></tr></thead>
                            <tbody>
                                <?php foreach ($bookingHistory as $booking): ?>
                                    <tr>
                                        <td>#<?= (int) $booking['booking_id'] ?></td>
                                        <td><?= htmlspecialchars($booking['room_number'] ?? ('Room #' . (int) $booking['room_id']), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($booking['booking_date'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($booking['check_in_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($booking['check_out_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($booking['booking_status'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <h3 class="room-subheading">Payment History</h3>
                <?php if ($paymentHistory === []): ?>
                    <p class="room-muted">No payment records are associated with this student.</p>
                <?php else: ?>
                    <div class="table-container">
                        <table class="room-table student-history-table">
                            <thead><tr><th>Payment ID</th><th>Billing Month</th><th>Amount</th><th>Payment Date</th><th>Method</th><th>Status</th></tr></thead>
                            <tbody>
                                <?php foreach ($paymentHistory as $payment): ?>
                                    <tr>
                                        <td>#<?= (int) $payment['payment_id'] ?></td>
                                        <td><?= $payment['billing_month'] === null ? 'Unassigned' : htmlspecialchars(substr($payment['billing_month'], 0, 7), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td>₱<?= number_format((float) $payment['amount'], 2) ?></td>
                                        <td><?= htmlspecialchars($payment['payment_date'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($payment['payment_method'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($payment['payment_status'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        </dialog>
    <?php elseif ($panelAction === 'delete' && $selectedStudent !== null): ?>
        <dialog class="record-dialog" aria-labelledby="student-delete-title">
            <section class="panel room-context-panel room-delete-panel">
                <div class="panel-head">
                    <div>
                        <h2 id="student-delete-title">Delete Student #<?= (int) $selectedStudent['student_id'] ?>?</h2>
                        <p><?= htmlspecialchars($selectedStudent['student_name'], ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                </div>

                <?php if ($references['identity_reviews'] > 0): ?>
                    <p class="room-notice error">
                        Deletion is blocked because this profile is part of an identity review. Both profiles are retained regardless of the review outcome.
                    </p>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                <?php elseif ($references['student_accounts'] > 0): ?>
                    <p class="room-notice error">
                        Deletion is blocked because this student has a linked login account. The account and student profile are both preserved.
                    </p>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                <?php elseif ($references['bookings'] === 0 && $references['payments'] === 0): ?>
                    <p>This profile has no booking or payment records. Confirm to delete the student profile only.</p>
                    <form method="post" action="students.php" class="room-form-actions">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="student_id" value="<?= (int) $selectedStudent['student_id'] ?>">
                        <input type="hidden" name="confirm_delete" value="yes">
                        <button class="room-button room-button-danger" type="submit">
                            <?= icon('delete') ?><span>Confirm Delete</span>
                        </button>
                        <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Cancel</button>
                    </form>
                <?php else: ?>
                    <p class="room-notice error">
                        Deletion is blocked because this student has <?= number_format($references['bookings']) ?> booking record(s)
                        and <?= number_format($references['payments']) ?> payment record(s). Related records are preserved.
                    </p>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                <?php endif; ?>
            </section>
        </dialog>
    <?php endif; ?>

    <section class="panel room-list-panel">
        <div class="panel-head room-list-heading">
            <div>
                <h2>Student Records</h2>
                <p><?= number_format(count($students)) ?> student record(s) shown</p>
            </div>
        </div>

        <form method="get" action="students.php" class="room-filter-form">
            <label class="room-field room-search-field" for="student-search">
                <span>Search by student name or ID</span>
                <input
                    id="student-search"
                    name="search"
                    type="search"
                    value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"
                    placeholder="Student name or ID">
            </label>
            <button class="room-button room-button-secondary" type="submit">
                <?= icon('search') ?><span>Search</span>
            </button>
            <?php if ($search !== ''): ?>
                <a class="room-button room-button-secondary" href="students.php">Clear</a>
            <?php endif; ?>
        </form>

        <div class="table-container">
            <table class="room-table student-record-table">
                <thead>
                    <tr>
                        <th>Student ID</th>
                        <th>Full Name</th>
                        <th>Contact Information</th>
                        <th>Assigned Room</th>
                        <th>Student Status</th>
                        <th>Account</th>
                        <th>Identity Verification</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($students === []): ?>
                        <tr><td class="empty" colspan="8">No student records match your search.</td></tr>
                    <?php else: ?>
                        <?php foreach ($students as $student): ?>
                            <?php
                            $studentReview = $identityReviewByStudent[(int) $student['student_id']] ?? null;
                            $identityStatus = $studentReview['review_status'] ?? '';
                            $identityStatusClass = $identityStatusClasses[$identityStatus] ?? '';
                                $accountUserId = $student['user_id'] === null ? null : (int) $student['user_id'];
                                $accountRole = $student['account_role'] ?? null;
                                $accountStudentCount = (int) ($student['account_student_count'] ?? 0);
                                if ($accountUserId === null) {
                                    $accountStatus = 'No account';
                                    $accountStatusClass = 'missing';
                                } elseif ($accountRole === 'admin') {
                                    $accountStatus = 'Admin link conflict';
                                    $accountStatusClass = 'conflict';
                                } elseif ($accountRole !== 'student') {
                                    $accountStatus = 'Invalid account link';
                                    $accountStatusClass = 'conflict';
                                } elseif ($accountStudentCount !== 1) {
                                    $accountStatus = 'Shared account link';
                                    $accountStatusClass = 'conflict';
                                } elseif ((int) $student['account_is_active'] === 1) {
                                    $accountStatus = 'Has account';
                                    $accountStatusClass = 'active';
                                } else {
                                    $accountStatus = 'Account inactive';
                                    $accountStatusClass = 'inactive';
                                }
                            ?>
                            <tr>
                                <td>#<?= (int) $student['student_id'] ?></td>
                                <td><strong><?= htmlspecialchars($student['student_name'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td><?= htmlspecialchars($student['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($student['room_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><span class="student-status-unavailable">Not tracked</span></td>
                                <td>
                                    <span class="student-account-status <?= htmlspecialchars($accountStatusClass, ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($accountStatus, ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($studentReview !== null): ?>
                                        <span class="student-identity-status <?= htmlspecialchars($identityStatusClass, ENT_QUOTES, 'UTF-8') ?>">
                                            <?= $identityStatus === 'Needs Further Review'
                                                ? 'Identity Verification Required'
                                                : htmlspecialchars($identityStatus, ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="student-status-unavailable">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <button
                                        class="room-icon-button record-actions-trigger"
                                        type="button"
                                        aria-label="Actions for student #<?= (int) $student['student_id'] ?>"
                                        aria-haspopup="menu"
                                        aria-expanded="false"
                                        aria-controls="record-action-menu"
                                        data-url-view="students.php?action=view&amp;id=<?= (int) $student['student_id'] ?>"
                                        data-url-account-status="students.php?action=account-status&amp;id=<?= (int) $student['student_id'] ?>"
                                        <?php if ($studentReview === null || $identityStatus !== 'Needs Further Review'): ?>
                                            data-url-edit="students.php?action=edit&amp;id=<?= (int) $student['student_id'] ?>"
                                        <?php endif; ?>
                                        <?php if ($studentReview === null): ?>
                                            data-url-delete="students.php?action=delete&amp;id=<?= (int) $student['student_id'] ?>"
                                        <?php endif; ?>
                                        <?php if ($studentReview !== null): ?>
                                            data-url-review="students.php?action=review&amp;id=<?= (int) $studentReview['student_id_low'] ?>&amp;other_id=<?= (int) $studentReview['student_id_high'] ?>"
                                        <?php endif; ?>
                                        <?php if ($accountUserId === null || ($accountRole === 'admin' && $accountStudentCount === 1)): ?>
                                            data-url-create-account="students.php?action=create-account&amp;id=<?= (int) $student['student_id'] ?>"
                                        <?php endif; ?>
                                        <?php if ($accountRole === 'student' && $accountStudentCount === 1): ?>
                                            data-url-reset-password="students.php?action=reset-password&amp;id=<?= (int) $student['student_id'] ?>"
                                        <?php endif; ?>
                                        title="Actions">
                                        <?= icon('more', 16) ?>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="record-action-menu" id="record-action-menu" role="menu" aria-label="Student actions" hidden>
            <a href="#" role="menuitem" data-record-action="review"><?= icon('accounts', 16) ?><span>Review Identity</span></a>
            <a href="#" role="menuitem" data-record-action="view"><?= icon('view', 16) ?><span>View Details</span></a>
            <a href="#" role="menuitem" data-record-action="account-status"><?= icon('accounts', 16) ?><span>View Account Status</span></a>
            <a href="#" role="menuitem" data-record-action="create-account"><?= icon('accounts', 16) ?><span>Create Account</span></a>
            <a href="#" role="menuitem" data-record-action="reset-password"><?= icon('edit', 16) ?><span>Reset Password</span></a>
            <a href="#" role="menuitem" data-record-action="edit"><?= icon('edit', 16) ?><span>Edit Student</span></a>
            <a class="danger" href="#" role="menuitem" data-record-action="delete"><?= icon('delete', 16) ?><span>Delete Student</span></a>
        </div>
    </section>
</div>

<?php include __DIR__ . '/../partials/footer.php'; ?>