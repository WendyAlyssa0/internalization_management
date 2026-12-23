-- Forms and templates: link a program requirement to a form in the Forms library.
--
--   program_requirements.form_id
--       NULL  = no linked form (the requirement may still have its own template file)
--       id    = the downloadable form from Admin > Forms that applicants download,
--               complete/sign and upload back as a PDF for this requirement.
--
-- Template used for a requirement: its own uploaded template first, then the linked form's file.
-- Safe to run more than once.

ALTER TABLE program_requirements
    ADD COLUMN IF NOT EXISTS form_id INT NULL AFTER requirement_id;

ALTER TABLE program_requirements
    ADD KEY IF NOT EXISTS idx_program_requirements_form (form_id);
