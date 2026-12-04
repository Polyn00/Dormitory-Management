<?php
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/../models/database.php';
$publicContactSettings = SystemSettings::getDormitorySettings(Database::connect());
$showPublicFooterContact = true;
$publicAssetPrefix = '../public/';
$publicPagePrefix = '';
$publicLoginHref = '../access/login.php';
$publicHomeHref = '../index.php';
$publicPageTitle = 'Payment Options | DormEase';
$activePublicPage = 'payments';
include __DIR__ . '/../partials/public-header.php';
?>
<main class="public-page">
<section class="public-page-hero">
    <span class="section-eyebrow">SIMPLE, SECURE RENTAL PAYMENTS</span>
    <h1>Convenient Payments</h1>
    <p>Understand how monthly rent is billed and how renter payment submissions are reviewed.</p>
</section>
<section class="public-content-grid public-content-grid-three" aria-label="Payment information">
    <article class="public-info-card">
        <span class="public-step">01</span>
        <h2>Monthly rental billing</h2>
        <p>Monthly bills reflect the rental amount agreed for the renter's room and occupancy type. Private Room and Shared Room rates follow the existing rental agreement rules.</p>
    </article>
    <article class="public-info-card">
        <span class="public-step">02</span>
        <h2>Cash or GCash</h2>
        <p>Renters can submit a Cash payment or a GCash payment through the student portal. Ask the administrator for official GCash payment details; they are not published on this public page.</p>
    </article>
    <article class="public-info-card">
        <span class="public-step">03</span>
        <h2>Submit and verify</h2>
        <p>Sign in to submit your payment details. The administrator verifies submissions and updates the payment status. Never share private payment records or transaction references publicly.</p>
    </article>
</section>
<section class="public-action-band">
    <div>
        <h2>Payment records stay private</h2>
        <p>Personal balances, references, and payment history are available only in the authenticated student portal.</p>
    </div>
    <a class="button" href="../access/login.php">Sign in</a>
</section>
</main>
<?php include __DIR__ . '/../partials/public-footer.php'; ?>
