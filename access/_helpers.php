<?php
require_once __DIR__ . '/../models/room.php';

function auth_read_room_id(PDO $connection, $value): int
{
    if (!is_string($value) && !is_int($value)) {
        return 0;
    }

    $roomId = filter_var($value, FILTER_VALIDATE_INT);
    if ($roomId === false || $roomId < 1) {
        return 0;
    }

    return Room::find($connection, (int) $roomId) === null ? 0 : (int) $roomId;
}

function auth_room_query(int $roomId): string
{
    return $roomId > 0 ? '?room_id=' . $roomId : '';
}

function auth_room_return_url(PDO $connection, int $roomId): string
{
    if ($roomId < 1) {
        return '../students/dashboard.php';
    }

    $room = Room::find($connection, $roomId);
    if ($room === null) {
        return '../students/dashboard.php';
    }

    $url = '../students/rooms.php?room=' . $roomId;
    if ($room['effective_status'] === 'Available' && (int) $room['available_beds'] > 0) {
        $url .= '#request-booking';
    }

    return $url;
}

function auth_csrf_token(): string
{
    if (!isset($_SESSION['auth_csrf_token']) || !is_string($_SESSION['auth_csrf_token'])) {
        $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['auth_csrf_token'];
}

function auth_csrf_is_valid($submittedToken): bool
{
    return is_string($submittedToken)
        && isset($_SESSION['auth_csrf_token'])
        && is_string($_SESSION['auth_csrf_token'])
        && hash_equals($_SESSION['auth_csrf_token'], $submittedToken);
}
