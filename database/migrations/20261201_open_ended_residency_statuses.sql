-- Extend residency status labels while retaining legacy enum values and rows.
-- NULL remains the existing Needs Review state. No student, booking, or payment
-- records are rewritten by this migration.
ALTER TABLE `students`
  MODIFY COLUMN `residency_status` ENUM(
    'Active', 'Pending', 'Inactive',
    'Pending Move-in', 'Active Resident', 'Moved Out'
  ) NULL DEFAULT NULL;

ALTER TABLE `student_residency_history`
  MODIFY COLUMN `old_status` ENUM(
    'Active', 'Pending', 'Inactive',
    'Pending Move-in', 'Active Resident', 'Moved Out'
  ) NULL DEFAULT NULL,
  MODIFY COLUMN `new_status` ENUM(
    'Active', 'Pending', 'Inactive',
    'Pending Move-in', 'Active Resident', 'Moved Out'
  ) NOT NULL;

-- Existing booking check-out dates are retained as historical data. Business
-- logic now treats only an explicit booking status or an administrator
-- confirmed Moved Out residency as ending occupancy.
