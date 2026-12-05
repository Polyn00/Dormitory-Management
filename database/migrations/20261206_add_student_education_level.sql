-- Preserve unclassified and unsupported values for review.
ALTER TABLE students
    ADD COLUMN IF NOT EXISTS education_level ENUM('Senior High School', 'College') NULL DEFAULT NULL AFTER home_address;

UPDATE students
SET education_level = 'College',
    year_level = CASE LOWER(TRIM(year_level))
        WHEN '1' THEN '1st Year' WHEN '1st year' THEN '1st Year'
        WHEN '2' THEN '2nd Year' WHEN '2nd year' THEN '2nd Year'
        WHEN '3' THEN '3rd Year' WHEN '3rd year' THEN '3rd Year'
        WHEN '4' THEN '4th Year' WHEN '4th year' THEN '4th Year'
        WHEN '5' THEN '5th Year' WHEN '5th year' THEN '5th Year'
    END
WHERE (education_level IS NULL OR education_level = 'College')
  AND LOWER(TRIM(year_level)) IN ('1','2','3','4','5','1st year','2nd year','3rd year','4th year','5th year');

UPDATE students
SET education_level = 'Senior High School',
    year_level = CASE LOWER(TRIM(year_level)) WHEN 'grade 11' THEN 'Grade 11' ELSE 'Grade 12' END
WHERE (education_level IS NULL OR education_level = 'Senior High School')
  AND LOWER(TRIM(year_level)) IN ('grade 11','grade 12');
