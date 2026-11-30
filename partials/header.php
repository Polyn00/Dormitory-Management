
<?php
require_once __DIR__ . '/icons.php';

if (!isset($pageTitle)) {
    $pageTitle = 'Dormitory Management System';
}

if (!isset($pageSubtitle)) {
    $pageSubtitle = 'DormEase Management System';
}

if (!isset($activePage)) {
    $activePage = '';
}

if (!isset($menuItems)) {
    $menuItems = require __DIR__ . '/../settings/menu.php';
}
$navigationLabel = $navigationLabel ?? 'Administrator navigation';
$userBadgeLabel = $userBadgeLabel ?? 'ADMIN';
$isStudentPortal = $userBadgeLabel === 'STUDENT';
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
          href="/dormitorysystem/public/css/dashboard.css?v=<?= filemtime(__DIR__ . '/../public/css/dashboard.css') ?>">
</head>

<body>

<div class="app-container<?= $isStudentPortal ? ' student-app-container' : '' ?>">

    <header class="topbar<?= $isStudentPortal ? ' student-topbar' : '' ?>">
        <div class="topbar-brand-group">
            <button
                class="hamburger-btn"
                id="hamburgerBtn"
                type="button"
                aria-expanded="<?= $isStudentPortal ? 'true' : 'false' ?>"
                aria-label="<?= $isStudentPortal ? 'Close menu' : 'Open menu' ?>"
                aria-controls="slideMenu">
                <span></span>
                <span></span>
                <span></span>
            </button>

            <div class="topbar-brand">
                <strong>DormEase</strong>
                <span>Dormitory Management System</span>
            </div>

            <div class="admin-indicator" aria-label="<?= htmlspecialchars($userBadgeLabel, ENT_QUOTES, 'UTF-8') ?>">
                <span class="admin-icon">✓</span>
                <span class="admin-label"><?= htmlspecialchars($userBadgeLabel, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        </div>
    </header>

    <div class="workspace-shell<?= $isStudentPortal ? ' student-workspace-shell' : '' ?>">

    <!-- EXPANDABLE MENU -->
    <nav class="slide-menu<?= $isStudentPortal ? ' student-sidebar open' : '' ?>" id="slideMenu" aria-label="<?= htmlspecialchars($navigationLabel, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="<?= $isStudentPortal ? 'false' : 'true' ?>">

        <div class="menu-links">
            <?php foreach ($menuItems as $section => $items): ?>
                <div class="menu-section">
                    <h2 class="menu-section-title"><?= htmlspecialchars($section, ENT_QUOTES, 'UTF-8') ?></h2>
                    <div class="menu-section-items">
                        <?php foreach ($items as $key => $item): ?>
                            <?php
                            $isActive = $activePage === $key;
                            $className = 'menu-link' . ($isActive ? ' active' : '');
                            ?>
                            <?php if ($item['link'] !== null): ?>
                                <a
                                    class="<?= $className ?>"
                                    href="<?= htmlspecialchars($item['link'], ENT_QUOTES, 'UTF-8') ?>"
                                    <?= $isActive ? 'aria-current="page"' : '' ?>>
                                    <?= icon($item['icon']) ?>
                                    <span><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                </a>
                            <?php else: ?>
                                <span class="<?= $className ?> unavailable" aria-disabled="true" title="This section is not available yet">
                                    <?= icon($item['icon']) ?>
                                    <span><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                </span>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

    </nav>

    <main class="main-content<?= $isStudentPortal ? ' student-main-content' : '' ?>">
        <div class="page-heading">
            <h1><?= htmlspecialchars($pageTitle) ?></h1>
            <p><?= htmlspecialchars($pageSubtitle) ?></p>
        </div>
