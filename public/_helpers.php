<?php
require_once __DIR__ . '/../models/system_settings.php';

function public_escape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function public_has_contact(array $settings): bool
{
    return public_has_contact_method($settings)
        || trim((string) ($settings['contact_person'] ?? '')) !== ''
        || trim((string) ($settings['address'] ?? '')) !== ''
        || trim((string) ($settings['visiting_hours'] ?? '')) !== '';
}

function public_has_contact_method(array $settings): bool
{
    return public_phone_href($settings['contact_number'] ?? '') !== ''
        || public_email_address($settings['email_address'] ?? '') !== ''
        || public_facebook_url($settings) !== ''
        || public_messenger_url($settings) !== '';
}

function public_phone_href($value): string
{
    $formattedPhone = trim((string) $value);
    if (preg_match('/\A\+?[0-9().\-\s]+\z/uD', $formattedPhone) !== 1) {
        return '';
    }

    $digits = preg_replace('/\D/', '', $formattedPhone);
    if (!is_string($digits) || $digits === '') {
        return '';
    }

    return strpos($formattedPhone, '+') === 0 ? '+' . $digits : $digits;
}

function public_email_address($value): string
{
    $email = trim((string) $value);
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '';
}

function public_safe_social_url($value): string
{
    $url = trim((string) $value);
    if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return '';
    }

    $parts = parse_url($url);
    if (!is_array($parts)
        || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['port'])
        || !in_array(strtolower((string) ($parts['host'] ?? '')), [
            'facebook.com',
            'www.facebook.com',
            'm.me',
            'messenger.com',
            'www.messenger.com',
        ], true)) {
        return '';
    }

    return $url;
}

function public_facebook_url(array $settings): string
{
    $url = trim((string) ($settings['facebook_page_url'] ?? ''));
    if ($url === '') {
        $legacy = trim((string) ($settings['facebook_messenger_url'] ?? ''));
        $legacyHost = strtolower((string) (parse_url($legacy, PHP_URL_HOST) ?: ''));
        if (in_array($legacyHost, ['facebook.com', 'www.facebook.com'], true)) {
            $url = $legacy;
        }
    }

    $url = public_safe_social_url($url);
    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
    return in_array($host, ['facebook.com', 'www.facebook.com'], true) ? $url : '';
}

function public_messenger_url(array $settings): string
{
    $url = trim((string) ($settings['messenger_url'] ?? ''));
    if ($url === '') {
        $legacy = trim((string) ($settings['facebook_messenger_url'] ?? ''));
        $legacyHost = strtolower((string) (parse_url($legacy, PHP_URL_HOST) ?: ''));
        if (in_array($legacyHost, ['m.me', 'messenger.com', 'www.messenger.com'], true)) {
            $url = $legacy;
        }
    }

    return public_safe_social_url($url);
}

function public_contact_href(array $settings, string $fallback): string
{
    $email = public_email_address($settings['email_address'] ?? '');
    if ($email !== '') {
        return 'mailto:' . $email;
    }

    $phone = public_phone_href($settings['contact_number'] ?? '');
    if ($phone !== '') {
        return 'tel:' . $phone;
    }

    $socialUrl = public_messenger_url($settings) ?: public_facebook_url($settings);
    if ($socialUrl !== '') {
        return $socialUrl;
    }

    return $fallback;
}

function public_message_href(array $settings): string
{
    $messengerUrl = public_messenger_url($settings);
    if ($messengerUrl !== '') {
        return $messengerUrl;
    }

    $email = public_email_address($settings['email_address'] ?? '');
    return $email !== '' ? 'mailto:' . $email : public_facebook_url($settings);
}

function public_contact_icon(string $type): string
{
    $paths = [
        'phone' => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2A19.8 19.8 0 0 1 11.2 19a19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 2 .7 2.9a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.2-1.3a2 2 0 0 1 2.1-.5c.9.3 1.9.6 2.9.7a2 2 0 0 1 1.8 2.1z"/>',
        'email' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'social' => '<circle cx="12" cy="12" r="10"/><path d="M15.5 8H14a2 2 0 0 0-2 2v2h3l-.5 3H12v5"/>',
        'messenger' => '<path d="M12 3a9 9 0 0 0-7.6 13.8L4 21l4.4-1.6A9 9 0 1 0 12 3z"/><path d="m7.5 14 3-3 2 1.5 4-3-3 4-2-1.5z"/>',
        'person' => '<circle cx="12" cy="8" r="4"/><path d="M5 21a7 7 0 0 1 14 0"/>',
        'address' => '<path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0z"/><circle cx="12" cy="10" r="2.5"/>',
        'hours' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'zoom' => '<circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/>',
    ];

    return '<svg class="public-contact-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
        . 'stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($paths[$type] ?? '') . '</svg>';
}

