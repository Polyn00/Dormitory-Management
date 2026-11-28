<?php
// Links are relative to warden/. Use null for sections without an existing page.
return [
    'ADMIN' => [
        'dashboard' => ['label' => 'Dashboard', 'icon' => 'dashboard', 'link' => 'dashboard.php'],
    ],
    'MANAGE' => [
        'rooms'       => ['label' => 'Room Management', 'icon' => 'rooms', 'link' => 'rooms.php'],
        'students'    => ['label' => 'Student Records', 'icon' => 'students', 'link' => 'students.php'],
        'bookings'    => ['label' => 'Booking Management', 'icon' => 'bookings', 'link' => 'bookings.php'],
        'payments'    => ['label' => 'Payment Management', 'icon' => 'payments', 'link' => 'payments.php'],
        'maintenance' => ['label' => 'Maintenance Requests', 'icon' => 'maintenance', 'link' => 'maintenance.php'],
    ],
    'SYSTEM' => [
        'settings' => ['label' => 'Settings', 'icon' => 'settings', 'link' => 'settings.php'],
        'logout'   => ['label' => 'Logout', 'icon' => 'logout', 'link' => '../access/logout.php'],
    ],
];