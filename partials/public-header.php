<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Explore DormEase accommodation, booking, payments, and renter support.">
    <title><?= public_escape($publicPageTitle) ?></title>
    <link rel="stylesheet" href="<?= public_escape($publicAssetPrefix) ?>css/landing.css?v=<?= filemtime(__DIR__ . '/../public/css/landing.css') ?>">
    <link rel="stylesheet" href="<?= public_escape($publicAssetPrefix) ?>css/date-fields.css?v=<?= filemtime(__DIR__ . '/../public/css/date-fields.css') ?>">
    <script defer src="<?= public_escape($publicAssetPrefix) ?>js/date-fields.js?v=<?= filemtime(__DIR__ . '/../public/js/date-fields.js') ?>"></script>
    <script defer src="<?= public_escape($publicAssetPrefix) ?>js/public-navigation.js?v=<?= filemtime(__DIR__ . '/../public/js/public-navigation.js') ?>"></script>
    <script defer src="<?= public_escape($publicAssetPrefix) ?>js/public-motion.js?v=<?= filemtime(__DIR__ . '/../public/js/public-motion.js') ?>"></script>
</head>
<body>
    <header class="site-header">
        <a class="brand" href="<?= public_escape($publicHomeHref) ?>" aria-label="DormEase home">
            <svg viewBox="0 0 48 48" aria-hidden="true">
                <path d="M6 22 24 7l18 15v18H6z" fill="none" stroke="currentColor" stroke-width="3" stroke-linejoin="round"/>
                <path d="M19 42V27h10v15" fill="none" stroke="currentColor" stroke-width="3"/>
            </svg>
            <span>DormEase</span>
        </a>
        <nav class="site-nav" aria-label="Main navigation">
            <a data-public-page="home" href="<?= public_escape($publicHomeHref) ?>"<?= $activePublicPage === 'home' ? ' aria-current="page"' : '' ?>>Home</a>
            <a data-public-page="rooms" href="<?= public_escape($publicPagePrefix) ?>rooms.php"<?= $activePublicPage === 'rooms' ? ' aria-current="page"' : '' ?>>Rooms</a>
            <a data-public-page="booking" href="<?= public_escape($publicPagePrefix) ?>booking.php"<?= $activePublicPage === 'booking' ? ' aria-current="page"' : '' ?>>Bookings</a>
            <a data-public-page="payments" href="<?= public_escape($publicPagePrefix) ?>payments.php"<?= $activePublicPage === 'payments' ? ' aria-current="page"' : '' ?>>Payments</a>
            <a data-public-page="maintenance" href="<?= public_escape($publicPagePrefix) ?>maintenance.php"<?= $activePublicPage === 'maintenance' ? ' aria-current="page"' : '' ?>>Maintenance</a>
            <a data-public-page="contact" href="<?= public_escape($publicPagePrefix) ?>contact.php"<?= $activePublicPage === 'contact' ? ' aria-current="page"' : '' ?>>Contact</a>
            <span class="site-nav-indicator" aria-hidden="true" hidden></span>
        </nav>
        <a class="button header-sign-in" href="<?= public_escape($publicLoginHref) ?>">Sign in</a>
    </header>
