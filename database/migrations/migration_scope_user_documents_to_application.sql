-- Approval & requirements workflow: tie every uploaded requirement file to ONE application.
-- Safe to run once on an existing database.

-- 1) Backfill uploads saved before application_id was filled in.
--    (An applicant can apply to a program only once, so user + program identifies the application.)
UPDATE user_documents ud
JOIN program_requirements pr ON pr.id = ud.requirement_id
JOIN applications a          ON a.applicant_id = ud.user_id AND a.program_id = pr.program_id
SET ud.application_id = a.id
WHERE ud.application_id IS NULL;

-- 2) One file per requirement per application.
ALTER TABLE user_documents
    ADD UNIQUE KEY uq_user_app_requirement (user_id, application_id, requirement_id);

-- 3) Faster checklist / admin review lookups.
ALTER TABLE user_documents
    ADD KEY idx_user_documents_application (application_id);
