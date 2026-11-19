<?php
// Sidebar menu. To add a page: add one line here.
//   'link' => the page file inside warden/   (use null if the page is not built yet)
return [
    'dashboard' => ['label' => 'Dashboard', 'icon' => 'dashboard', 'link' => 'dashboard.php'],
    'students'  => ['label' => 'Students',  'icon' => 'students',  'link' => 'students.php'],
    'rooms'     => ['label' => 'Rooms',     'icon' => 'rooms',     'link' => null],
    'payments'  => ['label' => 'Payments',  'icon' => 'payments',  'link' => null],
    'visitors'  => ['label' => 'Visitors',  'icon' => 'visitors',  'link' => null],
    'accounts'  => ['label' => 'Accounts',  'icon' => 'accounts',  'link' => null],
];