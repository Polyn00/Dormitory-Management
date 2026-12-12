<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'use_strict_mode' => true,
        'cookie_httponly' => true,
        'cookie_samesite' => ini_get('session.cookie_samesite') ?: 'Lax',
        'cookie_secure' => (bool) ini_get('session.cookie_secure')
            || (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off'),
    ]);
}

// Call this at the top of every protected page: require_login('admin');
function require_login(string $role, bool $allowTemporaryPassword = false): void {
    header('Cache-Control: no-store, private');

    if (empty($_SESSION['user_id']) || $_SESSION['role'] !== $role) {
        header('Location: ../access/login.php');
        exit;
    }

    require_once __DIR__ . '/../models/database.php';
    $connection = Database::connect();
    $statement = $connection->prepare(
        'SELECT role, is_active, password_hash, password_change_required FROM users WHERE user_id = :user_id'
    );
    $statement->execute(['user_id' => (int) $_SESSION['user_id']]);
    $account = $statement->fetch();
    if (!$account || $account['role'] !== $role || (int) $account['is_active'] !== 1
        || ($role === 'student' && !hash_equals(hash('sha256', $account['password_hash']), $_SESSION['student_password_fingerprint'] ?? ''))) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $cookie['path'], $cookie['domain'], $cookie['secure'], $cookie['httponly']);
        }
        session_destroy();
        header('Location: ../access/login.php');
        exit;
    }
    if ($role === 'student' && (int) $account['password_change_required'] === 1 && !$allowTemporaryPassword) {
        header('Location: ../access/change_temporary_password.php', true, 303);
        exit;
    }
}
