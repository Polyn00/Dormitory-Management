-- Source: the pre-branch-switch dormitory_db.sql backup (Git stash 0f85d50).
-- Preserve the original ID and maintenance hold. Skip if either identifier is occupied.
INSERT INTO rooms (room_id, room_number, capacity, monthly_rent, status)
SELECT 9, '109', 1, 2000.00, 'Maintenance'
WHERE NOT EXISTS (
    SELECT 1 FROM rooms WHERE room_id = 9 OR room_number = '109'
);
