-- Inbound participants: portal accounts and post-program submissions.
--
-- Inbound (foreign) participants do NOT pre-register. The administrator adds them on
-- Admin > Inbound Participants and assigns the PSU program. Optionally the admin gives
-- an email, which creates a portal account (users.account_type = 'Inbound') so the
-- participant can submit post-program narrative reports, evaluations and documentation.
--
--   inbound_participants.user_id / email     the linked portal account
--   post_program_submissions.inbound_id      files belong to an inbound record
--                                            (application_id is NULL for those)
--
-- Also brings an older inbound_participants table (full_name, institution, ...) up to the
-- columns the admin page uses. Safe to run more than once.

-- inbound_participants: columns used by admin/inbound_students.php ------------------
CREATE TABLE IF NOT EXISTS inbound_participants (
    id INT AUTO_INCREMENT PRIMARY KEY,
    first_name VARCHAR(120) NULL,
    last_name VARCHAR(120) NULL,
    participant_type VARCHAR(20) NOT NULL DEFAULT 'student',
    home_institution VARCHAR(255) NULL,
    country_name VARCHAR(120) NULL,
    program_id INT NULL,
    arrival_date DATE NULL,
    departure_date DATE NULL,
    narrative_report_path VARCHAR(500) NULL,
    evaluation_path VARCHAR(500) NULL,
    notes TEXT NULL,
    created_by INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE inbound_participants ADD COLUMN IF NOT EXISTS first_name VARCHAR(120) NULL AFTER id;
ALTER TABLE inbound_participants ADD COLUMN IF NOT EXISTS last_name VARCHAR(120) NULL AFTER first_name;
ALTER TABLE inbound_participants ADD COLUMN IF NOT EXISTS home_institution VARCHAR(255) NULL;
ALTER TABLE inbound_participants ADD COLUMN IF NOT EXISTS country_name VARCHAR(120) NULL;
ALTER TABLE inbound_participants ADD COLUMN IF NOT EXISTS narrative_report_path VARCHAR(500) NULL;
ALTER TABLE inbound_participants ADD COLUMN IF NOT EXISTS evaluation_path VARCHAR(500) NULL;
ALTER TABLE inbound_participants ADD COLUMN IF NOT EXISTS notes TEXT NULL;
ALTER TABLE inbound_participants ADD COLUMN IF NOT EXISTS created_by INT NULL;
-- An older layout had a required full_name column; the admin page stores first/last name.
ALTER TABLE inbound_participants MODIFY COLUMN IF EXISTS full_name VARCHAR(200) NULL;

-- portal account link
ALTER TABLE inbound_participants ADD COLUMN IF NOT EXISTS email VARCHAR(150) NULL;
ALTER TABLE inbound_participants ADD COLUMN IF NOT EXISTS user_id INT NULL;
ALTER TABLE inbound_participants ADD KEY IF NOT EXISTS idx_inbound_participants_user (user_id);

-- post-program submissions can belong to an inbound record ---------------------------
ALTER TABLE post_program_submissions MODIFY COLUMN application_id INT NULL;
ALTER TABLE post_program_submissions ADD COLUMN IF NOT EXISTS inbound_id INT NULL AFTER application_id;
ALTER TABLE post_program_submissions ADD KEY IF NOT EXISTS idx_post_program_inbound (inbound_id, item);
