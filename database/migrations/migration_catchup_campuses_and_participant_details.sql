-- Catch-up migration for databases that already have PART of
-- database/migrations/20261125_admin_comments.sql (e.g. campuses and degree_programs
-- tables exist with older short campus names like 'Lingayen'), followed by
-- database/migrations/migration_add_participant_details.sql.
--
-- Use this INSTEAD of re-running 20261125_admin_comments.sql when that file fails
-- with "Table 'campuses' already exists". It only adds what is missing and is
-- safe to run more than once. On a fresh database, run the two original
-- migrations in order instead.
--
-- Back up the database first (mysqldump or phpMyAdmin export).
--
-- What it does:
--   * renames short campus names to the canonical '<Name> Campus' form (ids kept)
--     and adds the missing campuses
--   * seeds the degree programs per campus (existing rows are kept)
--   * adds the missing partner countries
--   * users.account_type -> VARCHAR(40); users.coordinator_campus_id (one coordinator per campus)
--   * missing partners profile columns
--   * trigger applications_respect_program_window
--   * participant detail columns (alternate_email, employee_id_number, designation)

UPDATE campuses SET campus_name = 'Lingayen Campus'      WHERE campus_name = 'Lingayen';
UPDATE campuses SET campus_name = 'Bayambang Campus'     WHERE campus_name = 'Bayambang';
UPDATE campuses SET campus_name = 'Alaminos City Campus' WHERE campus_name = 'Alaminos City';
UPDATE campuses SET campus_name = 'Urdaneta City Campus' WHERE campus_name = 'Urdaneta City';
INSERT IGNORE INTO campuses (campus_name) VALUES
    ('Asingan Campus'), ('Binmaley Campus'), ('Infanta Campus'), ('San Carlos City Campus'), ('Sta. Maria Campus');

INSERT IGNORE INTO degree_programs (campus_id, program_name)
SELECT c.id, seed.program_name
FROM (
    SELECT 'Alaminos City Campus' AS campus_name, 'BEEd' AS program_name
    UNION ALL SELECT 'Alaminos City Campus', 'BSHM'
    UNION ALL SELECT 'Alaminos City Campus', 'BSTM'
    UNION ALL SELECT 'Sta. Maria Campus', 'BSEd Math'
    UNION ALL SELECT 'Sta. Maria Campus', 'BSEd English'
    UNION ALL SELECT 'Sta. Maria Campus', 'BSA'
    UNION ALL SELECT 'Sta. Maria Campus', 'BSABM'
    UNION ALL SELECT 'Sta. Maria Campus', 'BSABE'
    UNION ALL SELECT 'Urdaneta City Campus', 'BSEd Filipino'
    UNION ALL SELECT 'Urdaneta City Campus', 'BSEd Science'
    UNION ALL SELECT 'Urdaneta City Campus', 'BECEd'
    UNION ALL SELECT 'Urdaneta City Campus', 'AB English'
    UNION ALL SELECT 'Urdaneta City Campus', 'BSCE'
    UNION ALL SELECT 'Urdaneta City Campus', 'BSME'
    UNION ALL SELECT 'Urdaneta City Campus', 'BSEE'
    UNION ALL SELECT 'Urdaneta City Campus', 'BSCpE Embedded'
    UNION ALL SELECT 'Urdaneta City Campus', 'BSCpE SysNet'
    UNION ALL SELECT 'Urdaneta City Campus', 'BS Math'
    UNION ALL SELECT 'Urdaneta City Campus', 'BSArch'
    UNION ALL SELECT 'Lingayen Campus', 'BSBA OM'
    UNION ALL SELECT 'Lingayen Campus', 'BIT Auto'
    UNION ALL SELECT 'Lingayen Campus', 'BIT Electrical'
    UNION ALL SELECT 'Lingayen Campus', 'BIT FSM'
    UNION ALL SELECT 'Lingayen Campus', 'AB Econ'
    UNION ALL SELECT 'Lingayen Campus', 'BTLEd HE'
    UNION ALL SELECT 'Lingayen Campus', 'BTVTEd FSM'
    UNION ALL SELECT 'Lingayen Campus', 'BTVTEd GFD'
    UNION ALL SELECT 'Lingayen Campus', 'BS Bio'
    UNION ALL SELECT 'Lingayen Campus', 'BSCS'
    UNION ALL SELECT 'Lingayen Campus', 'BST'
    UNION ALL SELECT 'Lingayen Campus', 'BSND'
    UNION ALL SELECT 'Lingayen Campus', 'BSSW'
    UNION ALL SELECT 'Lingayen Campus', 'BS Math CIT'
    UNION ALL SELECT 'Lingayen Campus', 'BS Math Pure'
    UNION ALL SELECT 'Lingayen Campus', 'BS Math Stat'
    UNION ALL SELECT 'Lingayen Campus', 'BIT Drafting'
    UNION ALL SELECT 'Lingayen Campus', 'BIT Electronics'
    UNION ALL SELECT 'Lingayen Campus', 'BIT GFD'
    UNION ALL SELECT 'Lingayen Campus', 'BIT Mechanical'
    UNION ALL SELECT 'San Carlos City Campus', 'BSBA FM'
    UNION ALL SELECT 'San Carlos City Campus', 'BSBA MM'
    UNION ALL SELECT 'San Carlos City Campus', 'BSEd Social Studies'
    UNION ALL SELECT 'San Carlos City Campus', 'BSBA HRDM'
    UNION ALL SELECT 'San Carlos City Campus', 'BSOA'
    UNION ALL SELECT 'Asingan Campus', 'BSIT'
    UNION ALL SELECT 'Asingan Campus', 'BTLEd'
    UNION ALL SELECT 'Infanta Campus', 'BEEd'
    UNION ALL SELECT 'Bayambang Campus', 'BPEd'
    UNION ALL SELECT 'Bayambang Campus', 'BSN'
    UNION ALL SELECT 'Bayambang Campus', 'BPA'
    UNION ALL SELECT 'Bayambang Campus', 'BSIT Web/Mobile'
    UNION ALL SELECT 'Bayambang Campus', 'BSIT Data Analytics'
    UNION ALL SELECT 'Binmaley Campus', 'BSFAS'
    UNION ALL SELECT 'Binmaley Campus', 'BSES'
    UNION ALL SELECT 'Binmaley Campus', 'BSCrim'
) AS seed
INNER JOIN campuses c ON c.campus_name = seed.campus_name;

