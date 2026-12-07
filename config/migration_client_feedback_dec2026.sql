-- Client feedback, December 2026 (demo review).
--
--   users.office_unit                 Office / unit, typed by the applicant (Department stays in users.department,
--                                     Position / Role in users.designation, ID number in student/employee_id_number)
--   applications.participant_type     What the applicant participates as on this application:
--                                     student / faculty (teaching) / non-teaching
--   user_documents.remark             Admin feedback shown to the applicant ("Incomplete - please comply", ...)
--   user_documents.reviewed_at
--   post_program_submissions.remark   Same, for post-program files
--   applicant_passports.remark        Same, for passport records
--   travel_information                Flight number is optional. Applicants submit their own travel details and
--                                     itinerary; the office reviews them (pending -> approved / incomplete).
--   gallery_photos                    Internationalization activity photos for the public website
--   officials                         Office holders shown on the public website (editable as roles change)
--   history_milestones                Timeline entries for the public website History section
--
-- MariaDB. Safe to run more than once.

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS office_unit VARCHAR(150) NULL AFTER department;

ALTER TABLE applications
    ADD COLUMN IF NOT EXISTS participant_type VARCHAR(20) NULL AFTER mobility_type;

ALTER TABLE user_documents
    ADD COLUMN IF NOT EXISTS remark VARCHAR(500) NULL AFTER status,
    ADD COLUMN IF NOT EXISTS reviewed_at DATETIME NULL AFTER remark;

ALTER TABLE post_program_submissions
    ADD COLUMN IF NOT EXISTS remark VARCHAR(500) NULL AFTER status;

ALTER TABLE applicant_passports
    ADD COLUMN IF NOT EXISTS remark VARCHAR(500) NULL AFTER status;

ALTER TABLE travel_information
    MODIFY flight_number VARCHAR(50) NULL,
    ADD COLUMN IF NOT EXISTS itinerary_path VARCHAR(255) NULL AFTER arrival_airport,
    ADD COLUMN IF NOT EXISTS review_status ENUM('pending','approved','incomplete') NOT NULL DEFAULT 'pending' AFTER travel_status,
    ADD COLUMN IF NOT EXISTS review_remark VARCHAR(500) NULL AFTER review_status,
    ADD COLUMN IF NOT EXISTS reviewed_at DATETIME NULL AFTER review_remark,
    ADD COLUMN IF NOT EXISTS submitted_by_applicant TINYINT(1) NOT NULL DEFAULT 0 AFTER reviewed_at;

CREATE TABLE IF NOT EXISTS gallery_photos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    file_path VARCHAR(255) NOT NULL,
    caption VARCHAR(255) NULL,
    activity_date DATE NULL,
    show_in_hero TINYINT(1) NOT NULL DEFAULT 1,
    status ENUM('published','hidden') NOT NULL DEFAULT 'published',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_gallery_status_date (status, activity_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS officials (
    id INT AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(150) NOT NULL,
    position VARCHAR(150) NOT NULL,
    office VARCHAR(150) NULL,
    email VARCHAR(150) NULL,
    phone VARCHAR(40) NULL,
    bio TEXT NULL,
    photo_path VARCHAR(255) NULL,
    sort_order INT NOT NULL DEFAULT 0,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS history_milestones (
    id INT AUTO_INCREMENT PRIMARY KEY,
    year_label VARCHAR(20) NOT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    sort_order INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
