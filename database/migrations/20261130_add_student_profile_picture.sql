-- Store a server-generated private image filename for each student profile.
ALTER TABLE students
    ADD COLUMN profile_picture_path VARCHAR(64) NULL AFTER date_of_birth;
