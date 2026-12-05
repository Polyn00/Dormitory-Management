<?php
require_once __DIR__ . '/_bootstrap.php';

$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$page = $page === false ? 1 : max(1, $page);
$pageSize = 50;
$notifications = Student::getPortalNotifications($connection, $portalUserId, $pageSize, ($page - 1) * $pageSize);
$notificationCount = Student::getPortalNotificationCount($connection, $portalUserId);
$unreadCount = Student::getUnreadPortalNotificationCount($connection, $portalUserId);

render_student_header(
    'Notifications',
    'Review updates about your account, bookings, room, payments, and maintenance.',
    'student-dashboard',
    $portalMenu
);
?>
<div class="student-portal-content">
    <section class="panel student-notification-history-panel">
        <div class="student-notification-history-heading">
            <div>
                <h2>All Notifications</h2>
                <p data-notification-history-count><?= number_format($unreadCount) ?> unread</p>
            </div>
            <a class="room-button room-button-secondary" href="dashboard.php">Back to Dashboard</a>
        </div>
        <div class="student-notification-history-list" data-notification-history data-csrf-token="<?= $esc($portalCsrf) ?>">
            <?php if ($notifications === []): ?>
                <p class="student-notification-empty">No notifications yet.</p>
            <?php else: ?>
                <ul class="student-notification-list">
                    <?php foreach ($notifications as $notification): ?>
                        <li class="student-notification-item <?= $notification['read_at'] === null ? 'is-unread' : 'is-read' ?>">
                            <button class="student-notification-open" type="button" data-notification-open="<?= (int) $notification['notification_id'] ?>" aria-label="Open <?= $esc($notification['title']) ?>">
                                <span class="student-notification-icon" aria-hidden="true"><?= icon('bell', 18) ?></span>
                                <span class="student-notification-copy">
                                    <strong><?= $esc($notification['title']) ?></strong>
                                    <span class="student-notification-message"><?= $esc($notification['message']) ?></span>
                                    <time><?= $esc($notification['created_at']) ?></time>
                                </span>
                            </button>
                            <?php if ($notification['read_at'] === null): ?>
                                <button class="student-notification-read" type="button" data-notification-read="<?= (int) $notification['notification_id'] ?>">Mark as read</button>
                            <?php else: ?>
                                <span class="student-notification-read-state">Read</span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <nav class="student-notification-pagination" data-notification-pagination aria-label="Notification pages">
            <?php $pageCount = max(1, (int) ceil($notificationCount / $pageSize)); ?>
            <?php if ($page > 1): ?><a class="room-button room-button-secondary" href="?page=<?= $page - 1 ?>">Previous</a><?php endif; ?>
            <span>Page <?= $page ?> of <?= $pageCount ?></span>
            <?php if ($page < $pageCount): ?><a class="room-button room-button-secondary" href="?page=<?= $page + 1 ?>">Next</a><?php endif; ?>
        </nav>
    </section>
</div>
<?php render_student_footer(); ?>
