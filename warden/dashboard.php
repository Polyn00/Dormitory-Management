
<?php
require_once __DIR__ . '/../partials/session.php';
require_once __DIR__ . '/../partials/icons.php';
require_once __DIR__ . '/../models/database.php';
require_once __DIR__ . '/../models/room.php';
require_once __DIR__ . '/../models/booking.php';
require_once __DIR__ . '/../models/payment.php';
require_once __DIR__ . '/../models/student.php';

require_login('admin');

/* =========================================
   DASHBOARD DATA
========================================= */

$connection = Database::connect();
$roomStats = Room::getStats($connection);
$studentStats = Student::getStats($connection);
$bookingStats = Booking::getStats($connection);
$stats = [
    ['color' => 'sky', 'icon' => 'rooms', 'label' => 'Total Rooms', 'value' => $roomStats['total_rooms']],
    ['color' => 'mint', 'icon' => 'rooms', 'label' => 'Occupied Beds', 'value' => $roomStats['verified_occupied_beds'] . ' / ' . $roomStats['total_beds']],
    ['color' => 'lime', 'icon' => 'requests', 'label' => 'Pending Requests', 'value' => $bookingStats['pending_requests']],
    ['color' => 'lavender', 'icon' => 'students', 'label' => 'Student Accounts', 'value' => $studentStats['total_accounts']],
];
$paymentStats = Payment::getStats($connection);
$overdueRentBalances = count(array_filter(
    Payment::getMonthlySummaries($connection, Payment::currentBillingMonth($connection)),
    static fn(array $summary): bool => $summary['is_overdue']
));
$totalCollected = (float) $paymentStats['total_collected'];
$paidCount = (int) $paymentStats['paid_payments'];
$pendingCount = (int) $paymentStats['pending_payments'] + (int) $paymentStats['overdue_payments'];
$rejectedCount = (int) $paymentStats['rejected_payments'];
$totalPaymentCount = (int) $paymentStats['total_payments'];
$paidAngle = $totalPaymentCount > 0
    ? ($paidCount / $totalPaymentCount) * 360
    : 0;
$pendingAngle = $totalPaymentCount > 0
    ? ($pendingCount / $totalPaymentCount) * 360
    : 0;
$totalRecordedAmount = (float) $paymentStats['total_recorded_amount'];
$collectionProgress = $totalRecordedAmount > 0
    ? min(252, max(0, ($totalCollected / $totalRecordedAmount) * 252))
    : 0;

$chartStart = (string) $connection->query(
    "SELECT DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 7 MONTH), '%Y-%m-01')"
)->fetchColumn();
$chartStartDate = DateTimeImmutable::createFromFormat('!Y-m-d', $chartStart);
if (!$chartStartDate) {
    throw new UnexpectedValueException('The dashboard chart start date could not be calculated.');
}
$chartEndDate = $chartStartDate->modify('+8 months')->format('Y-m-d');
$movementQuery = $connection->prepare(<<<'SQL'
    SELECT DATE_FORMAT(event_date, '%Y-%m') AS month_key, movement, COUNT(*) AS total
    FROM (
        SELECT effective_date AS event_date,
            IF(new_status = 'Moved Out', 'left', 'joined') AS movement
        FROM student_residency_history
        WHERE (new_status = 'Moved Out' AND COALESCE(old_status, '') NOT IN ('Moved Out', 'Inactive'))
           OR (new_status IN ('Active', 'Active Resident') AND COALESCE(old_status, '') NOT IN ('Active', 'Active Resident'))
        UNION ALL
        SELECT s.move_in_date, 'joined' FROM students s
        WHERE s.residency_status IN ('Active', 'Active Resident', 'Moved Out', 'Inactive')
          AND NOT EXISTS (SELECT 1 FROM student_residency_history h
              WHERE h.student_id = s.student_id AND h.new_status IN ('Active', 'Active Resident'))
        UNION ALL
        SELECT s.move_out_date, 'left' FROM students s
        WHERE s.residency_status IN ('Moved Out', 'Inactive')
          AND NOT EXISTS (SELECT 1 FROM student_residency_history h
              WHERE h.student_id = s.student_id AND h.new_status = 'Moved Out')
    ) AS events
    WHERE event_date >= :start_date AND event_date < :end_date AND event_date <= CURDATE()
    GROUP BY month_key, movement
    SQL);
