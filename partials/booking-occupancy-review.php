<?php
$isCorrection = $panelAction === 'review';
$isReschedule = $panelAction === 'reschedule';
$isHistoricalReview = $panelAction === 'date-review';
$title = match ($panelAction) {
    'review' => 'Review Occupancy',
    'reschedule' => 'Reschedule Move-in',
    'date-review' => 'Review Historical Date',
    default => 'Confirm Actual Move-in',
};
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$money = static fn(?string $amount): string => $amount === null ? 'Not recorded' : '₱' . number_format((float) $amount, 2);
$occupancyLabel = static fn(?string $type): string => match ($type) {
    'Private Room' => 'Single Occupancy',
    'Shared Room' => 'Shared Occupancy',
    default => 'Not recorded',
};
$capacity = (int) $selectedBooking['room_capacity'];
$scheduled = $selectedBooking['check_in_date'] ?? $selectedBooking['booking_date'];
$earliest = $selectedBooking['earliest_actual_move_in'];
$lastStayDate = $selectedBooking['check_out_date'] === null ? '' : DormDate::shift($selectedBooking['check_out_date'], -1);
$latest = $lastStayDate === '' ? $currentDate : min($currentDate, $lastStayDate);
$actualDate = $readString($_POST, 'effective_date') ?: ($earliest <= $currentDate && $currentDate <= $latest ? $currentDate : '');
?>
<dialog class="record-dialog" data-open-on-load="true" aria-labelledby="occupancy-review-title">
    <section class="panel room-context-panel booking-dialog-panel">
        <div class="panel-head">
            <div><h2 id="occupancy-review-title"><?= $title ?> · Booking #<?= $bookingId ?></h2></div>
            <a class="room-button room-button-secondary" href="bookings.php?action=view&amp;id=<?= $bookingId ?>">Back to Booking</a>
        </div>
        <?php foreach ($errors as $error): ?>
            <p class="room-notice error" role="alert"><?= $escape($error) ?></p>
        <?php endforeach; ?>
        <dl class="room-details-grid booking-details-grid">
            <div><dt>Student</dt><dd><?= $escape($selectedBooking['student_name']) ?> · #<?= (int) $selectedBooking['student_id'] ?></dd></div>
            <div><dt>Contact</dt><dd><?= $escape($selectedBooking['contact_number'] ?? 'Not recorded') ?></dd></div>
            <div><dt>Currently assigned room</dt><dd><?= $escape($selectedBooking['assigned_room_number'] ?? 'Unassigned') ?></dd></div>
            <div><dt>Requested room</dt><dd><?= $escape($selectedBooking['room_number']) ?></dd></div>
            <div><dt>Capacity</dt><dd><?= $capacity ?> <?= $capacity === 1 ? 'bed space' : 'bed spaces' ?></dd></div>
            <div><dt>Scheduled move-in</dt><dd><?= $escape($scheduled) ?></dd></div>
            <div><dt><?= $isCorrection ? 'Original occupancy' : 'Agreed occupancy' ?></dt><dd><?= $occupancyLabel($selectedBooking['occupancy_type']) ?></dd></div>
            <div><dt><?= $isCorrection ? 'Original monthly agreement' : 'Monthly agreement' ?></dt><dd><?= $money($selectedBooking['student_monthly_rent']) ?> student rent · <?= $money($selectedBooking['room_monthly_rent']) ?> full room</dd></div>
        </dl>
        <form method="post" action="bookings.php" class="room-form">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="booking_id" value="<?= $bookingId ?>">
            <input type="hidden" name="action" value="<?= $escape($panelAction) ?>">
            <?php if ($isCorrection): ?>
                <input type="hidden" name="agreement_snapshot" value="<?= Booking::occupancyReviewFingerprint($selectedBooking) ?>">
                <div class="room-form-grid">
                    <label class="room-field"><span>Valid occupancy</span>
                        <select name="occupancy_type" id="booking-review-occupancy" required>
                            <?php foreach (Room::occupancyTypes($capacity) as $type): ?>
                                <?php $proposedRent = Room::calculateStudentRent($selectedBooking['monthly_rent'], $type); ?>
                                <option value="<?= $escape($type) ?>" data-rent="<?= $money($proposedRent) ?>"><?= $occupancyLabel($type) ?> · <?= $money($proposedRent) ?>/month</option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="room-field"><span>Proposed monthly agreement</span>
                        <output id="booking-review-rent" for="booking-review-occupancy"></output>
                        <small>Full room rate <?= $money($selectedBooking['monthly_rent']) ?></small>
                    </label>
                </div>
                <label class="room-field"><span>Reason for correction</span><textarea name="correction_reason" rows="3" minlength="10" maxlength="500" required><?= $escape($readString($_POST, 'correction_reason')) ?></textarea></label>
                <label class="student-room-conflict-confirm"><input type="checkbox" name="discussed" value="yes" required> I have discussed the revised occupancy and monthly rent with the student.</label>
                <p class="room-muted">The corrected booking remains a reservation until actual move-in is confirmed.</p>
            <?php elseif ($isReschedule): ?>
                <input type="hidden" name="previous_date" value="<?= $escape($selectedBooking['check_in_date'] ?? '') ?>">
                <label class="room-field"><span>New scheduled move-in date</span>
                    <input type="date" name="scheduled_date" min="<?= $escape($currentDate) ?>" max="<?= $escape($lastStayDate) ?>"
                        data-relative-min="0"
                        value="<?= $escape($readString($_POST, 'scheduled_date') ?: max($scheduled, $currentDate)) ?>" required>
                </label>
                <label class="room-field"><span>Reason for rescheduling</span>
                    <textarea name="reschedule_reason" rows="3" minlength="10" maxlength="500" required><?= $escape($readString($_POST, 'reschedule_reason')) ?></textarea>
                </label>
                <p class="room-muted">The original schedule is kept in booking history and the student receives a notification.</p>
            <?php elseif ($isHistoricalReview): ?>
                <p class="room-muted">Document a discrepancy for the booking record. Saving this review records the evidence and reviewer; scheduled dates, confirmed residency, and bills remain as recorded.</p>
                <label class="room-field"><span>Reported actual move-in date</span>
                    <input type="date" name="proposed_actual_date" max="<?= $escape($currentDate) ?>" data-relative-max="0"
                        value="<?= $escape($readString($_POST, 'proposed_actual_date')) ?>" required>
                </label>
                <label class="room-field"><span>Review notes and supporting evidence</span>
                    <textarea name="date_review_note" rows="3" minlength="10" maxlength="500" required><?= $escape($readString($_POST, 'date_review_note')) ?></textarea>
                </label>
                <a href="students.php?action=view&amp;id=<?= (int) $selectedBooking['student_id'] ?>">View student residency records</a>
            <?php else: ?>
                <input type="hidden" name="agreement_snapshot" value="<?= Booking::occupancyReviewFingerprint($selectedBooking) ?>">
                <label class="room-field"><span>Actual move-in or transfer date</span>
                    <input type="date" name="effective_date" min="<?= $escape($earliest) ?>" max="<?= $escape($latest) ?>" value="<?= $escape($actualDate) ?>"
                        data-relative-max="0" data-latest-stay-date="<?= $escape($lastStayDate) ?>"
                        data-scheduled-date="<?= $escape($scheduled) ?>" aria-describedby="actual-move-in-note actual-move-in-range" required>
                </label>
                <p id="actual-move-in-range" class="room-muted">
                    <?= $earliest <= $latest
                        ? 'Allowed dates: ' . $escape($earliest) . ' through ' . $escape($latest) . ' (Manila time). The booking date, recorded residency history, and expected move-out determine this range.'
                        : 'The booking and recorded residency history do not allow an actual move-in date.' ?>
                    <a href="bookings.php?action=date-review&amp;id=<?= $bookingId ?>">Review a historical discrepancy</a>.
                </p>
                <p id="actual-move-in-note" class="room-notice" aria-live="polite" <?= $actualDate === $scheduled && $earliest <= $latest ? 'hidden' : '' ?>>
                    <?= $earliest > $latest ? 'No actual move-in date fits the booking and residency history. Review the record before confirming.' : 'The actual move-in date differs from the scheduled date. Both dates will be kept.' ?>
                </p>
                <label class="student-room-conflict-confirm"><input type="checkbox" name="confirm_action" value="yes" required> I confirm the student has actually moved into the requested room. Any active stay in their prior room ends on this date.</label>
            <?php endif; ?>
            <div class="room-form-actions">
                <a class="room-button room-button-secondary" href="bookings.php?action=view&amp;id=<?= $bookingId ?>">Cancel</a>
                <button class="room-button room-button-primary" type="submit" <?= $panelAction === 'move-in' && $earliest > $latest ? 'disabled' : '' ?>><?= match ($panelAction) {
                    'review' => 'Save Correction', 'reschedule' => 'Save Schedule', 'date-review' => 'Record Review', default => 'Confirm Actual Move-in',
                } ?></button>
            </div>
        </form>
    </section>
</dialog>
<?php if ($isCorrection): ?>
<script>
    const occupancyReviewSelect = document.getElementById('booking-review-occupancy');
    const occupancyReviewRent = document.getElementById('booking-review-rent');
    const updateOccupancyReviewRent = () => {
        occupancyReviewRent.textContent = occupancyReviewSelect.selectedOptions[0].dataset.rent + ' student rent per month';
    };
    occupancyReviewSelect.addEventListener('change', updateOccupancyReviewRent);
    updateOccupancyReviewRent();
</script>
<?php endif; ?>
