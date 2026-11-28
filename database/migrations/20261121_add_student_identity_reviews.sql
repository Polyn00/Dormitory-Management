-- Stores administrator review outcomes without changing student, booking, or payment records.
CREATE TABLE `student_identity_reviews` (
  `student_id_low` int(11) NOT NULL,
  `student_id_high` int(11) NOT NULL,
  `review_status` enum('Needs Further Review','Confirmed Same Person','Confirmed Different People') NOT NULL DEFAULT 'Needs Further Review',
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`student_id_low`, `student_id_high`),
  KEY `idx_student_identity_reviews_high` (`student_id_high`),
  KEY `idx_student_identity_reviews_reviewer` (`reviewed_by`),
  CONSTRAINT `chk_student_identity_reviews_pair` CHECK (`student_id_low` < `student_id_high`),
  CONSTRAINT `fk_student_identity_reviews_low` FOREIGN KEY (`student_id_low`) REFERENCES `students` (`student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_student_identity_reviews_high` FOREIGN KEY (`student_id_high`) REFERENCES `students` (`student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_student_identity_reviews_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `student_identity_reviews` (`student_id_low`, `student_id_high`, `review_status`)
SELECT candidate.student_id_low, candidate.student_id_high, 'Needs Further Review'
FROM (
  SELECT 3 AS student_id_low, 6 AS student_id_high
  UNION ALL SELECT 4, 7
  UNION ALL SELECT 5, 8
) AS candidate
INNER JOIN `students` AS low_student ON low_student.student_id = candidate.student_id_low
INNER JOIN `students` AS high_student ON high_student.student_id = candidate.student_id_high
WHERE low_student.student_name <=> high_student.student_name
  AND low_student.contact_number <=> high_student.contact_number
  AND low_student.room_number <=> high_student.room_number;
