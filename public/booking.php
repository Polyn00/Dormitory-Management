<?php
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/../models/database.php';
$publicContactSettings = SystemSettings::getDormitorySettings(Database::connect());
$showPublicFooterContact = true;
$publicAssetPrefix = '../public/';
$publicPagePrefix = '';
$publicLoginHref = '../access/login.php';
$publicHomeHref = '../index.php';
$publicPageTitle = 'Room Booking | DormEase';
$activePublicPage = 'booking';
include __DIR__ . '/../partials/public-header.php';
?>
<main class="public-page">
<section class="public-page-hero">
    <span class="section-eyebrow">YOUR STAY, STEP BY STEP</span>
    <h1>Room Booking</h1>
    <p>Learn how to request a room, what happens during review, and how to prepare for move-in.</p>
</section>
<section class="public-content-grid" aria-label="Booking process">
    <article class="public-info-card">
        <span class="public-step">01</span>
        <h2>Explore rooms</h2>
        <p>Review current room availability, bed capacity, monthly rental rates, and the available occupancy options.</p>
    </article>
    <article class="public-info-card">
        <span class="public-step">02</span>
        <h2>Submit a request</h2>
        <p>Select a room, Private Room or Shared Room occupancy, and your intended move-in date. <a href="../access/signup.php">Create a student account</a> or sign in. An administrator must verify your identity before you can submit a booking request.</p>
    </article>
    <article class="public-info-card">
        <span class="public-step">03</span>
        <h2>Administrator review</h2>
        <p>Your request is recorded as pending until an administrator reviews it. A request does not confirm a room or move-in date; the administrator checks availability and rental terms before approval.</p>
    </article>
    <article class="public-info-card">
        <span class="public-step">04</span>
        <h2>Prepare for move-in</h2>
        <p>After approval, coordinate your arrival and move-in details with the dormitory administrator. Your confirmed room assignment and rental agreement are available in your student portal.</p>
    </article>
</section>
<section class="public-action-band">
    <div>
        <h2>Ready to look around?</h2>
        <p>Choose from rooms that are currently available.</p>
    </div>
    <a class="button" href="rooms.php">Browse Available Rooms <span aria-hidden="true">→</span></a>
</section>
</main>
<?php include __DIR__ . '/../partials/public-footer.php'; ?>
