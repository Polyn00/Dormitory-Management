<?php
if ($selectedRoom === null) {
    $rooms = Room::getRooms($connection);
    $photosByRoom = RoomPhoto::getForRooms($connection, array_column($rooms, 'room_id'));
} else {
    $selectedRoomPhotos = RoomPhoto::getForRoom($connection, (int) $selectedRoom['room_id']);
}
$requestButtonClass = $inStudentPortal ? 'room-button room-button-primary' : 'button';
?>
<?php if ($selectedRoom !== null): ?>
    <?php
    $roomStatus = (string) $selectedRoom['effective_status'];
    $canRequestRoom = $roomStatus === 'Available' && (int) $selectedRoom['available_beds'] > 0;
    $requestHref = '../access/login.php?room_id=' . (int) $selectedRoom['room_id'];
    $roomCapacity = (int) $selectedRoom['capacity'];
    $roomDescription = trim((string) ($selectedRoom['description'] ?? ''));
    $roomAmenities = array_values(array_filter(
        array_map('trim', preg_split('/\R/u', (string) ($selectedRoom['amenities'] ?? '')) ?: []),
        static fn(string $amenity): bool => $amenity !== ''
    ));
    $galleryPhotos = RoomPhoto::displayGallery($selectedRoom, $selectedRoomPhotos);
    ?>
    <section class="room-detail-layout" aria-label="Room details">
        <?php include __DIR__ . '/room-gallery.php'; ?>
        <div class="room-detail-content">
            <span class="availability-badge status-<?= public_escape(strtolower($roomStatus)) ?>"><?= public_escape($roomStatus) ?></span>
            <h2>Room <?= public_escape($selectedRoom['room_number']) ?></h2>
            <?php if ($roomDescription !== ''): ?><p class="room-detail-description"><?= nl2br(public_escape($roomDescription)) ?></p><?php endif; ?>
            <dl class="room-specs">
                <div><dt>Capacity</dt><dd><?= $roomCapacity ?> <?= $roomCapacity === 1 ? 'bed' : 'beds' ?></dd></div>
                <div><dt>Available beds</dt><dd><?= (int) $selectedRoom['available_beds'] ?> <?= (int) $selectedRoom['available_beds'] === 1 ? 'bed' : 'beds' ?></dd></div>
                <div><dt>Monthly room rate</dt><dd>₱<?= number_format((float) $selectedRoom['monthly_rent'], 2) ?></dd></div>
                <?php if ($roomCapacity === 1): ?>
                    <div><dt>Supported occupancy</dt><dd>Single Occupancy</dd></div>
                <?php else: ?>
                    <div><dt>Single Occupancy Rate</dt><dd>₱<?= number_format((float) $selectedRoom['monthly_rent'], 2) ?> / month</dd></div>
                    <div><dt>Shared Occupancy Rate</dt><dd>₱<?= number_format((float) Room::calculateStudentRent((string) $selectedRoom['monthly_rent'], 'Shared Room'), 2) ?> / person / month</dd></div>
                <?php endif; ?>
                <div><dt>Availability status</dt><dd><?= public_escape($roomStatus) ?></dd></div>
            </dl>
            <?php if ($roomAmenities !== []): ?>
                <section class="room-amenities" aria-labelledby="room-amenities-title">
                    <h3 id="room-amenities-title">Facilities &amp; Amenities</h3>
                    <ul><?php foreach ($roomAmenities as $amenity): ?><li><?= public_escape($amenity) ?></li><?php endforeach; ?></ul>
                </section>
            <?php endif; ?>
            <?php if ($canRequestRoom): ?>
                <?php if ($inStudentPortal && $bookingEligibilityMessage !== null): ?>
                    <p class="room-unavailable-note"><?= public_escape($bookingEligibilityMessage) ?></p>
                <?php elseif ($isSignedInStudent): ?>
                    <form class="booking-request-form" method="post" action="rooms.php?room=<?= (int) $selectedRoom['room_id'] ?>#request-booking" id="request-booking">
                        <h3>Request this room</h3>
                        <p class="form-note"><?= $roomCapacity === 1
                            ? 'This room accommodates one person at the full room rate.'
                            : 'Private occupancy reserves the entire room. Shared occupancy reserves one bed space.' ?></p>
                        <input type="hidden" name="csrf_token" value="<?= public_escape($csrfToken) ?>">
                        <input type="hidden" name="room_id" value="<?= (int) $selectedRoom['room_id'] ?>">
                        <label class="public-field">
                            <span>Occupancy type</span>
                            <select name="occupancy_type" required>
                                <option value="">Choose occupancy</option>
                                <option value="Private Room"<?= (int) $selectedRoom['available_beds'] < $roomCapacity ? ' disabled' : '' ?><?= ($_POST['occupancy_type'] ?? '') === 'Private Room' ? ' selected' : '' ?>>Single Occupancy — full room rate</option>
                                <?php if ($roomCapacity > 1): ?>
                                    <option value="Shared Room"<?= ($_POST['occupancy_type'] ?? '') === 'Shared Room' ? ' selected' : '' ?>>Shared Occupancy — half the room rate per person</option>
                                <?php endif; ?>
                            </select>
                        </label>
                        <div class="booking-date-fields">
                            <label class="public-field"><span>Move-in date</span><input type="date" name="check_in_date" data-relative-min="0" min="<?= public_escape($currentDate) ?>" value="<?= public_escape($checkIn ?? '') ?>" required></label>

                        </div>
                        <button class="<?= $requestButtonClass ?>" type="submit">Submit Booking Request</button>
                        <p class="form-note">Your request is pending until an administrator approves it.</p>
                    </form>
                <?php else: ?>
                    <a class="button room-request-button" href="<?= public_escape($requestHref) ?>">Sign in to Request Booking</a>
                <?php endif; ?>
            <?php else: ?>
                <p class="room-unavailable-note">This room is <?= $roomStatus === 'Maintenance' ? 'under maintenance' : public_escape(strtolower($roomStatus)) ?> and cannot be booked at this time.</p>
            <?php endif; ?>
            <a class="text-link" href="rooms.php">← Back to all rooms</a>
        </div>
    </section>
    <?php if (!$inStudentPortal) public_render_contact_section($settings); ?>
