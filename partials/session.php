<?php
if (session_status() === PHP_SESSION_NONE) session_start();

// Call this at the top of every protected page: require_login('admin');
function require_login(string $role): void {
    if (empty($_SESSION['user_id']) || $_SESSION['role'] !== $role) {
        header('Location: ../access/login.php');
        exit;
    }
}