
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

$stats = [
    [
        'color' => 'sky',
        'icon' => 'rooms',
        'label' => 'Vacant beds',
        'value' => '0 / 0'
    ],
    [
        'color' => 'lime',
        'icon' => 'requests',
        'label' => 'Pending requests',
        'value' => '0'
    ],
    [
        'color' => 'lavender',
        'icon' => 'students',
        'label' => 'Total students',
        'value' => '0'
    ],
];

$roomStats = Room::getStats(Database::connect());
$stats[0]['value'] = $roomStats['vacant_beds'] . ' / ' . $roomStats['total_beds'];
$studentStats = Student::getStats(Database::connect());
$stats[2]['value'] = $studentStats['total_students'];
$bookingStats = Booking::getStats(Database::connect());
$stats[1]['value'] = $bookingStats['pending_requests'];
$paymentStats = Payment::getStats(Database::connect());
$totalCollected = (float) $paymentStats['total_collected'];
$paidCount = (int) $paymentStats['paid_payments'];
$unpaidCount = (int) $paymentStats['pending_payments'] + (int) $paymentStats['overdue_payments'];
$paidAngle = (int) $paymentStats['total_payments'] > 0
    ? ($paidCount / (int) $paymentStats['total_payments']) * 360
    : 0;
$collectionProgress = (float) $paymentStats['total_recorded_amount'] > 0
    ? ($totalCollected / (float) $paymentStats['total_recorded_amount']) * 252
    : 0;

$chartScale = [25, 20, 15, 10, 5, 0];
$chartMonths = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug'];

$recentStudents = [];

/* =========================================
   PAGE SETTINGS
========================================= */

$pageTitle  = 'Admin';
$pageSubtitle = 'Dashboard';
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
        <div class="cards">

            <?php foreach ($stats as $stat): ?>
                <div class="card <?= htmlspecialchars($stat['color']) ?>">

                    <div class="card-icon">
                        <?= icon($stat['icon']) ?>
                    </div>

                    <div class="card-info">
                        <p><?= htmlspecialchars($stat['label']) ?></p>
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
                <h2>Newly joined vs left</h2>
                <p>Student movement overview</p>
            </div>

            <div class="legend">
                <span>
                    <i class="dot joined"></i>
                    Newly joined
                </span>

                <span>
                    <i class="dot left"></i>
                    Left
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
                            <div class="chart-bar joined" style="height: 0%;"></div>
                            <div class="chart-bar left" style="height: 0%;"></div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="chart-x">
                    <?php foreach ($chartMonths as $month): ?>
                        <span><?= $month ?></span>
                    <?php endforeach; ?>
                </div>

            </div>
        </div>

        <p class="empty">No data yet</p>

    </section>

    <!-- PAYMENT STATUS -->
    <section class="panel area-payment">

        <div class="panel-head">
            <div>
                <h2>Payment status</h2>
                <p>Overview of student payments</p>
            </div>
        </div>

        <div class="donut-wrap">
            <div class="donut<?= (int) $paymentStats['total_payments'] === 0 ? ' empty' : '' ?>" style="--paid-angle: <?= number_format($paidAngle, 2, '.', '') ?>deg;">
                <b><?= (int) $paymentStats['total_payments'] === 0
                    ? 'No payments<br>yet'
                    : 'Paid ' . number_format($paidCount) . '<br>Unpaid ' . number_format($unpaidCount) ?></b>
            </div>
        </div>

        <div class="legend">
            <span>
                <i class="dot joined"></i>
                Paid (<?= number_format($paidCount) ?>)
            </span>

            <span>
                <i class="dot left"></i>
                Unpaid (<?= number_format($unpaidCount) ?>)
            </span>
        </div>

    </section>

    <!-- RECENT STUDENTS -->
    <section class="panel area-table">

        <div class="panel-head">
            <div>
                <h2>Recent students</h2>
                <p>Recently registered dormitory students</p>
            </div>
        </div>

        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Room no.</th>
                        <th>Date joined</th>
                        <th>Status</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (empty($recentStudents)): ?>

                        <tr>
                            <td colspan="4" class="empty">
                                No students yet. They will appear here once you register them.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($recentStudents as $student): ?>
                            <tr>
                                <td><?= htmlspecialchars($student['name']) ?></td>
                                <td><?= htmlspecialchars($student['room_no']) ?></td>
                                <td><?= htmlspecialchars($student['date_joined']) ?></td>
                                <td><?= htmlspecialchars($student['status']) ?></td>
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
            <svg viewBox="0 0 200 115" width="200" height="115">
                <path
                    d="M 20 100 A 80 80 0 0 1 180 100"
                    fill="none"
                    stroke="#334155"
                    stroke-width="15"
                    stroke-linecap="round"
                />

                <path
                    d="M 20 100 A 80 80 0 0 1 180 100"
                    fill="none"
                    stroke="#38bdf8"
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
            <span>
                <i class="dot joined"></i>
                Collected
            </span>

            <span>
                <i class="dot left"></i>
                Pending
            </span>
        </div>

    </section>

</div>

<?php include __DIR__ . '/../partials/footer.php'; ?>
</body>
</html>
