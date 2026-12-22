-- =====================================================================
-- PSU Internationalization Management System
-- Database: internationalization_management  (was: internalization_management)
--
-- MariaDB/MySQL cannot rename a database, so this file creates the database
-- with the correct name and imports everything into it (tables, data, triggers).
-- HOW TO USE (phpMyAdmin): open the "SQL" tab with NO database selected,
-- or use Import with no database selected, and run this file.
-- Then change the database name in config/db.php.
-- The old database is not touched; drop it only after checking the new one.
-- =====================================================================

CREATE DATABASE IF NOT EXISTS `internationalization_management`
  DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE `internationalization_management`;

-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Dec 21, 2026 at 04:09 PM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `internationalization_management`
--

-- --------------------------------------------------------

--
-- Table structure for table `activity_monitoring`
--

CREATE TABLE `activity_monitoring` (
  `id` int(11) NOT NULL,
  `student_id` int(11) DEFAULT NULL,
  `week_number` int(11) DEFAULT NULL,
  `report` text DEFAULT NULL,
  `supervisor_feedback` text DEFAULT NULL,
  `progress` int(11) DEFAULT 0,
  `status` varchar(50) DEFAULT 'ongoing',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `agreement_types`
--

CREATE TABLE `agreement_types` (
  `id` int(11) NOT NULL,
  `agreement_name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `status` enum('Active','Inactive') DEFAULT 'Active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `agreement_types`
--

INSERT INTO `agreement_types` (`id`, `agreement_name`, `description`, `start_date`, `end_date`, `status`, `created_at`) VALUES
(1, 'MOA', 'Memorandum of Agreement', '2026-11-22', '2027-11-22', 'Active', '2026-11-06 17:17:41'),
(3, 'MOU', 'Memorandum of Understanding', '2026-10-22', '2027-10-22', 'Active', '2026-11-06 17:17:41');

-- --------------------------------------------------------

--
-- Table structure for table `announcements`
--

CREATE TABLE `announcements` (
  `id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `announcement` text NOT NULL,
  `publish_date` date NOT NULL,
  `expiry_date` date NOT NULL,
  `attachment_path` varchar(255) DEFAULT NULL,
  `status` enum('ongoing','completed') NOT NULL DEFAULT 'ongoing',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `created_by` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `announcements`
--

INSERT INTO `announcements` (`id`, `title`, `announcement`, `publish_date`, `expiry_date`, `attachment_path`, `status`, `created_at`, `created_by`) VALUES
(1, 'HUSH HUSH', 'In this town', '2026-12-05', '2026-12-15', NULL, 'ongoing', '2026-12-05 07:58:22', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `applicant_passports`
--

CREATE TABLE `applicant_passports` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `application_id` int(11) DEFAULT NULL,
  `availability` enum('available','pending') NOT NULL DEFAULT 'pending',
  `passport_number` varchar(30) DEFAULT NULL,
  `issuing_country` varchar(100) DEFAULT NULL,
  `issue_date` date DEFAULT NULL,
  `expiry_date` date DEFAULT NULL,
  `expected_release_date` date DEFAULT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `remark` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `applications`
--

CREATE TABLE `applications` (
  `id` int(11) NOT NULL,
  `applicant_id` int(11) NOT NULL,
  `program_id` int(11) DEFAULT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `department` varchar(100) DEFAULT NULL,
  `mobility_type` enum('Inbound','Outbound') NOT NULL,
  `participant_type` varchar(20) DEFAULT NULL,
  `semester` varchar(50) DEFAULT NULL,
  `school_year` varchar(20) DEFAULT NULL,
  `institution` varchar(150) DEFAULT NULL,
  `country` varchar(100) DEFAULT NULL,
  `status` enum('submitted','under_review','approved','traveling','rejected','completed') DEFAULT 'submitted',
  `documents_status` enum('pending','complete','incomplete') DEFAULT 'pending',
  `notes` text DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `approval_date` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `applications`
--

INSERT INTO `applications` (`id`, `applicant_id`, `program_id`, `reason`, `department`, `mobility_type`, `participant_type`, `semester`, `school_year`, `institution`, `country`, `status`, `documents_status`, `notes`, `reviewed_at`, `approval_date`, `created_at`, `updated_at`) VALUES
(12, 15, 4, NULL, NULL, 'Inbound', NULL, NULL, NULL, NULL, NULL, '', 'complete', NULL, NULL, NULL, '2026-11-25 02:20:17', '2026-11-25 02:21:09'),
(13, 17, 8, 'aosiajoisjrpiwjrpasofnlkxcncvndojapfoasf;slms;odfja;o;oejf;dofja;orj eojrqo jepojrq', 'Bachelor of Information Technology', 'Outbound', 'faculty', '2nd Semester', '2026-2027', 'sas', 'Thailand', 'approved', 'pending', NULL, '2026-12-17 23:56:59', NULL, '2026-12-09 08:29:47', '2026-12-17 15:56:59'),
(14, 18, 5, 'Test, Test. Test and Test Test, Test. Test and Test Test, Test. Test and Test Test, Test. Test and Test Test, Test. Test and Test Test, Test. Test and Test Test, Test. Test and Test', 'IT', 'Outbound', 'student', '1st Semester', '2016-2017', 'Van Lang University', 'Vietnam', 'approved', 'pending', NULL, '2026-12-15 10:02:32', NULL, '2026-12-15 01:54:23', '2026-12-15 02:02:32');

--
-- Triggers `applications`
--
DELIMITER $$
CREATE TRIGGER `notify_admin_new_application` AFTER INSERT ON `applications` FOR EACH ROW BEGIN
    DECLARE v_program_name VARCHAR(150);
    DECLARE v_user_name VARCHAR(200);

    SELECT program_name INTO v_program_name FROM programs WHERE id = NEW.program_id;
    SELECT CONCAT(first_name, ' ', last_name) INTO v_user_name FROM users WHERE id = NEW.applicant_id;

    INSERT INTO notifications (user_id, type, title, message)
    SELECT id, 'application', 'New Application Received',
           CONCAT(v_user_name, ' submitted an application for ', IFNULL(v_program_name, 'a program'), '.')
    FROM users
    WHERE user_role IN ('admin', 'super admin');
END
$$
DELIMITER ;
DELIMITER $$
CREATE TRIGGER `notify_user_status_change` AFTER UPDATE ON `applications` FOR EACH ROW BEGIN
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
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `application_documents`
--

CREATE TABLE `application_documents` (
  `id` int(11) NOT NULL,
  `application_id` int(11) NOT NULL,
  `requirement_id` int(11) DEFAULT NULL,
  `file_name` varchar(255) NOT NULL,
  `file_path` varchar(255) NOT NULL,
  `review_status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `remark` varchar(500) DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `audit_trail`
--

CREATE TABLE `audit_trail` (
  `id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `audit_trail`
--

INSERT INTO `audit_trail` (`id`, `user_id`, `action`, `description`, `created_at`) VALUES
(1, 3, 'update_user', 'Updated user account #9 (Wendy Latorre)', '2026-11-21 17:16:41'),
(2, 3, 'create_user', 'Created new campus coordinator account #10 (Campus Coordinator)', '2026-11-22 11:10:20'),
(3, 3, 'create_user', 'Created new ovplia staff account #11 (staff Ovplia)', '2026-11-22 11:14:07'),
(4, 3, 'create_user', 'Created new approving official account #12 (Campus Officials)', '2026-11-22 11:16:06'),
(5, 3, 'update_user', 'Updated user account #12 (Campus Officials)', '2026-11-22 11:18:03'),
(6, 3, 'create_user', 'Created new bor secretary account #13 (BOR Secrectary)', '2026-11-22 11:19:12'),
(7, 3, 'update_user', 'Updated user account #13 (BOR Secrectary)', '2026-11-22 11:20:51'),
(8, 3, 'reject_application', 'Application #6 was rejected.', '2026-11-22 15:44:44'),
(9, 3, 'reject_application', 'Application #7 was rejected.', '2026-11-22 15:48:58'),
(10, 3, 'reject_application', 'Application #8 was rejected.', '2026-11-22 15:55:02'),
(11, 3, 'reject_application', 'Application #9 was rejected.', '2026-11-22 15:55:07'),
(12, 3, 'approve_application', 'Application #10 was approved.', '2026-11-22 17:35:24'),
(13, 3, 'update_user', 'Updated user account #13 (BOR Secrectary)', '2026-11-25 00:50:30'),
(14, 3, 'delete_user', 'Deleted user account #12 (Campus Officials)', '2026-11-25 14:20:38'),
(15, 3, 'delete_user', 'Deleted user account #11 (staff Ovplia)', '2026-11-25 14:20:43'),
(16, 3, 'delete_user', 'Deleted user account #13 (BOR Secrectary)', '2026-11-25 14:20:47'),
(17, 3, 'delete_user', 'Deleted user account #10 (Campus Coordinator)', '2026-11-25 14:20:51'),
(18, 3, 'delete_user', 'Deleted user account #2 (Sherwin John Vizconde)', '2026-11-28 12:23:06'),
(19, 3, 'create_user', 'Created new super admin account #16 (Super Admin)', '2026-11-28 12:26:57'),
(20, 3, 'update_user', 'Updated user account #16 (Super Admin)', '2026-11-28 12:29:49'),
(21, 3, 'update_user', 'Updated user account #7 (Kurt Ian Lucas)', '2026-11-29 13:30:50'),
(22, 3, 'update_office_role', 'Updated the Role of the Internationalization Office page (public website): role text, contact information and 1 staff in the functional organization', '2026-12-06 10:43:52'),
(23, 3, 'update_user', 'Updated user account #7 (Kurt Ian Lucas)', '2026-12-06 11:56:26'),
(24, 3, 'update_office_role', 'Updated the Role of the Internationalization Office page (public website): role text, contact information and 1 staff in the functional organization', '2026-12-08 13:10:53'),
(25, 3, 'update_office_role', 'Updated the Role of the Internationalization Office page (public website): role text, contact information and 0 staff in the functional organization', '2026-12-08 13:35:28'),
(26, 3, 'Update Website & Portal Content', 'Changed: Small label above the title', '2026-12-08 14:05:36'),
(27, 3, 'create_user', 'Created new admin account #19 (test test)', '2026-12-15 02:44:53'),
(28, 3, 'update_user', 'Updated user account #19 (test test)', '2026-12-17 15:59:15'),
(29, 3, 'delete_user', 'Deleted user account #20 (TEST TEST)', '2026-12-20 15:06:06'),
(30, 3, 'update_user', 'Updated user account #21 (Hiro Tanaka)', '2026-12-20 15:30:13'),
(31, 3, 'update_user', 'Updated user account #15 (Litodane Llnones)', '2026-12-21 15:00:49');

-- --------------------------------------------------------

--
-- Table structure for table `campuses`
--

CREATE TABLE `campuses` (
  `id` int(10) UNSIGNED NOT NULL,
  `campus_name` varchar(150) NOT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `campuses`
--

INSERT INTO `campuses` (`id`, `campus_name`, `status`, `created_at`) VALUES
(5, 'Open University Systems (OUS)', 'active', '2026-11-25 12:59:25'),
(6, 'School of Advanced Studies (SAS)', 'active', '2026-11-25 12:59:25'),
(8, 'Alaminos Campus', 'active', '2026-11-29 05:54:07'),
(9, 'Asingan Campus', 'active', '2026-11-29 05:54:07'),
(10, 'Bayambang Campus', 'active', '2026-11-29 05:54:07'),
(11, 'Binmaley Campus', 'active', '2026-11-29 05:54:07'),
(12, 'Infanta Campus', 'active', '2026-11-29 05:54:07'),
(13, 'Lingayen Campus', 'active', '2026-11-29 05:54:07'),
(14, 'San Carlos Campus', 'active', '2026-11-29 05:54:07'),
(15, 'Sta. Maria Campus', 'active', '2026-11-29 05:54:07'),
(16, 'Urdaneta Campus', 'active', '2026-11-29 05:54:07');

-- --------------------------------------------------------

--
-- Table structure for table `countries`
--

CREATE TABLE `countries` (
  `id` int(11) NOT NULL,
  `country_name` varchar(100) NOT NULL,
  `country_code` varchar(10) DEFAULT NULL,
  `continent` varchar(50) DEFAULT NULL,
  `status` enum('Active','Inactive') DEFAULT 'Active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `countries`
--

INSERT INTO `countries` (`id`, `country_name`, `country_code`, `continent`, `status`, `created_at`) VALUES
(2, 'Philippines', NULL, NULL, 'Active', '2026-11-06 17:17:41'),
(5, 'Vietnam', NULL, NULL, 'Active', '2026-11-15 03:05:16'),
(6, 'Thailand', NULL, NULL, 'Active', '2026-11-25 04:48:24'),
(10, 'Indonesia', NULL, NULL, 'Active', '2026-12-14 14:11:18'),
(11, 'Malaysia', NULL, NULL, 'Active', '2026-12-14 14:11:18'),
(12, 'South Korea', NULL, NULL, 'Active', '2026-12-14 14:11:18');

-- --------------------------------------------------------

--
-- Table structure for table `countries_addresses`
--

CREATE TABLE `countries_addresses` (
  `id` int(11) NOT NULL,
  `country_name` varchar(100) NOT NULL,
  `region` varchar(100) DEFAULT NULL,
  `province` varchar(100) DEFAULT NULL,
  `city` varchar(100) DEFAULT NULL,
  `postal_code` varchar(20) DEFAULT NULL,
  `street_address` text DEFAULT NULL,
  `status` enum('active','inactive') DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `countries_addresses`
--

INSERT INTO `countries_addresses` (`id`, `country_name`, `region`, `province`, `city`, `postal_code`, `street_address`, `status`, `created_at`) VALUES
(1, 'Philippines', 'Region I - Ilocos Region', 'Pangasinan', 'San Carlos', NULL, '', 'active', '2026-11-07 11:19:07'),
(2, 'Vietnam', 'sdgsg', 'efsdgs', '', 'rert', 'dfdgfd', 'active', '2026-11-15 02:49:26'),
(3, 'Thailand', 'Central Thailand', 'Chiang Mai', '', '0000', 'Shangmai, Central Thailand, 0000, Thailand', 'active', '2026-11-25 01:37:28'),
(5, 'Philippines', 'Ilocos Region', 'Pangasinan', 'Bayambang', '2324', 'San Carlos, Pangasinan, Ilocos Region, 0200, Philippines', 'active', '2026-11-25 10:43:51'),
(6, 'Indonesia', '', 'Kepulauan Riau', '', '', 'Kepulauan Riau, Indonesia', 'active', '2026-11-29 13:12:09'),
(7, 'Bangladesh', '', 'Chuadanga District', '', '', 'Chuadanga District, Bangladesh', 'active', '2026-12-17 15:36:53');

-- --------------------------------------------------------

--
-- Table structure for table `deadlines`
--

CREATE TABLE `deadlines` (
  `id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `due_date` date NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `degree_programs`
--

CREATE TABLE `degree_programs` (
  `id` int(10) UNSIGNED NOT NULL,
  `campus_id` int(10) UNSIGNED NOT NULL,
  `program_name` varchar(200) NOT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `degree_programs`
--

INSERT INTO `degree_programs` (`id`, `campus_id`, `program_name`, `status`, `created_at`) VALUES
(1, 10, 'Bachelor of Science in Information Technology', 'active', '2026-11-25 12:59:25'),
(3, 6, 'Master of Arts in Education', 'active', '2026-11-25 12:59:25'),
(5, 15, 'BSEd Math', 'active', '2026-12-14 14:11:18'),
(6, 15, 'BSEd English', 'active', '2026-12-14 14:11:18'),
(7, 15, 'BSA', 'active', '2026-12-14 14:11:18'),
(8, 15, 'BSABM', 'active', '2026-12-14 14:11:18'),
(9, 15, 'BSABE', 'active', '2026-12-14 14:11:18'),
(10, 13, 'BSBA OM', 'active', '2026-12-14 14:11:18'),
(11, 13, 'BIT Auto', 'active', '2026-12-14 14:11:18'),
(12, 13, 'BIT Electrical', 'active', '2026-12-14 14:11:18'),
(13, 13, 'BIT FSM', 'active', '2026-12-14 14:11:18'),
(14, 13, 'AB Econ', 'active', '2026-12-14 14:11:18'),
(15, 13, 'BTLEd HE', 'active', '2026-12-14 14:11:18'),
(16, 13, 'BTVTEd FSM', 'active', '2026-12-14 14:11:18'),
(17, 13, 'BTVTEd GFD', 'active', '2026-12-14 14:11:18'),
(18, 13, 'BS Bio', 'active', '2026-12-14 14:11:18'),
(19, 13, 'BSCS', 'active', '2026-12-14 14:11:18'),
(20, 13, 'BST', 'active', '2026-12-14 14:11:18'),
(21, 13, 'BSND', 'active', '2026-12-14 14:11:18'),
(22, 13, 'BSSW', 'active', '2026-12-14 14:11:18'),
(23, 13, 'BS Math CIT', 'active', '2026-12-14 14:11:18'),
(24, 13, 'BS Math Pure', 'active', '2026-12-14 14:11:18'),
(25, 13, 'BS Math Stat', 'active', '2026-12-14 14:11:18'),
(26, 13, 'BIT Drafting', 'active', '2026-12-14 14:11:18'),
(27, 13, 'BIT Electronics', 'active', '2026-12-14 14:11:18'),
(28, 13, 'BIT GFD', 'active', '2026-12-14 14:11:18'),
(29, 13, 'BIT Mechanical', 'active', '2026-12-14 14:11:18'),
(30, 9, 'BSIT', 'active', '2026-12-14 14:11:18'),
(31, 9, 'BTLEd', 'active', '2026-12-14 14:11:18'),
(32, 12, 'BEEd', 'active', '2026-12-14 14:11:18'),
(33, 10, 'BPEd', 'active', '2026-12-14 14:11:18'),
(34, 10, 'BSN', 'active', '2026-12-14 14:11:18'),
(35, 10, 'BPA', 'active', '2026-12-14 14:11:18'),
(36, 10, 'BSIT Web/Mobile', 'active', '2026-12-14 14:11:18'),
(37, 10, 'BSIT Data Analytics', 'active', '2026-12-14 14:11:18'),
(38, 11, 'BSFAS', 'active', '2026-12-14 14:11:18'),
(39, 11, 'BSES', 'active', '2026-12-14 14:11:18'),
(40, 11, 'BSCrim', 'active', '2026-12-14 14:11:18');

-- --------------------------------------------------------

--
-- Table structure for table `documents`
--

CREATE TABLE `documents` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `application_id` int(11) DEFAULT NULL,
  `requirement_id` int(11) DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `file_type` varchar(50) DEFAULT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `status` varchar(50) DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `faculty`
--

CREATE TABLE `faculty` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `employee_id_number` varchar(50) DEFAULT NULL,
  `department` varchar(150) DEFAULT NULL,
  `position` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `faculty`
--

INSERT INTO `faculty` (`id`, `user_id`, `employee_id_number`, `department`, `position`, `created_at`) VALUES
(1, 15, 'PENDING-15', 'BS Information Technology major in Web and Mobile Technologies', 'Instructor', '2026-12-06 11:51:41');

-- --------------------------------------------------------

--
-- Table structure for table `faculty_records`
--

CREATE TABLE `faculty_records` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `employee_id_number` varchar(30) NOT NULL,
  `campus_id` int(11) DEFAULT NULL,
  `department` varchar(150) NOT NULL,
  `academic_rank` varchar(80) NOT NULL,
  `designation` varchar(150) DEFAULT NULL,
  `employment_status` enum('Permanent','Temporary','Contract of Service','Part-time') NOT NULL DEFAULT 'Permanent',
  `highest_degree` varchar(150) DEFAULT NULL,
  `specialization` varchar(150) DEFAULT NULL,
  `date_hired` date DEFAULT NULL,
  `years_in_service` tinyint(3) UNSIGNED DEFAULT NULL,
  `contact_number` varchar(20) DEFAULT NULL,
  `status` enum('active','inactive','retired') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `faculty_records`
--

INSERT INTO `faculty_records` (`id`, `user_id`, `employee_id_number`, `campus_id`, `department`, `academic_rank`, `designation`, `employment_status`, `highest_degree`, `specialization`, `date_hired`, `years_in_service`, `contact_number`, `status`, `created_at`, `updated_at`) VALUES
(1, 15, 'PENDING-15', NULL, 'BS Information Technology major in Web and Mobile Technologies', 'Instructor', NULL, 'Permanent', NULL, NULL, NULL, NULL, NULL, 'active', '2026-12-06 11:49:13', '2026-12-06 11:49:13');

-- --------------------------------------------------------

--
-- Table structure for table `forms`
--

CREATE TABLE `forms` (
  `id` int(11) NOT NULL,
  `form_name` varchar(255) DEFAULT NULL,
  `form_type` varchar(100) DEFAULT NULL,
  `post_program_item` varchar(30) DEFAULT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `status` enum('active','inactive') DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `form_schema` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`form_schema`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `forms`
--

INSERT INTO `forms` (`id`, `form_name`, `form_type`, `post_program_item`, `file_path`, `status`, `created_at`, `form_schema`) VALUES
(1, 'Applicant Information Form', 'online', NULL, NULL, 'active', '2026-11-07 11:26:50', NULL),
(2, 'Travel Authorization Request', 'online', NULL, NULL, 'active', '2026-11-07 11:28:46', '[\r\n        {\"type\": \"text\", \"name\": \"destination\", \"label\": \"Destination Country\", \"required\": true, \"placeholder\": \"e.g. Vietnam\"},\r\n        {\"type\": \"date\", \"name\": \"departure_date\", \"label\": \"Departure Date\", \"required\": true},\r\n        {\"type\": \"select\", \"name\": \"travel_type\", \"label\": \"Type of Travel\", \"required\": true, \"options\": [\"Student Exchange\", \"Faculty Exchange\", \"Internship\", \"Conference\"]},\r\n        {\"type\": \"textarea\", \"name\": \"purpose\", \"label\": \"Purpose of Travel\", \"required\": true, \"placeholder\": \"Briefly explain the reason for your travel\"},\r\n        {\"type\": \"checkbox\", \"name\": \"agreement\", \"label\": \"I confirm that all information provided is accurate.\", \"required\": true}\r\n    ]');

-- --------------------------------------------------------

--
-- Table structure for table `form_submissions`
--

CREATE TABLE `form_submissions` (
  `id` int(11) NOT NULL,
  `form_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `answers` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`answers`)),
  `status` enum('draft','submitted','approved') DEFAULT 'submitted',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `gallery_photos`
--

CREATE TABLE `gallery_photos` (
  `id` int(11) NOT NULL,
  `file_path` varchar(255) NOT NULL,
  `caption` varchar(255) DEFAULT NULL,
  `activity_date` date DEFAULT NULL,
  `show_in_hero` tinyint(1) NOT NULL DEFAULT 1,
  `status` enum('published','hidden') NOT NULL DEFAULT 'published',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `gallery_photos`
--

INSERT INTO `gallery_photos` (`id`, `file_path`, `caption`, `activity_date`, `show_in_hero`, `status`, `created_at`) VALUES
(1, 'uploads/gallery/4ea62a3223271919d3a2016267fd7e53.webp', NULL, NULL, 1, 'published', '2026-12-08 13:01:22');

-- --------------------------------------------------------

--
-- Table structure for table `history_milestones`
--

CREATE TABLE `history_milestones` (
  `id` int(11) NOT NULL,
  `year_label` varchar(20) NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `history_milestones`
--

INSERT INTO `history_milestones` (`id`, `year_label`, `title`, `description`, `sort_order`) VALUES
(1, 'dsdsdfs', 'sdfs', 'ssdfjsbfkasdfnlKSDNASFLNAS.FLNKEWEFLKWNELF', 0);

-- --------------------------------------------------------

--
-- Table structure for table `inbound_participants`
--

CREATE TABLE `inbound_participants` (
  `id` int(11) NOT NULL,
  `first_name` varchar(120) DEFAULT NULL,
  `last_name` varchar(120) DEFAULT NULL,
  `full_name` varchar(200) DEFAULT NULL,
  `institution` varchar(255) DEFAULT NULL,
  `country_id` int(11) DEFAULT NULL,
  `participant_type` enum('Student','Faculty','Non-Teaching') NOT NULL DEFAULT 'Student',
  `program_id` int(11) DEFAULT NULL,
  `arrival_date` date DEFAULT NULL,
  `departure_date` date DEFAULT NULL,
  `narrative_report` varchar(255) DEFAULT NULL,
  `evaluation_report` varchar(255) DEFAULT NULL,
  `photos` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`photos`)),
  `notes` text DEFAULT NULL,
  `status` enum('Ongoing','Completed') NOT NULL DEFAULT 'Ongoing',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `created_by` int(11) DEFAULT NULL,
  `home_institution` varchar(255) DEFAULT NULL,
  `country_name` varchar(120) DEFAULT NULL,
  `narrative_report_path` varchar(500) DEFAULT NULL,
  `evaluation_path` varchar(500) DEFAULT NULL,
  `email` varchar(150) DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL,
  `arrived_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `inbound_participants`
--

INSERT INTO `inbound_participants` (`id`, `first_name`, `last_name`, `full_name`, `institution`, `country_id`, `participant_type`, `program_id`, `arrival_date`, `departure_date`, `narrative_report`, `evaluation_report`, `photos`, `notes`, `status`, `created_at`, `created_by`, `home_institution`, `country_name`, `narrative_report_path`, `evaluation_path`, `email`, `user_id`, `arrived_at`) VALUES
(3, 'Hiro', 'Tanaka', NULL, NULL, NULL, 'Faculty', 13, '2026-12-17', '2027-02-18', NULL, NULL, NULL, 'Sample record for testing the inbound portal.', 'Ongoing', '2026-12-20 15:18:21', NULL, 'Kyoto University', 'Japan', NULL, NULL, 'sample.inbound@psu-test.local', 21, NULL),
(4, 'test', 'test', NULL, NULL, NULL, 'Faculty', NULL, NULL, NULL, NULL, NULL, NULL, '', 'Ongoing', '2026-12-20 15:38:43', 3, 'Nam', 'Thailand', NULL, NULL, 'test@gmail.com', 22, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `non_teaching`
--

CREATE TABLE `non_teaching` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `employee_id_number` varchar(30) NOT NULL,
  `department` varchar(150) NOT NULL,
  `position` varchar(150) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `non_teaching_personnel`
--

CREATE TABLE `non_teaching_personnel` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `employee_id_number` varchar(30) NOT NULL,
  `campus_id` int(11) DEFAULT NULL,
  `office_unit` varchar(150) NOT NULL,
  `position` varchar(150) NOT NULL,
  `employment_status` enum('Permanent','Temporary','Casual','Contract of Service','Job Order') NOT NULL DEFAULT 'Permanent',
  `date_hired` date DEFAULT NULL,
  `years_in_service` tinyint(3) UNSIGNED DEFAULT NULL,
  `supervisor_name` varchar(150) DEFAULT NULL,
  `contact_number` varchar(20) DEFAULT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `type` enum('application','approval','rejected','document','reminder','announcement','mobility','system') NOT NULL DEFAULT 'system',
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `link` varchar(255) DEFAULT NULL,
  `dedupe_key` varchar(120) DEFAULT NULL,
  `is_read` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `notifications`
--

INSERT INTO `notifications` (`id`, `user_id`, `type`, `title`, `message`, `link`, `dedupe_key`, `is_read`, `created_at`) VALUES
(1, 2, '', 'New Application Received', 'Julio Obero submitted an application for IZN Exchange Student 2026.', NULL, NULL, 1, '2026-11-06 17:17:41'),
(2, 4, '', 'Application Approved', 'Congratulations! Your application for IZN Exchange Student 2026 has been approved.', NULL, NULL, 1, '2026-11-06 17:17:41'),
(3, 2, '', 'New Application Received', 'Julio Obero submitted an application for sddf.', NULL, NULL, 1, '2026-11-07 15:12:28'),
(4, 3, '', 'New Application Received', 'Julio Obero submitted an application for sddf.', NULL, NULL, 1, '2026-11-07 15:12:28'),
(5, 7, '', 'New Application Received', 'Julio Obero submitted an application for sddf.', NULL, NULL, 0, '2026-11-07 15:12:28'),
(6, 2, '', 'New Application Received', 'Julio Obero submitted an application for IZN Exchange Student 2028.', NULL, NULL, 1, '2026-11-07 16:56:16'),
(7, 3, '', 'New Application Received', 'Julio Obero submitted an application for IZN Exchange Student 2028.', NULL, NULL, 1, '2026-11-07 16:56:16'),
(8, 7, '', 'New Application Received', 'Julio Obero submitted an application for IZN Exchange Student 2028.', NULL, NULL, 0, '2026-11-07 16:56:16'),
(9, 4, 'rejected', 'Application Rejected', 'We regret to inform you that your application for sddf was not approved. Please review the details provided by the Internationalization Office.', NULL, NULL, 1, '2026-11-09 05:46:39'),
(10, 4, 'rejected', 'Application Rejected', 'We regret to inform you that your application for IZN Exchange Student 2026 was not approved. Please review the details provided by the Internationalization Office.', NULL, NULL, 1, '2026-11-10 14:02:51'),
(11, 4, 'rejected', 'Application Rejected', 'We regret to inform you that your application for IZN Exchange Student 2028 was not approved. Please review the details provided by the Internationalization Office.', NULL, NULL, 1, '2026-11-10 14:40:54'),
(12, 2, '', 'New Application Received', 'Wendy Alyssa Latorre submitted an application for Faculty Exchange 2027.', NULL, NULL, 0, '2026-11-16 08:06:15'),
(13, 3, '', 'New Application Received', 'Wendy Alyssa Latorre submitted an application for Faculty Exchange 2027.', NULL, NULL, 1, '2026-11-16 08:06:15'),
(14, 7, '', 'New Application Received', 'Wendy Alyssa Latorre submitted an application for Faculty Exchange 2027.', NULL, NULL, 0, '2026-11-16 08:06:15'),
(15, 2, '', 'New Application Received', 'Wendy Alyssa Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 0, '2026-11-22 15:41:56'),
(16, 3, '', 'New Application Received', 'Wendy Alyssa Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 1, '2026-11-22 15:41:56'),
(17, 7, '', 'New Application Received', 'Wendy Alyssa Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 0, '2026-11-22 15:41:56'),
(18, 3, 'rejected', 'Application Rejected', 'We regret to inform you that your application for IZN student exchange 2027 was not approved. Please review the details provided by the Internationalization Office.', NULL, NULL, 1, '2026-11-22 15:44:44'),
(19, 3, 'rejected', 'Application Rejected', 'Your application was rejected.', NULL, NULL, 1, '2026-11-22 15:44:44'),
(20, 2, '', 'New Application Received', 'Wendy Alyssa Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 0, '2026-11-22 15:45:25'),
(21, 3, '', 'New Application Received', 'Wendy Alyssa Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 1, '2026-11-22 15:45:25'),
(22, 7, '', 'New Application Received', 'Wendy Alyssa Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 0, '2026-11-22 15:45:25'),
(23, 3, 'rejected', 'Application Rejected', 'We regret to inform you that your application for IZN student exchange 2027 was not approved. Please review the details provided by the Internationalization Office.', NULL, NULL, 1, '2026-11-22 15:48:58'),
(24, 3, 'rejected', 'Application Rejected', 'Your application was rejected.', NULL, NULL, 1, '2026-11-22 15:48:58'),
(25, 2, '', 'New Application Received', 'Wendy Alyssa Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 0, '2026-11-22 15:49:14'),
(26, 3, '', 'New Application Received', 'Wendy Alyssa Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 1, '2026-11-22 15:49:14'),
(27, 7, '', 'New Application Received', 'Wendy Alyssa Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 0, '2026-11-22 15:49:14'),
(28, 2, '', 'New Application Received', 'Wendy Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 0, '2026-11-22 15:52:37'),
(29, 3, '', 'New Application Received', 'Wendy Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 1, '2026-11-22 15:52:37'),
(30, 7, '', 'New Application Received', 'Wendy Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 0, '2026-11-22 15:52:37'),
(31, 3, 'rejected', 'Application Rejected', 'We regret to inform you that your application for IZN student exchange 2027 was not approved. Please review the details provided by the Internationalization Office.', NULL, NULL, 1, '2026-11-22 15:55:02'),
(32, 3, 'rejected', 'Application Rejected', 'Your application was rejected.', NULL, NULL, 1, '2026-11-22 15:55:02'),
(33, 9, 'rejected', 'Application Rejected', 'We regret to inform you that your application for IZN student exchange 2027 was not approved. Please review the details provided by the Internationalization Office.', NULL, NULL, 1, '2026-11-22 15:55:07'),
(34, 9, 'rejected', 'Application Rejected', 'Your application was rejected.', NULL, NULL, 1, '2026-11-22 15:55:07'),
(35, 2, '', 'New Application Received', 'Wendy Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 0, '2026-11-22 16:07:58'),
(36, 3, '', 'New Application Received', 'Wendy Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 1, '2026-11-22 16:07:58'),
(37, 7, '', 'New Application Received', 'Wendy Latorre submitted an application for IZN student exchange 2027.', NULL, NULL, 0, '2026-11-22 16:07:58'),
(38, 9, '', 'Application Approved', 'Congratulations! Your application for IZN student exchange 2027 has been approved. You may now proceed with the next requirements.', NULL, NULL, 1, '2026-11-22 17:35:24'),
(39, 9, 'approval', 'Application Approved', 'Your application has been approved.', NULL, NULL, 1, '2026-11-22 17:35:24'),
(40, 2, '', 'New Application Received', 'Litodane Llnones submitted an application for Faculty Exchange 2027.', NULL, NULL, 0, '2026-11-25 02:20:17'),
(41, 3, '', 'New Application Received', 'Litodane Llnones submitted an application for Faculty Exchange 2027.', NULL, NULL, 1, '2026-11-25 02:20:17'),
(42, 7, '', 'New Application Received', 'Litodane Llnones submitted an application for Faculty Exchange 2027.', NULL, NULL, 0, '2026-11-25 02:20:17'),
(43, 9, 'document', 'Document Approved', 'Your travel for IZN student exchange 2027 was approved by the Internationalization Office.', NULL, NULL, 1, '2026-12-04 14:35:16'),
(44, 9, 'document', 'Document Approved', 'Your 3 for IZN student exchange 2027 was approved by the Internationalization Office.', NULL, NULL, 1, '2026-12-04 14:35:20'),
(45, 9, 'document', 'Document Approved', 'Your 2 for IZN student exchange 2027 was approved by the Internationalization Office.', NULL, NULL, 1, '2026-12-04 14:35:24'),
(46, 9, 'document', 'Document Approved', 'Your 1 for IZN student exchange 2027 was approved by the Internationalization Office.', NULL, NULL, 1, '2026-12-04 14:35:26'),
(47, 9, 'reminder', 'Incomplete Requirements', 'IZN student exchange 2027: 1 required item is still missing or needs attention: Passport information.', '?page=documents&application=10', 'missing:10:approved:2026-49', 1, '2026-12-06 12:37:06'),
(48, 9, 'announcement', 'Announcement: HUSH HUSH', 'In this town (Until Dec 15, 2026.)', '../public/website.php#announcements', 'announcement:1', 1, '2026-12-06 12:37:06'),
(57, 9, 'reminder', 'Incomplete Requirements', 'IZN student exchange 2027: 1 required item is still missing or needs attention: Passport information.', '?page=documents&application=10', 'missing:10:approved:2026-50', 1, '2026-12-08 12:36:33'),
(59, 15, 'document', 'Document Approved', 'Your travel for Faculty Exchange 2027 was approved by the Internationalization Office.', '?page=documents&application=12#req-2', NULL, 1, '2026-12-08 14:36:25'),
(62, 17, 'announcement', 'Invitation: New Program Open', 'FC 2027 is now open for applications until Jan 01, 2027. You are eligible to apply.', '?page=program_detail&id=8', 'program_open:8', 1, '2026-12-09 08:27:44'),
(63, 17, 'announcement', 'Announcement: HUSH HUSH', 'In this town (Until Dec 15, 2026.)', '../public/website.php#announcements', 'announcement:1', 0, '2026-12-09 08:27:44'),
(64, 3, 'application', 'New Application Received', 'Janice Francisco submitted an application for FC 2027.', NULL, NULL, 0, '2026-12-09 08:29:47'),
(65, 7, 'application', 'New Application Received', 'Janice Francisco submitted an application for FC 2027.', NULL, NULL, 0, '2026-12-09 08:29:47'),
(66, 16, 'application', 'New Application Received', 'Janice Francisco submitted an application for FC 2027.', NULL, NULL, 0, '2026-12-09 08:29:47'),
(82, 9, 'reminder', 'Incomplete Requirements', 'IZN student exchange 2027: 1 required item is still missing or needs attention: Passport information.', '?page=documents&application=10', 'missing:10:approved:2026-51', 1, '2026-12-14 08:54:41'),
(86, 3, 'system', 'Travel Information Request', 'Wendy Latorre requested: Passport details for IZN student exchange 2027. [user #9 / app #10 / passport]', NULL, NULL, 0, '2026-12-14 09:06:17'),
(87, 7, 'system', 'Travel Information Request', 'Wendy Latorre requested: Passport details for IZN student exchange 2027. [user #9 / app #10 / passport]', NULL, NULL, 0, '2026-12-14 09:06:17'),
(88, 16, 'system', 'Travel Information Request', 'Wendy Latorre requested: Passport details for IZN student exchange 2027. [user #9 / app #10 / passport]', NULL, NULL, 0, '2026-12-14 09:06:17'),
(119, 18, 'announcement', 'Announcement: HUSH HUSH', 'In this town (Until Dec 15, 2026.)', '../public/website.php#announcements', 'announcement:1', 1, '2026-12-15 01:51:12'),
(120, 3, 'application', 'New Application Received', 'kurt lucas submitted an application for IZN student exchange 2027.', NULL, NULL, 0, '2026-12-15 01:54:23'),
(121, 7, 'application', 'New Application Received', 'kurt lucas submitted an application for IZN student exchange 2027.', NULL, NULL, 0, '2026-12-15 01:54:23'),
(122, 16, 'application', 'New Application Received', 'kurt lucas submitted an application for IZN student exchange 2027.', NULL, NULL, 0, '2026-12-15 01:54:23'),
(124, 18, 'approval', 'Application Approved', 'Congratulations! Your application for IZN student exchange 2027 has been approved. Your document checklist is now open: please upload your requirements.', '?page=documents&application=14', NULL, 0, '2026-12-15 02:02:32'),
(125, 18, 'document', 'Document Approved', 'Your faculty for IZN student exchange 2027 was approved by the Internationalization Office.', '?page=documents&application=14#req-5', NULL, 0, '2026-12-15 02:03:07'),
(126, 18, 'document', 'Document Approved', 'Your student for IZN student exchange 2027 was approved by the Internationalization Office.', '?page=documents&application=14#req-6', NULL, 0, '2026-12-15 02:03:11'),
(127, 18, 'document', 'Document Approved', 'Your travel for IZN student exchange 2027 was approved by the Internationalization Office.', '?page=documents&application=14#req-3', NULL, 0, '2026-12-15 02:03:15'),
(128, 9, 'announcement', 'Invitation: New Program Open', 'Exchange Program is now open for applications until Dec 30, 2026. You are eligible to apply.', '?page=program_detail&id=12', 'program_open:12', 1, '2026-12-17 08:58:25'),
(132, 17, 'approval', 'Application Approved', 'Congratulations! Your application for FC 2027 has been approved. Your document checklist is now open: please upload your requirements.', '?page=documents&application=13', NULL, 0, '2026-12-17 15:56:59'),
(149, 20, 'mobility', 'Welcome to Pangasinan State University', 'You are registered as an inbound participant. You do not need to apply. During and after your stay, submit your narrative report, evaluation and requested documentation on the Post-program page.', '?page=post_program', 'inbound_welcome:2', 1, '2026-12-20 15:01:55'),
(150, 21, 'mobility', 'Welcome to Pangasinan State University', 'You are registered as an inbound participant in Visiting Scholars Program (Sample). You do not need to apply. During and after your stay, submit your narrative report, evaluation and requested documentation on the Post-program page.', NULL, NULL, 1, '2026-12-20 15:18:21'),
(151, 22, 'mobility', 'Welcome to Pangasinan State University', 'You are registered as an inbound participant. You do not need to apply. During and after your stay, submit your narrative report, evaluation and requested documentation on the Post-program page.', '?page=post_program', 'inbound_welcome:4', 1, '2026-12-20 15:38:43'),
(153, 15, 'announcement', 'Invitation: New Program Open', 'Exchange Program is now open for applications until Dec 30, 2026. You are eligible to apply.', '?page=program_detail&id=12', 'program_open:12', 1, '2026-12-21 15:01:15'),
(154, 15, 'reminder', 'Incomplete Requirements', 'Faculty Exchange 2027: 1 required item is still missing or needs attention: test test.', '?page=documents&application=12', 'missing:12:submitted:2026-52', 1, '2026-12-21 15:06:18');

-- --------------------------------------------------------

--
-- Table structure for table `office_functions`
--

CREATE TABLE `office_functions` (
  `id` int(10) UNSIGNED NOT NULL,
  `title` varchar(150) NOT NULL,
  `position` varchar(150) NOT NULL DEFAULT '',
  `description` text NOT NULL,
  `photo` varchar(255) NOT NULL DEFAULT '',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_by` varchar(150) NOT NULL DEFAULT '',
  `updated_by` varchar(150) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `partners`
--

CREATE TABLE `partners` (
  `id` int(11) NOT NULL,
  `institution_name` varchar(255) NOT NULL,
  `country_id` int(11) DEFAULT NULL,
  `address_record_id` int(11) DEFAULT NULL,
  `contact_first_name` varchar(100) DEFAULT NULL,
  `contact_middle_name` varchar(100) DEFAULT NULL,
  `contact_last_name` varchar(100) DEFAULT NULL,
  `contact_email` varchar(150) DEFAULT NULL,
  `agreement_type_id` int(11) DEFAULT NULL,
  `expiry_date` date DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `status` enum('Active','Inactive') DEFAULT 'Active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `created_by` int(11) DEFAULT NULL,
  `tagline` varchar(255) DEFAULT NULL,
  `background` text DEFAULT NULL,
  `offerings` text DEFAULT NULL,
  `collaboration_areas` text DEFAULT NULL,
  `profile_photos` text DEFAULT NULL,
  `brochure_path` varchar(255) DEFAULT NULL,
  `moa_path` varchar(255) DEFAULT NULL,
  `logo_path` varchar(255) DEFAULT NULL,
  `website_url` varchar(500) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `partners`
--

INSERT INTO `partners` (`id`, `institution_name`, `country_id`, `address_record_id`, `contact_first_name`, `contact_middle_name`, `contact_last_name`, `contact_email`, `agreement_type_id`, `expiry_date`, `notes`, `status`, `created_at`, `created_by`, `tagline`, `background`, `offerings`, `collaboration_areas`, `profile_photos`, `brochure_path`, `moa_path`, `logo_path`, `website_url`) VALUES
(78, 'Van Lang University', 5, 2, 'Wendy', '', 'Latorre', 'latorrewendy5@gmail.com', 1, '2028-12-22', 'should fecth the institution name', 'Active', '2026-11-15 03:05:16', NULL, '', '', '', '[]', '[]', NULL, NULL, 'uploads/partners/89c44b88b5f962c7193d84c9f22f14ab.jpg', NULL),
(79, 'sas', 6, 3, 'sa', 's', 'sas', 'sa@gmail.com', 1, '2030-12-12', '', 'Active', '2026-11-29 13:19:47', NULL, 'Thai Land', 't', 't', '[\"trainings\"]', '[]', NULL, NULL, NULL, NULL),
(80, 'fdgafg', 10, 6, 'Test', 'm', 'test', 'sample@example.com', 3, '2026-12-31', '', 'Active', '2026-12-15 02:11:53', NULL, '', '', '', '[\"trainings\",\"conferences\",\"research\",\"staff exchange\"]', '[]', NULL, NULL, 'uploads/partners/fbe0d233046aea54786fb97fba6a88f7.jpg', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `password_resets`
--

CREATE TABLE `password_resets` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `email` varchar(255) NOT NULL,
  `otp_hash` varchar(255) DEFAULT NULL,
  `token_hash` char(64) DEFAULT NULL,
  `attempts` tinyint(3) UNSIGNED DEFAULT 0,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `password_resets`
--

INSERT INTO `password_resets` (`id`, `user_id`, `email`, `otp_hash`, `token_hash`, `attempts`, `expires_at`, `used_at`, `created_at`) VALUES
(1, 9, '23bgu0353_ms@psu.edu.ph', NULL, 'c695246fb1e2e84eb2e911bbdb24b410a2d664bffdec4003ce6c37f234b91fa4', 0, '2026-11-22 16:27:45', '2026-11-22 16:15:56', '2026-11-22 16:12:45'),
(2, 9, '23bgu0353_ms@psu.edu.ph', NULL, '96647b5aca31a31d0e679cab67f6ecacbf560c7cf25db28f9d660063beb12539', 0, '2026-11-22 16:30:56', '2026-11-22 16:17:58', '2026-11-22 16:15:56'),
(3, 9, '23bgu0353_ms@psu.edu.ph', NULL, '3671be42b96f4d07cabbe6c6bd525ea76aeb2d8829dff896065f2f0e8dd31ae8', 0, '2026-11-22 16:32:58', '2026-11-30 14:08:12', '2026-11-22 16:17:58'),
(4, 9, '23bgu0353_ms@psu.edu.ph', NULL, 'ac29d4eeabd3f4c46c41f8ab51988263d27fbe50d7ea23e0bef7e186848f54f8', 0, '2026-11-30 14:18:12', '2026-11-30 14:08:52', '2026-11-30 14:08:12');

-- --------------------------------------------------------

--
-- Table structure for table `post_program_submissions`
--

CREATE TABLE `post_program_submissions` (
  `id` int(11) NOT NULL,
  `application_id` int(11) DEFAULT NULL,
  `inbound_id` int(11) DEFAULT NULL,
  `user_id` int(11) NOT NULL,
  `item` enum('narrative_report','evaluation','certificate','documentation') NOT NULL,
  `file_path` varchar(255) NOT NULL,
  `original_name` varchar(255) DEFAULT NULL,
  `caption` varchar(255) DEFAULT NULL,
  `status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `remark` varchar(500) DEFAULT NULL,
  `uploaded_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `programs`
--

CREATE TABLE `programs` (
  `id` int(11) NOT NULL,
  `program_name` varchar(150) NOT NULL,
  `category_id` int(11) DEFAULT NULL,
  `program_type` varchar(255) DEFAULT NULL,
  `eligible_department` text DEFAULT NULL,
  `eligible_account_type` varchar(50) NOT NULL DEFAULT 'Student',
  `country_id` int(11) DEFAULT NULL,
  `partner_id` int(11) DEFAULT NULL,
  `partner_institution` varchar(255) DEFAULT NULL,
  `agreement_type_id` int(11) DEFAULT NULL,
  `status` enum('Active','Upcoming','Completed','Suspended') DEFAULT 'Active',
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `description` text DEFAULT NULL,
  `slots` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `created_by` int(11) DEFAULT NULL,
  `program_types` text DEFAULT NULL,
  `nature_of_partnership` varchar(255) DEFAULT NULL,
  `eligible_degree_programs` text DEFAULT NULL,
  `eligible_campuses` text DEFAULT NULL,
  `eligible_participant_types` text DEFAULT NULL,
  `mobility_direction` varchar(10) NOT NULL DEFAULT 'outbound',
  `application_start_date` date DEFAULT NULL,
  `application_end_date` date DEFAULT NULL,
  `slots_confirmed` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `programs`
--

INSERT INTO `programs` (`id`, `program_name`, `category_id`, `program_type`, `eligible_department`, `eligible_account_type`, `country_id`, `partner_id`, `partner_institution`, `agreement_type_id`, `status`, `start_date`, `end_date`, `description`, `slots`, `created_at`, `created_by`, `program_types`, `nature_of_partnership`, `eligible_degree_programs`, `eligible_campuses`, `eligible_participant_types`, `mobility_direction`, `application_start_date`, `application_end_date`, `slots_confirmed`) VALUES
(4, 'Faculty Exchange 2027', NULL, 'Faculty', 'All Departments', 'Faculty', 5, 78, NULL, NULL, 'Active', '2026-12-01', '2027-02-01', 'hshshs', 3, '2026-11-15 03:41:24', NULL, NULL, NULL, NULL, NULL, NULL, 'outbound', NULL, NULL, 0),
(5, 'IZN student exchange 2027', NULL, 'Student Exchange', 'All Departments', 'Student', 5, 78, NULL, NULL, 'Upcoming', '2027-10-20', '2027-11-20', 'yrtyr', 2, '2026-11-22 09:36:11', NULL, NULL, NULL, NULL, NULL, NULL, 'outbound', NULL, NULL, 0),
(8, 'FC 2027', NULL, 'Foreign Cultural', 'Bachelor of Science in Information Technology', 'Faculty', 6, 79, 'sas', NULL, 'Active', '2026-11-30', '2027-12-11', 'sads', 5, '2026-11-29 13:27:25', NULL, '[\"Foreign Cultural\"]', 'sa', '[1]', '[10]', '[\"faculty\"]', 'outbound', '2026-12-01', '2027-01-01', 0),
(9, 'FC 2027 Batch 1', NULL, 'Foreign Cultural', 'Bachelor of Science in Information Technology', 'Faculty', 6, 79, 'sas', NULL, 'Upcoming', '2027-11-29', '2027-11-29', 'sads', 5, '2026-11-29 13:28:31', NULL, '[\"Foreign Cultural\"]', 'sa', '[1]', '[10]', '[\"faculty\"]', 'outbound', '2027-11-29', '2027-11-29', 0),
(10, 'FC 2027 Batch 2', NULL, 'Foreign Cultural', 'Bachelor of Science in Information Technology', 'Faculty', 6, 79, 'sas', NULL, 'Upcoming', '2028-12-04', '2028-12-04', 'sads', 5, '2026-12-04 13:11:03', NULL, '[\"Foreign Cultural\"]', 'sa', '[1]', '[10]', '[\"faculty\"]', 'outbound', '2028-12-04', '2028-12-04', 0),
(11, 'IZN Exchange student 2028', NULL, 'Student Exchange', 'BPA', 'Student', 5, 78, 'Van Lang University', NULL, 'Active', '2026-12-25', '2027-01-10', 'program', 3, '2026-12-15 01:42:02', NULL, '[\"Student Exchange\"]', 'sas', '[35]', '[10]', '[\"student\"]', 'outbound', '2016-12-10', '2027-01-10', 0),
(12, 'Exchange Program', NULL, 'Cultural, Faculty, Foreign Cultural, Student Exchange', 'AB Econ, Bachelor of Science in Information Technology, Bachelor of Secondary Education, BEEd, BIT Auto, BIT Drafting, BIT Electrical, BIT Electronics, BIT FSM, BIT GFD, BIT Mechanical, BPA, BPEd, BS Bio, BS Math CIT, BS Math Pure, BS Math Stat, BSA, BSABE, BSABM, BSBA OM, BSCrim, BSCS, BSEd English, BSEd Math, BSES, BSFAS, BSIT, BSIT Data Analytics, BSIT Web/Mobile, BSN, BSND, BSSW, BST, BTLEd, BTLEd HE, BTVTEd FSM, BTVTEd GFD, Master of Arts in Education', 'Both', 10, 80, 'fdgafg', NULL, 'Active', '2027-01-30', '2027-03-31', 'Test', 0, '2026-12-15 02:16:17', NULL, '[\"Cultural\",\"Faculty\",\"Foreign Cultural\",\"Student Exchange\"]', 'MOU', '[30,31,1,35,33,37,36,34,40,39,38,32,2,14,11,26,12,27,13,28,29,18,23,24,25,10,19,21,22,20,15,16,17,3,7,9,8,6,5]', '[8,3,9,2,10,11,12,1,13,5,14,6,15,16,4]', '[\"student\",\"faculty\"]', 'outbound', '2025-11-01', '2026-12-30', 0),
(13, 'Visiting Scholars Program (Sample)', NULL, NULL, NULL, 'Student', NULL, NULL, NULL, NULL, 'Active', '2026-12-13', '2027-03-20', NULL, 0, '2026-12-20 15:18:21', NULL, NULL, NULL, NULL, NULL, NULL, 'Inbound', NULL, NULL, 0);

-- --------------------------------------------------------

--
-- Table structure for table `program_category`
--

CREATE TABLE `program_category` (
  `id` int(11) NOT NULL,
  `category_name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `status` enum('Active','Inactive') DEFAULT 'Active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `program_category`
--

INSERT INTO `program_category` (`id`, `category_name`, `description`, `status`, `created_at`) VALUES
(1, 'Faculty', 'mobility', 'Active', '2026-11-14 14:41:42'),
(2, 'Student Exchange', 'mobility student', 'Active', '2026-11-15 02:53:29'),
(3, 'Cultural', 'Cultural Mobility', 'Active', '2026-11-25 04:41:06'),
(4, 'Foreign Cultural', 'hfgawkawjenlw', 'Active', '2026-11-25 15:06:17');

-- --------------------------------------------------------

--
-- Table structure for table `program_requirements`
--

CREATE TABLE `program_requirements` (
  `id` int(11) NOT NULL,
  `program_id` int(11) NOT NULL,
  `requirement_id` int(11) NOT NULL,
  `form_id` int(11) DEFAULT NULL,
  `applicant_type` enum('student','faculty','non-teaching') NOT NULL DEFAULT 'student',
  `requirement_category` enum('program','travel') NOT NULL DEFAULT 'program',
  `is_required` tinyint(1) DEFAULT 1,
  `template_path` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `requirement_file` varchar(255) DEFAULT NULL,
  `submit_with_application` tinyint(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `program_requirements`
--

INSERT INTO `program_requirements` (`id`, `program_id`, `requirement_id`, `form_id`, `applicant_type`, `requirement_category`, `is_required`, `template_path`, `created_at`, `requirement_file`, `submit_with_application`) VALUES
(11, 8, 6, NULL, 'student', 'program', 1, 'uploads/requirement_templates/sir-kim-comments_31f3c630.pdf', '2026-12-21 15:03:20', NULL, 1),
(12, 9, 6, NULL, 'student', 'program', 1, 'uploads/requirement_templates/sir-kim-comments_31f3c630.pdf', '2026-12-21 15:03:20', NULL, 1),
(13, 10, 6, NULL, 'student', 'program', 1, 'uploads/requirement_templates/sir-kim-comments_31f3c630.pdf', '2026-12-21 15:03:20', NULL, 1),
(14, 4, 7, NULL, 'student', 'program', 1, 'uploads/requirement_templates/sir-kim-comments_7a9e0d72.pdf', '2026-12-21 15:06:08', NULL, 1),
(15, 4, 7, NULL, 'faculty', 'program', 1, 'uploads/requirement_templates/sir-kim-comments_7a9e0d72.pdf', '2026-12-21 15:06:08', NULL, 1),
(16, 4, 7, NULL, 'non-teaching', 'program', 1, 'uploads/requirement_templates/sir-kim-comments_7a9e0d72.pdf', '2026-12-21 15:06:08', NULL, 1);

-- --------------------------------------------------------

--
-- Table structure for table `requirements`
--

CREATE TABLE `requirements` (
  `id` int(11) NOT NULL,
  `requirement_name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `requirements`
--

INSERT INTO `requirements` (`id`, `requirement_name`, `description`, `created_at`) VALUES
(6, 'Test', NULL, '2026-12-21 15:03:20'),
(7, 'test test', NULL, '2026-12-21 15:06:08');

-- --------------------------------------------------------

--
-- Table structure for table `requirements_library`
--

CREATE TABLE `requirements_library` (
  `id` int(11) NOT NULL,
  `requirement_name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `settings`
--

CREATE TABLE `settings` (
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `settings`
--

INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES
('about_contact_address', 'Alvear St., Poblacion, Lingayen, 2401 Pangasinan'),
('about_contact_email', 'ovplia@psu.edu.ph'),
('about_contact_facebook', 'https://www.facebook.com/OVPLIA'),
('about_contact_hours', 'Monday to Friday, 8:00 AM to 5:00 PM'),
('about_contact_phone', '(075) 632-6513'),
('about_history', 'Pangasinan State University set up its International Affairs Office in 2013, under University President Dr. Victoriano C. Estira, with Dr. Sally A. Jarin as its first director.\n\nThe office forged PSU\'s first international partnership with Maejo University in Thailand, and a sisterhood with Soka University in Japan soon followed. More partners came from Thailand, Taiwan, Malaysia and Nigeria, and PSU held International Academic Summits in 2014, 2016 and 2019 together with SEAMEO-INNOTECH and its partner universities.\n\nUnder the 6th University President, Dr. Dexter R. Buted, PSU joined international networks such as AUAP, UMAP, SEAMEO and SEAMEO-INNOTECH, and in 2017 approved an international internship program. In 2019 alone, the SEA-TVET and SEA-Teacher programs sent 136 PSU students abroad and brought 224 international students to PSU.\n\nThe office has since grown to 159 international linkages. Today the University\'s local and international linkages are led by the Office of the Vice President for Local and International Affairs (OVPLIA).'),
('about_mission', ''),
('about_office_role', 'Through the Office of the Vice President for Local and International Affairs (OVPLIA), Pangasinan State University builds global engagement and brings an international dimension to campus life. The office:\n• forms and maintains partnerships with universities and institutions abroad\n• opens study abroad, exchange and cultural immersion opportunities for students and faculty\n• supports international research collaboration\n• helps prepare PSU students and faculty to compete professionally on the global stage'),
('about_office_role_updated_at', '2026-12-08 14:35:28'),
('about_office_role_updated_by', 'Wendy Alyssa'),
('about_org_staff', '[]'),
('about_vision', 'To be a leading industry-driven State University in the ASEAN region by 2030.'),
('academic_year', '2026-2027'),
('allow_registration', '0'),
('email_verification', '1'),
('login_attempts', '5'),
('maintenance_message', ''),
('maintenance_mode', '0'),
('organization', 'Pangasinan State University'),
('password_length', '8'),
('portal_faculty_ranks', ''),
('portal_intro_applications', ''),
('portal_intro_home', ''),
('portal_intro_notifications', ''),
('portal_intro_partners', ''),
('portal_intro_programs', ''),
('portal_intro_schedule', ''),
('portal_intro_travel', ''),
('portal_passport_months', ''),
('portal_year_levels', ''),
('pp_certificate_help', ''),
('pp_certificate_label', ''),
('pp_documentation_help', ''),
('pp_documentation_label', ''),
('pp_evaluation_help', ''),
('pp_evaluation_label', ''),
('pp_in_documentation_help', ''),
('pp_in_documentation_label', ''),
('pp_in_evaluation_help', ''),
('pp_in_narrative_report_help', ''),
('pp_narrative_report_help', ''),
('pp_narrative_report_label', ''),
('semester', 'First Semester'),
('session_timeout', '30'),
('site_content_updated_at', '2026-12-08 15:05:36'),
('site_content_updated_by', 'Wendy Alyssa'),
('smtp_email', ''),
('smtp_host', ''),
('smtp_port', ''),
('smtp_sender', ''),
('system_name', 'PSU Internationalization Management System'),
('web_about_intro', ''),
('web_cta_inbound', ''),
('web_cta_text', ''),
('web_cta_title', ''),
('web_faq', ''),
('web_footer_about', ''),
('web_handbook_url', ''),
('web_hero_desc', ''),
('web_hero_eyebrow', 'Student, Faculty, Non-Teaching & Staff Mobility Portal'),
('web_hero_highlight', ''),
('web_hero_title', ''),
('web_instagram_url', '');

-- --------------------------------------------------------

--
-- Table structure for table `students`
--

CREATE TABLE `students` (
  `id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `student_id_number` varchar(30) DEFAULT NULL,
  `program` varchar(150) DEFAULT NULL,
  `year_level` varchar(20) DEFAULT NULL,
  `first_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `students`
--

INSERT INTO `students` (`id`, `user_id`, `student_id_number`, `program`, `year_level`, `first_name`, `last_name`, `created_at`) VALUES
(1, 3, 'PENDING-3', 'Not specified', 'Not specified', NULL, NULL, '2026-12-06 11:51:41'),
(2, 4, 'PENDING-4', 'BSIT', 'Not specified', NULL, NULL, '2026-12-06 11:51:41'),
(3, 7, 'PENDING-7', 'Not specified', 'Not specified', NULL, NULL, '2026-12-06 11:51:41'),
(4, 9, '23-bgu-0353', 'BS Information Technology major in Web and Mobile Technologies', 'Not specified', NULL, NULL, '2026-12-06 11:51:41'),
(5, 14, '22-BGU-1283', 'BS Information Technology', '4th Year', NULL, NULL, '2026-12-06 11:51:41'),
(6, 16, 'PENDING-16', 'Not specified', 'Not specified', NULL, NULL, '2026-12-06 11:51:41');

-- --------------------------------------------------------

--
-- Table structure for table `student_records`
--

CREATE TABLE `student_records` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `student_id_number` varchar(30) NOT NULL,
  `campus_id` int(11) DEFAULT NULL,
  `program` varchar(150) NOT NULL,
  `major` varchar(150) DEFAULT NULL,
  `year_level` varchar(30) NOT NULL,
  `section` varchar(30) DEFAULT NULL,
  `enrollment_status` enum('Regular','Irregular') NOT NULL DEFAULT 'Regular',
  `gwa` decimal(4,2) DEFAULT NULL,
  `guardian_name` varchar(150) DEFAULT NULL,
  `guardian_contact` varchar(20) DEFAULT NULL,
  `contact_number` varchar(20) DEFAULT NULL,
  `status` enum('active','inactive','graduated') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `student_records`
--

INSERT INTO `student_records` (`id`, `user_id`, `student_id_number`, `campus_id`, `program`, `major`, `year_level`, `section`, `enrollment_status`, `gwa`, `guardian_name`, `guardian_contact`, `contact_number`, `status`, `created_at`, `updated_at`) VALUES
(1, 3, 'PENDING-3', NULL, 'Not specified', NULL, 'Not specified', NULL, 'Regular', NULL, NULL, NULL, NULL, 'active', '2026-12-06 11:49:13', '2026-12-06 11:49:13'),
(2, 4, 'PENDING-4', NULL, 'BSIT', NULL, 'Not specified', NULL, 'Regular', NULL, NULL, NULL, NULL, 'active', '2026-12-06 11:49:13', '2026-12-06 11:49:13'),
(3, 7, 'PENDING-7', NULL, 'Not specified', NULL, 'Not specified', NULL, 'Regular', NULL, NULL, NULL, NULL, 'active', '2026-12-06 11:49:13', '2026-12-06 11:49:13'),
(4, 9, '23-bgu-0353', NULL, 'BS Information Technology major in Web and Mobile Technologies', NULL, 'Not specified', NULL, 'Regular', NULL, NULL, NULL, NULL, 'active', '2026-12-06 11:49:13', '2026-12-06 11:49:13'),
(5, 14, '22-BGU-1283', NULL, 'BS Information Technology', NULL, '4th Year', NULL, 'Regular', NULL, NULL, NULL, NULL, 'active', '2026-12-06 11:49:13', '2026-12-06 11:49:13'),
(6, 16, 'PENDING-16', NULL, 'Not specified', NULL, 'Not specified', NULL, 'Regular', NULL, NULL, NULL, NULL, 'active', '2026-12-06 11:49:13', '2026-12-06 11:49:13');

-- --------------------------------------------------------

--
-- Table structure for table `system_settings`
--

CREATE TABLE `system_settings` (
  `id` int(11) NOT NULL,
  `system_name` varchar(150) DEFAULT NULL,
  `organization` varchar(150) DEFAULT NULL,
  `academic_year` varchar(20) DEFAULT NULL,
  `semester` varchar(30) DEFAULT NULL,
  `session_timeout` int(11) DEFAULT 30,
  `password_length` int(11) DEFAULT 8,
  `login_attempts` int(11) DEFAULT 5,
  `allow_registration` tinyint(1) DEFAULT 1,
  `email_verification` tinyint(1) DEFAULT 1,
  `maintenance_mode` tinyint(1) DEFAULT 0,
  `maintenance_message` text DEFAULT NULL,
  `smtp_host` varchar(150) DEFAULT NULL,
  `smtp_port` int(11) DEFAULT NULL,
  `smtp_email` varchar(150) DEFAULT NULL,
  `smtp_sender` varchar(150) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `travel_information`
--

CREATE TABLE `travel_information` (
  `id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `application_id` int(11) DEFAULT NULL,
  `applicant_name` varchar(150) DEFAULT NULL,
  `destination_country` varchar(100) DEFAULT NULL,
  `destination_city` varchar(100) DEFAULT NULL,
  `host_institution` varchar(191) DEFAULT NULL,
  `airline` varchar(100) DEFAULT NULL,
  `departure_date` date DEFAULT NULL,
  `departure_time` time NOT NULL,
  `departure_airport` varchar(150) NOT NULL,
  `flight_number` varchar(50) DEFAULT NULL,
  `booking_reference` varchar(30) DEFAULT NULL,
  `arrival_date` date DEFAULT NULL,
  `arrival_time` time NOT NULL,
  `arrival_airport` varchar(150) NOT NULL,
  `itinerary_path` varchar(255) DEFAULT NULL,
  `return_flight_number` varchar(30) DEFAULT NULL,
  `return_date` date DEFAULT NULL,
  `return_time` time DEFAULT NULL,
  `travel_status` varchar(20) NOT NULL DEFAULT 'pending',
  `review_status` enum('pending','approved','incomplete') NOT NULL DEFAULT 'pending',
  `review_remark` varchar(500) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `submitted_by_applicant` tinyint(1) NOT NULL DEFAULT 0,
  `remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `arrival_confirmed_at` datetime DEFAULT NULL,
  `arrival_note` varchar(300) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `travel_information`
--

INSERT INTO `travel_information` (`id`, `user_id`, `application_id`, `applicant_name`, `destination_country`, `destination_city`, `host_institution`, `airline`, `departure_date`, `departure_time`, `departure_airport`, `flight_number`, `booking_reference`, `arrival_date`, `arrival_time`, `arrival_airport`, `itinerary_path`, `return_flight_number`, `return_date`, `return_time`, `travel_status`, `review_status`, `review_remark`, `reviewed_at`, `submitted_by_applicant`, `remarks`, `created_at`, `updated_at`, `arrival_confirmed_at`, `arrival_note`) VALUES
(1, 9, 10, 'Wendy Latorre', 'Vietnam', NULL, 'Van Lang University', 'Philippines', '2027-10-20', '06:00:00', 'Manila', 'PR 001', 'X1FWJ', '2027-11-20', '10:00:00', 'Vietnam', NULL, 'PR 002', '2027-11-21', '14:30:00', 'pending', 'approved', NULL, NULL, 0, 'eere', '2026-12-09 15:07:33', '2026-12-10 12:37:07', NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `travel_requirements`
--

CREATE TABLE `travel_requirements` (
  `id` int(11) NOT NULL,
  `program_id` int(11) NOT NULL,
  `requirement_id` int(11) NOT NULL,
  `applicant_type` varchar(30) NOT NULL,
  `is_required` tinyint(1) NOT NULL DEFAULT 1,
  `template_path` varchar(255) DEFAULT NULL,
  `form_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `first_name` varchar(100) NOT NULL,
  `middle_name` varchar(100) DEFAULT NULL,
  `extension_name` varchar(20) DEFAULT NULL,
  `last_name` varchar(100) NOT NULL,
  `suffix` varchar(20) DEFAULT NULL,
  `student_id_number` varchar(30) DEFAULT NULL,
  `employee_id_number` varchar(30) DEFAULT NULL,
  `birthdate` date DEFAULT NULL,
  `sex` enum('Male','Female','Prefer not to say') DEFAULT NULL,
  `program` varchar(150) DEFAULT NULL,
  `year_level` varchar(50) DEFAULT NULL,
  `faculty_rank` varchar(100) DEFAULT NULL,
  `designation` varchar(150) DEFAULT NULL,
  `email` varchar(150) NOT NULL,
  `alternate_email` varchar(150) DEFAULT NULL,
  `department` varchar(150) DEFAULT NULL,
  `office_unit` varchar(150) DEFAULT NULL,
  `contact` varchar(20) DEFAULT NULL,
  `user_role` enum('super admin','admin','applicant','faculty','campus coordinator','ovplia staff','approving official','bor secretary') DEFAULT 'applicant',
  `account_type` varchar(30) DEFAULT NULL,
  `campus_id` int(11) DEFAULT NULL,
  `status` enum('active','inactive') DEFAULT 'active',
  `password_hash` varchar(255) NOT NULL,
  `reset_token` varchar(64) DEFAULT NULL,
  `reset_token_expiry` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `profile_picture` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `first_name`, `middle_name`, `extension_name`, `last_name`, `suffix`, `student_id_number`, `employee_id_number`, `birthdate`, `sex`, `program`, `year_level`, `faculty_rank`, `designation`, `email`, `alternate_email`, `department`, `office_unit`, `contact`, `user_role`, `account_type`, `campus_id`, `status`, `password_hash`, `reset_token`, `reset_token_expiry`, `created_at`, `profile_picture`) VALUES
(3, 'Wendy Alyssa', NULL, NULL, 'Latorre', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'SAwlatorre@psuxizn.com', NULL, NULL, NULL, NULL, 'super admin', 'Student', NULL, 'active', '$2y$10$lEArMgSGVfOSljWLLiPrmOUNRkYNyI1uaYPVZ72iKvWDU/myZkRiC', NULL, NULL, '2026-11-06 17:17:41', NULL),
(4, 'Julio', NULL, NULL, 'Obero', NULL, NULL, NULL, NULL, NULL, 'BSIT', NULL, NULL, NULL, 'APjobero@psuxizn.com', NULL, NULL, NULL, NULL, 'applicant', 'Student', NULL, 'active', '$2y$10$UyknPCZRSTarJVz7Xo1z9uODQDCek96tCYF6jff290.vX2Jh1n0RO', NULL, NULL, '2026-11-06 17:17:41', NULL),
(7, 'Kurt Ian', NULL, NULL, 'Lucas', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'ADklucas@psuxizn.com', NULL, NULL, NULL, NULL, 'admin', 'Student', NULL, 'active', '$2y$10$9vWAbh0lwo2duqXEL3RqKO9s8jy/AAxj7z797c2PLwqxXMonvKN1m', NULL, NULL, '2026-11-06 17:17:41', NULL),
(9, 'Wendy', NULL, NULL, 'Latorre', NULL, '23-bgu-0353', NULL, '2004-09-26', 'Female', 'Bachelor of Science in Information Technology', '4th Year', NULL, NULL, '23bgu0353_ms@psu.edu.ph', NULL, 'Bachelor of Science in Information Technology', NULL, '09876543219', 'applicant', 'Student', 10, 'active', '$2y$10$j38WsIlNZEfIzAQWOTJIWOJTlUfzDnuIJp6KXbyY/JXzDqb/B/t26', NULL, NULL, '2026-11-13 09:13:18', NULL),
(14, 'Kurt', NULL, NULL, 'Lucas', NULL, '22-BGU-1283', NULL, '2003-08-10', 'Male', 'BS Information Technology', '4th Year', NULL, NULL, 'kurtian30@gmail.com', NULL, 'BS Information Technology major in Web and Mobile Technologies', NULL, NULL, 'applicant', 'Student', NULL, 'active', '$2y$10$PeDboCmsBJjFVZwwwTa7tOpJcmefGAzq1kMGDsISJHLJ87HX4s5I6', NULL, NULL, '2026-11-23 04:40:01', NULL),
(15, 'Litodane', NULL, NULL, 'Llnones', NULL, '26-bgu-0001', NULL, '2000-10-26', 'Male', 'BSIT Web/Mobile', NULL, 'Instructor', NULL, 'litodane@gmail.com', NULL, 'BS Information Technology major in Web and Mobile Technologies', NULL, NULL, 'applicant', 'faculty', 10, 'active', '$2y$10$qd4I/8TA5IFh7q8Ejuj2cOk8pvYvq6KX0JjISP2IvNpREz/Uiev8C', NULL, NULL, '2026-11-25 02:11:06', NULL),
(16, 'Super', NULL, NULL, 'Admin', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Superadmin@gmail.com', NULL, NULL, NULL, '09932475839', 'super admin', 'Student', NULL, 'active', '$2y$10$qlJODEEQWasPz0c6Oj0BF.AqQuJCmrwyRGxSHgLRopn2SCEFm5f46', NULL, NULL, '2026-11-28 05:26:57', NULL),
(17, 'Janice', NULL, NULL, 'Francisco', NULL, NULL, '26-bgu-0001', '1999-10-10', 'Female', 'Bachelor of Science in Information Technology', NULL, 'Professor', 'Chairman', 'janice@gmail.com', NULL, 'Bachelor of Information Technology', NULL, '095484544454', 'applicant', 'Faculty', 10, 'active', '$2y$10$HDZLYQdT.BCN026dItAxvubTxT6fxPQppVy11c/9RlzV4drN2Kv3K', NULL, NULL, '2026-12-09 08:27:25', NULL),
(18, 'kurt', NULL, NULL, 'lucas', NULL, '222-bbb-2222', NULL, '2003-08-10', 'Male', 'BSIT Web/Mobile', '5th Year', NULL, 'Class President', 'sample@example.com', NULL, 'IT', '\'Sample', '091234567890', 'applicant', 'Student', 10, 'active', '$2y$10$I.dOIFLqKd2nk/U4MZQL6O6kC1B5XqRkON6lgtrisgTqGnw0mmQl2', NULL, NULL, '2026-12-15 01:50:03', NULL),
(19, 'test', NULL, NULL, 'test', NULL, NULL, NULL, '2001-06-15', NULL, NULL, NULL, NULL, NULL, 'ADttest@psuxizn.com', NULL, NULL, NULL, NULL, 'admin', 'Student', NULL, 'active', '$2y$10$n2TkeKXvOkHV4/Btl2PJwe.cjEBZsBWvbrZACGbf3OcriJAM6QNDG', NULL, NULL, '2026-12-14 19:44:53', NULL),
(21, 'Hiro', NULL, NULL, 'Tanaka', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'sample.inbound@psu-test.local', NULL, NULL, NULL, NULL, 'applicant', 'Inbound', NULL, 'active', '$2y$10$m3Y3MvEnabX0nhXjaycH2e/m7APZ3lRE73Ig19w8jWV/y9noHiqvK', NULL, NULL, '2026-12-20 15:18:21', NULL),
(22, 'test', NULL, NULL, 'test', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'test@gmail.com', NULL, NULL, NULL, NULL, 'applicant', 'Inbound', NULL, 'active', '$2y$10$CDW7E1Hq59rTgp0C4Mk4LuCh3vlPOmu3ENYcjS7buGMsN9JIZA682', NULL, NULL, '2026-12-20 15:38:43', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `user_documents`
--

CREATE TABLE `user_documents` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `application_id` int(11) DEFAULT NULL,
  `requirement_id` int(11) NOT NULL,
  `requirement_source` enum('program','travel') NOT NULL DEFAULT 'program',
  `file_path` varchar(255) NOT NULL,
  `status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `remark` varchar(500) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `uploaded_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `user_documents`
--

INSERT INTO `user_documents` (`id`, `user_id`, `application_id`, `requirement_id`, `requirement_source`, `file_path`, `status`, `remark`, `reviewed_at`, `uploaded_at`) VALUES
(1, 9, 10, 4, 'program', 'uploads/user_docs/e5cba53a41f0c73bf254915fa3c132bd.pdf', 'approved', NULL, NULL, '2026-11-23 01:14:38'),
(2, 9, 10, 5, 'program', 'uploads/user_docs/368020f347d8a4c096ed767d086c3e2c.pdf', 'approved', NULL, NULL, '2026-11-23 01:14:47'),
(3, 9, 10, 6, 'program', 'uploads/user_docs/946bb5c2539ff6d804fee0c3107ccac7.pdf', 'approved', NULL, NULL, '2026-11-23 01:14:55'),
(4, 9, 10, 3, 'program', 'uploads/user_docs/7b70d348aa47b099fcd50c89fbc9b820.pdf', 'approved', NULL, NULL, '2026-11-23 01:15:00'),
(5, 15, 12, 2, 'program', 'uploads/user_docs/595805d49c12a819d26abdda85c62a7d.pdf', 'approved', NULL, '2026-12-08 22:36:25', '2026-11-25 10:21:09'),
(9, 15, 12, 15, 'program', 'uploads/user_docs/a4dc46f6fd90cffff8a95dd649faa33b.pdf', 'pending', NULL, NULL, '2026-12-21 23:06:46');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `activity_monitoring`
--
ALTER TABLE `activity_monitoring`
  ADD PRIMARY KEY (`id`),
  ADD KEY `student_id` (`student_id`);

--
-- Indexes for table `agreement_types`
--
ALTER TABLE `agreement_types`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `announcements`
--
ALTER TABLE `announcements`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `applicant_passports`
--
ALTER TABLE `applicant_passports`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_applicant_passports_user` (`user_id`);

--
-- Indexes for table `applications`
--
ALTER TABLE `applications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_application_user` (`applicant_id`),
  ADD KEY `fk_application_program` (`program_id`);

--
-- Indexes for table `application_documents`
--
ALTER TABLE `application_documents`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_doc_application` (`application_id`),
  ADD KEY `idx_doc_requirement` (`requirement_id`);

--
-- Indexes for table `audit_trail`
--
ALTER TABLE `audit_trail`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `campuses`
--
ALTER TABLE `campuses`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `campus_name` (`campus_name`);

--
-- Indexes for table `countries`
--
ALTER TABLE `countries`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `countries_addresses`
--
ALTER TABLE `countries_addresses`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `deadlines`
--
ALTER TABLE `deadlines`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `degree_programs`
--
ALTER TABLE `degree_programs`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_campus_program` (`campus_id`,`program_name`);

--
-- Indexes for table `documents`
--
ALTER TABLE `documents`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_document_user` (`user_id`),
  ADD KEY `idx_documents_application` (`application_id`),
  ADD KEY `idx_documents_requirement` (`requirement_id`);

--
-- Indexes for table `faculty`
--
ALTER TABLE `faculty`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `faculty_records`
--
ALTER TABLE `faculty_records`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_fr_user` (`user_id`),
  ADD UNIQUE KEY `uq_fr_employee_id` (`employee_id_number`),
  ADD KEY `idx_fr_campus` (`campus_id`),
  ADD KEY `idx_fr_department` (`department`),
  ADD KEY `idx_fr_status` (`status`);

--
-- Indexes for table `forms`
--
ALTER TABLE `forms`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `form_submissions`
--
ALTER TABLE `form_submissions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `form_id` (`form_id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `gallery_photos`
--
ALTER TABLE `gallery_photos`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_gallery_status_date` (`status`,`activity_date`);

--
-- Indexes for table `history_milestones`
--
ALTER TABLE `history_milestones`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `inbound_participants`
--
ALTER TABLE `inbound_participants`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_inbound_country` (`country_id`),
  ADD KEY `idx_inbound_participants_user` (`user_id`),
  ADD KEY `idx_inbound_user` (`user_id`);

--
-- Indexes for table `non_teaching`
--
ALTER TABLE `non_teaching`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_nt_user` (`user_id`);

--
-- Indexes for table `non_teaching_personnel`
--
ALTER TABLE `non_teaching_personnel`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_ntp_user` (`user_id`),
  ADD UNIQUE KEY `uq_ntp_employee_id` (`employee_id_number`),
  ADD KEY `idx_ntp_campus` (`campus_id`),
  ADD KEY `idx_ntp_office` (`office_unit`),
  ADD KEY `idx_ntp_status` (`status`);

--
-- Indexes for table `notifications`
--
ALTER TABLE `notifications`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_notifications_user_dedupe` (`user_id`,`dedupe_key`);

--
-- Indexes for table `office_functions`
--
ALTER TABLE `office_functions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_office_functions_order` (`is_active`,`sort_order`);

--
-- Indexes for table `partners`
--
ALTER TABLE `partners`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_country` (`country_id`),
  ADD KEY `idx_agreement` (`agreement_type_id`),
  ADD KEY `idx_partners_address_record` (`address_record_id`);

--
-- Indexes for table `password_resets`
--
ALTER TABLE `password_resets`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_email` (`email`),
  ADD KEY `idx_expires` (`expires_at`),
  ADD KEY `idx_password_resets_token_hash` (`token_hash`);

--
-- Indexes for table `post_program_submissions`
--
ALTER TABLE `post_program_submissions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_post_program_app_item` (`application_id`,`item`),
  ADD KEY `fk_post_program_user` (`user_id`),
  ADD KEY `idx_post_program_inbound` (`inbound_id`,`item`),
  ADD KEY `idx_pp_inbound` (`inbound_id`);

--
-- Indexes for table `programs`
--
ALTER TABLE `programs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `country_id` (`country_id`),
  ADD KEY `partner_id` (`partner_id`),
  ADD KEY `agreement_type_id` (`agreement_type_id`);

--
-- Indexes for table `program_category`
--
ALTER TABLE `program_category`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `program_requirements`
--
ALTER TABLE `program_requirements`
  ADD PRIMARY KEY (`id`),
  ADD KEY `program_id` (`program_id`),
  ADD KEY `requirement_id` (`requirement_id`),
  ADD KEY `idx_program_requirements_form` (`form_id`),
  ADD KEY `idx_program_requirements_category` (`requirement_category`);

--
-- Indexes for table `requirements`
--
ALTER TABLE `requirements`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `requirements_library`
--
ALTER TABLE `requirements_library`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `settings`
--
ALTER TABLE `settings`
  ADD PRIMARY KEY (`setting_key`);

--
-- Indexes for table `students`
--
ALTER TABLE `students`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `student_records`
--
ALTER TABLE `student_records`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_sr_user` (`user_id`),
  ADD UNIQUE KEY `uq_sr_student_no` (`student_id_number`),
  ADD KEY `idx_sr_campus` (`campus_id`),
  ADD KEY `idx_sr_program` (`program`),
  ADD KEY `idx_sr_status` (`status`);

--
-- Indexes for table `system_settings`
--
ALTER TABLE `system_settings`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `travel_information`
--
ALTER TABLE `travel_information`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_travel_status` (`travel_status`),
  ADD KEY `idx_travel_departure` (`departure_date`),
  ADD KEY `idx_travel_application` (`application_id`);

--
-- Indexes for table `travel_requirements`
--
ALTER TABLE `travel_requirements`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_travel_req` (`program_id`,`requirement_id`,`applicant_type`),
  ADD KEY `idx_travel_req_requirement` (`requirement_id`),
  ADD KEY `idx_travel_req_form` (`form_id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`email`);

--
-- Indexes for table `user_documents`
--
ALTER TABLE `user_documents`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_app_requirement` (`application_id`,`requirement_id`),
  ADD UNIQUE KEY `uq_user_app_requirement` (`user_id`,`application_id`,`requirement_id`),
  ADD KEY `idx_user_documents_application` (`application_id`),
  ADD KEY `idx_user_documents_source` (`requirement_source`,`requirement_id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `activity_monitoring`
--
ALTER TABLE `activity_monitoring`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `agreement_types`
--
ALTER TABLE `agreement_types`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `announcements`
--
ALTER TABLE `announcements`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `applicant_passports`
--
ALTER TABLE `applicant_passports`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `applications`
--
ALTER TABLE `applications`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=15;

--
-- AUTO_INCREMENT for table `application_documents`
--
ALTER TABLE `application_documents`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `audit_trail`
--
ALTER TABLE `audit_trail`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=32;

--
-- AUTO_INCREMENT for table `campuses`
--
ALTER TABLE `campuses`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=17;

--
-- AUTO_INCREMENT for table `countries`
--
ALTER TABLE `countries`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=13;

--
-- AUTO_INCREMENT for table `countries_addresses`
--
ALTER TABLE `countries_addresses`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `deadlines`
--
ALTER TABLE `deadlines`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `degree_programs`
--
ALTER TABLE `degree_programs`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=69;

--
-- AUTO_INCREMENT for table `documents`
--
ALTER TABLE `documents`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `faculty`
--
ALTER TABLE `faculty`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `faculty_records`
--
ALTER TABLE `faculty_records`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `forms`
--
ALTER TABLE `forms`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `form_submissions`
--
ALTER TABLE `form_submissions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `gallery_photos`
--
ALTER TABLE `gallery_photos`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `history_milestones`
--
ALTER TABLE `history_milestones`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `inbound_participants`
--
ALTER TABLE `inbound_participants`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `non_teaching`
--
ALTER TABLE `non_teaching`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `non_teaching_personnel`
--
ALTER TABLE `non_teaching_personnel`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `notifications`
--
ALTER TABLE `notifications`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=156;

--
-- AUTO_INCREMENT for table `office_functions`
--
ALTER TABLE `office_functions`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `partners`
--
ALTER TABLE `partners`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=81;

--
-- AUTO_INCREMENT for table `password_resets`
--
ALTER TABLE `password_resets`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `post_program_submissions`
--
ALTER TABLE `post_program_submissions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `programs`
--
ALTER TABLE `programs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=14;

--
-- AUTO_INCREMENT for table `program_category`
--
ALTER TABLE `program_category`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `program_requirements`
--
ALTER TABLE `program_requirements`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=17;

--
-- AUTO_INCREMENT for table `requirements`
--
ALTER TABLE `requirements`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `requirements_library`
--
ALTER TABLE `requirements_library`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `students`
--
ALTER TABLE `students`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `student_records`
--
ALTER TABLE `student_records`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `system_settings`
--
ALTER TABLE `system_settings`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `travel_information`
--
ALTER TABLE `travel_information`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `travel_requirements`
--
ALTER TABLE `travel_requirements`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=23;

--
-- AUTO_INCREMENT for table `user_documents`
--
ALTER TABLE `user_documents`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `activity_monitoring`
--
ALTER TABLE `activity_monitoring`
  ADD CONSTRAINT `activity_monitoring_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `applicant_passports`
--
ALTER TABLE `applicant_passports`
  ADD CONSTRAINT `fk_applicant_passports_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `applications`
--
ALTER TABLE `applications`
  ADD CONSTRAINT `fk_application_program` FOREIGN KEY (`program_id`) REFERENCES `programs` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_application_user` FOREIGN KEY (`applicant_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `degree_programs`
--
ALTER TABLE `degree_programs`
  ADD CONSTRAINT `fk_dp_campus` FOREIGN KEY (`campus_id`) REFERENCES `campuses` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `documents`
--
ALTER TABLE `documents`
  ADD CONSTRAINT `fk_document_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `faculty`
--
ALTER TABLE `faculty`
  ADD CONSTRAINT `faculty_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `faculty_records`
--
ALTER TABLE `faculty_records`
  ADD CONSTRAINT `fk_fr_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `form_submissions`
--
ALTER TABLE `form_submissions`
  ADD CONSTRAINT `fk_sub_form` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_sub_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `inbound_participants`
--
ALTER TABLE `inbound_participants`
  ADD CONSTRAINT `fk_inbound_country` FOREIGN KEY (`country_id`) REFERENCES `countries` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `non_teaching_personnel`
--
ALTER TABLE `non_teaching_personnel`
  ADD CONSTRAINT `fk_ntp_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `partners`
--
ALTER TABLE `partners`
  ADD CONSTRAINT `fk_partner_agreement` FOREIGN KEY (`agreement_type_id`) REFERENCES `agreement_types` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_partner_country` FOREIGN KEY (`country_id`) REFERENCES `countries` (`id`) ON DELETE SET NULL ON UPDATE CASCADE;

--
-- Constraints for table `post_program_submissions`
--
ALTER TABLE `post_program_submissions`
  ADD CONSTRAINT `fk_post_program_application` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_post_program_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `programs`
--
ALTER TABLE `programs`
  ADD CONSTRAINT `programs_ibfk_1` FOREIGN KEY (`country_id`) REFERENCES `countries` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `programs_ibfk_2` FOREIGN KEY (`partner_id`) REFERENCES `partners` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `programs_ibfk_3` FOREIGN KEY (`agreement_type_id`) REFERENCES `agreement_types` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `program_requirements`
--
ALTER TABLE `program_requirements`
  ADD CONSTRAINT `program_requirements_ibfk_1` FOREIGN KEY (`program_id`) REFERENCES `programs` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `program_requirements_ibfk_2` FOREIGN KEY (`requirement_id`) REFERENCES `requirements` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `students`
--
ALTER TABLE `students`
  ADD CONSTRAINT `students_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

--
-- Constraints for table `student_records`
--
ALTER TABLE `student_records`
  ADD CONSTRAINT `fk_sr_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `travel_requirements`
--
ALTER TABLE `travel_requirements`
  ADD CONSTRAINT `fk_travel_req_form` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_travel_req_program` FOREIGN KEY (`program_id`) REFERENCES `programs` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_travel_req_requirement` FOREIGN KEY (`requirement_id`) REFERENCES `requirements` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
