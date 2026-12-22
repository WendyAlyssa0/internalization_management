-- =====================================================================
-- drop_unused_tables.sql: removes tables that no page of the system uses
-- Checked against all 276 PHP files of the project (Dec 21, 2026):
-- none of these tables is read or written anywhere. All are empty or hold only
-- placeholder rows (PENDING-x) copied from users, where the real data lives.
-- Run AFTER fix_database.sql and applicant_records.sql. Keep the old database as a backup.
-- =====================================================================
USE `internationalization_management`;

-- KEPT on purpose: student_records, faculty_records, non_teaching_personnel
-- (one table per applicant type, filled automatically by applicant_records.sql)

DROP TABLE IF EXISTS
  `faculty`,                  -- older copy of faculty_records
  `non_teaching`,             -- older copy of non_teaching_personnel
  `system_settings`,          -- settings live in `settings` (General Settings page)
  `application_documents`,    -- uploads live in `user_documents`
  `requirements_library`,     -- requirement names live in `requirements`
  `deadlines`,                -- deadlines come from programs.application_end_date
  `office_functions`;         -- office staff are saved in settings (about_org_staff)
