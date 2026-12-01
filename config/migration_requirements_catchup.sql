-- Catch-up for the requirements, document uploads, passport, forms, post-program, notification and inbound features.
--
-- Run this ONE file on any database that shows errors such as
--   "Unknown column 'pr.submit_with_application'"
-- It adds every column/table those pages use and skips anything that already exists,
-- so it is safe to run more than once (MariaDB 10.0.2+ / XAMPP).
--
-- It covers these individual migrations:
--   migration_add_requirement_file.sql
--   migration_add_user_document_review_status.sql
--   migration_add_application_materials.sql
--   migration_add_applicant_passports.sql
--   migration_add_requirement_form_link.sql
--   migration_add_post_program.sql
--   migration_add_notification_links.sql (notification links, reminders, status triggers)
--   migration_inbound_portal.sql (inbound participant portal accounts)
-- plus program_requirements.applicant_type / template_path and user_documents.application_id.

-- program_requirements -------------------------------------------------------
ALTER TABLE program_requirements
    ADD COLUMN IF NOT EXISTS applicant_type VARCHAR(40) NULL AFTER requirement_id;
ALTER TABLE program_requirements
    ADD COLUMN IF NOT EXISTS template_path VARCHAR(500) NULL AFTER applicant_type;
ALTER TABLE program_requirements
    ADD COLUMN IF NOT EXISTS requirement_file VARCHAR(255) NULL;
ALTER TABLE program_requirements
    ADD COLUMN IF NOT EXISTS submit_with_application TINYINT(1) NOT NULL DEFAULT 0 AFTER is_required;
ALTER TABLE program_requirements
    ADD COLUMN IF NOT EXISTS form_id INT NULL AFTER requirement_id;
ALTER TABLE program_requirements
    ADD KEY IF NOT EXISTS idx_program_requirements_form (form_id);

-- user_documents (uploads tied to one application, with admin review status) ---
ALTER TABLE user_documents
    ADD COLUMN IF NOT EXISTS application_id INT NULL AFTER user_id;
ALTER TABLE user_documents
    ADD COLUMN IF NOT EXISTS status VARCHAR(50) NOT NULL DEFAULT 'pending' AFTER file_path;
ALTER TABLE user_documents
    ADD KEY IF NOT EXISTS idx_user_documents_application (application_id);

-- applications (pre-registration answers) -------------------------------------
ALTER TABLE applications
    ADD COLUMN IF NOT EXISTS semester VARCHAR(50) NULL;
ALTER TABLE applications
    ADD COLUMN IF NOT EXISTS school_year VARCHAR(20) NULL;

-- applicant_passports ---------------------------------------------------------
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

-- post-program submissions ---------------------------------------------------
CREATE TABLE IF NOT EXISTS post_program_submissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    application_id INT NOT NULL,
    user_id INT NOT NULL,
    item ENUM('narrative_report','evaluation','certificate','documentation') NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NULL,
    caption VARCHAR(255) NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_post_program_app_item (application_id, item),
    CONSTRAINT fk_post_program_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_post_program_application
        FOREIGN KEY (application_id) REFERENCES applications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE forms
    ADD COLUMN IF NOT EXISTS post_program_item VARCHAR(30) NULL AFTER form_type;

-- notifications: links, reminders, mobility type, status triggers ------------
ALTER TABLE notifications
    ADD COLUMN IF NOT EXISTS link VARCHAR(255) NULL AFTER message;
ALTER TABLE notifications
    ADD COLUMN IF NOT EXISTS dedupe_key VARCHAR(120) NULL AFTER link;
ALTER TABLE notifications
    ADD UNIQUE KEY IF NOT EXISTS uq_notifications_user_dedupe (user_id, dedupe_key);
ALTER TABLE notifications
    MODIFY COLUMN type ENUM('application','approval','rejected','document','reminder','announcement','mobility','system')
        NOT NULL DEFAULT 'system';

DROP TRIGGER IF EXISTS notify_user_status_change;
DROP TRIGGER IF EXISTS notify_admin_new_application;

DELIMITER $$

CREATE TRIGGER notify_user_status_change
AFTER UPDATE ON applications
FOR EACH ROW
BEGIN
    DECLARE v_program_name VARCHAR(150);
    DECLARE v_title VARCHAR(255);
    DECLARE v_message TEXT;
    DECLARE v_type VARCHAR(50);
    DECLARE v_link VARCHAR(255);

    IF NOT (OLD.status <=> NEW.status) THEN
        SELECT program_name INTO v_program_name FROM programs WHERE id = NEW.program_id;
        SET v_program_name = IFNULL(v_program_name, 'your selected program');

        IF NEW.status = 'approved' THEN
            SET v_type = 'approval';
            SET v_title = 'Application Approved';
            SET v_message = CONCAT('Congratulations! Your application for ', v_program_name,
                ' has been approved. Your document checklist is now open: please upload your requirements.');
            SET v_link = CONCAT('?page=documents&application=', NEW.id);
        ELSEIF NEW.status = 'rejected' THEN
            SET v_type = 'rejected';
            SET v_title = 'Application Rejected';
            SET v_message = CONCAT('We regret to inform you that your application for ', v_program_name,
                ' was not approved. Please review the details provided by the Internationalization Office.');
            SET v_link = CONCAT('?page=my_application_detail&id=', NEW.id);
        ELSEIF NEW.status = 'under_review' THEN
            SET v_type = 'application';
            SET v_title = 'Application Under Review';
            SET v_message = CONCAT('Your application for ', v_program_name, ' is currently being reviewed by the admin.');
            SET v_link = CONCAT('?page=my_application_detail&id=', NEW.id);
        ELSEIF NEW.status = 'traveling' THEN
            SET v_type = 'mobility';
            SET v_title = 'Mobility Update: Traveling';
            SET v_message = CONCAT('Your mobility for ', v_program_name,
                ' is now marked as traveling. Have a safe trip, and keep your passport and travel documents with you.');
            SET v_link = CONCAT('?page=travel_information&id=', NEW.id);
        ELSEIF NEW.status = 'completed' THEN
            SET v_type = 'mobility';
            SET v_title = 'Mobility Completed';
            SET v_message = CONCAT('Your mobility for ', v_program_name,
                ' is marked as completed. Please submit your post-program requirements: narrative report, evaluation, certificate, and photos.');
            SET v_link = CONCAT('?page=post_program&application=', NEW.id);
        END IF;

        IF v_title IS NOT NULL THEN
            INSERT INTO notifications (user_id, type, title, message, link)
            VALUES (NEW.applicant_id, v_type, v_title, v_message, v_link);
        END IF;
    END IF;
END$$

CREATE TRIGGER notify_admin_new_application
AFTER INSERT ON applications
FOR EACH ROW
BEGIN
    DECLARE v_program_name VARCHAR(150);
    DECLARE v_user_name VARCHAR(200);

    SELECT program_name INTO v_program_name FROM programs WHERE id = NEW.program_id;
    SELECT CONCAT(first_name, ' ', last_name) INTO v_user_name FROM users WHERE id = NEW.applicant_id;

    INSERT INTO notifications (user_id, type, title, message)
    SELECT id, 'application', 'New Application Received',
           CONCAT(v_user_name, ' submitted an application for ', IFNULL(v_program_name, 'a program'), '.')
    FROM users
    WHERE user_role IN ('admin', 'super admin');
END$$

DELIMITER ;

-- inbound participants: portal accounts and post-program submissions -------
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
