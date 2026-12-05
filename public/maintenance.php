<?php
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/../models/database.php';
$publicContactSettings = SystemSettings::getDormitorySettings(Database::connect());
$showPublicFooterContact = true;
$publicAssetPrefix = '../public/';
$publicPagePrefix = '';
$publicLoginHref = '../access/login.php';
$publicHomeHref = '../index.php';
$publicPageTitle = 'Maintenance & Support | DormEase';
$activePublicPage = 'maintenance';
include __DIR__ . '/../partials/public-header.php';
?>
<main class="public-page">
<section class="public-page-hero">
    <span class="section-eyebrow">HERE WHEN YOU NEED US</span>
    <h1>Maintenance &amp; Support</h1>
    <p>Keep your room safe and comfortable by letting the dormitory team know when something needs attention.</p>
</section>
<section class="public-content-grid public-content-grid-three" aria-label="Maintenance support">
    <article class="public-info-card">
        <span class="public-step">01</span>
        <h2>What can be reported?</h2>
        <p>Active renters can report issues such as electrical, plumbing, furniture, internet, or door and lock problems, and describe anything else that needs review.</p>
    </article>
    <article class="public-info-card">
        <span class="public-step">02</span>
        <h2>Submit a request</h2>
        <p>Sign in to the student portal and submit a request with an issue category, short title, and description. A verified room assignment is required to route a request.</p>
    </article>
    <article class="public-info-card">
        <span class="public-step">03</span>
        <h2>Track progress</h2>
        <p>Review your maintenance request list in the portal to follow its current status as the dormitory administrator and maintenance team process it.</p>
    </article>
</section>
<section class="public-action-band">
    <div>
        <h2>Already renting with us?</h2>
        <p>Sign in to submit a maintenance request and track your existing requests.</p>
    </div>
    <a class="button" href="../access/login.php">Sign in</a>
</section>
</main>
<?php include __DIR__ . '/../partials/public-footer.php'; ?>
