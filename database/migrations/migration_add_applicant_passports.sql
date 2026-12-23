-- Requirements and document uploads: passport information and passport copy.
--
-- One row per applicant. A passport belongs to the person, so the same record is
-- shown on the checklist of every application they make.
--   availability  'available' = the applicant has a valid passport (details + PDF copy)
--                 'pending'   = still applying for / renewing it (expected release date)
--   status        admin review of the uploaded copy: pending / approved / rejected
--   application_id  the application the applicant was working on when they last saved it
--
-- Safe to run more than once.

CREATE TABLE IF NOT EXISTS applicant_passports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    application_id INT NULL,
    availability ENUM('available','pending') NOT NULL DEFAULT 'pending',
    passport_number VARCHAR(30) NULL,
    issuing_country VARCHAR(100) NULL,
    issue_date DATE NULL,
    expiry_date DATE NULL,
    expected_release_date DATE NULL,
    file_path VARCHAR(255) NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_applicant_passports_user (user_id),
    CONSTRAINT fk_applicant_passports_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
