<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../models/payment.php';

$role = $_SESSION['role'] ?? '';
if (!in_array($role, ['admin', 'student'], true)) {
    http_response_code(404);
    exit;
}
require_login($role);
$connection = Database::connect();
$userId = (int) $_SESSION['user_id'];
$kind = $_GET['kind'] ?? '';
$image = null;

if ($kind === 'qr') {
    $statement = $connection->query(
        "SELECT qr_filename FROM payment_configuration
         WHERE configuration_id = 1 AND qr_filename IS NOT NULL
           AND gcash_account_name <> '' AND gcash_account_number <> ''"
    );
    $image = $statement->fetchColumn() ?: null;
} elseif ($kind === 'receipt') {
    $paymentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if ($paymentId > 0) {
        $student = $role === 'student' ? Payment::getStudentForUser($connection, $userId) : null;
        if ($role === 'admin' || $student !== null) {
            $sql = 'SELECT receipt.filename
                    FROM payment_receipts AS receipt
                    JOIN payments AS p ON p.payment_id = receipt.payment_id
                    WHERE p.payment_id = :payment_id';
            $params = ['payment_id' => $paymentId];
            if ($role === 'student') {
                $sql .= ' AND p.student_id = :student_id';
                $params['student_id'] = $student['student_id'];
            }
            $statement = $connection->prepare($sql);
            $statement->execute($params);
            $image = $statement->fetchColumn() ?: null;
        }
    }
}

PaymentImage::send($image);
