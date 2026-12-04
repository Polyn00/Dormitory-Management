<?php
require_once __DIR__ . '/system_settings.php';

class RegistrationEmail
{
    public static function sendSubmission(string $emailAddress, string $fullName, int $roomId = 0): bool
    {
        $loginUrl = self::applicationUrl('access/login.php', $roomId);
        if ($loginUrl === null) {
            return self::configurationFailure();
        }

        return self::deliver(
            $emailAddress,
            'DormEase registration submitted',
            "Hello {$fullName},\n\n"
                . "Your DormEase registration was submitted successfully. Your account is active and identity verification is pending.\n"
                . "A dormitory administrator will review your identity before approving any booking. Registration does not reserve, assign, or guarantee a room.\n\n"
                . "Sign in: {$loginUrl}\n"
        );
    }

    public static function sendApproval(string $emailAddress, string $fullName, int $roomId, bool $accountActive = true): bool
    {
        $loginUrl = self::applicationUrl('access/login.php', $roomId);
        if ($loginUrl === null) {
            return self::configurationFailure();
        }

        return self::deliver(
            $emailAddress,
            'Your DormEase identity verification is approved',
            "Hello {$fullName},\n\n"
                . "Your DormEase identity verification has been approved.\n"
                . ($accountActive
                    ? "You can sign in using this link:\n{$loginUrl}\n\n"
                    : "Your account access remains disabled. Contact the dormitory administrator if you believe it should be enabled. Sign-in link: {$loginUrl}\n\n")
                . "Identity verification does not reserve or assign a room. Any booking request remains subject to availability and administrator review.\n"
        );
    }

    public static function sendRejection(PDO $connection, string $emailAddress, string $fullName, string $reason): bool
    {
        $loginUrl = self::applicationUrl('access/login.php');
        $contactUrl = self::applicationUrl('public/contact.php');
        if ($loginUrl === null || $contactUrl === null) {
            return self::configurationFailure();
        }

        $settings = [];
        try {
            $settings = SystemSettings::getDormitorySettings($connection);
        } catch (PDOException $exception) {
            error_log('DormEase rejection email could not load dormitory contact settings.');
        }
        $contactLines = [];
        foreach ([
            'Contact person' => $settings['contact_person'] ?? '',
            'Phone' => $settings['contact_number'] ?? '',
            'Email' => $settings['email_address'] ?? '',
            'Address' => $settings['address'] ?? '',
        ] as $label => $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                $contactLines[] = $label . ': ' . $value;
            }
        }
        if ($contactLines === []) {
            $contactLines[] = 'Dormitory contact information: ' . $contactUrl;
        }

        return self::deliver(
            $emailAddress,
            'Update about your DormEase registration',
            "Hello {$fullName},\n\n"
                . "Your DormEase identity verification was rejected. Your account access remains separate from this identity decision.\n"
                . "Reason: {$reason}\n\n"
                . "If you have questions, contact the dormitory:\n"
                . implode("\n", $contactLines) . "\n"
                . "Sign in: {$loginUrl}\n"
        );
    }

    private static function applicationUrl(string $path, int $roomId = 0): ?string
    {
        $baseUrl = trim((string) getenv('DORMEASE_APP_URL'));
        $parts = parse_url($baseUrl);
        if ($baseUrl === '' || filter_var($baseUrl, FILTER_VALIDATE_URL) === false
            || !is_array($parts)
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || trim((string) ($parts['host'] ?? '')) === ''
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        $url = rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
        if ($roomId > 0) {
            $url .= '?room_id=' . $roomId;
        }
        return $url;
    }

    private static function deliver(string $emailAddress, string $subject, string $body): bool
    {
        $sender = trim((string) getenv('DORMEASE_EMAIL_FROM'));
        if (!filter_var($emailAddress, FILTER_VALIDATE_EMAIL)
            || !filter_var($sender, FILTER_VALIDATE_EMAIL)
            || !function_exists('mail')) {
            return self::configurationFailure();
        }

        $headers = "From: {$sender}\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n";
        $deliveryWarning = false;
        set_error_handler(static function (int $severity) use (&$deliveryWarning): bool {
            if ($severity === E_WARNING) {
                $deliveryWarning = true;
                return true;
            }
            return false;
        }, E_WARNING);
        try {
            $sent = mail($emailAddress, $subject, $body, $headers);
        } finally {
            restore_error_handler();
        }

        if (!$sent || $deliveryWarning) {
            error_log('DormEase email notification could not be delivered by PHP mail().');
            return false;
        }
        return true;
    }

    private static function configurationFailure(): bool
    {
        error_log('DormEase email notification was not sent; configure DORMEASE_APP_URL, DORMEASE_EMAIL_FROM, and PHP mail transport.');
        return false;
    }
}
