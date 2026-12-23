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