<?php else: ?>
    <section class="room-list" aria-label="Dormitory rooms">
        <?php if (!$rooms): ?>
            <p class="<?= $inStudentPortal ? 'room-notice' : 'public-notice' ?>">No rooms are currently listed. Please check back later or contact the dormitory.</p>
        <?php endif; ?>
        <?php foreach ($rooms as $room): ?>
            <?php
            $roomStatus = (string) $room['effective_status'];
            $canRequestRoom = $roomStatus === 'Available' && (int) $room['available_beds'] > 0;
            $roomCapacity = (int) $room['capacity'];
            $coverPhoto = RoomPhoto::displayGallery($room, $photosByRoom[(int) $room['room_id']] ?? [])[0];
            $roomDescription = trim((string) ($room['description'] ?? ''));
            ?>
            <article class="public-room-card">
                <a class="public-room-card-main" href="rooms.php?room=<?= (int) $room['room_id'] ?>" aria-label="View Room <?= public_escape($room['room_number']) ?>">
                    <div class="public-room-photo">
                        <img src="<?= public_escape($coverPhoto['src']) ?>" alt="<?= public_escape($coverPhoto['alt']) ?>" loading="lazy">
                        <span class="availability-badge status-<?= public_escape(strtolower($roomStatus)) ?>"><?= public_escape($roomStatus) ?></span>
                        <?php if ($coverPhoto['illustrative']): ?><span class="image-disclosure">Illustrative photo</span><?php endif; ?>
                    </div>
                    <div class="public-room-card-content">
                        <h2>Room <?= public_escape($room['room_number']) ?></h2>
                        <p><?= $roomCapacity ?> <?= $roomCapacity === 1 ? 'bed' : 'beds' ?> · <?= (int) $room['available_beds'] ?> <?= (int) $room['available_beds'] === 1 ? 'bed' : 'beds' ?> available</p>
                        <?php if ($roomDescription !== ''): ?><p class="room-list-description"><?= public_escape($roomDescription) ?></p><?php endif; ?>
                        <p class="room-list-rent">₱<?= number_format((float) $room['monthly_rent'], 2) ?> <span>/ room / month</span></p>
                        <p class="room-list-occupancy">Single Occupancy: ₱<?= number_format((float) $room['monthly_rent'], 2) ?> / month<?php if ($roomCapacity > 1): ?> · Shared Occupancy: ₱<?= number_format((float) Room::calculateStudentRent((string) $room['monthly_rent'], 'Shared Room'), 2) ?> / person / month<?php endif; ?></p>
                    </div>
                </a>
                <div class="public-room-card-actions">
                    <a class="text-link" href="rooms.php?room=<?= (int) $room['room_id'] ?>">View Room <span aria-hidden="true">→</span></a>
                    <?php if ($canRequestRoom && (!$inStudentPortal || $bookingEligibilityMessage === null)): ?>
                        <?php if ($isSignedInStudent): ?>
                            <a class="<?= $requestButtonClass ?>" href="rooms.php?room=<?= (int) $room['room_id'] ?>#request-booking">Request Booking</a>
                        <?php else: ?>
                            <a class="button" href="../access/login.php?room_id=<?= (int) $room['room_id'] ?>">Request Booking</a>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </section>
    <?php if (!$inStudentPortal) public_render_contact_section($settings); ?>
<?php endif; ?>
