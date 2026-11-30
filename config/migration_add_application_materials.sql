-- Browse and apply for programs: initial application materials.
--
--   program_requirements.submit_with_application
--       1 = the applicant uploads this document together with the application
--           (e.g. a letter of intent), before the application is reviewed.
--       0 = the usual flow: uploaded on the Documents page after approval.
--
-- The application form itself stores its answers in existing columns:
--   applications.semester, applications.school_year, applications.reason
--   (statement of purpose), applications.department (applicant's program/office).
-- Safe to run more than once.

ALTER TABLE program_requirements
    ADD COLUMN IF NOT EXISTS submit_with_application TINYINT(1) NOT NULL DEFAULT 0 AFTER is_required;
