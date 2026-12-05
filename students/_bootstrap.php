<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../partials/icons.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/payment.php';
require_once __DIR__ . '/../models/student.php';
require_once __DIR__ . '/../models/maintenance.php';
require_once __DIR__ . '/../models/booking.php';
require_login('student');

$connection = Database::connect();
$portalUserId = (int) $_SESSION['user_id'];
$portalStudent = Payment::getStudentForUser($connection, $portalUserId);
$portalIsActiveResident = $portalStudent !== null
    && Student::isActiveResidentForUser($connection, $portalUserId);
$portalCsrf = $_SESSION['student_portal_csrf'] ?? '';
if (!is_string($portalCsrf) || $portalCsrf === '') {
    $portalCsrf = bin2hex(random_bytes(32));
    $_SESSION['student_portal_csrf'] = $portalCsrf;
}
$portalFlash = $_SESSION['student_portal_flash'] ?? null;
unset($_SESSION['student_portal_flash']);
$portalMenu = [
    'STUDENT' => [
        'student-dashboard' => ['label' => 'Dashboard', 'icon' => 'students', 'link' => 'dashboard.php'],
        'student-profile' => ['label' => 'My Profile', 'icon' => 'accounts', 'link' => 'profile.php'],
        'student-room' => ['label' => 'My Room', 'icon' => 'rooms', 'link' => 'room.php'],
        'student-bookings' => ['label' => 'My Bookings', 'icon' => 'bookings', 'link' => 'bookings.php'],
        'student-payments' => ['label' => 'My Payments', 'icon' => 'payments', 'link' => 'payments.php'],
        'student-maintenance' => ['label' => 'Maintenance Requests', 'icon' => 'maintenance', 'link' => 'maintenance.php'],
    ],
    'SYSTEM' => [
        'student-settings' => ['label' => 'Settings', 'icon' => 'settings', 'link' => 'settings.php'],
        'logout' => ['label' => 'Logout', 'icon' => 'logout', 'link' => '../access/logout.php'],
    ],
];
$esc = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$money = static fn($value): string => $value === null ? 'Pending' : '₱' . number_format((float) $value, 2);
$dateLabel = static function ($value): string {
    if (!$value) return 'Not recorded';
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
    return $date ? $date->format('M j, Y') : 'Not recorded';
};
function render_student_header(
    string $title,
    string $subtitle,
    string $active,
    array $menu,
    bool $includeRoomExplorationStyles = false
): void
{
    $pageTitle = $title; $pageSubtitle = $subtitle; $activePage = $active;
    $menuItems = $menu; $navigationLabel = 'Student navigation'; $userBadgeLabel = 'STUDENT';
    $portalCsrf = is_string($_SESSION['student_portal_csrf'] ?? null)
        ? $_SESSION['student_portal_csrf']
        : '';
    include __DIR__ . '/../partials/header.php';
}
function render_student_footer(): void { include __DIR__ . '/../partials/student-footer.php'; }
