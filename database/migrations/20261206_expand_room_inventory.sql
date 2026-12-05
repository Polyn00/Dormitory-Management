-- Add the approved inventory. Use new IDs so historical ID gaps stay untouched.
-- An unresolved room-number assignment puts the new room on a maintenance hold.
START TRANSACTION;

INSERT INTO rooms (room_number, capacity, monthly_rent, status)
SELECT inventory.room_number, inventory.capacity, inventory.monthly_rent,
       CASE WHEN EXISTS (
           SELECT 1 FROM students AS s WHERE s.room_number = inventory.room_number
             AND (s.residency_status IS NULL OR s.residency_status IN ('Active', 'Active Resident', 'Pending', 'Pending Move-in'))
             AND (s.move_out_date IS NULL OR s.move_out_date > CURDATE())
       ) THEN 'Maintenance' ELSE 'Available' END
FROM (
    SELECT '104' AS room_number, 2 AS capacity, 2500.00 AS monthly_rent
    UNION ALL SELECT '105', 2, 2500.00
    UNION ALL SELECT '106', 2, 3000.00
    UNION ALL SELECT '107', 2, 3000.00
    UNION ALL SELECT '110', 1, 2000.00
) AS inventory
WHERE NOT EXISTS (SELECT 1 FROM rooms AS r WHERE r.room_number = inventory.room_number)
ORDER BY inventory.room_number;

COMMIT;
