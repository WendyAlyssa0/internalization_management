-- =====================================================================
-- fix_database.sql: clean-up for internationalization_management
-- Run AFTER importing internationalization_management.sql.
-- phpMyAdmin: select the database "internationalization_management", open SQL, run.
-- Safe to run more than once. The old database (internalization_management) is not touched.
-- =====================================================================
USE `internationalization_management`;

-- 1. Application #12 had a blank status (MariaDB stored '' because 'traveling' was not allowed)
--    and was marked Inbound although Faculty Exchange 2027 is an outbound program for PSU faculty.
--    It goes back to the review queue as Submitted.
UPDATE applications a
JOIN programs p ON p.id = a.program_id
SET a.status = 'submitted'
WHERE a.status = '';

UPDATE applications a
JOIN programs p ON p.id = a.program_id
SET a.mobility_type = 'Outbound'
WHERE a.mobility_type = 'Inbound' AND LOWER(p.mobility_direction) = 'outbound';

-- 2. Old notifications with a blank type get the right one (from their title)
UPDATE notifications SET type = 'application' WHERE type = '' AND title LIKE 'New Application%';
UPDATE notifications SET type = 'approval'    WHERE type = '' AND title LIKE '%Approved%';
UPDATE notifications SET type = 'rejected'    WHERE type = '' AND title LIKE '%Rejected%';
UPDATE notifications SET type = 'system'      WHERE type = '';

-- 3. Notifications of deleted accounts
DELETE n FROM notifications n LEFT JOIN users u ON u.id = n.user_id WHERE u.id IS NULL;

-- 4. Uploaded documents and travel records of an application that no longer exists (#10)
DELETE d FROM user_documents d LEFT JOIN applications a ON a.id = d.application_id
WHERE d.application_id IS NOT NULL AND a.id IS NULL;
DELETE t FROM travel_information t LEFT JOIN applications a ON a.id = t.application_id
WHERE t.application_id IS NOT NULL AND a.id IS NULL;

-- 5. Staff accounts are not students or faculty: clear the participant type
--    (they were counted as "Student" in reports) and remove their placeholder records
UPDATE users SET account_type = NULL WHERE user_role <> 'applicant' AND account_type IS NOT NULL;
DELETE s FROM student_records s JOIN users u ON u.id = s.user_id WHERE u.user_role <> 'applicant';
DELETE s FROM students s        JOIN users u ON u.id = s.user_id WHERE u.user_role <> 'applicant'
  AND NOT EXISTS (SELECT 1 FROM activity_monitoring m WHERE m.student_id = s.id);
DELETE f FROM faculty_records f JOIN users u ON u.id = f.user_id WHERE u.user_role <> 'applicant';
DELETE f FROM faculty f         JOIN users u ON u.id = f.user_id WHERE u.user_role <> 'applicant';

-- 6. One account per student / employee number, enforced by the database too (Sir Kim #10)
ALTER TABLE users ADD UNIQUE INDEX IF NOT EXISTS uq_users_student_no  (student_id_number);
ALTER TABLE users ADD UNIQUE INDEX IF NOT EXISTS uq_users_employee_no (employee_id_number);

-- 7. Links between tables, so deleting an account or application also removes its
--    notifications, documents and travel records (no more orphan rows)
ALTER TABLE notifications
  ADD FOREIGN KEY IF NOT EXISTS fk_notifications_user (user_id) REFERENCES users (id) ON DELETE CASCADE;
ALTER TABLE user_documents
  ADD FOREIGN KEY IF NOT EXISTS fk_user_documents_user (user_id) REFERENCES users (id) ON DELETE CASCADE,
  ADD FOREIGN KEY IF NOT EXISTS fk_user_documents_application (application_id) REFERENCES applications (id) ON DELETE CASCADE;
ALTER TABLE travel_information
  ADD FOREIGN KEY IF NOT EXISTS fk_travel_user (user_id) REFERENCES users (id) ON DELETE CASCADE,
  ADD FOREIGN KEY IF NOT EXISTS fk_travel_application (application_id) REFERENCES applications (id) ON DELETE CASCADE;
ALTER TABLE inbound_participants
  ADD FOREIGN KEY IF NOT EXISTS fk_inbound_user (user_id) REFERENCES users (id) ON DELETE SET NULL;
ALTER TABLE post_program_submissions
  ADD FOREIGN KEY IF NOT EXISTS fk_post_program_inbound (inbound_id) REFERENCES inbound_participants (id) ON DELETE CASCADE;

-- 8. Duplicate indexes (same column indexed twice)
ALTER TABLE inbound_participants     DROP INDEX IF EXISTS idx_inbound_user;
ALTER TABLE post_program_submissions DROP INDEX IF EXISTS idx_pp_inbound;
