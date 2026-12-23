-- Post-program submissions: narrative report, evaluation, certificate, photos and documentation.
--
--   post_program_submissions   files a participant submits after the program, per application
--       item    narrative_report | evaluation | certificate | documentation
--       status  admin review: pending / approved / rejected (admin Documents page)
--   forms.post_program_item    marks a downloadable form in the Forms library as the
--                              template for one of those items (NULL = not a template)
--
-- Safe to run more than once.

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
