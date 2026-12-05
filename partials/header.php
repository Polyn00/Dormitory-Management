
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
$isAdminPortal = !$isStudentPortal;
if ($isAdminPortal && (empty($_SESSION['admin_portal_csrf']) || !is_string($_SESSION['admin_portal_csrf']))) {
    $_SESSION['admin_portal_csrf'] = bin2hex(random_bytes(32));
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
          href="/dormitorysystem/public/css/dashboard.css?v=<?= filemtime(__DIR__ . '/../public/css/dashboard.css') ?>">
    <?php if (!empty($includeRoomExplorationStyles)): ?>
        <link rel="stylesheet"
              href="../public/css/room-exploration.css?v=<?= filemtime(__DIR__ . '/../public/css/room-exploration.css') ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="../public/css/date-fields.css?v=<?= filemtime(__DIR__ . '/../public/css/date-fields.css') ?>">
    <script defer src="../public/js/date-fields.js?v=<?= filemtime(__DIR__ . '/../public/js/date-fields.js') ?>"></script>
    <?php include __DIR__ . '/password-assets.php'; ?>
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
        <?php if ($isStudentPortal): ?>
            <div class="student-topbar-actions">
                <div class="student-notification-center" data-notification-center data-api-url="/dormitorysystem/students/notifications_api.php" data-csrf-token="<?= htmlspecialchars($portalCsrf ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <button class="student-notification-trigger" type="button" aria-label="Notifications" aria-expanded="false" aria-controls="student-notification-popover" data-notification-toggle>
                        <?= icon('bell', 20) ?>
                        <span class="student-notification-count" data-notification-count hidden></span>
                    </button>
                    <section class="student-notification-popover" id="student-notification-popover" aria-label="Notifications" hidden>
                        <header class="student-notification-popover-heading">
                            <h2>Notifications</h2>
                            <button class="student-notification-mark-all" type="button" data-notification-mark-all>Mark all as read</button>
                        </header>
                        <div class="student-notification-tabs" role="tablist" aria-label="Notification filter">
                            <button type="button" role="tab" aria-selected="true" aria-label="All" data-notification-filter="all">All</button>
                            <button type="button" role="tab" aria-selected="false" aria-label="Unread" data-notification-filter="unread">Unread</button>
                        </div>
                        <div class="student-notification-items" data-notification-items aria-live="polite">
                            <p class="student-notification-empty">Loading notifications…</p>
                        </div>
                        <a class="student-notification-history-link" href="/dormitorysystem/students/notifications.php">View All Notifications</a>
                    </section>
                </div>
            </div>
        <?php elseif ($isAdminPortal): ?>
            <div class="student-topbar-actions">
                <div class="student-notification-center" data-notification-center data-api-url="/dormitorysystem/warden/notifications_api.php" data-csrf-token="<?= htmlspecialchars($_SESSION['admin_portal_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                    <button class="student-notification-trigger" type="button" aria-label="Notifications" aria-expanded="false" aria-controls="admin-notification-popover" data-notification-toggle>
                        <?= icon('bell', 20) ?>
                        <span class="student-notification-count" data-notification-count hidden></span>
                    </button>
                    <section class="student-notification-popover" id="admin-notification-popover" aria-label="Notifications" hidden>
                        <header class="student-notification-popover-heading">
                            <h2>Notifications</h2>
                            <button class="student-notification-mark-all" type="button" data-notification-mark-all>Mark all as read</button>
                        </header>
                        <div class="student-notification-tabs" role="tablist" aria-label="Notification filter">
                            <button type="button" role="tab" aria-selected="true" aria-label="All" data-notification-filter="all">All</button>
                            <button type="button" role="tab" aria-selected="false" aria-label="Unread" data-notification-filter="unread">Unread</button>
                        </div>
                        <div class="student-notification-items" data-notification-items aria-live="polite">
                            <p class="student-notification-empty">Loading notifications…</p>
                        </div>
                    </section>
                </div>
            </div>
        <?php endif; ?>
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
        <div class="page-heading<?= isset($renderPageHeadingAction) ? ' page-heading-with-action' : '' ?>">
            <h1><?= htmlspecialchars($pageTitle) ?></h1>
            <?php if (trim((string) $pageSubtitle) !== ''): ?>
                <p><?= htmlspecialchars($pageSubtitle) ?></p>
            <?php endif; ?>
            <?php if (isset($renderPageHeadingAction)): ?>
                <div class="page-heading-action"><?php $renderPageHeadingAction(); ?></div>
            <?php endif; ?>
        </div>