$movementQuery->execute(['start_date' => $chartStart, 'end_date' => $chartEndDate]);
$movementByMonth = [];
foreach ($movementQuery->fetchAll() as $movement) {
    $movementByMonth[$movement['month_key']][$movement['movement']] = (int) $movement['total'];
}
$chartMonths = [];
$chartMaximum = 0;
$chartMovementTotal = 0;
for ($monthOffset = 0; $monthOffset < 8; $monthOffset++) {
    $monthDate = $chartStartDate->modify('+' . $monthOffset . ' months');
    $monthKey = $monthDate->format('Y-m');
    $joined = (int) ($movementByMonth[$monthKey]['joined'] ?? 0);
    $left = (int) ($movementByMonth[$monthKey]['left'] ?? 0);
    $chartMonths[] = ['label' => $monthDate->format('M'), 'joined' => $joined, 'left' => $left];
    $chartMaximum = max($chartMaximum, $joined, $left);
    $chartMovementTotal += $joined + $left;
}
$chartScaleStep = max(1, (int) ceil($chartMaximum / 5));
$chartScale = array_map(static fn(int $tick): int => $tick * $chartScaleStep, [5, 4, 3, 2, 1, 0]);
$chartScaleMaximum = max(1, $chartScaleStep * 5);

$recentStudents = Student::getRecentAccounts($connection);

/* =========================================
   PAGE SETTINGS
========================================= */

$pageTitle  = 'Welcome back, Admin!';
$pageSubtitle = '';
$activePage = 'dashboard';
$extraCss   = 'dashboard.css';

include __DIR__ . '/../partials/header.php';
?>

    <!-- =====================================
     DASHBOARD CONTENT
====================================== -->

