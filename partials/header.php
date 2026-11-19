
<?php
if (!isset($pageTitle)) {
    $pageTitle = 'Dormitory Management System';
}

if (!isset($activePage)) {
    $activePage = '';
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title><?= htmlspecialchars($pageTitle) ?></title>

    <!-- DASHBOARD CSS -->
    <link rel="stylesheet"
          href="/dormitorysystem/public/css/dashboard.css">
</head>

<body>

<div class="app-container">

    <!-- MENU OVERLAY -->
    <div class="menu-overlay" id="menuOverlay"></div>

    <!-- SLIDING MENU -->
    <nav class="slide-menu" id="slideMenu">

        <div class="slide-menu-header">

            <h2>DormEase</h2>

            <button
                class="close-menu"
                id="closeMenu"
                type="button"
                aria-label="Close menu">

                &times;

            </button>

        </div>

        <div class="menu-links">

            <a href="/dormitorysystem/warden/dashboard.php">
                Dashboard
            </a>

            <a href="/dormitorysystem/warden/rooms/index.php">
                Rooms
            </a>

            <a href="/dormitorysystem/warden/payments/index.php">
                Payments
            </a>

            <a href="/dormitorysystem/warden/students/index.php">
                Students Records
            </a>

            <a href="/dormitorysystem/warden/bookings/index.php">
                Booking
            </a>

        </div>

    </nav>

    <!-- MAIN CONTENT -->
    <main class="main-content">

        <!-- TOPBAR -->
        <header class="topbar">

            <!-- HAMBURGER -->
            <button
                class="hamburger-btn"
                id="hamburgerBtn"
                type="button"
                aria-expanded="false"
                aria-label="Open menu">

                <span></span>
                <span></span>
                <span></span>

            </button>

            <!-- PAGE TITLE -->
            <div class="page-heading">

                <h1><?= htmlspecialchars($pageTitle) ?></h1>

                <p>DormEase Management System</p>

            </div>

            <!-- ADMIN INDICATOR -->
            <div class="admin-indicator">

                <div class="admin-heading">

                    <span class="admin-icon">✓</span>

                    <span>ADMINISTRATOR</span>

                </div>

                <span class="admin-subtitle">
                    DORMEASE MANAGEMENT
                </span>

            </div>

        </header>
