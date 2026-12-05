<?php
// Old registration links lead to sign-in. Student accounts are issued by administrators.
$roomId = filter_var($_GET['room_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
header('Location: login.php' . ($roomId ? '?room_id=' . $roomId : ''), true, 303);
exit;
