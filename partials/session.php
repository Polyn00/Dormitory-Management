<?php
if (session_status() === PHP_SESSION_NONE) session_start();

// Call this at the top of every protected page: require_login('admin');
function require_login(string $role): void {
    header('Cache-Control: no-store, private');

    if (empty($_SESSION['user_id']) || $_SESSION['role'] !== $role) {
        header('Location: ../access/login.php');
        exit;
    }

    require_once __DIR__ . '/../models/database.php';
    $connection = Database::connect();
    $statement = $connection->prepare(
        'SELECT role, is_active FROM users WHERE user_id = :user_id'
    );
    $statement->execute(['user_id' => (int) $_SESSION['user_id']]);
    $account = $statement->fetch();
    if (!$account || $account['role'] !== $role || (int) $account['is_active'] !== 1) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $cookie['path'], $cookie['domain'], $cookie['secure'], $cookie['httponly']);
        }
        session_destroy();
        header('Location: ../access/login.php');
        exit;
    }
}
