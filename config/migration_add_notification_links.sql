-- Notifications: links, de-duplication, mobility type, and the status triggers.
--
--   notifications.link        where the applicant acts on it, e.g. ?page=documents&application=10
--   notifications.dedupe_key  one notification per (user, key) for automatic reminders
--                             (missing requirements, deadlines, announcements ...)
--   notifications.type        adds 'mobility' (traveling / completed / travel details)
--
--   notify_user_status_change     applicant is told when their application is under review,
--                                 approved, rejected, traveling or completed (with a link)
--   notify_admin_new_application  admins are told about every new application
--
-- Safe to run more than once. Works with the MySQL client and phpMyAdmin (uses DELIMITER).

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
