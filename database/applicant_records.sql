-- =====================================================================
-- applicant_records.sql: one table per applicant type, kept up to date automatically
--
--   Student       -> student_records
--   Faculty       -> faculty_records
--   Non-teaching  -> non_teaching_personnel
--
-- Every applicant account (users.user_role = 'applicant') gets a row in the table of
-- its type. The triggers below keep it in step with the users table whenever an
-- account is created or edited (Register, User Management, Profile), and move the row
-- if the type changes. Deleting the account deletes the row (existing foreign keys).
-- Staff accounts and inbound visitors have no row.
--
-- Run AFTER fix_database.sql (phpMyAdmin: select the database, SQL tab, Go).
-- Safe to run more than once.
-- =====================================================================
USE `internationalization_management`;

DROP PROCEDURE IF EXISTS sync_applicant_record;
DROP TRIGGER IF EXISTS users_sync_records_insert;
DROP TRIGGER IF EXISTS users_sync_records_update;

DELIMITER $$

CREATE PROCEDURE sync_applicant_record(
    IN p_id INT, IN p_role VARCHAR(30), IN p_type VARCHAR(30),
    IN p_student_no VARCHAR(30), IN p_employee_no VARCHAR(30), IN p_campus INT,
    IN p_program VARCHAR(150), IN p_year VARCHAR(50), IN p_rank VARCHAR(100),
    IN p_designation VARCHAR(150), IN p_department VARCHAR(150), IN p_office VARCHAR(150),
    IN p_contact VARCHAR(20))
BEGIN
    DECLARE v_type VARCHAR(20) DEFAULT '';
    DECLARE v_no   VARCHAR(30);

    IF p_role = 'applicant' THEN
        SET v_type = CASE
            WHEN LOWER(TRIM(p_type)) = 'student' THEN 'student'
            WHEN LOWER(TRIM(p_type)) IN ('faculty', 'teaching') THEN 'faculty'
            WHEN LOWER(REPLACE(REPLACE(TRIM(p_type), '-', ''), ' ', '')) IN ('nonteaching', 'nonteachingstaff', 'staff') THEN 'nonteaching'
            ELSE '' END;
    END IF;

    -- A person is in one table only: remove the row from the other tables
    IF v_type <> 'student'     THEN DELETE FROM student_records        WHERE user_id = p_id; END IF;
    IF v_type <> 'faculty'     THEN DELETE FROM faculty_records        WHERE user_id = p_id; END IF;
    IF v_type <> 'nonteaching' THEN DELETE FROM non_teaching_personnel WHERE user_id = p_id; END IF;

    IF v_type = 'student' THEN
        SET v_no = COALESCE(NULLIF(TRIM(p_student_no), ''), CONCAT('PENDING-', p_id));
        INSERT INTO student_records (user_id, student_id_number, campus_id, program, year_level, contact_number)
        VALUES (p_id, v_no, p_campus, COALESCE(NULLIF(p_program, ''), 'Not specified'),
                COALESCE(NULLIF(p_year, ''), 'Not specified'), p_contact)
        ON DUPLICATE KEY UPDATE student_id_number = VALUES(student_id_number), campus_id = VALUES(campus_id),
            program = VALUES(program), year_level = VALUES(year_level), contact_number = VALUES(contact_number);

    ELSEIF v_type = 'faculty' THEN
        SET v_no = COALESCE(NULLIF(TRIM(p_employee_no), ''), CONCAT('PENDING-', p_id));
        INSERT INTO faculty_records (user_id, employee_id_number, campus_id, department, academic_rank, designation, contact_number)
        VALUES (p_id, v_no, p_campus, COALESCE(NULLIF(p_department, ''), NULLIF(p_program, ''), 'Not specified'),
                COALESCE(NULLIF(p_rank, ''), 'Not specified'), NULLIF(p_designation, ''), p_contact)
        ON DUPLICATE KEY UPDATE employee_id_number = VALUES(employee_id_number), campus_id = VALUES(campus_id),
            department = VALUES(department), academic_rank = VALUES(academic_rank),
            designation = VALUES(designation), contact_number = VALUES(contact_number);

    ELSEIF v_type = 'nonteaching' THEN
        SET v_no = COALESCE(NULLIF(TRIM(p_employee_no), ''), CONCAT('PENDING-', p_id));
        INSERT INTO non_teaching_personnel (user_id, employee_id_number, campus_id, office_unit, position, contact_number)
        VALUES (p_id, v_no, p_campus, COALESCE(NULLIF(p_office, ''), NULLIF(p_department, ''), 'Not specified'),
                COALESCE(NULLIF(p_designation, ''), 'Not specified'), p_contact)
        ON DUPLICATE KEY UPDATE employee_id_number = VALUES(employee_id_number), campus_id = VALUES(campus_id),
            office_unit = VALUES(office_unit), position = VALUES(position), contact_number = VALUES(contact_number);
    END IF;
END$$

CREATE TRIGGER users_sync_records_insert AFTER INSERT ON users FOR EACH ROW
BEGIN
    CALL sync_applicant_record(NEW.id, NEW.user_role, NEW.account_type, NEW.student_id_number, NEW.employee_id_number,
        NEW.campus_id, NEW.program, NEW.year_level, NEW.faculty_rank, NEW.designation, NEW.department, NEW.office_unit, NEW.contact);
END$$

CREATE TRIGGER users_sync_records_update AFTER UPDATE ON users FOR EACH ROW
BEGIN
    CALL sync_applicant_record(NEW.id, NEW.user_role, NEW.account_type, NEW.student_id_number, NEW.employee_id_number,
        NEW.campus_id, NEW.program, NEW.year_level, NEW.faculty_rank, NEW.designation, NEW.department, NEW.office_unit, NEW.contact);
END$$

-- Fill the tables for the accounts that already exist
DROP PROCEDURE IF EXISTS sync_all_applicant_records$$
CREATE PROCEDURE sync_all_applicant_records()
BEGIN
    DECLARE done INT DEFAULT 0;
    DECLARE c_id INT; DECLARE c_role, c_type VARCHAR(30); DECLARE c_sno, c_eno VARCHAR(30); DECLARE c_campus INT;
    DECLARE c_prog VARCHAR(150); DECLARE c_year VARCHAR(50); DECLARE c_rank VARCHAR(100);
    DECLARE c_desig, c_dept, c_office VARCHAR(150); DECLARE c_contact VARCHAR(20);
    DECLARE cur CURSOR FOR SELECT id, user_role, account_type, student_id_number, employee_id_number, campus_id,
        program, year_level, faculty_rank, designation, department, office_unit, contact FROM users;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;
    OPEN cur;
    each_user: LOOP
        FETCH cur INTO c_id, c_role, c_type, c_sno, c_eno, c_campus, c_prog, c_year, c_rank, c_desig, c_dept, c_office, c_contact;
        IF done THEN LEAVE each_user; END IF;
        CALL sync_applicant_record(c_id, c_role, c_type, c_sno, c_eno, c_campus, c_prog, c_year, c_rank, c_desig, c_dept, c_office, c_contact);
    END LOOP;
    CLOSE cur;
END$$

DELIMITER ;

CALL sync_all_applicant_records();
DROP PROCEDURE IF EXISTS sync_all_applicant_records;
