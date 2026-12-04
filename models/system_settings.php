<?php
require_once __DIR__ . '/database.php';

class SystemSettings
{
    public static function getAdministrator(PDO $connection, int $userId): ?array
    {
        $statement = $connection->prepare(
            'SELECT user_id, full_name, username, email_address, role, is_active
             FROM users
             WHERE user_id = :user_id AND role = \'admin\' AND is_active = 1'
        );
        $statement->execute(['user_id' => $userId]);
        $administrator = $statement->fetch();

        return $administrator === false ? null : $administrator;
    }

    public static function updateAdministrator(
        PDO $connection,
        int $userId,
        string $fullName,
        string $username,
        ?string $emailAddress
    ): void {
        $connection->beginTransaction();

        try {
            $existing = $connection->prepare(
                'SELECT user_id
                 FROM users
                 WHERE user_id = :user_id AND role = \'admin\' AND is_active = 1
                 FOR UPDATE'
            );
            $existing->execute(['user_id' => $userId]);
            if ($existing->fetchColumn() === false) {
                throw new DomainException('The administrator account could not be found.');
            }

            $update = $connection->prepare(
                'UPDATE users
                 SET full_name = :full_name,
                     username = :username,
                     email_address = :email_address
                 WHERE user_id = :user_id AND role = \'admin\''
            );
            $update->execute([
                'full_name' => $fullName,
                'username' => $username,
                'email_address' => $emailAddress,
                'user_id' => $userId,
            ]);
            $connection->commit();
        } catch (PDOException | DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public static function changeAdministratorPassword(
        PDO $connection,
        int $userId,
        string $currentPassword,
        string $newPassword
    ): void {
        $connection->beginTransaction();

        try {
            $statement = $connection->prepare(
                'SELECT password_hash
                 FROM users
                 WHERE user_id = :user_id AND role = \'admin\' AND is_active = 1
                 FOR UPDATE'
            );
            $statement->execute(['user_id' => $userId]);
            $passwordHash = $statement->fetchColumn();

            if ($passwordHash === false || !password_verify($currentPassword, (string) $passwordHash)) {
                throw new DomainException('The current password is incorrect.');
            }

            $update = $connection->prepare(
                'UPDATE users
                 SET password_hash = :password_hash
                 WHERE user_id = :user_id AND role = \'admin\''
            );
            $update->execute([
                'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                'user_id' => $userId,
            ]);
            $connection->commit();
        } catch (PDOException | DomainException $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public static function getDormitorySettings(PDO $connection): array
    {
        $statement = $connection->query(
            'SELECT dormitory_name, contact_person, address, contact_number, email_address,
                    facebook_messenger_url, facebook_page_url, messenger_url, visiting_hours,
                    description, confirm_settings_save
             FROM dormitory_settings
             WHERE settings_id = 1'
        );
        $settings = $statement->fetch();

        return $settings === false
            ? [
                'dormitory_name' => '',
                'contact_person' => '',
                'address' => '',
                'contact_number' => '',
                'email_address' => '',
                'facebook_messenger_url' => '',
                'facebook_page_url' => '',
                'messenger_url' => '',
                'visiting_hours' => '',
                'description' => '',
                'confirm_settings_save' => 1,
            ]
            : $settings;
    }

    public static function saveDormitorySettings(PDO $connection, array $settings): void
    {
        $statement = $connection->prepare(
            'INSERT INTO dormitory_settings (
                settings_id, dormitory_name, contact_person, address, contact_number, email_address,
                facebook_messenger_url, facebook_page_url, messenger_url, visiting_hours, description
             ) VALUES (
                1, :dormitory_name, :contact_person, :address, :contact_number, :email_address,
                NULL, :facebook_page_url, :messenger_url, :visiting_hours, :description
             )
             ON DUPLICATE KEY UPDATE
                dormitory_name = VALUES(dormitory_name),
                contact_person = VALUES(contact_person),
                address = VALUES(address),
                contact_number = VALUES(contact_number),
                email_address = VALUES(email_address),
                facebook_messenger_url = NULL,
                facebook_page_url = VALUES(facebook_page_url),
                messenger_url = VALUES(messenger_url),
                visiting_hours = VALUES(visiting_hours),
                description = VALUES(description)'
        );
        $statement->execute([
            'dormitory_name' => $settings['dormitory_name'],
            'contact_person' => trim((string) $settings['contact_person']) === '' ? null : $settings['contact_person'],
            'address' => trim((string) $settings['address']) === '' ? null : $settings['address'],
            'contact_number' => $settings['contact_number'],
            'email_address' => $settings['email_address'],
            'facebook_page_url' => trim((string) $settings['facebook_page_url']) === '' ? null : $settings['facebook_page_url'],
            'messenger_url' => trim((string) $settings['messenger_url']) === '' ? null : $settings['messenger_url'],
            'visiting_hours' => $settings['visiting_hours'],
            'description' => $settings['description'],
        ]);
    }

    public static function savePreferences(PDO $connection, bool $confirmSettingsSave): void
    {
        $statement = $connection->prepare(
            'INSERT INTO dormitory_settings (
                settings_id, dormitory_name, address, confirm_settings_save
             ) VALUES (1, \'\', \'\', :confirm_settings_save)
             ON DUPLICATE KEY UPDATE
                confirm_settings_save = VALUES(confirm_settings_save)'
        );
        $statement->execute([
            'confirm_settings_save' => $confirmSettingsSave ? 1 : 0,
        ]);
    }
}
