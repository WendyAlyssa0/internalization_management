-- Turns on the weekly activity reports (Mobility > Post-program, and the Narrative report).
-- In phpMyAdmin: click the database internationalization_management, open Import, choose this file, press Import.
-- Safe to run more than once. Nothing is deleted.

ALTER TABLE activity_monitoring
    ADD COLUMN IF NOT EXISTS application_id INT NULL DEFAULT NULL AFTER student_id,
    ADD COLUMN IF NOT EXISTS inbound_id     INT NULL DEFAULT NULL AFTER application_id,
    ADD COLUMN IF NOT EXISTS feedback_at    DATETIME NULL DEFAULT NULL AFTER supervisor_feedback,
    ADD COLUMN IF NOT EXISTS feedback_by    INT NULL DEFAULT NULL AFTER feedback_at;

ALTER TABLE activity_monitoring
    ADD INDEX IF NOT EXISTS idx_am_application (application_id),
    ADD INDEX IF NOT EXISTS idx_am_inbound (inbound_id);

-- student_id was linked to the old "students" table. The system now saves the id of the user account there.
SET @fk = (SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_monitoring'
             AND COLUMN_NAME = 'student_id' AND REFERENCED_TABLE_NAME = 'students' LIMIT 1);

SET @sql = IF(@fk IS NULL, 'DO 0', CONCAT('ALTER TABLE activity_monitoring DROP FOREIGN KEY `', @fk, '`'));
PREPARE step FROM @sql; EXECUTE step; DEALLOCATE PREPARE step;

-- Old rows: change the student number to the user account of that student (only the first time)
SET @sql = IF(@fk IS NULL, 'DO 0', 'UPDATE activity_monitoring am JOIN students s ON s.id = am.student_id SET am.student_id = s.user_id WHERE s.user_id IS NOT NULL AND am.application_id IS NULL AND am.inbound_id IS NULL');
PREPARE step FROM @sql; EXECUTE step; DEALLOCATE PREPARE step;
