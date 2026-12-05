<?php
require_once __DIR__ . '/models/database.php';
require_once __DIR__ . '/models/system_settings.php';
require_once __DIR__ . '/public/_helpers.php';

$connection = Database::connect();
$dormitorySettings = SystemSettings::getDormitorySettings($connection);
$hasPublicContact = public_has_contact($dormitorySettings);
$hasPublicContactMethod = public_has_contact_method($dormitorySettings);
$contactHref = public_contact_href($dormitorySettings, '#contact');
$publicAssetPrefix = 'public/';
$publicPagePrefix = 'public/';
$publicLoginHref = 'access/login.php';
$publicHomeHref = 'index.php';
$publicPageTitle = 'DormEase | Dormitory Accommodation';
$activePublicPage = 'home';
include __DIR__ . '/partials/public-header.php';
?>
    <main>
        <section class="hero" aria-labelledby="welcome-title">
            <div class="hero-content">
                <h1 id="welcome-title">A safe place to rest,<br> a better place to grow.</h1>
                <p>Students can check their room assignment, review their bookings, and track monthly payments. Administrators can manage rooms, review payments, and track maintenance.</p>
            </div>
        </section>

        <section class="services" aria-labelledby="services-title">
            <div class="services-intro">
                <span class="section-eyebrow">A BETTER DORMITORY EXPERIENCE</span>
                <h2 id="services-title">Our Services</h2>
                <p>Feel at home with the essentials for a comfortable, well-supported student stay.</p>
            </div>

            <div class="service-grid">
                <article class="service-card" aria-labelledby="rooms-title">
                    <a class="service-card-link" href="public/rooms.php">
                    <div class="service-image-wrap">
                        <img src="public/images/service-accommodation.jpg"
                            alt="Illustrative photo of a student dormitory room with a double-deck bed."
                            width="1200" height="675" loading="lazy">
                        <span class="image-disclosure">Illustrative photo</span>
                    </div>
                    <div class="service-card-content">
                        <span class="service-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M3 20V5m0 11h18v4M3 11h18v5M7 11V8h5a3 3 0 0 1 3 3"/>
                            </svg>
                        </span>
                        <h3 id="rooms-title">Rooms &amp; Accommodation</h3>
                        <p>Settle into comfortable student accommodation and keep track of your assigned room.</p>
                        <span class="service-card-action">Explore Rooms <span aria-hidden="true">→</span></span>
                    </div>
                    </a>
                </article>

                <article class="service-card" aria-labelledby="bookings-title">
                    <a class="service-card-link" href="public/booking.php">
                    <div class="service-image-wrap">
                        <img src="public/images/service-booking.jpg"
                            alt="Illustrative photo of a guest checking in at an accommodation desk."
                            width="1200" height="675" loading="lazy">
                        <span class="image-disclosure">Illustrative photo</span>
                    </div>
                    <div class="service-card-content">
                        <span class="service-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="3" y="5" width="18" height="16" rx="2"/>
                                <path d="M16 3v4M8 3v4M3 10h18m-13 5 2 2 4-4"/>
                            </svg>
                        </span>
                        <h3 id="bookings-title">Room Booking</h3>
                        <p>Send a room booking request and follow its status while it is reviewed by the dormitory team.</p>
                        <span class="service-card-action">How to Book <span aria-hidden="true">→</span></span>
                    </div>
                    </a>
                </article>

                <article class="service-card" aria-labelledby="payments-title">
                    <a class="service-card-link" href="public/payments.php">
                    <div class="service-image-wrap">
                        <img src="public/images/service-payments.jpg"
                            alt="Illustrative photo of a mobile phone being used for a contactless payment."
                            width="1200" height="675" loading="lazy">
                        <span class="image-disclosure">Illustrative photo</span>
                    </div>
                    <div class="service-card-content">
                        <span class="service-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="6" y="2" width="12" height="20" rx="2"/>
                                <path d="M10 18h4m-5-9h6m-5-3h4"/>
                            </svg>
                        </span>
                        <h3 id="payments-title">Convenient Payments</h3>
                        <p>Review monthly rental balances and payment history, then submit Cash or GCash payments for administrator verification.</p>
                        <span class="service-card-action">Payment Options <span aria-hidden="true">→</span></span>
                    </div>
                    </a>
                </article>

                <article class="service-card" aria-labelledby="maintenance-title">
                    <a class="service-card-link" href="public/maintenance.php">
                    <div class="service-image-wrap">
                        <img src="public/images/service-maintenance.jpg"
                            alt="Illustrative photo of a repair worker using a drill for a home maintenance task."
                            width="1200" height="675" loading="lazy">
                        <span class="image-disclosure">Illustrative photo</span>
                    </div>
                    <div class="service-card-content">
                        <span class="service-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m14.7 6.3 3 3M5 19l7.8-7.8m-1.4-1.4 3.2-3.2a4 4 0 0 0 5.3-5.3l-2.4 2.4-2.8-.7-.7-2.8L21.4.8a4 4 0 0 0-5.3 5.3l-3.2 3.2"/>
                                <path d="m4 20 2-2"/>
                            </svg>
                        </span>
                        <h3 id="maintenance-title">Maintenance &amp; Support</h3>
                        <p>Send a maintenance request for your room and follow its status as the team works to address it.</p>
                        <span class="service-card-action">Learn More <span aria-hidden="true">→</span></span>
                    </div>
                    </a>
                </article>
            </div>
        </section>

        <section class="services-cta" aria-labelledby="services-cta-title">
            <div class="services-cta-content">
                <span class="section-eyebrow">WE'RE HERE TO HELP</span>
                <h2 id="services-cta-title">Find Your Home Away From Home</h2>
                <p>Interested in exploring our dormitory or have any questions? Feel free to contact us for more information or to arrange a visit.</p>
                <?php if ($hasPublicContactMethod): ?>
                    <a class="button cta-button" href="<?= public_escape($contactHref) ?>">Contact Us</a>
                <?php endif; ?>
                <?php if ($hasPublicContact): ?>
                    <div id="contact"><?php public_render_contact_details($dormitorySettings); ?></div>
                <?php endif; ?>
            </div>
        </section>
    </main>
    <?php include __DIR__ . '/partials/public-footer.php'; ?>
</body>
</html>
