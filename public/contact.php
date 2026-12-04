<?php
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/../models/database.php';

$settings = SystemSettings::getDormitorySettings(Database::connect());
$dormitoryName = trim((string) ($settings['dormitory_name'] ?? ''));
$contactPerson = trim((string) ($settings['contact_person'] ?? ''));
$phone = trim((string) ($settings['contact_number'] ?? ''));
$phoneHref = public_phone_href($phone);
$email = public_email_address($settings['email_address'] ?? '');
$address = trim((string) ($settings['address'] ?? ''));
$visitingHours = trim((string) ($settings['visiting_hours'] ?? ''));
$facebookUrl = public_facebook_url($settings);
$messengerUrl = public_messenger_url($settings);
$messageUrl = $messengerUrl !== '' ? $messengerUrl : $facebookUrl;
$hasContactDetails = public_has_contact($settings);
$hasDirectContact = $phoneHref !== '' || $email !== '' || $facebookUrl !== '' || $messengerUrl !== '';

$publicAssetPrefix = '../public/';
$publicPagePrefix = '';
$publicLoginHref = '../access/login.php';
$publicHomeHref = '../index.php';
$publicPageTitle = 'Contact Us | DormEase';
$activePublicPage = 'contact';
include __DIR__ . '/../partials/public-header.php';
?>
<main class="public-page contact-page">
    <section class="public-page-hero" aria-labelledby="contact-title">
        <span class="section-eyebrow">WE'RE HERE TO HELP</span>
        <h1 id="contact-title">Contact Us</h1>
        <p>Have questions about our rooms, rental rates, or availability? Feel free to contact us for more information or to arrange a dormitory visit.</p>
    </section>

    <?php if (!$hasContactDetails): ?>
        <p class="public-notice contact-unconfigured" role="status">Official dormitory contact information has not been configured yet.</p>
    <?php endif; ?>

    <section class="contact-information-grid" aria-label="Dormitory contact information">
        <article class="contact-information-card">
            <span class="service-icon" aria-hidden="true"><?= public_contact_icon('person') ?></span>
            <h2>Get in Touch</h2>
            <?php if ($dormitoryName !== ''): ?>
                <p class="contact-information-dormitory"><strong>Dormitory:</strong> <?= public_escape($dormitoryName) ?></p>
            <?php endif; ?>
            <dl class="contact-information-list">
                <?php if ($contactPerson !== ''): ?>
                    <div>
                        <dt><?= public_contact_icon('person') ?>Owner or contact person</dt>
                        <dd><?= public_escape($contactPerson) ?></dd>
                    </div>
                <?php endif; ?>
                <?php if ($phoneHref !== ''): ?>
                    <div>
                        <dt><?= public_contact_icon('phone') ?>Contact number</dt>
                        <dd><a href="tel:<?= public_escape($phoneHref) ?>"><?= public_escape($phone) ?></a></dd>
                    </div>
                <?php endif; ?>
                <?php if ($email !== ''): ?>
                    <div>
                        <dt><?= public_contact_icon('email') ?>Email address</dt>
                        <dd><a href="mailto:<?= public_escape($email) ?>"><?= public_escape($email) ?></a></dd>
                    </div>
                <?php endif; ?>
                <?php if ($facebookUrl !== ''): ?>
                    <div>
                        <dt><?= public_contact_icon('social') ?>Facebook</dt>
                        <dd><a href="<?= public_escape($facebookUrl) ?>" target="_blank" rel="noopener noreferrer">Visit our page</a></dd>
                    </div>
                <?php endif; ?>
                <?php if ($messengerUrl !== ''): ?>
                    <div>
                        <dt><?= public_contact_icon('messenger') ?>Messenger</dt>
                        <dd><a href="<?= public_escape($messengerUrl) ?>" target="_blank" rel="noopener noreferrer">Message us</a></dd>
                    </div>
                <?php endif; ?>
            </dl>
            <?php if (!$hasDirectContact && $contactPerson === ''): ?>
                <p class="contact-information-empty">Direct contact methods have not been configured yet.</p>
            <?php endif; ?>
            <?php if ($phoneHref !== '' || $email !== '' || $messageUrl !== ''): ?>
                <div class="contact-information-actions" aria-label="Contact actions">
                    <?php if ($phoneHref !== ''): ?>
                        <a class="button" href="tel:<?= public_escape($phoneHref) ?>">Call Us</a>
                    <?php endif; ?>
                    <?php if ($email !== ''): ?>
                        <a class="button" href="mailto:<?= public_escape($email) ?>">Email Us</a>
                    <?php endif; ?>
                    <?php if ($messageUrl !== ''): ?>
                        <a class="button" href="<?= public_escape($messageUrl) ?>" target="_blank" rel="noopener noreferrer">Message Us</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </article>

        <article class="contact-information-card">
            <span class="service-icon" aria-hidden="true"><?= public_contact_icon('address') ?></span>
            <h2>Visit Us</h2>
            <dl class="contact-information-list">
                <?php if ($address !== ''): ?>
                    <div>
                        <dt><?= public_contact_icon('address') ?>Dormitory address</dt>
                        <dd><?= public_escape($address) ?></dd>
                    </div>
                <?php endif; ?>
                <?php if ($visitingHours !== ''): ?>
                    <div>
                        <dt><?= public_contact_icon('hours') ?>Visiting hours</dt>
                        <dd><?= public_escape($visitingHours) ?></dd>
                    </div>
                <?php endif; ?>
            </dl>
            <?php if ($address === '' && $visitingHours === ''): ?>
                <p class="contact-information-empty">Visiting details have not been configured yet.</p>
            <?php endif; ?>
        </article>
    </section>
</main>
<?php include __DIR__ . '/../partials/public-footer.php'; ?>