function public_render_contact_details(array $settings): void
{
    $dormitoryName = trim((string) ($settings['dormitory_name'] ?? ''));
    $contactPerson = trim((string) ($settings['contact_person'] ?? ''));
    $phone = trim((string) ($settings['contact_number'] ?? ''));
    $phoneHref = public_phone_href($phone);
    $email = public_email_address($settings['email_address'] ?? '');
    $address = trim((string) ($settings['address'] ?? ''));
    $facebookUrl = public_facebook_url($settings);
    $messengerUrl = public_messenger_url($settings);
    $visitingHours = trim((string) ($settings['visiting_hours'] ?? ''));
    $messageHref = public_message_href($settings);
    ?>
    <div class="public-contact-details" id="contact-details">
        <?php if ($dormitoryName !== ''): ?>
            <p><strong>Dormitory:</strong> <?= public_escape($dormitoryName) ?></p>
        <?php endif; ?>
        <?php if ($contactPerson !== ''): ?>
            <p><?= public_contact_icon('person') ?><strong>Contact person:</strong> <?= public_escape($contactPerson) ?></p>
        <?php endif; ?>
        <?php if ($phoneHref !== ''): ?>
            <p><?= public_contact_icon('phone') ?><strong>Contact number:</strong>
                <a href="tel:<?= public_escape($phoneHref) ?>"><?= public_escape($phone) ?></a>
            </p>
        <?php endif; ?>
        <?php if ($email !== ''): ?>
            <p><?= public_contact_icon('email') ?><strong>Email:</strong> <a href="mailto:<?= public_escape($email) ?>"><?= public_escape($email) ?></a></p>
        <?php endif; ?>
        <?php if ($facebookUrl !== ''): ?>
            <p><?= public_contact_icon('social') ?><strong>Facebook:</strong> <a href="<?= public_escape($facebookUrl) ?>" target="_blank" rel="noopener noreferrer">Visit our page</a></p>
        <?php endif; ?>
        <?php if ($messengerUrl !== ''): ?>
            <p><?= public_contact_icon('messenger') ?><strong>Messenger:</strong> <a href="<?= public_escape($messengerUrl) ?>" target="_blank" rel="noopener noreferrer">Message us</a></p>
        <?php endif; ?>
        <?php if ($address !== ''): ?>
            <p><?= public_contact_icon('address') ?><strong>Address:</strong> <?= public_escape($address) ?></p>
        <?php endif; ?>
        <?php if ($visitingHours !== ''): ?>
            <p><?= public_contact_icon('hours') ?><strong>Visiting hours:</strong> <?= public_escape($visitingHours) ?></p>
        <?php endif; ?>
    </div>
    <?php if ($phoneHref !== '' || $messageHref !== ''): ?>
        <div class="public-contact-actions">
            <?php if ($phoneHref !== ''): ?><a class="button" href="tel:<?= public_escape($phoneHref) ?>">Call Us</a><?php endif; ?>
            <?php if ($messageHref !== ''): ?>
                <a class="button" href="<?= public_escape($messageHref) ?>"<?= strpos($messageHref, 'https://') === 0 ? ' target="_blank" rel="noopener noreferrer"' : '' ?>>Message Us</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php
}

function public_render_contact_section(array $settings): void
{
    $dormitoryName = trim((string) ($settings['dormitory_name'] ?? ''));
    $hasContactDetails = public_has_contact($settings);
    ?>
    <section class="public-contact-panel" aria-labelledby="public-contact-title">
        <h2 id="public-contact-title">Interested in Visiting Our Dormitory?</h2>
        <p>Have questions about our rooms or want to see the accommodation in person? Feel free to contact us for more information or to arrange a visit.</p>
    <?php if ($hasContactDetails || $dormitoryName !== ''): ?>
            <?php public_render_contact_details($settings); ?>
    <?php endif; ?>
    <?php if (!$hasContactDetails): ?>
        <p class="contact-information-empty">Official dormitory contact information has not been configured yet.</p>
        <?php endif; ?>
    </section>
    <?php
}
