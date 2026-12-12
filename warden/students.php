<?php
require_once __DIR__ . '/../partials/password-field.php';
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../partials/icons.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/student.php';
require_once __DIR__ . '/../models/booking.php';
require_once __DIR__ . '/../partials/student-education.php';
require_once __DIR__ . '/../models/room.php';
require_once __DIR__ . '/../models/registration_email.php';

require_login('admin');

$connection = Database::connect();
if (empty($_SESSION['student_csrf_token'])) {
    $_SESSION['student_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['student_csrf_token'];
if (empty($_SESSION['student_workflow_submission_token'])) {
    $_SESSION['student_workflow_submission_token'] = bin2hex(random_bytes(32));
}
$workflowSubmissionToken = $_SESSION['student_workflow_submission_token'];
$flash = $_SESSION['student_flash'] ?? null;
unset($_SESSION['student_flash']);

$errors = [];
$issuedTemporaryPassword = null;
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
$newStudentForm = [
    'first_name' => '', 'middle_name' => '', 'last_name' => '', 'gender' => '', 'date_of_birth' => '',
    'contact_number' => '', 'email_address' => '', 'home_address' => '', 'school_name' => '',
    'education_level' => '', 'course_program' => '', 'year_level' => '', 'emergency_contact_person' => '',
    'emergency_contact_relationship' => '', 'emergency_contact_number' => '',
    'occupancy_type' => '', 'room_id' => '', 'username' => '',
];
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
$roomAssignmentHistory = [];
$roomAssignmentState = ['under_review' => false, 'conflicts' => [], 'approved_bookings' => []];
$assignedRoomDetails = null;
$paymentHistory = [];
$reviewLowBookings = [];
$reviewHighBookings = [];
$reviewLowPayments = [];
$reviewHighPayments = [];

$requestedAction = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? $readString($_POST, 'action')
    : $readString($_GET, 'action');
$identityBookingId = $parseStudentId(($_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET)['review_for_booking'] ?? 0);
$identityBooking = $identityBookingId > 0 ? Booking::find($connection, $identityBookingId) : null;
$backToBooking = $identityBooking === null ? null : 'bookings.php?action=view&id=' . $identityBookingId;
$identityReviewUserId = $identityBooking !== null && in_array($identityBooking['identity_status'], ['Pending verification', 'Unverified'], true)
    ? (int) $identityBooking['identity_user_id'] : 0;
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
        'add-student',
        'update-residency',
        'update-rental-agreement',
        'confirm-room-assignment',
    ], true)
    ? $requestedAction
    : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $readString($_POST, 'csrf_token');
    if (!hash_equals($csrfToken, $submittedToken)) {
        $errors[] = 'Your session token has expired. Reload the page and try again.';
    } elseif (in_array($requestedAction, ['confirm-room-assignment', 'update-residency', 'update-rental-agreement'], true)
        && !hash_equals($workflowSubmissionToken, $readString($_POST, 'workflow_token'))) {
        $errors[] = 'This form was already submitted or has expired. Review the current record and try again.';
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
    } elseif ($requestedAction === 'approve-registration') {
        $registrationUserId = $parseStudentId($_POST['user_id'] ?? 0);
        $identityVerified = $readString($_POST, 'identity_verified') === 'yes';
        if ($registrationUserId < 1) {
            $errors[] = 'The pending renter registration could not be identified.';
        }
        if ($identityBookingId > 0) {
            if ($identityBooking === null || $registrationUserId !== (int) $identityBooking['identity_user_id']) {
                $errors[] = 'This verification request does not match the account linked to the booking. Reload the booking and try again.';
            } elseif ($identityReviewUserId < 1) {
                $errors[] = 'This account is no longer eligible for verification here. Check the identity status and resolve any account conflicts before continuing.';
            }
        }
        if (!$identityVerified) {
            $errors[] = 'Verify the renter identity using the dormitory verification procedure before approval.';
        }
        if ($errors === []) {
            try {
                $reviewedRegistration = Student::approvePublicRenterRegistration(
                    $connection,
                    $registrationUserId,
                    (int) $_SESSION['user_id']
                );
                RegistrationEmail::sendApproval(
                    (string) $reviewedRegistration['email_address'],
                    (string) ($reviewedRegistration['full_name'] ?: $reviewedRegistration['student_name']),
                    (int) ($reviewedRegistration['registration_room_id'] ?? 0),
                    (int) $reviewedRegistration['is_active'] === 1
                );
                if ($backToBooking !== null) {
                    $_SESSION['booking_flash'] = [
                        'type' => 'success',
                        'message' => 'Student identity verified. You can now review the booking for approval.',
                    ];
                    header('Location: ' . $backToBooking, true, 303);
                    exit;
                }
                $_SESSION['student_flash'] = [
                    'type' => 'success',
                    'message' => 'Identity verified successfully.',
                ];
                header('Location: students.php', true, 303);
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Renter registration approval database error: ' . $exception->getMessage());
                $errors[] = 'The renter account could not be approved because of a database error.';
            }
        }
    } elseif ($requestedAction === 'reject-registration') {
        $registrationUserId = $parseStudentId($_POST['user_id'] ?? 0);
        $reviewConfirmed = $readString($_POST, 'review_confirmed') === 'yes';
        $rejectionReason = $readString($_POST, 'rejection_reason');
        if ($registrationUserId < 1) {
            $errors[] = 'The pending renter registration could not be identified.';
        }
        if (!$reviewConfirmed) {
            $errors[] = 'Confirm that you reviewed the customer information before rejecting this registration.';
        }
        if ($rejectionReason === '') {
            $errors[] = 'Enter a rejection reason for the customer.';
        }
        if ($errors === []) {
            try {
                $reviewedRegistration = Student::rejectPublicRenterRegistration(
                    $connection,
                    $registrationUserId,
                    (int) $_SESSION['user_id'],
                    $rejectionReason
                );
                RegistrationEmail::sendRejection(
                    $connection,
                    (string) $reviewedRegistration['email_address'],
                    (string) ($reviewedRegistration['full_name'] ?: $reviewedRegistration['student_name']),
                    $rejectionReason
                );
                $_SESSION['student_flash'] = [
                    'type' => 'success',
                    'message' => 'Identity verification was rejected.',
                ];
                header('Location: students.php', true, 303);
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Renter registration rejection database error: ' . $exception->getMessage());
                $errors[] = 'The renter account could not be rejected because of a database error.';
            }
        }
    } elseif ($panelAction === 'add-student') {
        $profileKeys = [
            'first_name', 'middle_name', 'last_name', 'gender', 'date_of_birth', 'contact_number', 'email_address',
            'home_address', 'education_level', 'school_name', 'course_program', 'year_level', 'emergency_contact_person',
            'emergency_contact_relationship', 'emergency_contact_number',             'occupancy_type', 'room_id',
        ];
        foreach ($profileKeys as $key) $newStudentForm[$key] = $readString($_POST, $key);
        $newStudentForm['identity_verified'] = $readString($_POST, 'identity_verified');
        $newStudentForm['username'] = $readString($_POST, 'username');
        $password = $readPassword($_POST, 'password');
        $confirmPassword = $readPassword($_POST, 'confirm_password');
        if ($password !== $confirmPassword) $errors[] = 'The password confirmation does not match.';
        if ($errors === []) {
            try {
                $newId = Student::createStudentWithProfileAndAccount(
                    $connection,
                    $newStudentForm,
                    $newStudentForm['username'],
                    $password,
                    (int) $_SESSION['user_id']
                );
                $createdStudent = Student::find($connection, $newId);
                $emailSent = $createdStudent !== null && RegistrationEmail::sendApproval(
                    (string) ($createdStudent['account_email'] ?? ''),
                    (string) $createdStudent['student_name'],
                    (int) $newStudentForm['room_id']
                );
                $_SESSION['student_flash'] = [
                    'type' => 'success',
                    'message' => 'Verified student account created. The selected room is only a preference. '
                        . ($emailSent
                            ? 'The registration email was accepted by the email transport for delivery.'
                            : 'The registration email could not be sent; configure email delivery.'),
                ];
                header('Location: students.php', true, 303);
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Student registration database error: ' . $exception->getMessage());
                $errors[] = 'The student could not be registered because of a database error.';
            } catch (RuntimeException $exception) {
                error_log('Student registration password hashing error: ' . $exception->getMessage());
                $errors[] = 'The password could not be secured. No account was created.';
            }
        }
    } elseif (in_array($panelAction, ['update-residency', 'update-rental-agreement'], true)) {
        unset($_SESSION['student_workflow_submission_token']);
        $_SESSION['student_workflow_submission_token'] = bin2hex(random_bytes(32));
        $workflowSubmissionToken = $_SESSION['student_workflow_submission_token'];
        $studentId = $parseStudentId($_POST['student_id'] ?? 0);
        $effectiveDate = $readString($_POST, 'effective_date');
        try {
            if ($panelAction === 'update-residency') {
                Student::updateResidencyStatus($connection, $studentId, $readString($_POST, 'residency_status'), $effectiveDate, (int) $_SESSION['user_id']);
                $_SESSION['student_flash'] = ['type' => 'success', 'message' => 'Residency status updated and recorded.'];
            } else {
                Student::updateRentalAgreement($connection, $studentId, $readString($_POST, 'occupancy_type'), $effectiveDate, (int) $_SESSION['user_id']);
                $_SESSION['student_flash'] = ['type' => 'success', 'message' => 'Rental agreement updated and recorded. Existing monthly bills and payments were not changed.'];
            }
            header('Location: students.php', true, 303);
            exit;
        } catch (DomainException $exception) {
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Student residency or rental update database error: ' . $exception->getMessage());
            $errors[] = 'The requested student update could not be saved because of a database error.';
        }
        $panelAction = $requestedAction;

    } elseif ($panelAction === 'confirm-room-assignment') {
        unset($_SESSION['student_workflow_submission_token']);
        $_SESSION['student_workflow_submission_token'] = bin2hex(random_bytes(32));
        $workflowSubmissionToken = $_SESSION['student_workflow_submission_token'];
        $studentId = $parseStudentId($_POST['student_id'] ?? 0);
        $roomId = $parseStudentId($_POST['room_id'] ?? 0);
        $keptBookingId = $parseStudentId($_POST['retained_booking_id'] ?? 0);
        $checkIn = $readString($_POST, 'check_in_date');
        $checkOutValue = $readString($_POST, 'check_out_date');
        $cancelOtherBookings = $readString($_POST, 'cancel_other_approved_bookings') === 'yes';
        try {
            $confirmed = Student::confirmRoomAssignment(
                $connection,
                $studentId,
                $roomId,
                $readString($_POST, 'occupancy_type'),
                $checkIn,
                $checkOutValue !== '' ? $checkOutValue : null,
                $keptBookingId,
                $cancelOtherBookings,
                $readString($_POST, 'decision_note'),
                (int) $_SESSION['user_id']
            );
            $roomMoveInInstruction = $keptBookingId > 0
                ? 'Use Confirm Actual Move-in in Booking Management after the student arrives.'
                : 'Record the actual move-in in Student Records after the student arrives.';
            $_SESSION['student_flash'] = [
                'type' => 'success',
                'message' => 'Room ' . $confirmed['room_number'] . ' assignment confirmed. ' . $roomMoveInInstruction,
            ];
            header('Location: students.php', true, 303);
            exit;
        } catch (DomainException $exception) {
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Student room assignment confirmation database error: ' . $exception->getMessage());
            $errors[] = 'The room assignment could not be confirmed because of a database error.';
        }
        $panelAction = 'confirm-room-assignment';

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
                    $emailAddress === '' ? null : $emailAddress,
                    (int) $_SESSION['user_id'],
                    $readString($_POST, 'identity_verified') === 'yes'
                );
                $_SESSION['student_flash'] = [
                    'type' => 'success',
                    'message' => 'Verified student account created and linked. Share the temporary password securely.',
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
        $resetIntent = $_SESSION['student_password_reset_intent'] ?? [];
        if (($resetIntent['student_id'] ?? 0) !== $studentId
            || !isset($resetIntent['token'])
            || !hash_equals($resetIntent['token'], $readString($_POST, 'reset_token'))) {
            $errors[] = 'This reset form expired. Reopen the student record and try again.';
        } elseif ($readString($_POST, 'identity_confirmed') !== 'yes' || $readString($_POST, 'reset_confirmed') !== 'yes') {
            $errors[] = 'Confirm that you verified the student’s identity and intend to reset their password.';
        } else {
            unset($_SESSION['student_password_reset_intent']);
            try {
                $issuedTemporaryPassword = Student::resetStudentPassword(
                    $connection, $studentId, $resetIntent['user_id'], (int) $_SESSION['user_id']
                );
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (Throwable $exception) {
                error_log('DormEase: administrator-assisted password reset failed.');
                $errors[] = 'The password could not be reset. No temporary password was issued.';
            }
        }
    } elseif ($panelAction === 'edit') {
        $studentId = $parseStudentId($_POST['student_id'] ?? 0);
        $studentName = $readString($_POST, 'student_name');
        $contactNumber = $readString($_POST, 'contact_number');
        $formStudent = [
            'student_name' => $studentName,
            'contact_number' => $contactNumber,
        ] + StudentEducation::values($_POST);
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
                    $contactNumber === '' ? null : $contactNumber,
                    $_POST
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

    if ($panelAction !== 'review' && $panelAction !== 'add-student' && $selectedStudent === null) {
        $errors[] = 'The requested student could not be found.';
        $panelAction = '';
    } elseif ($panelAction !== 'review' && $panelAction !== 'add-student') {
        $references = Student::getReferenceCounts($connection, $studentId);
        if ($panelAction === 'edit' && $references['pending_identity_reviews'] > 0) {
            $errors[] = 'This profile is read-only while identity verification is required.';
            $panelAction = '';
        } elseif (in_array($panelAction, ['view', 'confirm-room-assignment', 'update-residency', 'update-rental-agreement'], true)) {
            if (in_array($panelAction, ['view', 'confirm-room-assignment'], true)) {
                $bookingHistory = Student::getBookings($connection, $studentId);
                $roomAssignmentState = Student::getCurrentRoomAssignmentState($connection, $studentId);
            }
            if ($panelAction === 'view') {
                $roomAssignmentHistory = Student::getRoomAssignmentHistory($connection, $studentId);
                $paymentHistory = Student::getPayments($connection, $studentId);
            }
            if ($selectedStudent['room_number'] !== null) {
                $assignedRoomQuery = $connection->prepare('SELECT room_id,room_number,capacity,monthly_rent,status FROM rooms WHERE room_number=:room_number');
                $assignedRoomQuery->execute(['room_number' => $selectedStudent['room_number']]);
                $assignedRoomDetails = $assignedRoomQuery->fetch() ?: null;
            }
        } elseif ($panelAction === 'edit' && !$formSubmitted) {
            $formStudent = [
                'student_name' => $selectedStudent['student_name'],
                'contact_number' => $selectedStudent['contact_number'] ?? '',
            ];
        }
    }
}

$search = $readString($_GET, 'search');
$statusFilter = $readString($_GET, 'residency_status');
if (!in_array($statusFilter, ['Active Resident', 'Pending Move-in', 'Moved Out', 'Review'], true)) $statusFilter = '';
$today = (string) $connection->query('SELECT CURDATE()')->fetchColumn();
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
$students = Student::getStudents($connection, $search, $statusFilter);
$pendingRegistrations = Student::getPendingPublicRegistrations($connection);
$registrationReviewHistory = Student::getPublicRegistrationReviewHistory($connection);
$legacyStudents = Student::getLegacyStudents($connection);
$assignmentRooms = Room::getRooms($connection);
$availableRooms = array_values(array_filter($assignmentRooms, static fn(array $room): bool => $room['effective_status'] === 'Available' && (int) $room['available_beds'] > 0));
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

    <?php if ($panelAction !== 'add-student'): ?>
        <?php foreach ($errors as $error): ?>
            <div class="room-notice error" role="alert">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php if ($backToBooking !== null): ?>
        <div class="room-notice">
            <a href="<?= htmlspecialchars($backToBooking) ?>">Back to Booking #<?= $identityBookingId ?></a>
            <?php if ($identityReviewUserId === 0): ?>
                <span> · <?= htmlspecialchars($identityBooking['identity_status']) ?> · </span>
                <a href="students.php?action=view&amp;id=<?= (int) $identityBooking['student_id'] ?>">View Student Profile</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <section class="cards student-record-stats" aria-label="Student account and residency statistics">
        <article class="card sky"><div class="card-icon"><?= icon('accounts') ?></div><div class="card-info"><p>Student Accounts</p><h2><?= number_format((int) $studentStats['total_accounts']) ?></h2></div></article>
        <article class="card sky"><div class="card-icon"><?= icon('students') ?></div><div class="card-info"><p>Registered Customers</p><h2><?= number_format((int) $studentStats['registered_customers']) ?></h2></div></article>
        <article class="card lime"><div class="card-icon"><?= icon('check') ?></div><div class="card-info"><p>Active Residents</p><h2><?= number_format((int) $studentStats['residents_active']) ?></h2></div></article>
        <article class="card lavender"><div class="card-icon"><?= icon('bookings') ?></div><div class="card-info"><p>Reserved / Pending Move-in</p><h2><?= number_format((int) $studentStats['residents_pending']) ?></h2></div></article>
        <article class="card mint"><div class="card-icon"><?= icon('logout') ?></div><div class="card-info"><p>Inactive Residents</p><h2><?= number_format((int) $studentStats['residents_inactive']) ?></h2></div></article>
        <article class="card sky"><div class="card-icon"><?= icon('rooms') ?></div><div class="card-info"><p>Not Yet Residents</p><h2><?= number_format((int) $studentStats['residency_needs_review']) ?></h2></div></article>
    </section>

    <section class="panel student-pending-registrations" aria-labelledby="pending-registrations-title">
        <div class="panel-head room-list-heading">
            <div>
            <h2 id="pending-registrations-title">Pending Identity Verification</h2>
            <p><?= number_format(count($pendingRegistrations)) ?> account(s) require an identity decision.</p>
            </div>
        </div>
        <p class="room-muted">Verify student information for accounts without a recorded identity decision.</p>
        <?php if ($pendingRegistrations === []): ?>
            <p class="room-muted">There are no student accounts awaiting identity verification.</p>
        <?php else: ?>
            <div class="table-container">
                <table class="room-table">
                    <thead><tr><th>Applicant</th><th>Contact information</th><th>Selected room</th><th>Account access</th><th>Registration date</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($pendingRegistrations as $registration): ?>
                        <tr id="registration-<?= (int) $registration['user_id'] ?>" class="notification-record-target">
                            <td>
                                <strong><?= htmlspecialchars($registration['student_name'] ?? 'Profile needs review', ENT_QUOTES, 'UTF-8') ?></strong>
                                <br><span class="room-muted"><?= htmlspecialchars($registration['username'], ENT_QUOTES, 'UTF-8') ?><?= $registration['student_id'] === null ? '' : ' · Student #' . (int) $registration['student_id'] ?></span>
                            </td>
                            <td>
                                <span class="student-review-email"><?= htmlspecialchars($registration['email_address'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span><br>
                                <span class="room-muted"><?= htmlspecialchars($registration['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span>
                            </td>
                            <td><?= $registration['selected_room_number'] === null ? '—' : 'Room ' . htmlspecialchars($registration['selected_room_number'], ENT_QUOTES, 'UTF-8') . ' · not reserved' ?></td>
                            <td><?= (int) $registration['is_active'] === 1 ? 'Active' : 'Disabled' ?></td>
                            <td><?= htmlspecialchars($registration['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="student-registration-actions">
                                <?php if ((int) $registration['linked_student_count'] === 1 && $registration['student_id'] !== null): ?>
                                    <div class="student-registration-action-stack">
                                        <a class="room-button room-button-secondary student-review-action" href="students.php?action=view&amp;id=<?= (int) $registration['student_id'] ?>">View Profile</a>
                                        <div class="student-registration-decision-actions">
                                            <button class="room-button room-button-primary student-review-action" type="button" data-open-registration-review="approve"
                                                <?= $identityReviewUserId === (int) $registration['user_id'] ? 'data-booking-identity-review="' . $identityBookingId . '"' : '' ?>
                                                data-user-id="<?= (int) $registration['user_id'] ?>"
                                                data-student-id="<?= (int) $registration['student_id'] ?>"
                                                data-status="Pending identity verification"
                                                data-education="<?= htmlspecialchars(json_encode(StudentEducation::summary($registration), JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8') ?>"
                                                data-education-review="<?= StudentEducation::needsReview($registration) ? '1' : '0' ?>"
                                                data-name="<?= htmlspecialchars($registration['student_name'] ?? 'Profile needs review', ENT_QUOTES, 'UTF-8') ?>"
                                                data-username="<?= htmlspecialchars($registration['username'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-email="<?= htmlspecialchars($registration['email_address'] ?? '—', ENT_QUOTES, 'UTF-8') ?>"
                                                data-contact="<?= htmlspecialchars($registration['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?>"
                                                data-room="<?= htmlspecialchars($registration['selected_room_number'] === null ? 'No selected room' : 'Room ' . $registration['selected_room_number'], ENT_QUOTES, 'UTF-8') ?>">Approve</button>
                                            <?php if ($registration['registration_status'] === 'Pending'): ?>
                                            <button class="room-button room-button-danger student-review-action" type="button" data-open-registration-review="reject"
                                                data-user-id="<?= (int) $registration['user_id'] ?>"
                                                data-student-id="<?= (int) $registration['student_id'] ?>"
                                                data-status="Pending identity verification"
                                                data-education="<?= htmlspecialchars(json_encode(StudentEducation::summary($registration), JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8') ?>"
                                                data-education-review="<?= StudentEducation::needsReview($registration) ? '1' : '0' ?>"
                                                data-name="<?= htmlspecialchars($registration['student_name'] ?? 'Profile needs review', ENT_QUOTES, 'UTF-8') ?>"
                                                data-username="<?= htmlspecialchars($registration['username'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-email="<?= htmlspecialchars($registration['email_address'] ?? '—', ENT_QUOTES, 'UTF-8') ?>"
                                                data-contact="<?= htmlspecialchars($registration['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?>"
                                                data-room="<?= htmlspecialchars($registration['selected_room_number'] === null ? 'No selected room' : 'Room ' . $registration['selected_room_number'], ENT_QUOTES, 'UTF-8') ?>">Reject</button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php else: ?>
                                    <span class="room-muted">Profile link requires review</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <dialog class="record-dialog student-registration-review-dialog" id="approve-registration-dialog" aria-labelledby="approve-registration-title">
            <section class="panel room-context-panel">
                <header class="panel-head"><div><h2 id="approve-registration-title">Approve identity verification?</h2><p data-registration-applicant-summary></p></div></header>
                <dl class="room-details-grid" data-registration-applicant-details></dl>
                <form method="post" action="students.php" class="room-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="approve-registration">
                    <input type="hidden" name="review_for_booking" value="">
                    <?php if ($backToBooking !== null && $requestedAction === 'approve-registration'): ?>
                        <?php foreach ($errors as $error): ?>
                            <p class="room-notice error" role="alert"><?= htmlspecialchars($error) ?></p>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <input type="hidden" name="user_id" value="">
                    <label class="registration-identity-confirmation"><input type="checkbox" name="identity_verified" value="yes" required data-identity-decision-confirm><span>I verified this applicant’s identity.</span></label>
                    <footer class="student-modal-footer">
                        <?php if ($backToBooking !== null): ?>
                            <a class="room-button room-button-secondary" data-identity-back-to-booking href="<?= htmlspecialchars($backToBooking) ?>" hidden>Back to Booking</a>
                        <?php endif; ?>
                        <button class="room-button room-button-secondary" type="button" data-registration-review-close>Cancel</button>
                        <button class="room-button room-button-primary" type="submit" data-identity-decision-submit disabled>Verify Identity</button>
                    </footer>
                </form>
            </section>
        </dialog>
        <dialog class="record-dialog student-registration-review-dialog" id="reject-registration-dialog" aria-labelledby="reject-registration-title">
            <section class="panel room-context-panel">
                <header class="panel-head"><div><h2 id="reject-registration-title">Reject identity verification?</h2><p data-registration-applicant-summary></p></div></header>
                <dl class="room-details-grid" data-registration-applicant-details></dl>
                <form method="post" action="students.php" class="room-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="reject-registration">
                    <input type="hidden" name="user_id" value="">
                    <label class="room-field"><span>Required rejection reason</span><textarea name="rejection_reason" maxlength="1000" rows="4" required data-identity-rejection-reason></textarea></label>
                    <label class="registration-identity-confirmation"><input type="checkbox" name="review_confirmed" value="yes" required data-identity-decision-confirm><span>I reviewed this applicant’s information.</span></label>
                    <footer class="student-modal-footer"><button class="room-button room-button-secondary" type="button" data-registration-review-close>Cancel</button><button class="room-button room-button-danger" type="submit" data-identity-decision-submit disabled>Reject</button></footer>
                </form>
            </section>
        </dialog>
    </section>

    <dialog class="record-dialog student-add-dialog" id="student-add-dialog" data-open-on-load="<?= $panelAction === 'add-student' && $errors !== [] ? 'true' : 'false' ?>" aria-labelledby="add-student-title" aria-describedby="add-student-description">
        <section class="panel room-context-panel student-registration-modal">
            <header class="student-modal-header">
                <div><p class="student-modal-eyebrow">STUDENT RECORDS</p><h2 id="add-student-title">Add Student</h2><p id="add-student-description">Create a student profile and login account together.</p></div>
                <button class="room-icon-button student-modal-close" type="button" data-record-dialog-close aria-label="Close Add Student dialog" title="Close"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
            </header>
            <?php if ($panelAction === 'add-student' && $errors !== []): ?>
                <div class="student-modal-errors" role="alert" aria-live="assertive"><strong>Please correct the following:</strong><ul><?php foreach ($errors as $error): ?><li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <form method="post" action="students.php" class="room-form student-registration-form" autocomplete="on">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="add-student">
                <fieldset class="student-form-section">
                    <legend>Personal Information</legend>
                    <div class="student-form-grid">
                        <label class="room-field"><span>First Name</span><input name="first_name" maxlength="100" value="<?= htmlspecialchars($newStudentForm['first_name'], ENT_QUOTES, 'UTF-8') ?>" autocomplete="given-name" required autofocus></label>
                        <label class="room-field"><span>Middle Name (optional)</span><input name="middle_name" maxlength="100" value="<?= htmlspecialchars($newStudentForm['middle_name'], ENT_QUOTES, 'UTF-8') ?>" autocomplete="additional-name"></label>
                        <label class="room-field"><span>Last Name</span><input name="last_name" maxlength="100" value="<?= htmlspecialchars($newStudentForm['last_name'], ENT_QUOTES, 'UTF-8') ?>" autocomplete="family-name" required></label>
                        <label class="room-field"><span>Gender</span><select name="gender" required><option value="">Select gender</option><?php foreach (['Female', 'Male', 'Non-binary', 'Prefer not to say'] as $gender): ?><option value="<?= htmlspecialchars($gender, ENT_QUOTES, 'UTF-8') ?>" <?= $newStudentForm['gender'] === $gender ? 'selected' : '' ?>><?= htmlspecialchars($gender, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
                        <label class="room-field"><span>Date of Birth</span><input type="date" name="date_of_birth" data-relative-max="-1" max="<?= htmlspecialchars(DormDate::shift($today, -1), ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($newStudentForm['date_of_birth'], ENT_QUOTES, 'UTF-8') ?>" required></label>
                        <label class="room-field"><span>Contact Number</span><input name="contact_number" maxlength="20" value="<?= htmlspecialchars($newStudentForm['contact_number'], ENT_QUOTES, 'UTF-8') ?>" autocomplete="tel" required></label>
                        <label class="room-field"><span>Email Address</span><input type="email" name="email_address" maxlength="254" value="<?= htmlspecialchars($newStudentForm['email_address'], ENT_QUOTES, 'UTF-8') ?>" autocomplete="email" required></label>
                        <label class="room-field"><span>Home Address</span><input name="home_address" maxlength="500" value="<?= htmlspecialchars($newStudentForm['home_address'], ENT_QUOTES, 'UTF-8') ?>" autocomplete="street-address" required></label>
                        <?php render_student_education_fields($newStudentForm); ?>
                    </div>
                </fieldset>
                <fieldset class="student-form-section">
                    <legend>Emergency Contact</legend>
                    <div class="student-form-grid">
                        <label class="room-field"><span>Contact Person</span><input name="emergency_contact_person" maxlength="150" value="<?= htmlspecialchars($newStudentForm['emergency_contact_person'], ENT_QUOTES, 'UTF-8') ?>" required></label>
                        <label class="room-field"><span>Relationship</span><input name="emergency_contact_relationship" maxlength="100" value="<?= htmlspecialchars($newStudentForm['emergency_contact_relationship'], ENT_QUOTES, 'UTF-8') ?>" required></label>
                        <label class="room-field"><span>Emergency Contact Number</span><input name="emergency_contact_number" maxlength="30" value="<?= htmlspecialchars($newStudentForm['emergency_contact_number'], ENT_QUOTES, 'UTF-8') ?>" required></label>
                    </div>
                </fieldset>
                <fieldset class="student-form-section">
                    <legend>Room Preference</legend>
                    <p class="room-muted">This preference is not a reservation or room assignment. The customer must sign in and submit a booking request.</p>
                    <div class="student-form-grid">
                        <label class="room-field"><span>Occupancy Type</span><select name="occupancy_type" id="student-occupancy-type" required><option value="">Select occupancy type</option><?php foreach (Room::occupancyTypes() as $type): ?><option value="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>" <?= $newStudentForm['occupancy_type'] === $type ? 'selected' : '' ?>><?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
                        <label class="room-field"><span>Preferred Room</span><select name="room_id" id="student-room-assignment" required><option value="">Select a room preference</option><?php foreach ($assignmentRooms as $room): ?><option value="<?= (int) $room['room_id'] ?>" <?= $room['effective_status'] !== 'Available' ? 'disabled' : '' ?> data-rent="<?= htmlspecialchars((string) $room['monthly_rent'], ENT_QUOTES, 'UTF-8') ?>" data-status="<?= htmlspecialchars($room['effective_status'], ENT_QUOTES, 'UTF-8') ?>" data-available-beds="<?= (int) $room['available_beds'] ?>" data-room-capacity="<?= (int) $room['capacity'] ?>" <?= $newStudentForm['room_id'] === (string) $room['room_id'] ? 'selected' : '' ?>>Room <?= htmlspecialchars($room['room_number'], ENT_QUOTES, 'UTF-8') ?> · <?= (int) $room['available_beds'] ?> bed(s) available · <?= htmlspecialchars($room['effective_status'], ENT_QUOTES, 'UTF-8') ?> · PHP <?= number_format((float) $room['monthly_rent'], 2) ?> full room rate</option><?php endforeach; ?></select></label>
                    </div>
                    <p class="room-muted student-rent-preview" id="student-rent-preview" aria-live="polite">Any rent displayed is an estimate only and is not an agreement.</p>
                </fieldset>
                <fieldset class="student-form-section">
                    <legend>Account Information</legend>
                    <div class="student-form-grid">
                        <label class="room-field"><span>Username</span><input name="username" minlength="3" maxlength="50" pattern="[A-Za-z0-9._-]+" value="<?= htmlspecialchars($newStudentForm['username'], ENT_QUOTES, 'UTF-8') ?>" autocomplete="username" required></label>
                        <?php render_password_field('student-add-password', 'password', 'Password', 'Enter a temporary password', 'new-password', ''); ?>
                        <?php render_password_field('student-add-confirm-password', 'confirm_password', 'Confirm Password', 'Re-enter the password', 'new-password', 'student-add-password'); ?>
                    </div>
                </fieldset>
                <?php if ($availableRooms === []): ?><p class="room-notice error">There are currently no rooms with an available bed.</p><?php endif; ?>
                <label class="student-registration-review-confirmation">
                    <input type="checkbox" name="identity_verified" value="yes" <?= ($newStudentForm['identity_verified'] ?? '') === 'yes' ? 'checked' : '' ?> required>
                    <span>I verified this student’s identity and information.</span>
                </label>
                <div class="room-form-actions student-modal-actions"><button class="room-button room-button-secondary" type="button" data-record-dialog-close>Cancel</button><button class="room-button room-button-primary" type="submit" <?= $availableRooms === [] ? 'disabled' : '' ?>>Create Student</button></div>
            </form>
        </section>
    </dialog>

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
        <dialog class="record-dialog" data-open-on-load="<?= $panelAction === 'review' ? 'true' : 'false' ?>" aria-labelledby="student-identity-review-title">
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
        <dialog class="record-dialog" data-open-on-load="<?= $panelAction === 'create-account' ? 'true' : 'false' ?>" aria-labelledby="student-account-create-title">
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
                            <?php render_password_field('student-account-password', 'temporary_password', 'Temporary Password', 'Enter a temporary password', 'new-password', ''); ?>
                            <?php render_password_field('student-account-confirm-password', 'confirm_password', 'Confirm Temporary Password', 'Re-enter the password', 'new-password', 'student-account-password'); ?>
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

                        <label class="student-account-link-confirm">
                            <input type="checkbox" name="identity_verified" value="yes" required>
                            <span>I verified this student’s identity and information.</span>
                        </label>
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
        <dialog class="record-dialog" data-open-on-load="<?= $panelAction === 'account-status' ? 'true' : 'false' ?>" aria-labelledby="student-account-status-title">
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
        <dialog class="record-dialog" data-open-on-load="<?= $panelAction === 'reset-password' ? 'true' : 'false' ?>" aria-labelledby="student-password-reset-title">
            <section class="panel room-context-panel">
                <div class="panel-head">
                    <div>
                        <h2 id="student-password-reset-title">Reset Student Password</h2>
                        <p>Student #<?= (int) $selectedStudent['student_id'] ?> — <?= htmlspecialchars($selectedStudent['student_name'], ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                    <button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button>
                </div>

                <?php if ($issuedTemporaryPassword !== null): ?>
                    <p class="room-notice success" role="status">Password reset. Share this temporary password privately with the verified student. They must change it at sign-in.</p>
                    <p><code data-issued-password><?= htmlspecialchars($issuedTemporaryPassword, ENT_QUOTES, 'UTF-8') ?></code></p>
                    <a class="room-button room-button-secondary" href="students.php?action=account-status&amp;id=<?= (int) $selectedStudent['student_id'] ?>">Back to Account Status</a>
                    <script>window.addEventListener('pagehide', () => document.querySelector('[data-issued-password]')?.remove());</script>
                <?php elseif (!$canResetPassword): ?>
                    <p class="room-notice error">Password reset is available only for a student account linked to exactly one student record.</p>
                <?php else: ?>
                    <?php
                    $resetToken = bin2hex(random_bytes(32));
                    $_SESSION['student_password_reset_intent'] = [
                        'student_id' => (int) $selectedStudent['student_id'], 'user_id' => $linkedUserId, 'token' => $resetToken,
                    ];
                    ?>
                    <p class="room-muted">Account <strong><?= htmlspecialchars($selectedStudent['account_username'] ?? '', ENT_QUOTES, 'UTF-8') ?></strong>. A temporary password will be shown once. Current sessions will end.</p>
                    <form method="post" action="students.php" class="room-form">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="reset-password">
                        <input type="hidden" name="student_id" value="<?= (int) $selectedStudent['student_id'] ?>">
                        <input type="hidden" name="reset_token" value="<?= $resetToken ?>">
                        <label class="registration-identity-confirmation"><input type="checkbox" name="identity_confirmed" value="yes" required> I verified this student’s identity.</label>
                        <label class="registration-identity-confirmation"><input type="checkbox" name="reset_confirmed" value="yes" required> Generate a temporary password for this account.</label>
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
        <dialog class="record-dialog" data-open-on-load="<?= $panelAction === 'edit' ? 'true' : 'false' ?>" aria-labelledby="student-edit-title">
            <section class="panel room-context-panel">
                <div class="panel-head">
                    <div>
                        <h2 id="student-edit-title">Edit Student #<?= (int) $selectedStudent['student_id'] ?></h2>
                        <p>Update the student’s name, contact number, and academic information.</p>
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

                    <?php $academicReview = StudentEducation::needsReview($selectedStudent); ?>
                    <?php if ($academicReview): ?>
                        <?php render_student_education_summary($selectedStudent); ?>
                        <p class="room-muted">Complete all four fields to replace the existing academic information, or leave them blank to keep it for review.</p>
                    <?php endif; ?>
                    <?php render_student_education_fields($formSubmitted ? $formStudent : ($academicReview ? [] : $selectedStudent), !$academicReview); ?>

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
        <?php
        $adminInitials = '';
        foreach (array_slice(preg_split('/\s+/', trim((string) $selectedStudent['student_name']), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 2) as $initialPart) $adminInitials .= strtoupper(substr($initialPart, 0, 1));
        $selectedResidencyStatus = $selectedStudent['residency_status'] ?? null;
        $selectedResidencyClass = in_array($selectedResidencyStatus, ['Active', 'Active Resident'], true)
            ? 'status-active'
            : (in_array($selectedResidencyStatus, ['Pending', 'Pending Move-in'], true)
                ? 'status-pending'
                : (in_array($selectedResidencyStatus, ['Inactive', 'Moved Out'], true)
                    ? 'status-inactive'
                    : 'needs-review'));
        ?>
        <dialog class="record-dialog student-admin-dialog" data-open-on-load="true" aria-labelledby="student-view-title">
            <section class="panel room-context-panel student-admin-modal">
                <header class="student-modal-header"><div class="student-view-identity"><?php if (!empty($selectedStudent['profile_picture_path'])): ?><img src="../students/profile_image.php?student_id=<?= (int) $selectedStudent['student_id'] ?>" alt="" class="admin-student-profile-photo"><?php else: ?><span class="admin-student-profile-photo admin-student-profile-initials"><?= htmlspecialchars($adminInitials ?: 'S', ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?><div><h2 id="student-view-title"><?= htmlspecialchars($selectedStudent['student_name'], ENT_QUOTES, 'UTF-8') ?></h2><p>Student #<?= (int) $selectedStudent['student_id'] ?> <span class="student-account-status <?= !empty($selectedStudent['account_is_active']) ? 'active' : 'inactive' ?>"><?= !empty($selectedStudent['account_is_active']) ? 'Account active' : 'Account inactive' ?></span> <span class="student-residency-badge <?= $selectedResidencyClass ?>"><?= htmlspecialchars(Student::residencyLabel($selectedResidencyStatus), ENT_QUOTES, 'UTF-8') ?></span></p></div></div><button class="room-icon-button student-modal-close" type="button" data-record-dialog-close aria-label="Close">×</button></header>
                <nav class="student-record-tabs" role="tablist" aria-label="Student details"><button id="student-tab-personal" role="tab" aria-selected="true" tabindex="0" aria-controls="student-panel-personal" data-student-tab="student-panel-personal">Personal Information</button><button id="student-tab-room" role="tab" aria-selected="false" tabindex="-1" aria-controls="student-panel-room" data-student-tab="student-panel-room">Room &amp; Residency</button><button id="student-tab-bookings" role="tab" aria-selected="false" tabindex="-1" aria-controls="student-panel-bookings" data-student-tab="student-panel-bookings">Booking History</button><button id="student-tab-payments" role="tab" aria-selected="false" tabindex="-1" aria-controls="student-panel-payments" data-student-tab="student-panel-payments">Payment History</button></nav>
                <div class="student-modal-body">
                    <section id="student-panel-personal" class="student-tab-panel" role="tabpanel" aria-labelledby="student-tab-personal"><div class="student-detail-grid">
                        <section class="student-detail-subsection"><h3>Personal Information</h3><dl><div><dt>Gender</dt><dd><?= htmlspecialchars($selectedStudent['gender'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div><div><dt>Date of birth</dt><dd><?= htmlspecialchars($selectedStudent['date_of_birth'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div><div><dt>Contact number</dt><dd><?= htmlspecialchars($selectedStudent['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div><div><dt>Email address</dt><dd><?= htmlspecialchars($selectedStudent['email_address'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div><div class="student-detail-wide"><dt>Home address</dt><dd><?= htmlspecialchars($selectedStudent['home_address'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div></dl></section>
                        <section class="student-detail-subsection"><h3>Academic Information</h3><?php render_student_education_summary($selectedStudent); ?></section>
                        <section class="student-detail-subsection"><h3>Emergency Contact</h3><dl><div><dt>Contact person</dt><dd><?= htmlspecialchars($selectedStudent['emergency_contact_person'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div><div><dt>Relationship</dt><dd><?= htmlspecialchars($selectedStudent['emergency_contact_relationship'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div><div><dt>Contact number</dt><dd><?= htmlspecialchars($selectedStudent['emergency_contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div></dl></section>
                        <section class="student-detail-subsection"><h3>Account Information</h3><dl><div><dt>Username</dt><dd><?= htmlspecialchars($selectedStudent['account_username'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div><div><dt>Account email</dt><dd><?= htmlspecialchars($selectedStudent['account_email'] ?? '—', ENT_QUOTES, 'UTF-8') ?></dd></div><div><dt>Account access</dt><dd><?= !empty($selectedStudent['account_is_active']) ? 'Active' : 'Disabled' ?></dd></div><div><dt>Identity verification</dt><dd><?= htmlspecialchars(match ($selectedStudent['account_registration_status'] ?? null) { 'Pending' => 'Pending', 'Approved' => 'Verified', 'Rejected' => 'Rejected', default => 'Not recorded' }, ENT_QUOTES, 'UTF-8') ?></dd></div><?php if (($selectedStudent['account_registration_status'] ?? null) === 'Rejected' && !empty($selectedStudent['account_rejection_reason'])): ?><div class="student-detail-wide"><dt>Rejection reason</dt><dd><?= nl2br(htmlspecialchars($selectedStudent['account_rejection_reason'], ENT_QUOTES, 'UTF-8')) ?></dd></div><?php endif; ?></dl></section>
                    </div></section>
                    <section id="student-panel-room" class="student-tab-panel" role="tabpanel" aria-labelledby="student-tab-room" hidden><?php if ($roomAssignmentState['under_review']): ?><div class="student-assignment-note"><strong>Room assignment pending confirmation</strong><p>Conflicting room information needs administrator review. No records have been changed.</p></div><?php endif; ?><div class="student-detail-grid"><section class="student-detail-subsection"><h3>Current Agreement</h3><dl><div><dt>Assigned room</dt><dd><?= htmlspecialchars($selectedStudent['room_number'] ?? 'Not confirmed', ENT_QUOTES, 'UTF-8') ?></dd></div><div><dt>Occupancy type</dt><dd><?= htmlspecialchars($selectedStudent['occupancy_type'] ?? 'Not confirmed', ENT_QUOTES, 'UTF-8') ?></dd></div><div><dt>Monthly rent</dt><dd><?= $selectedStudent['agreed_monthly_rent'] === null ? 'Not confirmed' : '₱' . number_format((float) $selectedStudent['agreed_monthly_rent'], 2) ?></dd></div><div><dt>Residency</dt><dd><?= htmlspecialchars(Student::residencyLabel($selectedResidencyStatus), ENT_QUOTES, 'UTF-8') ?></dd></div></dl></section><section class="student-detail-subsection"><h3>Assignment Decisions</h3><?php if ($roomAssignmentHistory === []): ?><p class="room-muted">No room assignment decisions recorded.</p><?php else: ?><ul class="student-decision-list"><?php foreach ($roomAssignmentHistory as $decision): ?><li><strong>Room <?= htmlspecialchars($decision['new_room_number'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($decision['new_occupancy_type'], ENT_QUOTES, 'UTF-8') ?></strong><span>₱<?= number_format((float) $decision['new_student_monthly_rent'], 2) ?> monthly · <?= htmlspecialchars($decision['new_move_in_date'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($decision['administrator_username'], ENT_QUOTES, 'UTF-8') ?></span><p><?= htmlspecialchars($decision['decision_note'], ENT_QUOTES, 'UTF-8') ?></p></li><?php endforeach; ?></ul><?php endif; ?></section></div></section>
                    <section id="student-panel-bookings" class="student-tab-panel" role="tabpanel" aria-labelledby="student-tab-bookings" hidden><?php if ($bookingHistory === []): ?><p class="student-history-empty">No booking history is available.</p><?php else: ?><div class="student-history-scroll"><table class="room-table student-history-table"><thead><tr><th>Booking</th><th>Room</th><th>Booked</th><th>Move-in</th><th>Move-out</th><th>Status</th></tr></thead><tbody><?php foreach ($bookingHistory as $booking): ?><tr><td>#<?= (int) $booking['booking_id'] ?></td><td><?= htmlspecialchars($booking['room_number'] ?? ('Room #' . (int) $booking['room_id']), ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($booking['booking_date'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($booking['check_in_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($booking['check_out_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($booking['booking_status'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
                    <section id="student-panel-payments" class="student-tab-panel" role="tabpanel" aria-labelledby="student-tab-payments" hidden><?php if ($paymentHistory === []): ?><p class="student-history-empty">No payment history is available.</p><?php else: ?><div class="student-history-scroll"><table class="room-table student-history-table"><thead><tr><th>Payment</th><th>Billing month</th><th>Amount</th><th>Date</th><th>Method</th><th>Status</th></tr></thead><tbody><?php foreach ($paymentHistory as $payment): ?><tr><td>#<?= (int) $payment['payment_id'] ?></td><td><?= $payment['billing_month'] === null ? 'Unassigned' : htmlspecialchars(substr($payment['billing_month'], 0, 7), ENT_QUOTES, 'UTF-8') ?></td><td>₱<?= number_format((float) $payment['amount'], 2) ?></td><td><?= htmlspecialchars($payment['payment_date'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($payment['payment_method'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($payment['payment_status'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
                </div><footer class="student-modal-footer"><button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button></footer>
            </section>
        </dialog>
    <?php elseif (in_array($panelAction, ['confirm-room-assignment','update-residency','update-rental-agreement'], true) && $selectedStudent !== null): ?>
        <dialog class="record-dialog student-admin-dialog" data-open-on-load="true" aria-labelledby="student-workflow-title"><section class="panel room-context-panel student-admin-modal">
            <header class="student-modal-header"><div><h2 id="student-workflow-title"><?= $panelAction === 'confirm-room-assignment' ? 'Confirm Room Assignment' : ($panelAction === 'update-residency' ? 'Confirm Move-in / Manage Residency' : 'Change Rental Agreement') ?></h2><p><?= htmlspecialchars($selectedStudent['student_name'], ENT_QUOTES, 'UTF-8') ?> · Student #<?= (int) $selectedStudent['student_id'] ?></p></div><button class="room-icon-button student-modal-close" type="button" data-record-dialog-close aria-label="Close">×</button></header>
            <?php if ($errors !== []): ?><div class="room-notice error" role="alert"><?php foreach ($errors as $error): ?><p><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endforeach; ?></div><?php endif; ?>
            <?php if ($panelAction === 'confirm-room-assignment'): ?>
            <form method="post" action="students.php" class="student-workflow-form"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="workflow_token" value="<?= htmlspecialchars($workflowSubmissionToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="confirm-room-assignment"><input type="hidden" name="student_id" value="<?= (int) $selectedStudent['student_id'] ?>"><div class="student-modal-body">
                <div class="student-assignment-note"><strong><?= $roomAssignmentState['under_review'] ? 'Conflicting room details' : 'Current room assignment' ?></strong><p>Current profile: <?= htmlspecialchars($selectedStudent['room_number'] ?? 'No room', ENT_QUOTES, 'UTF-8') ?>. <?php foreach ($roomAssignmentState['conflicts'] as $assignmentConflict): ?>Approved booking: <?= htmlspecialchars($assignmentConflict['room_number'] ?? ('Room #' . $assignmentConflict['room_id']), ENT_QUOTES, 'UTF-8') ?>. <?php endforeach; ?><?= $roomAssignmentState['under_review'] ? 'Review the records and confirm the correct arrangement.' : 'Confirm updated room and rental details only when verified.' ?></p></div>
                <div class="student-workflow-grid"><label class="room-field"><span>Confirmed room</span><select name="room_id" id="confirm-room-id" required><option value="">Select room</option><?php foreach ($assignmentRooms as $assignmentRoom): ?><option value="<?= (int) $assignmentRoom['room_id'] ?>" data-monthly-rent="<?= htmlspecialchars((string) $assignmentRoom['monthly_rent'], ENT_QUOTES, 'UTF-8') ?>" data-room-capacity="<?= (int) $assignmentRoom['capacity'] ?>" <?= $assignmentRoom['effective_status'] === 'Maintenance' ? 'disabled' : '' ?>><?= htmlspecialchars($assignmentRoom['room_number'], ENT_QUOTES, 'UTF-8') ?> · ₱<?= number_format((float) $assignmentRoom['monthly_rent'], 2) ?> · <?= htmlspecialchars($assignmentRoom['effective_status'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label><label class="room-field"><span>Booking decision</span><select name="retained_booking_id" id="confirm-retained-booking" required><option value="0">No booking retained</option><?php foreach ($bookingHistory as $booking): if ($booking['booking_status'] !== 'Approved') continue; ?><option value="<?= (int) $booking['booking_id'] ?>" data-room-id="<?= (int) $booking['room_id'] ?>" data-check-in="<?= htmlspecialchars($booking['check_in_date'] ?? $booking['booking_date'], ENT_QUOTES, 'UTF-8') ?>" data-check-out="<?= htmlspecialchars($booking['check_out_date'] ?? '', ENT_QUOTES, 'UTF-8') ?>">Retain booking #<?= (int) $booking['booking_id'] ?> · Room <?= htmlspecialchars($booking['room_number'] ?? ('#' . $booking['room_id']), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label><label class="room-field"><span>Occupancy type</span><select name="occupancy_type" id="confirm-occupancy-type" required><option value="">Select</option><?php foreach (Room::occupancyTypes() as $type): ?><option value="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label><label class="room-field"><span>Move-in date</span><input name="check_in_date" type="date" data-relative-min="0" min="<?= $today ?>" required></label><label class="room-field"><span>Expected move-out</span><input name="check_out_date" type="date" data-relative-min="1" min="<?= DormDate::shift($today, 1) ?>" data-date-after="check_in_date"></label><label class="room-field"><span>Calculated monthly rent</span><output id="confirm-rent-preview" class="room-resolution-rent">Select room and occupancy</output></label><label class="room-field student-detail-wide"><span>Resolution note</span><textarea name="decision_note" rows="2" minlength="10" maxlength="500" required></textarea></label><label class="student-room-conflict-confirm student-detail-wide" id="confirm-cancel-overlap-wrap" hidden><input type="checkbox" name="cancel_other_approved_bookings" value="yes"> I confirm overlapping approved bookings may be cancelled. History will be retained.</label></div></div><footer class="student-modal-footer"><button class="room-button room-button-secondary" type="button" data-record-dialog-close>Cancel</button><button class="room-button room-button-primary" type="submit">Confirm Assignment</button></footer></form>
            <?php elseif ($panelAction === 'update-residency'): ?><form method="post" action="students.php" class="student-workflow-form"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="workflow_token" value="<?= htmlspecialchars($workflowSubmissionToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="update-residency"><input type="hidden" name="student_id" value="<?= (int) $selectedStudent['student_id'] ?>"><div class="student-modal-body"><p class="student-current-value">Current status: <strong><?= htmlspecialchars(Student::residencyLabel($selectedStudent['residency_status'] ?? null), ENT_QUOTES, 'UTF-8') ?></strong></p><div class="student-workflow-grid"><label class="room-field"><span>Residency status</span><select name="residency_status" id="residency-status-date-source" required><option value="">Select status</option><?php foreach (Student::residencyStatuses() as $status): ?><option value="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>" <?= $selectedStudent['residency_status'] === $status ? 'selected' : '' ?>><?= htmlspecialchars($status === 'Active Resident' ? 'Active resident — confirm move-in' : Student::residencyLabel($status), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label><label class="room-field"><span>Actual move-in / effective date</span><input type="date" name="effective_date" min="<?= htmlspecialchars(Student::latestActualResidencyDate($connection, (int) $selectedStudent['student_id']) ?? '') ?>" max="<?= $today ?>" data-status-source="residency-status-date-source" data-residency-date data-move-in="<?= htmlspecialchars($selectedStudent['move_in_date'] ?? '') ?>" value="<?= htmlspecialchars($today, ENT_QUOTES, 'UTF-8') ?>" required></label></div></div><footer class="student-modal-footer"><button class="room-button room-button-secondary" type="button" data-record-dialog-close>Cancel</button><button class="room-button room-button-primary" type="submit">Confirm Status</button></footer></form>
            <?php else: ?><form method="post" action="students.php" class="student-workflow-form"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="workflow_token" value="<?= htmlspecialchars($workflowSubmissionToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="update-rental-agreement"><input type="hidden" name="student_id" value="<?= (int) $selectedStudent['student_id'] ?>"><div class="student-modal-body"><p class="student-current-value">Assigned room: <strong><?= htmlspecialchars($selectedStudent['room_number'] ?? 'Not confirmed', ENT_QUOTES, 'UTF-8') ?></strong> · Current agreement: <strong><?= htmlspecialchars($selectedStudent['occupancy_type'] ?? 'Not confirmed', ENT_QUOTES, 'UTF-8') ?></strong> · <strong><?= $selectedStudent['agreed_monthly_rent'] === null ? 'Rent not confirmed' : '₱' . number_format((float) $selectedStudent['agreed_monthly_rent'], 2) . '/month' ?></strong></p><div class="student-workflow-grid"><label class="room-field"><span>New occupancy type</span><select name="occupancy_type" id="rental-occupancy-type" required><option value="">Select occupancy type</option><?php foreach (Room::occupancyTypes((int) ($assignedRoomDetails['capacity'] ?? 2)) as $type): ?><option value="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>" <?= $selectedStudent['occupancy_type'] === $type ? 'selected' : '' ?>><?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label><label class="room-field"><span>Effective date</span><input type="date" name="effective_date" value="<?= htmlspecialchars($today, ENT_QUOTES, 'UTF-8') ?>" required></label><div class="room-field"><span>Recalculated monthly rent</span><output id="rental-rent-preview" class="room-resolution-rent" data-room-rate="<?= htmlspecialchars((string) ($assignedRoomDetails['monthly_rent'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"><?= $assignedRoomDetails === null ? 'Room rate unavailable' : 'Select occupancy type' ?></output></div></div><p class="room-muted">Existing bills and payments remain unchanged.</p></div><footer class="student-modal-footer"><button class="room-button room-button-secondary" type="button" data-record-dialog-close>Cancel</button><button class="room-button room-button-primary" type="submit" <?= $assignedRoomDetails === null ? 'disabled' : '' ?>>Save Changes</button></footer></form><?php endif; ?>
        </section></dialog>
    <?php elseif ($panelAction === 'delete' && $selectedStudent !== null): ?>
        <dialog class="record-dialog" data-open-on-load="<?= $panelAction === 'delete' ? 'true' : 'false' ?>" aria-labelledby="student-delete-title">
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
            <button class="room-button student-add-button" type="button" data-dialog-trigger="student-add-dialog">+ Add Student</button>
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
            <label class="room-field" for="student-residency-filter">
                <span>Residency status</span>
                <select id="student-residency-filter" name="residency_status">
                    <option value="">All residency statuses</option>
                    <?php foreach (['Active Resident', 'Pending Move-in', 'Moved Out'] as $status): ?>
                        <option value="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= htmlspecialchars(Student::residencyLabel($status), ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                    <option value="Review" <?= $statusFilter === 'Review' ? 'selected' : '' ?>>Not yet a resident / unrecorded</option>
                </select>
            </label>
            <button class="room-button room-button-secondary" type="submit">
                <?= icon('search') ?><span>Search</span>
            </button>
            <?php if ($search !== '' || $statusFilter !== ''): ?>
                <a class="room-button room-button-secondary" href="students.php">Clear</a>
            <?php endif; ?>
        </form>

        <div class="table-container<?= $students === [] ? ' student-empty-table-container' : '' ?>">
            <table class="room-table student-record-table<?= $students === [] ? ' student-record-table-empty' : '' ?>">
                <thead>
                    <tr>
                        <th>Student ID</th>
                        <th>Full Name</th>
                        <th>Contact Information</th>
                        <th>Assigned Room</th>
                        <th>Residency Status</th>
                        <th>Account Access</th>
                        <th>Registration Verification</th>
                        <th>Duplicate Profile Review</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($students === []): ?>
                        <tr><td class="empty" colspan="9"><div class="student-empty-state"><span class="student-empty-icon" aria-hidden="true"><?= icon('students', 34) ?></span><strong><?= $search === '' ? 'No registered students yet' : 'No students found' ?></strong><span><?= $search === '' ? 'Students appear here after they have a valid student login account.' : 'Try a different name or student ID.' ?></span></div></td></tr>
                    <?php else: ?>
                        <?php foreach ($students as $student): ?>
                            <?php
                            $studentReview = $identityReviewByStudent[(int) $student['student_id']] ?? null;
                            $duplicateReviewStatus = $studentReview['review_status'] ?? '';
                            $duplicateReviewClass = $identityStatusClasses[$duplicateReviewStatus] ?? '';
                            $residencyStatus = $student['residency_status'] ?? null;
                            $residencyLabel = Student::residencyLabel($residencyStatus);
                            $residencyStatusClass = in_array($residencyStatus, ['Active', 'Active Resident'], true)
                                ? 'status-active'
                                : (in_array($residencyStatus, ['Pending', 'Pending Move-in'], true)
                                    ? 'status-pending'
                                    : (in_array($residencyStatus, ['Inactive', 'Moved Out'], true)
                                        ? 'status-inactive'
                                        : 'needs-review'));
                            $registrationStatus = $student['account_registration_status'] ?? null;
                            $registrationLabel = match ($registrationStatus) {
                                'Approved' => 'Verified',
                                'Pending' => 'Pending verification',
                                'Rejected' => 'Rejected',
                                default => 'Not recorded',
                            };
                            $registrationStatusClass = match ($registrationStatus) {
                                'Approved' => 'same',
                                'Pending' => 'required',
                                'Rejected' => 'rejected',
                                default => '',
                            };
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
                                    $accountStatus = 'Access active';
                                    $accountStatusClass = 'active';
                                } else {
                                    $accountStatus = 'Access disabled';
                                    $accountStatusClass = 'inactive';
                                }
                            ?>
                            <tr>
                                <td>#<?= (int) $student['student_id'] ?></td>
                                <td><span class="admin-student-name-cell"><?php if (!empty($student['profile_picture_path'])): ?><img src="../students/profile_image.php?student_id=<?= (int) $student['student_id'] ?>" alt="" class="admin-student-list-photo"><?php else: ?><?php $rowInitials = ''; foreach (array_slice(preg_split('/\s+/', trim((string) $student['student_name']), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 2) as $initialPart) $rowInitials .= strtoupper(substr($initialPart, 0, 1)); ?><span class="admin-student-list-photo admin-student-profile-initials" aria-hidden="true"><?= htmlspecialchars($rowInitials ?: 'S', ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?><strong><?= htmlspecialchars($student['student_name'], ENT_QUOTES, 'UTF-8') ?></strong></span><?php if (StudentEducation::needsReview($student)): ?><div class="room-muted">Academic information needs review</div><?php endif; ?></td>
                                <td><?= htmlspecialchars($student['contact_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($student['room_number'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><span class="student-residency-badge <?= $residencyStatusClass ?>"><?= htmlspecialchars($residencyLabel, ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td>
                                    <span class="student-account-status <?= htmlspecialchars($accountStatusClass, ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($accountStatus, ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="student-identity-status <?= htmlspecialchars($registrationStatusClass, ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($registrationLabel, ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                    <?php if ($registrationStatus === 'Rejected' && !empty($student['account_rejection_reason'])): ?>
                                        <br><small><?= htmlspecialchars($student['account_rejection_reason'], ENT_QUOTES, 'UTF-8') ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($studentReview !== null): ?>
                                        <span class="student-identity-status <?= htmlspecialchars($duplicateReviewClass, ENT_QUOTES, 'UTF-8') ?>">
                                            <?= $duplicateReviewStatus === 'Needs Further Review'
                                                ? 'Needs further review'
                                                : htmlspecialchars($duplicateReviewStatus, ENT_QUOTES, 'UTF-8') ?>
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
                                        data-url-confirm-room-assignment="students.php?action=confirm-room-assignment&amp;id=<?= (int) $student['student_id'] ?>"
                                        data-url-account-status="students.php?action=account-status&amp;id=<?= (int) $student['student_id'] ?>"
                                        data-url-update-residency="students.php?action=update-residency&amp;id=<?= (int) $student['student_id'] ?>"
                                        data-url-update-rental-agreement="students.php?action=update-rental-agreement&amp;id=<?= (int) $student['student_id'] ?>"
                                        <?php if ($studentReview === null || $duplicateReviewStatus !== 'Needs Further Review'): ?>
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
            <div class="record-action-group"><strong>Student</strong><a href="#" role="menuitem" data-record-action="view"><?= icon('view', 16) ?><span>View Details</span></a><a href="#" role="menuitem" data-record-action="edit"><?= icon('edit', 16) ?><span>Edit Student</span></a><a href="#" role="menuitem" data-record-action="review"><?= icon('accounts', 16) ?><span>Review Identity</span></a><a class="danger" href="#" role="menuitem" data-record-action="delete"><?= icon('delete', 16) ?><span>Delete Student</span></a></div>
            <div class="record-action-group"><strong>Residency</strong><a href="#" role="menuitem" data-record-action="confirm-room-assignment"><?= icon('view', 16) ?><span>Confirm Room Assignment</span></a><a href="#" role="menuitem" data-record-action="update-residency"><?= icon('edit', 16) ?><span>Manage Residency Status</span></a><a href="#" role="menuitem" data-record-action="update-rental-agreement"><?= icon('payments', 16) ?><span>Change Rental Agreement</span></a></div>
            <div class="record-action-group"><strong>Account</strong><a href="#" role="menuitem" data-record-action="account-status"><?= icon('accounts', 16) ?><span>View Account Status</span></a><a href="#" role="menuitem" data-record-action="create-account"><?= icon('accounts', 16) ?><span>Create Account</span></a><a href="#" role="menuitem" data-record-action="reset-password"><?= icon('edit', 16) ?><span>Reset Password</span></a></div>
        </div>
    </section>

    <details class="panel admin-review-accordion" data-review-table>
        <summary class="admin-review-summary">
            <span><strong>Registration Review History</strong><small>Past identity decisions with reasons and reviewer details.</small></span>
            <span class="admin-review-count"><?= number_format(count($registrationReviewHistory)) ?> records</span>
            <?php include __DIR__ . '/../partials/admin-review-toggle.php'; ?>
        </summary>
        <div class="admin-review-content">
            <?php if ($registrationReviewHistory === []): ?>
                <p class="room-muted">No public registration decisions have been recorded.</p>
            <?php else: ?>
                <div class="admin-review-controls">
                    <label class="room-field"><span>Search history</span><input type="search" data-review-search placeholder="Applicant, email, room, reviewer"></label>
                    <div class="admin-review-pagination"><button type="button" class="room-button room-button-secondary" data-review-prev>Previous</button><span data-review-page></span><button type="button" class="room-button room-button-secondary" data-review-next>Next</button></div>
                </div>
                <div class="table-container"><table class="room-table admin-compact-table"><thead><tr><th>Applicant</th><th>Email</th><th>Selected room</th><th>Decision</th><th>Reason</th><th>Reviewed by</th><th>Reviewed at</th></tr></thead><tbody>
                <?php foreach ($registrationReviewHistory as $review): ?>
                    <?php $reason = (string) ($review['rejection_reason'] ?? ''); ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($review['full_name'], ENT_QUOTES, 'UTF-8') ?></strong><br><span class="room-muted"><?= htmlspecialchars($review['username'], ENT_QUOTES, 'UTF-8') ?></span></td>
                        <td><?= htmlspecialchars($review['email_address'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= $review['selected_room_number'] === null ? '—' : 'Room ' . htmlspecialchars($review['selected_room_number'], ENT_QUOTES, 'UTF-8') . ' · preference' ?></td>
                        <td><span class="student-identity-status <?= $review['registration_status'] === 'Approved' ? 'same' : 'rejected' ?>"><?= htmlspecialchars($review['registration_status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                        <td><?php if ($reason === ''): ?>—<?php elseif (mb_strlen($reason) > 80): ?><span class="admin-review-truncated"><?= htmlspecialchars(mb_substr($reason, 0, 80), ENT_QUOTES, 'UTF-8') ?>…</span> <button type="button" class="admin-review-detail-button" data-review-details="<?= htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') ?>" data-review-title="Rejection reason">View details</button><?php else: ?><?= htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') ?><?php endif; ?></td>
                        <td><?= htmlspecialchars($review['reviewer_name'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($review['reviewed_at'], ENT_QUOTES, 'UTF-8') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </div>
    </details>

    <details class="panel admin-review-accordion student-legacy-panel" data-review-table>
        <summary class="admin-review-summary">
            <span><strong id="legacy-students-title">Legacy Records &amp; Account Conflicts</strong><small>Review links without automatically merging accounts or history.</small></span>
            <span class="admin-review-count"><?= number_format(count($legacyStudents)) ?> unresolved</span>
            <?php include __DIR__ . '/../partials/admin-review-toggle.php'; ?>
        </summary>
        <div class="admin-review-content">
            <?php if ($legacyStudents === []): ?>
                <p class="room-muted student-legacy-empty">No unlinked or conflicting records need review.</p>
            <?php else: ?>
                <div class="admin-review-controls">
                    <label class="room-field"><span>Search records</span><input type="search" data-review-search placeholder="Name, ID, contact, account"></label>
                    <div class="admin-review-pagination"><button type="button" class="room-button room-button-secondary" data-review-prev>Previous</button><span data-review-page></span><button type="button" class="room-button room-button-secondary" data-review-next>Next</button></div>
                </div>
                <div class="table-container"><table class="room-table admin-compact-table"><thead><tr><th>Student</th><th>Current link</th><th>Related history</th><th>Actions</th></tr></thead><tbody>
                <?php foreach ($legacyStudents as $legacy): ?>
                    <?php
                    $legacyRole = $legacy['account_role'] ?? null;
                    $canCreateLegacyAccount = $legacy['user_id'] === null || ($legacyRole === 'admin' && (int) $legacy['account_student_count'] === 1);
                    $legacyDetails = 'Student #' . (int) $legacy['student_id'] . "\nName: " . $legacy['student_name']
                        . "\nContact: " . ($legacy['contact_number'] ?? 'No contact number')
                        . "\nLinked account: " . ($legacy['account_username'] ?? 'None')
                        . "\nRole: " . ($legacyRole ?? 'No account')
                        . "\nBookings: " . (int) $legacy['booking_count']
                        . "\nPayments: " . (int) $legacy['payment_count'];
                    ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($legacy['student_name'], ENT_QUOTES, 'UTF-8') ?></strong><br><span class="room-muted">#<?= (int) $legacy['student_id'] ?> · <?= htmlspecialchars($legacy['contact_number'] ?? 'No contact number', ENT_QUOTES, 'UTF-8') ?></span></td>
                        <td><?= $legacy['user_id'] === null ? 'Unlinked' : htmlspecialchars(($legacy['account_username'] ?? 'Missing account') . ' · ' . ($legacyRole ?? 'invalid link'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= (int) $legacy['booking_count'] ?> booking(s), <?= (int) $legacy['payment_count'] ?> payment(s)</td>
                        <td class="admin-review-actions">
                            <button type="button" class="admin-review-detail-button" data-review-details="<?= htmlspecialchars($legacyDetails, ENT_QUOTES, 'UTF-8') ?>" data-review-title="Legacy student record">View Details</button>
                            <?php if ($canCreateLegacyAccount): ?><a class="room-button room-button-secondary student-review-action" href="students.php?action=create-account&amp;id=<?= (int) $legacy['student_id'] ?>">Verify &amp; Link Account</a><?php elseif ($legacyRole === 'admin' && (int) $legacy['account_student_count'] > 1): ?><span class="room-muted">Shared account; review required</span><?php else: ?><span class="room-muted">Manual review required</span><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </div>
    </details>
    <dialog class="record-dialog admin-review-details-dialog" id="admin-review-details-dialog" aria-labelledby="admin-review-details-title">
        <section class="panel room-context-panel">
            <div class="panel-head"><h2 id="admin-review-details-title" data-review-detail-title>Record details</h2><button class="room-button room-button-secondary" type="button" data-record-dialog-close>Close</button></div>
            <p class="admin-review-detail-copy" data-review-detail-copy></p>
        </section>
    </dialog>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const registrationReviewFields = [
        ['Full name', 'name'],
        ['Student ID / username', 'identity'],
        ['Email', 'email'],
        ['Contact', 'contact'],
        ['Selected room', 'room'],
        ['Current verification status', 'status'],
    ];
    document.querySelectorAll('[data-open-registration-review]').forEach((button) => {
        button.addEventListener('click', () => {
            const action = button.dataset.openRegistrationReview;
            const dialog = document.getElementById(`${action}-registration-dialog`);
            if (!dialog) return;
            const form = dialog.querySelector('form');
            form?.reset();
            const userId = form?.querySelector('[name="user_id"]');
            if (userId) userId.value = button.dataset.userId || '';
            const booking = form?.querySelector('[name="review_for_booking"]');
            if (booking) booking.value = button.dataset.bookingIdentityReview || '';
            const back = form?.querySelector('[data-identity-back-to-booking]');
            if (back) back.hidden = !booking?.value;
            const summary = dialog.querySelector('[data-registration-applicant-summary]');
            if (summary) summary.textContent = `${button.dataset.name || 'Applicant'} · @${button.dataset.username || ''}`;
            const details = dialog.querySelector('[data-registration-applicant-details]');
            if (details) {
                details.replaceChildren();
                registrationReviewFields.forEach(([label, key]) => {
                    const row = document.createElement('div');
                    const term = document.createElement('dt');
                    const value = document.createElement('dd');
                    term.textContent = label;
                    value.textContent = key === 'identity'
                        ? `${button.dataset.studentId ? `Student #${button.dataset.studentId} · ` : ''}@${button.dataset.username || '—'}`
                        : button.dataset[key] || '—';
                    row.append(term, value);
                    details.append(row);
                });
            }
            if (details) {
                const education = JSON.parse(button.dataset.education || '{}');
                if (button.dataset.educationReview === '1') education['Academic review'] = 'Academic information needs review.';
                for (const [label, text] of Object.entries(education)) {
                    const row = document.createElement('div');
                    const term = document.createElement('dt');
                    const value = document.createElement('dd');
                    term.textContent = label;
                    value.textContent = text || 'Not recorded';
                    row.append(term, value);
                    details.append(row);
                }
            }
            const confirmation = form?.querySelector('[data-identity-decision-confirm]');
            const reason = form?.querySelector('[data-identity-rejection-reason]');
            const submit = form?.querySelector('[data-identity-decision-submit]');
            if (reason) reason.setCustomValidity('');
            const updateSubmitState = () => {
                if (submit) {
                    submit.disabled = !confirmation?.checked
                        || (action === 'reject' && !reason?.value.trim());
                }
            };
            if (confirmation) confirmation.onchange = updateSubmitState;
            if (reason) {
                reason.oninvalid = () => {
                    if (!reason.value.trim()) reason.setCustomValidity('Enter a non-whitespace rejection reason.');
                };
                reason.oninput = () => {
                    reason.setCustomValidity('');
                    updateSubmitState();
                };
            }
            updateSubmitState();
            window.openDormEaseDialog(dialog);
        });
    });
    document.querySelectorAll('.student-registration-review-dialog').forEach((dialog) => {
        const form = dialog.querySelector('form');
        const summary = dialog.querySelector('[data-registration-applicant-summary]');
        const details = dialog.querySelector('[data-registration-applicant-details]');
        const rejectionReason = form?.querySelector('[data-identity-rejection-reason]');
        if (form && rejectionReason) {
            form.addEventListener('submit', (event) => {
                if (!rejectionReason.value.trim()) {
                    event.preventDefault();
                    rejectionReason.setCustomValidity('Enter a non-whitespace rejection reason.');
                    rejectionReason.reportValidity();
                }
            });
        }
        dialog.addEventListener('close', () => {
            form?.reset();
            const userId = form?.querySelector('[name="user_id"]');
            if (userId) userId.value = '';
            if (rejectionReason) rejectionReason.setCustomValidity('');
            if (summary) summary.textContent = '';
            details?.replaceChildren();
        });
    });
    document.querySelectorAll('[data-registration-review-close]').forEach((button) => {
        button.addEventListener('click', () => button.closest('dialog')?.close());
    });

    document.querySelector('[data-booking-identity-review]')?.click();

    const roomSelect = document.getElementById('confirm-room-id');
    const bookingSelect = document.getElementById('confirm-retained-booking');
    const occupancySelect = document.getElementById('confirm-occupancy-type');
    const preview = document.getElementById('confirm-rent-preview');
    const updateRent = () => {
        if (!preview || !roomSelect || !occupancySelect) return;
        const selectedRoom = roomSelect.selectedOptions[0];
        const shared = occupancySelect.querySelector('option[value="Shared Room"]');
        shared.disabled = Number(selectedRoom?.dataset.roomCapacity) === 1;
        if (shared.disabled && shared.selected) occupancySelect.value = '';
        const fullRent = Number(selectedRoom?.dataset.monthlyRent || 0);
        const type = occupancySelect.value;
        preview.textContent = fullRent > 0 && type
            ? `₱${(type === 'Private Room' ? fullRent : fullRent / 2).toFixed(2)} per month (${type === 'Private Room' ? 'full room rent' : 'half of the room rent'})`
            : 'Choose a room and occupancy type';
    };
    bookingSelect?.addEventListener('change', () => {
        const bookingRoom = bookingSelect.selectedOptions[0]?.dataset.roomId;
        if (bookingRoom && roomSelect) roomSelect.value = bookingRoom;
        updateRent();
    });
    roomSelect?.addEventListener('change', updateRent);
    occupancySelect?.addEventListener('change', updateRent);
    updateRent();
});
</script>

<script src="../public/js/education-fields.js?v=<?= filemtime(__DIR__ . '/../public/js/education-fields.js') ?>" defer></script>
<?php include __DIR__ . '/../partials/footer.php'; ?>