<div class="layout">

    <!-- STATISTICS CARDS -->
    <section class="area-cards">
        <div class="cards dashboard-summary-cards">

            <?php foreach ($stats as $stat): ?>
                <div class="card <?= htmlspecialchars($stat['color']) ?>">

                    <div class="card-icon">
                        <?= icon($stat['icon']) ?>
                    </div>

                    <div class="card-info">
                        <p<?= $stat['label'] === 'Pending Requests' ? ' title="Pending room booking requests"' : '' ?>><?= htmlspecialchars($stat['label']) ?></p>
                        <h2><?= htmlspecialchars($stat['value']) ?></h2>
                    </div>

                </div>
            <?php endforeach; ?>

        </div>
    </section>

    <!-- NEWLY JOINED VS LEFT -->
    <section class="panel area-chart">

        <div class="panel-head">
            <div>
                <h2>Resident move-ins and move-outs</h2>
                <p>Confirmed residency activity</p>
            </div>

            <div class="legend">
                <span>
                    <i class="dot joined"></i>
                    Moved in
                </span>

                <span>
                    <i class="dot left"></i>
                    Moved out
                </span>
            </div>
        </div>

        <div class="chart">

            <div class="chart-y">
                <?php foreach ($chartScale as $number): ?>
                    <span><?= $number ?></span>
                <?php endforeach; ?>
            </div>

            <div class="chart-plot">

                <div class="chart-bars">
                    <?php foreach ($chartMonths as $month): ?>
                        <div class="chart-group">
                            <div class="chart-bar joined" style="height: <?= number_format($month['joined'] / $chartScaleMaximum * 100, 2, '.', '') ?>%;" title="Move-ins: <?= number_format($month['joined']) ?>"></div>
                            <div class="chart-bar left" style="height: <?= number_format($month['left'] / $chartScaleMaximum * 100, 2, '.', '') ?>%;" title="Move-outs: <?= number_format($month['left']) ?>"></div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="chart-x">
                    <?php foreach ($chartMonths as $month): ?>
                        <span><?= htmlspecialchars($month['label'], ENT_QUOTES, 'UTF-8') ?></span>
                    <?php endforeach; ?>
                </div>

            </div>
        </div>

        <?php if ($chartMovementTotal === 0): ?><p class="empty">No move-ins or move-outs recorded in this period.</p><?php endif; ?>

    </section>

    <!-- PAYMENT STATUS -->
    <section class="panel area-payment">

        <div class="panel-head">
            <div>
                <h2>Payment status</h2>
                <p>Overdue rent balances this month: <?= number_format($overdueRentBalances) ?></p>
            </div>
        </div>

        <div class="donut-wrap">
            <div class="donut<?= $totalPaymentCount === 0 ? ' empty' : '' ?>" style="--paid-angle: <?= number_format($paidAngle, 2, '.', '') ?>deg; --pending-angle: <?= number_format($pendingAngle, 2, '.', '') ?>deg;">
                <b><?= $totalPaymentCount === 0
                    ? 'No payments<br>yet'
                    : 'Paid ' . number_format($paidCount) . '<br>Pending / overdue ' . number_format($pendingCount) . '<br>Rejected ' . number_format($rejectedCount) ?></b>
            </div>
        </div>

        <div class="legend">
            <span><i class="dot payment-paid"></i>Paid (<?= number_format($paidCount) ?>)</span>
            <span><i class="dot payment-pending"></i>Pending / overdue (<?= number_format($pendingCount) ?>)</span>
            <span><i class="dot payment-rejected"></i>Rejected (<?= number_format($rejectedCount) ?>)</span>
        </div>

    </section>

    <!-- RECENT STUDENTS -->
    <section class="panel area-table">

        <div class="panel-head">
            <div>
                <h2>Recent Student Accounts</h2>
                <p>Recently created student login accounts</p>
            </div>
        </div>

        <div class="table-container">
            <table class="recent-accounts-table">
                <thead>
                    <tr>
                        <th>Applicant</th>
                        <th>Room / Preference</th>
                        <th>Registered</th>
                        <th>Identity / Access</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (empty($recentStudents)): ?>

                        <tr>
                            <td colspan="4" class="empty">
                                No student accounts have been created yet.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($recentStudents as $student): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($student['name'], ENT_QUOTES, 'UTF-8') ?></strong><br><span class="room-muted">@<?= htmlspecialchars($student['username'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td><?= htmlspecialchars($student['room_label'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($student['date_joined'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= (int) $student['is_active'] === 1 ? htmlspecialchars($student['identity_status'], ENT_QUOTES, 'UTF-8') : 'Access disabled' ?></td>
                            </tr>
                        <?php endforeach; ?>

                    <?php endif; ?>

                </tbody>
            </table>
        </div>

    </section>

    <!-- REVENUE OVERVIEW -->
    <section class="panel area-revenue">

        <div class="panel-head">
            <div>
                <h2>Revenue overview</h2>
                <p>Payment collection summary</p>
            </div>
        </div>

        <div class="gauge">
            <svg viewBox="0 0 200 115" width="200" height="115" role="img" aria-label="Collected payments compared with all recorded payments">
                <path
                    d="M 20 100 A 80 80 0 0 1 180 100"
                    fill="none"
                    class="gauge-track"
                    stroke-width="15"
                    stroke-linecap="round"
                />

                <path
                    d="M 20 100 A 80 80 0 0 1 180 100"
                    fill="none"
                    class="gauge-progress"
                    stroke-width="15"
                    stroke-linecap="round"
                    stroke-dasharray="<?= number_format($collectionProgress, 2, '.', '') ?> 252"
                />
            </svg>
        </div>

        <div class="total">
            ₱<?= number_format($totalCollected, 2) ?>
        </div>

        <p class="total-label">Collected</p>

        <div class="legend">
            <span><i class="dot payment-paid"></i>Collected</span>
            <span><i class="dot payment-pending"></i>Not collected</span>
        </div>

    </section>

</div>

<?php include __DIR__ . '/../partials/footer.php'; ?>
</body>
</html>