INSERT INTO countries (country_name, status)
SELECT country_name, 'Active'
FROM (
    SELECT 'Vietnam' AS country_name
    UNION ALL SELECT 'Thailand'
    UNION ALL SELECT 'Indonesia'
    UNION ALL SELECT 'Malaysia'
    UNION ALL SELECT 'South Korea'
) AS partner_countries
WHERE NOT EXISTS (
    SELECT 1 FROM countries existing WHERE existing.country_name = partner_countries.country_name
);

ALTER TABLE users
    MODIFY COLUMN account_type VARCHAR(40) NOT NULL DEFAULT 'Student',
    ADD COLUMN IF NOT EXISTS coordinator_campus_id INT UNSIGNED
        GENERATED ALWAYS AS (
            CASE
                WHEN LOWER(REPLACE(user_role, '_', ' ')) = 'campus coordinator' THEN campus_id
                ELSE NULL
            END
        ) STORED,
    ADD UNIQUE KEY IF NOT EXISTS uq_users_campus_coordinator (coordinator_campus_id);

ALTER TABLE partners
    ADD COLUMN IF NOT EXISTS tagline VARCHAR(255) NULL AFTER institution_name,
    ADD COLUMN IF NOT EXISTS background TEXT NULL AFTER tagline,
    ADD COLUMN IF NOT EXISTS offerings TEXT NULL AFTER background,
    ADD COLUMN IF NOT EXISTS collaboration_areas TEXT NULL AFTER notes,
    ADD COLUMN IF NOT EXISTS profile_photos TEXT NULL AFTER collaboration_areas,
    ADD COLUMN IF NOT EXISTS brochure_path VARCHAR(500) NULL AFTER profile_photos,
    ADD COLUMN IF NOT EXISTS moa_path VARCHAR(500) NULL AFTER brochure_path;

DELIMITER $$
CREATE TRIGGER IF NOT EXISTS applications_respect_program_window
BEFORE INSERT ON applications
FOR EACH ROW
BEGIN
    DECLARE application_open DATE;
    DECLARE application_close DATE;

    SELECT application_start_date, application_end_date
      INTO application_open, application_close
      FROM programs
     WHERE id = NEW.program_id;

    IF application_open IS NOT NULL AND CURDATE() < application_open THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Applications have not opened for this program.';
    END IF;

    IF application_close IS NOT NULL AND CURDATE() > application_close THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The application period for this program has closed.';
    END IF;
END$$
DELIMITER ;

-- Account registration and profile: participant details for outbound PSU users.
-- Apply after database/migrations/20261125_admin_comments.sql (campuses, degree_programs, users.campus_id).
--
--   users.email              : institutional/school email (@psu.edu.ph), used to log in
--   users.alternate_email    : optional personal email
--   users.student_id_number  : student number (Student accounts)
--   users.employee_id_number : employee ID (Faculty and Non-teaching accounts)
--   users.faculty_rank       : academic rank (Faculty accounts)
--   users.designation        : Faculty: optional designation (e.g. Department Chair)
--                              Non-teaching: position (e.g. Administrative Officer II)
--   users.department         : program (Student/Faculty) or office/unit (Non-teaching)

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS alternate_email VARCHAR(150) NULL AFTER email,
    ADD COLUMN IF NOT EXISTS employee_id_number VARCHAR(30) NULL AFTER student_id_number,
    ADD COLUMN IF NOT EXISTS designation VARCHAR(150) NULL AFTER faculty_rank,
    MODIFY department VARCHAR(150) NULL;
