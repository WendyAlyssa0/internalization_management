-- Catch-up for the requirements, document uploads, passport, forms and post-program features.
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
