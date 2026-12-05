    </main>
</div>
</div>

<script src="/dormitorysystem/warden/dashboard.js?v=<?= filemtime(__DIR__ . '/../warden/dashboard.js') ?>"></script>
<?php if (!empty($isAdminPortal)): ?>
<script src="/dormitorysystem/students/notifications.js?v=<?= filemtime(__DIR__ . '/../students/notifications.js') ?>" defer></script>
<script src="/dormitorysystem/warden/review-tables.js?v=<?= filemtime(__DIR__ . '/../warden/review-tables.js') ?>" defer></script>
<?php endif; ?>

</body>
</html>
