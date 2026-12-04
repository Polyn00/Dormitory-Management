<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Explore DormEase accommodation, booking, payments, and renter support.">
    <title><?= public_escape($publicPageTitle) ?></title>
    <link rel="stylesheet" href="<?= public_escape($publicAssetPrefix) ?>css/landing.css?v=<?= filemtime(__DIR__ . '/../public/css/landing.css') ?>">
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
            <a href="<?= public_escape($publicHomeHref) ?>"<?= $activePublicPage === 'home' ? ' aria-current="page"' : '' ?>>Home</a>
            <a href="<?= public_escape($publicPagePrefix) ?>rooms.php"<?= $activePublicPage === 'rooms' ? ' aria-current="page"' : '' ?>>Rooms</a>
            <a href="<?= public_escape($publicPagePrefix) ?>booking.php"<?= $activePublicPage === 'booking' ? ' aria-current="page"' : '' ?>>Bookings</a>
            <a href="<?= public_escape($publicPagePrefix) ?>payments.php"<?= $activePublicPage === 'payments' ? ' aria-current="page"' : '' ?>>Payments</a>
            <a href="<?= public_escape($publicPagePrefix) ?>maintenance.php"<?= $activePublicPage === 'maintenance' ? ' aria-current="page"' : '' ?>>Maintenance</a>
            <a href="<?= public_escape($publicPagePrefix) ?>contact.php"<?= $activePublicPage === 'contact' ? ' aria-current="page"' : '' ?>>Contact</a>
        </nav>
        <a class="button header-sign-in" href="<?= public_escape($publicLoginHref) ?>">Sign in</a>
    </header>
