-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: localhost
-- Generation Time: Feb 25, 2026 at 07:21 PM
-- Server version: 10.11.14-MariaDB-ubu2204
-- PHP Version: 8.0.30

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `libr_final_library`
--

DELIMITER $$
--
-- Procedures
--
CREATE DEFINER=`libraybc`@`localhost` PROCEDURE `restore_book_from_archive` (IN `p_archive_id` INT, IN `p_restoration_notes` TEXT, IN `p_restored_by` INT)   BEGIN
    DECLARE v_book_id INT;
    DECLARE v_title VARCHAR(255);
    DECLARE v_author VARCHAR(255);
    DECLARE v_isbn VARCHAR(32);
    DECLARE v_category_id INT;
    DECLARE v_category VARCHAR(128);
    DECLARE v_publisher VARCHAR(128);
    DECLARE v_year_published INT;
    DECLARE v_price DECIMAL(10,2);
    DECLARE v_description TEXT;
    DECLARE v_cover_image VARCHAR(255);
    DECLARE v_cover_image_cache VARCHAR(255);
    DECLARE v_copies_data LONGTEXT;
    DECLARE v_copies_count INT;
    DECLARE v_i INT DEFAULT 0;
    DECLARE v_copy JSON;
    DECLARE v_new_copy_id INT;
    DECLARE v_copy_number VARCHAR(32);
    DECLARE v_barcode VARCHAR(64);
    DECLARE v_status VARCHAR(20);
    DECLARE v_section VARCHAR(10);
    DECLARE v_shelf VARCHAR(2);
    DECLARE v_row VARCHAR(2);
    DECLARE v_slot VARCHAR(2);
    DECLARE v_condition VARCHAR(20);
    DECLARE v_notes TEXT;
    DECLARE v_acquisition_date DATE;
    DECLARE v_purchase_price DECIMAL(10,2);
    DECLARE v_is_active TINYINT(1);
    DECLARE v_created_at DATETIME;
    DECLARE v_temp_price VARCHAR(20);
    DECLARE v_temp_date VARCHAR(20);
    DECLARE v_temp_condition VARCHAR(20);
    
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        GET DIAGNOSTICS CONDITION 1 @sqlstate = RETURNED_SQLSTATE, @errno = MYSQL_ERRNO, @text = MESSAGE_TEXT;
        ROLLBACK;
        SELECT CONCAT('Error: ', @text, ' (SQLSTATE: ', @sqlstate, ')') AS error_message;
    END;

    -- Validate p_restored_by is a valid integer
    IF p_restored_by IS NULL OR p_restored_by = 0 OR p_restored_by NOT BETWEEN 1 AND 999999 THEN
        SELECT CONCAT('Error: Invalid user ID (', IFNULL(p_restored_by, 'NULL'), '). Must be a valid integer.') AS error_message;
    END IF;

    START TRANSACTION;
    
    -- Get archive record
    SELECT 
        original_book_id, title, author, isbn, category_id, category, 
        publisher, year_published, price, description, cover_image, 
        cover_image_cache, copies_data, copies_count
    INTO 
        v_book_id, v_title, v_author, v_isbn, v_category_id, v_category,
        v_publisher, v_year_published, v_price, v_description, v_cover_image,
        v_cover_image_cache, v_copies_data, v_copies_count
    FROM books_archive 
    WHERE id = p_archive_id 
    AND archive_status = 'deleted'
    FOR UPDATE;
    
    IF v_copies_data IS NULL OR v_copies_count = 0 OR v_copies_count IS NULL THEN
        ROLLBACK;
        SELECT 'Error: No copies data found in archive' AS error_message;
    END IF;
    
    -- Check if ISBN already exists (if provided)
    IF v_isbn IS NOT NULL AND v_isbn != '' THEN
        IF EXISTS (SELECT 1 FROM books WHERE isbn = v_isbn AND is_active = 1) THEN
            ROLLBACK;
            SELECT CONCAT('Error: A book with ISBN ', v_isbn, ' already exists in the catalogue') AS error_message;
        END IF;
    END IF;
    
    -- Insert the book back (use new ID to avoid conflicts)
    INSERT INTO books (
        title, author, isbn, category_id, category, publisher,
        year_published, price, description, cover_image, cover_image_cache,
        is_active, created_at, total_copies_cache, available_copies_cache
    ) VALUES (
        v_title, v_author, v_isbn, v_category_id, v_category, v_publisher,
        v_year_published, v_price, v_description, v_cover_image, v_cover_image_cache,
        1, NOW(), 0, 0
    );
    
    SET v_book_id = LAST_INSERT_ID();
    
    -- Restore each copy
    SET v_i = 0;
    WHILE v_i < JSON_LENGTH(v_copies_data) DO
        SET v_copy = JSON_EXTRACT(v_copies_data, CONCAT('$[', v_i, ']'));
        
        SET v_copy_number = JSON_UNQUOTE(JSON_EXTRACT(v_copy, '$.copy_number'));
        SET v_barcode = JSON_UNQUOTE(JSON_EXTRACT(v_copy, '$.barcode'));
        SET v_status = JSON_UNQUOTE(JSON_EXTRACT(v_copy, '$.status'));
        SET v_section = JSON_UNQUOTE(JSON_EXTRACT(v_copy, '$.current_section'));
        SET v_shelf = JSON_UNQUOTE(JSON_EXTRACT(v_copy, '$.current_shelf'));
        SET v_row = JSON_UNQUOTE(JSON_EXTRACT(v_copy, '$.current_row'));
        SET v_slot = JSON_UNQUOTE(JSON_EXTRACT(v_copy, '$.current_slot'));
        
        -- Handle book_condition carefully - ensure it matches ENUM values
        SET v_temp_condition = JSON_UNQUOTE(JSON_EXTRACT(v_copy, '$.book_condition'));
        IF v_temp_condition IS NULL OR v_temp_condition = 'null' OR v_temp_condition = '' THEN
            SET v_condition = 'good'; -- Default to 'good'
        ELSE
            -- Map to valid ENUM values
            CASE v_temp_condition
                WHEN 'new' THEN SET v_condition = 'new';
                WHEN 'good' THEN SET v_condition = 'good';
                WHEN 'fair' THEN SET v_condition = 'fair';
                WHEN 'poor' THEN SET v_condition = 'poor';
                WHEN 'damaged' THEN SET v_condition = 'damaged';
                WHEN 'lost' THEN SET v_condition = 'lost';
                -- If it's a longer string or invalid value, default to 'good'
                ELSE SET v_condition = 'good';
            END CASE;
        END IF;
        
        SET v_notes = JSON_UNQUOTE(JSON_EXTRACT(v_copy, '$.notes'));
        
        -- Handle acquisition_date carefully
        SET v_temp_date = JSON_UNQUOTE(JSON_EXTRACT(v_copy, '$.acquisition_date'));
        IF v_temp_date IS NULL OR v_temp_date = 'null' OR v_temp_date = '' OR v_temp_date = '0000-00-00' THEN
            SET v_acquisition_date = NULL;
        ELSE
            BEGIN
                DECLARE CONTINUE HANDLER FOR SQLWARNING, SQLEXCEPTION 
                BEGIN END;
                SET v_acquisition_date = CAST(v_temp_date AS DATE);
            END;
        END IF;
        
        -- Handle purchase_price carefully
        SET v_temp_price = JSON_UNQUOTE(JSON_EXTRACT(v_copy, '$.purchase_price'));
        IF v_temp_price IS NULL OR v_temp_price = 'null' OR v_temp_price = '' THEN
            SET v_purchase_price = NULL;
        ELSE
            BEGIN
                DECLARE CONTINUE HANDLER FOR SQLWARNING, SQLEXCEPTION 
                BEGIN END;
                SET v_purchase_price = CAST(v_temp_price AS DECIMAL(10,2));
            END;
        END IF;
        
        SET v_is_active = JSON_EXTRACT(v_copy, '$.is_active');
        
        -- Convert NULL strings to actual NULL
        IF v_section = 'null' OR v_section = '' OR v_section IS NULL THEN 
            SET v_section = NULL; 
        ELSE
            -- Extract only the first character if it's a longer string
            SET v_section = LEFT(v_section, 1);
        END IF;
        
        IF v_shelf = 'null' OR v_shelf = '' OR v_shelf IS NULL THEN 
            SET v_shelf = NULL; 
        END IF;
        
        IF v_row = 'null' OR v_row = '' OR v_row IS NULL THEN 
            SET v_row = NULL; 
        END IF;
        
        IF v_slot = 'null' OR v_slot = '' OR v_slot IS NULL THEN 
            SET v_slot = NULL; 
        END IF;
        
        IF v_notes = 'null' OR v_notes = '' OR v_notes IS NULL THEN 
            SET v_notes = NULL; 
        END IF;
        
        IF v_is_active IS NULL OR v_is_active = 'null' THEN 
            SET v_is_active = 1; 
        END IF;
        
        -- Insert the copy
        INSERT INTO book_copies (
            book_id, copy_number, barcode, status, current_section,
            current_shelf, current_row, current_slot, acquisition_date,
            purchase_price, book_condition, notes, is_active, created_at
        ) VALUES (
            v_book_id, v_copy_number, v_barcode, COALESCE(v_status, 'available'), v_section,
            v_shelf, v_row, v_slot, v_acquisition_date,
            v_purchase_price, v_condition, v_notes, v_is_active, NOW()
        );
        
        SET v_i = v_i + 1;
    END WHILE;
    
    -- Update the archive record
    UPDATE books_archive 
    SET 
        archive_status = 'restored',
        restored_at = NOW(),
        restored_by = p_restored_by,
        restoration_notes = p_restoration_notes
    WHERE id = p_archive_id;
    
    COMMIT;
    
    SELECT 
        v_book_id AS new_book_id,
        v_title AS title,
        v_i AS copies_restored,
        'Book restored successfully' AS message;
END$$

CREATE DEFINER=`libraybc`@`localhost` PROCEDURE `restore_user_from_archive` (IN `p_archive_id` INT, IN `p_restoration_notes` TEXT, IN `p_restored_by` INT)   BEGIN
    DECLARE v_user_id INT;
    DECLARE v_username VARCHAR(64);
    DECLARE v_email VARCHAR(128);
    DECLARE v_name VARCHAR(128);
    DECLARE v_phone VARCHAR(32);
    DECLARE v_address VARCHAR(255);
    DECLARE v_profile_picture VARCHAR(255);
    DECLARE v_patron_id INT;
    DECLARE v_student_id VARCHAR(32);
    DECLARE v_role ENUM('admin','librarian','assistant','teacher','student','non_staff');
    DECLARE v_twofa_enabled TINYINT(1);
    DECLARE v_status ENUM('active','disabled');
    DECLARE v_created_at DATETIME;
    DECLARE v_updated_at DATETIME;
    DECLARE v_last_login DATETIME;
    DECLARE v_email_verified TINYINT(1);
    
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        GET DIAGNOSTICS CONDITION 1 @sqlstate = RETURNED_SQLSTATE, @errno = MYSQL_ERRNO, @text = MESSAGE_TEXT;
        ROLLBACK;
        SELECT CONCAT('Error: ', @text, ' (SQLSTATE: ', @sqlstate, ')') AS error_message;
    END;

    -- Validate p_restored_by
    IF p_restored_by IS NULL OR p_restored_by = 0 OR p_restored_by NOT BETWEEN 1 AND 999999 THEN
        SELECT CONCAT('Error: Invalid user ID (', IFNULL(p_restored_by, 'NULL'), '). Must be a valid integer.') AS error_message;
    END IF;

    START TRANSACTION;
    
    -- Get archive record
    SELECT 
        original_user_id, username, email, name, phone, address,
        profile_picture, patron_id, student_id, role, twofa_enabled,
        status, created_at, updated_at, last_login, email_verified
    INTO 
        v_user_id, v_username, v_email, v_name, v_phone, v_address,
        v_profile_picture, v_patron_id, v_student_id, v_role, v_twofa_enabled,
        v_status, v_created_at, v_updated_at, v_last_login, v_email_verified
    FROM users_archive 
    WHERE id = p_archive_id 
    AND archive_status = 'archived'
    FOR UPDATE;
    
    -- Check if username already exists
    IF EXISTS (SELECT 1 FROM users WHERE username = v_username) THEN
        SET v_username = CONCAT(v_username, '_restored_', UNIX_TIMESTAMP());
    END IF;
    
    -- Check if email already exists
    IF EXISTS (SELECT 1 FROM users WHERE email = v_email) THEN
        SET v_email = CONCAT('restored_', v_email);
    END IF;
    
    -- Restore the user
    INSERT INTO users (
        username, email, name, phone, address, profile_picture,
        patron_id, student_id, role, twofa_enabled, status,
        created_at, updated_at, last_login, email_verified,
        password_hash
    ) VALUES (
        v_username, v_email, v_name, v_phone, v_address, v_profile_picture,
        v_patron_id, v_student_id, v_role, v_twofa_enabled, v_status,
        v_created_at, NOW(), v_last_login, v_email_verified,
        '$2y$10$' -- Placeholder - user will need to reset password
    );
    
    SET v_user_id = LAST_INSERT_ID();
    
    -- Update the archive record
    UPDATE users_archive 
    SET 
        archive_status = 'restored',
        restored_at = NOW(),
        restored_by = p_restored_by,
        restoration_notes = p_restoration_notes
    WHERE id = p_archive_id;
    
    COMMIT;
    
    SELECT 
        v_user_id AS new_user_id,
        v_name AS name,
        v_username AS username,
        'User restored successfully. Password needs to be reset.' AS message;
END$$

DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `ai_placement_history`
--

CREATE TABLE `ai_placement_history` (
  `id` int(11) NOT NULL,
  `book_id` int(11) NOT NULL,
  `category_id` int(11) DEFAULT NULL,
  `recommended_section` char(1) NOT NULL,
  `recommended_shelf` tinyint(4) NOT NULL,
  `recommended_row` tinyint(4) NOT NULL,
  `recommended_slot` tinyint(4) NOT NULL,
  `actual_section` char(1) DEFAULT NULL,
  `actual_shelf` tinyint(4) DEFAULT NULL,
  `actual_row` tinyint(4) DEFAULT NULL,
  `actual_slot` tinyint(4) DEFAULT NULL,
  `confidence_score` decimal(5,4) DEFAULT 1.0000,
  `placement_date` datetime NOT NULL DEFAULT current_timestamp(),
  `is_correct` tinyint(1) DEFAULT NULL,
  `notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `ai_placement_history`
--

INSERT INTO `ai_placement_history` (`id`, `book_id`, `category_id`, `recommended_section`, `recommended_shelf`, `recommended_row`, `recommended_slot`, `actual_section`, `actual_shelf`, `actual_row`, `actual_slot`, `confidence_score`, `placement_date`, `is_correct`, `notes`) VALUES
(59, 40, 5, 'E', 2, 2, 2, 'E', 2, 2, 2, 0.9500, '2026-01-27 05:45:13', 1, 'Auto-assigned during copy creation'),
(60, 47, 5, 'E', 1, 3, 1, 'E', 1, 3, 1, 0.9500, '2026-01-27 05:45:24', 1, 'Auto-assigned during copy creation'),
(61, 47, 5, 'E', 1, 3, 1, 'E', 1, 3, 2, 0.9500, '2026-01-27 05:45:24', 1, 'Auto-assigned during copy creation'),
(62, 47, 5, 'E', 1, 3, 1, 'E', 1, 3, 3, 0.9500, '2026-01-27 05:45:24', 1, 'Auto-assigned during copy creation'),
(63, 48, 1, 'A', 1, 2, 3, 'A', 1, 2, 3, 0.9500, '2026-01-27 05:45:46', 1, 'Auto-assigned during copy creation'),
(64, 45, 2, 'B', 1, 1, 1, 'B', 1, 1, 1, 0.9500, '2026-01-27 05:46:13', 1, 'Auto-assigned during copy creation'),
(65, 45, 2, 'B', 1, 1, 1, 'B', 1, 1, 2, 0.9500, '2026-01-27 05:46:13', 1, 'Auto-assigned during copy creation'),
(66, 45, 2, 'B', 1, 1, 1, 'B', 1, 1, 3, 0.9500, '2026-01-27 05:46:13', 1, 'Auto-assigned during copy creation'),
(67, 45, 2, 'B', 1, 1, 1, 'B', 1, 1, 4, 0.9500, '2026-01-27 05:46:13', 1, 'Auto-assigned during copy creation'),
(68, 44, 1, 'A', 1, 3, 1, 'A', 1, 3, 1, 0.9500, '2026-01-27 05:46:34', 1, 'Auto-assigned during copy creation'),
(69, 44, 1, 'A', 1, 3, 1, 'A', 1, 3, 2, 0.9500, '2026-01-27 05:46:34', 1, 'Auto-assigned during copy creation'),
(70, 44, 1, 'A', 1, 3, 1, 'A', 1, 3, 3, 0.9500, '2026-01-27 05:46:34', 1, 'Auto-assigned during copy creation'),
(71, 44, 1, 'A', 1, 3, 1, 'A', 1, 3, 4, 0.9500, '2026-01-27 05:46:34', 1, 'Auto-assigned during copy creation'),
(72, 44, 1, 'A', 1, 3, 1, 'A', 1, 3, 5, 0.9500, '2026-01-27 05:46:34', 1, 'Auto-assigned during copy creation'),
(73, 42, 4, 'D', 2, 3, 1, 'D', 2, 3, 1, 0.9500, '2026-01-27 05:47:09', 1, 'Auto-assigned during copy creation'),
(74, 42, 4, 'D', 2, 3, 1, 'D', 2, 3, 2, 0.9500, '2026-01-27 05:47:09', 1, 'Auto-assigned during copy creation'),
(75, 42, 4, 'D', 2, 3, 1, 'D', 2, 3, 3, 0.9500, '2026-01-27 05:47:09', 1, 'Auto-assigned during copy creation'),
(76, 46, 4, 'D', 3, 1, 1, 'D', 3, 1, 1, 0.9500, '2026-01-27 05:47:18', 1, 'Auto-assigned during copy creation'),
(77, 46, 4, 'D', 3, 1, 1, 'D', 3, 1, 2, 0.9500, '2026-01-27 05:47:18', 1, 'Auto-assigned during copy creation'),
(78, 46, 4, 'D', 3, 1, 1, 'D', 3, 1, 3, 0.9500, '2026-01-27 05:47:18', 1, 'Auto-assigned during copy creation'),
(79, 46, 4, 'D', 3, 1, 1, 'D', 3, 1, 4, 0.9500, '2026-01-27 05:47:18', 1, 'Auto-assigned during copy creation'),
(80, 46, 4, 'D', 3, 1, 1, 'D', 3, 1, 5, 0.9500, '2026-01-27 05:47:18', 1, 'Auto-assigned during copy creation'),
(81, 46, 4, 'D', 3, 1, 1, 'D', 3, 1, 6, 0.9500, '2026-01-27 05:47:18', 1, 'Auto-assigned during copy creation'),
(82, 46, 4, 'D', 3, 1, 1, 'D', 3, 1, 7, 0.9500, '2026-01-27 05:47:18', 1, 'Auto-assigned during copy creation'),
(83, 39, 1, 'A', 2, 2, 3, 'A', 2, 2, 3, 0.9500, '2026-01-27 05:47:38', 1, 'Auto-assigned during copy creation'),
(84, 43, 5, 'E', 2, 2, 3, 'E', 2, 2, 3, 0.9500, '2026-01-27 05:48:11', 1, 'Auto-assigned during copy creation'),
(85, 43, 5, 'E', 2, 2, 3, 'E', 2, 2, 4, 0.9500, '2026-01-27 05:48:11', 1, 'Auto-assigned during copy creation'),
(89, 54, 1, 'A', 1, 1, 1, 'A', 1, 1, 4, 0.9500, '2026-02-14 20:43:29', 1, 'Applied AI recommendation for: The Pragmatic Programmer: From Journeyman to Master'),
(90, 54, 1, 'A', 1, 1, 1, 'A', 1, 1, 5, 0.9500, '2026-02-14 20:43:29', 1, 'Applied AI recommendation for: The Pragmatic Programmer: From Journeyman to Master'),
(91, 54, 1, 'A', 1, 1, 1, 'A', 1, 2, 4, 0.9500, '2026-02-14 20:43:29', 1, 'Applied AI recommendation for: The Pragmatic Programmer: From Journeyman to Master'),
(92, 54, 1, 'A', 1, 1, 1, 'A', 2, 1, 4, 0.9500, '2026-02-14 20:43:29', 1, 'Applied AI recommendation for: The Pragmatic Programmer: From Journeyman to Master'),
(93, 54, 1, 'A', 1, 1, 1, 'A', 1, 1, 6, 0.9500, '2026-02-14 20:43:29', 1, 'Applied AI recommendation for: The Pragmatic Programmer: From Journeyman to Master'),
(94, 41, 4, 'D', 3, 2, 1, 'D', 3, 2, 1, 0.9500, '2026-02-15 01:35:37', 1, 'Auto-assigned during copy creation'),
(95, 41, 4, 'D', 3, 2, 1, 'D', 3, 2, 2, 0.9500, '2026-02-15 01:35:37', 1, 'Auto-assigned during copy creation'),
(96, 41, 4, 'D', 3, 2, 1, 'D', 3, 2, 3, 0.9500, '2026-02-15 01:35:37', 1, 'Auto-assigned during copy creation'),
(97, 41, 4, 'D', 3, 2, 1, 'D', 3, 2, 4, 0.9500, '2026-02-15 01:35:37', 1, 'Auto-assigned during copy creation'),
(98, 41, 4, 'D', 3, 2, 1, 'D', 3, 2, 5, 0.9500, '2026-02-15 01:35:37', 1, 'Auto-assigned during copy creation'),
(99, 41, 4, 'D', 3, 2, 1, 'D', 3, 2, 6, 0.9500, '2026-02-15 01:35:37', 1, 'Auto-assigned during copy creation'),
(100, 41, 4, 'D', 3, 2, 1, 'D', 3, 2, 7, 0.9500, '2026-02-15 01:35:37', 1, 'Auto-assigned during copy creation'),
(101, 41, 4, 'D', 3, 2, 1, 'D', 3, 2, 8, 0.9500, '2026-02-15 01:35:37', 1, 'Auto-assigned during copy creation'),
(102, 41, 4, 'D', 3, 2, 1, 'D', 3, 2, 9, 0.9500, '2026-02-15 01:35:37', 1, 'Auto-assigned during copy creation'),
(103, 41, 4, 'D', 3, 2, 1, 'D', 3, 2, 10, 0.9500, '2026-02-15 01:35:37', 1, 'Auto-assigned during copy creation'),
(104, 53, 2, 'B', 1, 1, 1, 'B', 1, 2, 1, 0.9500, '2026-02-15 04:05:20', 1, 'Applied AI recommendation for: Man\'s Search for Meaning'),
(105, 53, 2, 'B', 1, 1, 1, 'B', 1, 2, 2, 0.9500, '2026-02-15 04:05:20', 1, 'Applied AI recommendation for: Man\'s Search for Meaning'),
(106, 53, 2, 'B', 1, 1, 1, 'B', 1, 2, 3, 0.9500, '2026-02-15 04:05:20', 1, 'Applied AI recommendation for: Man\'s Search for Meaning'),
(107, 53, 2, 'B', 1, 1, 1, 'B', 1, 1, 5, 0.9500, '2026-02-15 04:05:21', 1, 'Applied AI recommendation for: Man\'s Search for Meaning'),
(108, 53, 2, 'B', 1, 1, 1, 'B', 1, 1, 6, 0.9500, '2026-02-15 04:05:21', 1, 'Applied AI recommendation for: Man\'s Search for Meaning'),
(109, 53, 2, 'B', 1, 1, 1, 'B', 1, 1, 7, 0.9500, '2026-02-15 04:05:21', 1, 'Applied AI recommendation for: Man\'s Search for Meaning'),
(110, 59, 3, 'C', 1, 1, 1, 'C', 1, 1, 1, 0.9500, '2026-02-15 04:05:22', 1, 'Applied AI recommendation for: The Selfish Gene'),
(111, 59, 3, 'C', 1, 1, 1, 'C', 1, 1, 2, 0.9500, '2026-02-15 04:05:22', 1, 'Applied AI recommendation for: The Selfish Gene'),
(112, 59, 3, 'C', 1, 1, 1, 'C', 1, 1, 3, 0.9500, '2026-02-15 04:05:22', 1, 'Applied AI recommendation for: The Selfish Gene'),
(113, 59, 3, 'C', 1, 1, 1, 'C', 1, 1, 4, 0.9500, '2026-02-15 04:05:22', 1, 'Applied AI recommendation for: The Selfish Gene'),
(114, 59, 3, 'C', 1, 1, 1, 'C', 1, 1, 5, 0.9500, '2026-02-15 04:05:23', 1, 'Applied AI recommendation for: The Selfish Gene'),
(115, 64, 3, 'C', 1, 1, 1, 'C', 1, 2, 1, 0.9500, '2026-02-15 04:05:26', 1, 'Applied AI recommendation for: A Brief History of Time'),
(116, 64, 3, 'C', 1, 1, 1, 'C', 1, 2, 2, 0.9500, '2026-02-15 04:05:27', 1, 'Applied AI recommendation for: A Brief History of Time'),
(117, 64, 3, 'C', 1, 1, 1, 'C', 1, 2, 3, 0.9500, '2026-02-15 04:05:27', 1, 'Applied AI recommendation for: A Brief History of Time'),
(118, 64, 3, 'C', 1, 1, 1, 'C', 1, 2, 4, 0.9500, '2026-02-15 04:05:27', 1, 'Applied AI recommendation for: A Brief History of Time'),
(119, 64, 3, 'C', 1, 1, 1, 'C', 1, 1, 6, 0.9500, '2026-02-15 04:05:27', 1, 'Applied AI recommendation for: A Brief History of Time'),
(120, 64, 3, 'C', 1, 1, 1, 'C', 1, 1, 7, 0.9500, '2026-02-15 04:05:28', 1, 'Applied AI recommendation for: A Brief History of Time'),
(121, 65, 3, 'C', 1, 1, 1, 'C', 2, 1, 1, 0.9500, '2026-02-15 04:05:29', 1, 'Applied AI recommendation for: A Brief History of Time'),
(122, 65, 3, 'C', 1, 1, 1, 'C', 2, 1, 2, 0.9500, '2026-02-15 04:05:29', 1, 'Applied AI recommendation for: A Brief History of Time'),
(123, 65, 3, 'C', 1, 1, 1, 'C', 2, 1, 3, 0.9500, '2026-02-15 04:05:29', 1, 'Applied AI recommendation for: A Brief History of Time'),
(124, 65, 3, 'C', 1, 1, 1, 'C', 2, 1, 4, 0.9500, '2026-02-15 04:05:29', 1, 'Applied AI recommendation for: A Brief History of Time'),
(125, 65, 3, 'C', 1, 1, 1, 'C', 1, 2, 5, 0.9500, '2026-02-15 04:05:30', 1, 'Applied AI recommendation for: A Brief History of Time'),
(126, 65, 3, 'C', 1, 1, 1, 'C', 1, 3, 1, 0.9500, '2026-02-15 04:05:33', 1, 'Applied AI recommendation for: A Brief History of Time'),
(127, 53, 2, 'B', 1, 1, 1, 'B', 2, 1, 1, 0.9500, '2026-02-15 07:01:08', 1, 'Applied AI recommendation for: Man\'s Search for Meaning');

-- --------------------------------------------------------

--
-- Table structure for table `attendance_logs`
--

CREATE TABLE `attendance_logs` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `patron_id` int(11) NOT NULL,
  `library_id` varchar(32) NOT NULL,
  `time_in` datetime NOT NULL,
  `time_out` datetime DEFAULT NULL,
  `status` enum('in','out') DEFAULT 'in',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `attendance_logs`
--

INSERT INTO `attendance_logs` (`id`, `user_id`, `patron_id`, `library_id`, `time_in`, `time_out`, `status`, `created_at`) VALUES
(1, 13, 11, '123123123', '2026-01-07 18:39:32', '2026-01-07 18:42:45', 'out', '2026-01-07 10:39:32');

-- --------------------------------------------------------

--
-- Table structure for table `audit_logs`
--

CREATE TABLE `audit_logs` (
  `id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `action` varchar(32) NOT NULL,
  `entity` varchar(64) NOT NULL,
  `entity_id` int(11) DEFAULT NULL,
  `details` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `audit_logs`
--

INSERT INTO `audit_logs` (`id`, `user_id`, `action`, `entity`, `entity_id`, `details`, `created_at`) VALUES
(1013, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 06:04:26'),
(1014, NULL, 'update', 'item_status', 4, '{\"item_name\":\"Bookend Set\",\"item_code\":\"LIB-OTHER-004\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 11:26:12'),
(1015, NULL, 'update', 'item_status', 15, '{\"item_name\":\"Wooden Bookshelf\",\"item_code\":\"LIB-FUR-001\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 11:48:17'),
(1016, NULL, 'update', 'item_status', 14, '{\"item_name\":\"Study Table\",\"item_code\":\"LIB-FUR-002\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 11:48:21'),
(1017, NULL, 'update', 'item_status', 13, '{\"item_name\":\"Office Chair\",\"item_code\":\"LIB-FUR-003\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 11:48:26'),
(1018, NULL, 'update', 'item_status', 12, '{\"item_name\":\"Magazine Rack\",\"item_code\":\"LIB-FUR-004\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 11:48:29'),
(1019, NULL, 'update', 'item_status', 11, '{\"item_name\":\"Book Cart\",\"item_code\":\"LIB-EQP-003\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 11:48:38'),
(1020, NULL, 'update', 'item_status', 10, '{\"item_name\":\"Projector\",\"item_code\":\"LIB-ELEC-001\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 11:48:41'),
(1021, NULL, 'update', 'item_status', 9, '{\"item_name\":\"Desktop Computer\",\"item_code\":\"LIB-ELEC-002\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 11:48:45'),
(1022, 1, 'logout', 'auth', NULL, 'Laptop/Desktop', '2026-02-14 12:03:40'),
(1023, NULL, 'otp_sent', 'auth', 13, 'Laptop/Desktop', '2026-02-14 12:34:52'),
(1024, NULL, 'otp_sent', 'auth', 13, 'Laptop/Desktop', '2026-02-14 12:36:44'),
(1025, NULL, 'otp_sent', 'auth', 13, 'Laptop/Desktop', '2026-02-14 12:38:13'),
(1026, 13, 'login', 'auth', 13, 'Laptop/Desktop', '2026-02-14 12:38:21'),
(1027, 13, 'logout', 'auth', NULL, 'Laptop/Desktop', '2026-02-14 12:38:24'),
(1028, NULL, 'otp_sent', 'auth', 13, 'Laptop/Desktop', '2026-02-14 12:41:12'),
(1029, 13, 'login', 'auth', 13, 'Laptop/Desktop', '2026-02-14 12:41:36'),
(1030, 13, 'logout', 'auth', NULL, 'Laptop/Desktop', '2026-02-14 12:42:07'),
(1031, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 12:42:44'),
(1032, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 12:42:55'),
(1033, 1, 'delete', 'books', 55, 'Laptop/Desktop', '2026-02-14 12:43:42'),
(1034, 1, 'update', 'ebooks', 30, '{\"title\":\"asdasdaa\"}', '2026-02-14 12:43:59'),
(1035, 1, 'update', 'ebooks', 29, '{\"title\":\"asd23222\"}', '2026-02-14 12:44:14'),
(1036, 1, 'restore', 'ebooks', 29, '{\"restored\":true}', '2026-02-14 12:44:21'),
(1037, 1, 'restore', 'ebooks', 30, '{\"restored\":true}', '2026-02-14 12:44:26'),
(1038, 1, 'update', 'ebooks', 30, '{\"title\":\"asdasdaa\"}', '2026-02-14 12:48:09'),
(1039, 1, 'restore', 'ebooks', 30, '{\"restored\":true}', '2026-02-14 12:48:33'),
(1040, NULL, 'otp_sent', 'auth', 13, 'Laptop/Desktop', '2026-02-14 13:01:53'),
(1041, 13, 'login', 'auth', 13, 'Laptop/Desktop', '2026-02-14 13:02:08'),
(1042, 1, 'update', 'ebooks', 30, '{\"title\":\"asdasdaa\"}', '2026-02-14 13:03:21'),
(1043, 1, 'restore', 'ebooks', 30, '{\"restored\":true}', '2026-02-14 13:03:26'),
(1044, 1, 'update', 'ebooks', 30, '{\"title\":\"asdasdaa\"}', '2026-02-14 13:03:36'),
(1045, 1, 'restore', 'ebooks', 30, '{\"restored\":true}', '2026-02-14 13:03:41'),
(1046, 1, 'reject', 'ebook_requests', 6, '{\"ebook_id\":30,\"ebook_title\":\"asdasdaa\",\"patron_id\":11,\"rejection_reason\":\"asd\"}', '2026-02-14 13:03:54'),
(1047, 13, 'create', 'ebook_requests', 7, '{\"ebook_title\":\"asdasdaa\",\"access_type\":\"restricted\"}', '2026-02-14 13:04:03'),
(1048, 1, 'update', 'ebooks', 29, '{\"title\":\"asd232221\"}', '2026-02-14 13:04:37'),
(1049, 1, 'update', 'ebooks', 28, '{\"title\":\"asd\"}', '2026-02-14 13:04:41'),
(1050, 1, 'update', 'ebooks', 27, '{\"title\":\"Introduction to Computer Science1\"}', '2026-02-14 13:04:47'),
(1051, 1, 'update', 'ebooks', 25, '{\"title\":\"Fundamentals of Database Systems2\"}', '2026-02-14 13:04:51'),
(1052, 1, 'update', 'ebooks', 21, '{\"title\":\"Introduction to Computer Programming1\"}', '2026-02-14 13:04:55'),
(1053, 1, 'reject', 'ebook_requests', 7, '{\"ebook_id\":30,\"ebook_title\":\"asdasdaa\",\"patron_id\":11,\"rejection_reason\":\"asd\"}', '2026-02-14 13:05:42'),
(1054, 13, 'create', 'ebook_requests', 8, '{\"ebook_title\":\"asdasdaa\",\"access_type\":\"restricted\",\"reason\":\"asdasd\"}', '2026-02-14 13:28:06'),
(1055, 1, 'update', 'ebooks', 30, '{\"title\":\"asdasdaaa\"}', '2026-02-14 13:53:56'),
(1056, 1, 'approve', 'ebook_requests', 8, '{\"ebook_id\":30,\"ebook_title\":\"asdasdaaa\",\"patron_id\":11,\"patron_borrow_count\":2}', '2026-02-14 13:56:27'),
(1057, 1, 'logout', 'auth', NULL, 'Laptop/Desktop', '2026-02-14 14:02:58'),
(1058, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:03:36'),
(1059, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:03:53'),
(1060, 1, 'logout', 'auth', NULL, 'Laptop/Desktop', '2026-02-14 14:03:59'),
(1061, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:04:26'),
(1062, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:04:47'),
(1063, 1, 'logout', 'auth', NULL, 'Laptop/Desktop', '2026-02-14 14:04:51'),
(1064, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:05:05'),
(1065, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:05:12'),
(1066, 1, 'logout', 'auth', NULL, 'Laptop/Desktop', '2026-02-14 14:15:01'),
(1067, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:15:40'),
(1068, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:15:49'),
(1069, 1, 'logout', 'auth', NULL, 'Laptop/Desktop', '2026-02-14 14:18:21'),
(1070, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:18:43'),
(1071, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:18:49'),
(1072, 1, 'logout', 'auth', NULL, 'Laptop/Desktop', '2026-02-14 14:25:30'),
(1073, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:25:54'),
(1074, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:25:59'),
(1075, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:28:47'),
(1076, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:28:52'),
(1077, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:35:43'),
(1078, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 14:35:48'),
(1079, 13, 'password_otp_sent', 'auth', 13, 'Laptop/Desktop', '2026-02-14 14:50:39'),
(1080, 13, 'password_otp_verified', 'auth', 13, 'Laptop/Desktop', '2026-02-14 14:51:15'),
(1081, 13, 'password_change', 'auth', 13, 'Laptop/Desktop', '2026-02-14 14:51:15'),
(1082, NULL, 'otp_sent', 'auth', 13, 'Laptop/Desktop', '2026-02-14 14:51:44'),
(1083, 13, 'login', 'auth', 13, 'Laptop/Desktop', '2026-02-14 14:51:51'),
(1084, 13, 'password_otp_sent', 'auth', 13, 'Laptop/Desktop', '2026-02-14 14:53:56'),
(1085, 13, 'password_otp_verified', 'auth', 13, 'Laptop/Desktop', '2026-02-14 14:54:10'),
(1086, 13, 'password_change', 'auth', 13, 'Laptop/Desktop', '2026-02-14 14:54:10'),
(1087, NULL, 'otp_sent', 'auth', 13, 'Laptop/Desktop', '2026-02-14 14:54:33'),
(1088, 13, 'login', 'auth', 13, 'Laptop/Desktop', '2026-02-14 14:54:41'),
(1089, NULL, 'otp_sent', 'auth', 13, 'Laptop/Desktop', '2026-02-14 14:57:59'),
(1090, 13, 'login', 'auth', 13, 'Laptop/Desktop', '2026-02-14 14:58:08'),
(1091, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 15:28:52'),
(1092, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 15:28:53'),
(1093, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 15:28:55'),
(1094, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 15:28:56'),
(1095, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 15:28:57'),
(1096, NULL, 'otp_resend', 'auth', 1, 'Laptop/Desktop', '2026-02-14 15:31:42'),
(1097, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 15:32:11'),
(1098, NULL, 'import', 'books', 55, '{\"storage_id\":6,\"title\":\"The Selfish Gene\"}', '2026-02-14 15:39:21'),
(1099, 1, 'delete', 'books', 55, 'Laptop/Desktop', '2026-02-14 15:40:33'),
(1100, NULL, 'import', 'books', 56, '{\"storage_id\":9,\"title\":\"A Brief History of Time\"}', '2026-02-14 15:43:25'),
(1101, NULL, 'import', 'ebooks', 32, '{\"storage_id\":2,\"title\":\"ksadia\"}', '2026-02-14 15:46:51'),
(1102, NULL, 'sync_student', 'users', 14, 'Laptop/Desktop', '2026-02-14 15:47:59'),
(1103, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 15:48:01'),
(1104, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-14 15:48:45'),
(1105, 14, 'create', 'ebook_requests', 9, '{\"ebook_title\":\"asdasdaaa\",\"access_type\":\"restricted\",\"reason\":\"asdasd\"}', '2026-02-14 15:49:52'),
(1106, 1, 'approve', 'ebook_requests', 9, '{\"ebook_id\":30,\"ebook_title\":\"asdasdaaa\",\"patron_id\":13,\"patron_borrow_count\":0}', '2026-02-14 15:50:27'),
(1107, 14, 'password_otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 15:56:20'),
(1108, 14, 'password_otp_verified', 'auth', 14, 'Laptop/Desktop', '2026-02-14 15:56:37'),
(1109, 14, 'password_change', 'auth', 14, 'Laptop/Desktop', '2026-02-14 15:56:37'),
(1110, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 15:57:23'),
(1111, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-14 15:57:42'),
(1112, NULL, 'otp_sent', 'auth', 1, 'Phone', '2026-02-14 15:58:19'),
(1113, NULL, 'sync_student', 'users', 14, 'Phone', '2026-02-14 15:58:59'),
(1114, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 16:06:17'),
(1115, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-14 16:06:33'),
(1116, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 16:15:07'),
(1117, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-14 16:15:19'),
(1118, NULL, 'sync_student', 'users', 15, 'Laptop/Desktop', '2026-02-14 16:23:23'),
(1119, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 16:27:19'),
(1120, NULL, 'otp_resend', 'auth', 1, 'Laptop/Desktop', '2026-02-14 16:27:51'),
(1121, NULL, 'otp_resend', 'auth', 1, 'Laptop/Desktop', '2026-02-14 16:29:11'),
(1122, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 16:30:01'),
(1123, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 16:30:16'),
(1124, NULL, 'update', 'item_status', 14, '{\"item_name\":\"Study Table\",\"item_code\":\"LIB-FUR-002\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 16:31:17'),
(1125, NULL, 'update', 'item_status', 15, '{\"item_name\":\"Wooden Bookshelf\",\"item_code\":\"LIB-FUR-001\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 16:36:14'),
(1126, NULL, 'update', 'item_status', 15, '{\"item_name\":\"Wooden Bookshelf\",\"item_code\":\"LIB-FUR-001\",\"old_status\":\"in_use\",\"new_status\":\"maintenance\"}', '2026-02-14 16:36:37'),
(1127, NULL, 'update', 'item_status', 15, '{\"item_name\":\"Wooden Bookshelf\",\"item_code\":\"LIB-FUR-001\",\"old_status\":\"maintenance\",\"new_status\":\"maintenance\"}', '2026-02-14 16:37:36'),
(1128, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 16:59:42'),
(1129, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-14 17:00:23'),
(1130, 14, 'create', 'reservations', 159, 'Laptop/Desktop', '2026-02-14 17:02:12'),
(1131, 1, 'update', 'reservations', 159, 'Laptop/Desktop', '2026-02-14 17:03:25'),
(1132, 14, 'create', 'reservations', 160, 'Laptop/Desktop', '2026-02-14 17:07:09'),
(1133, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 17:21:54'),
(1134, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 17:22:12'),
(1135, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 17:23:09'),
(1136, NULL, 'sync_student', 'users', 16, 'Laptop/Desktop', '2026-02-14 17:35:48'),
(1137, NULL, 'otp_sent', 'auth', 16, 'Laptop/Desktop', '2026-02-14 17:35:50'),
(1138, 16, 'login', 'auth', 16, 'Laptop/Desktop', '2026-02-14 17:36:19'),
(1139, 1, 'restore', 'books_archive', 4, '{\"title\":\"The Selfish Gene\",\"notes\":\"SFSFISJIJDIW\"}', '2026-02-14 17:40:08'),
(1140, 1, 'update', 'users', 14, 'Laptop/Desktop', '2026-02-14 17:41:38'),
(1141, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 17:42:39'),
(1142, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-14 17:42:57'),
(1143, 1, 'update', 'users', 14, 'Laptop/Desktop', '2026-02-14 17:43:49'),
(1144, 1, 'update', 'users', 14, 'Laptop/Desktop', '2026-02-14 17:44:08'),
(1145, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 17:54:10'),
(1146, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-14 17:54:22'),
(1147, 1, 'update', 'users', 14, 'Laptop/Desktop', '2026-02-14 18:03:53'),
(1148, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 18:04:07'),
(1149, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-14 18:04:29'),
(1150, 1, 'update', 'users', 14, 'Laptop/Desktop', '2026-02-14 18:05:46'),
(1151, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 18:10:01'),
(1152, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 18:10:38'),
(1153, 1, 'delete', 'books', 41, 'Laptop/Desktop', '2026-02-14 18:15:12'),
(1154, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 18:23:51'),
(1155, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 18:24:22'),
(1156, 1, 'restore', 'books_archive', 5, '{\"title\":\"1984\",\"notes\":\"SADA\"}', '2026-02-14 18:24:35'),
(1157, 1, 'delete', 'books', 56, 'Laptop/Desktop', '2026-02-14 18:25:28'),
(1158, 1, 'delete', 'books', 63, 'Laptop/Desktop', '2026-02-14 18:26:07'),
(1159, 1, 'restore', 'books_archive', 7, '{\"title\":\"1984\",\"notes\":\"DWADA\"}', '2026-02-14 18:26:13'),
(1160, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 18:26:47'),
(1161, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-14 18:27:10'),
(1162, 1, 'update', 'users', 14, 'Laptop/Desktop', '2026-02-14 18:27:29'),
(1163, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 18:27:58'),
(1164, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-14 18:28:11'),
(1165, 1, 'update', 'users', 14, 'Laptop/Desktop', '2026-02-14 18:28:27'),
(1166, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 18:39:12'),
(1167, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-14 18:39:36'),
(1168, 14, 'create', 'reservations', 161, 'Laptop/Desktop', '2026-02-14 18:44:51'),
(1169, 1, 'create', 'borrow_logs', 113, 'Laptop/Desktop', '2026-02-14 18:45:45'),
(1170, 1, 'update', 'reservations', 161, 'Laptop/Desktop', '2026-02-14 18:45:45'),
(1171, 14, 'create', 'reservations', 162, 'Laptop/Desktop', '2026-02-14 18:52:17'),
(1172, 1, 'update', 'reservations', 162, 'Laptop/Desktop', '2026-02-14 18:52:23'),
(1173, 1, 'update', 'borrow_logs', 112, 'Laptop/Desktop', '2026-02-14 18:53:05'),
(1174, 1, 'update', 'book_copies', 195, 'Laptop/Desktop', '2026-02-14 18:53:06'),
(1175, 1, 'update', 'reservations', 158, 'Laptop/Desktop', '2026-02-14 18:53:06'),
(1176, 14, 'create', 'reservations', 163, 'Laptop/Desktop', '2026-02-14 18:57:14'),
(1177, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 18:57:28'),
(1178, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 18:57:47'),
(1179, 1, 'update', 'users', 14, 'Laptop/Desktop', '2026-02-14 18:58:25'),
(1180, 1, 'create', 'borrow_logs', 114, 'Laptop/Desktop', '2026-02-14 18:59:21'),
(1181, 1, 'update', 'reservations', 163, 'Laptop/Desktop', '2026-02-14 18:59:21'),
(1182, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 19:08:54'),
(1183, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 19:09:21'),
(1184, 1, 'update', 'users', 13, 'Laptop/Desktop', '2026-02-14 19:10:02'),
(1185, NULL, 'import', 'books', 54, '{\"storage_id\":10,\"title\":\"The Pragmatic Programmer: From Journeyman to Master\"}', '2026-02-14 19:11:31'),
(1186, NULL, 'sync_student', 'users', 16, 'Laptop/Desktop', '2026-02-14 19:19:39'),
(1187, NULL, 'otp_sent', 'auth', 16, 'Laptop/Desktop', '2026-02-14 19:19:51'),
(1188, 16, 'login', 'auth', 16, 'Laptop/Desktop', '2026-02-14 19:20:31'),
(1189, 1, 'update', 'borrow_logs', 114, 'Laptop/Desktop', '2026-02-14 19:24:29'),
(1190, 1, 'update', 'book_copies', 305, 'Laptop/Desktop', '2026-02-14 19:24:29'),
(1191, 1, 'update', 'reservations', 163, 'Laptop/Desktop', '2026-02-14 19:24:30'),
(1192, NULL, 'sync_student', 'users', 17, 'Laptop/Desktop', '2026-02-14 19:26:14'),
(1193, NULL, 'otp_sent', 'auth', 17, 'Laptop/Desktop', '2026-02-14 19:26:15'),
(1194, NULL, 'otp_sent', 'auth', 16, 'Laptop/Desktop', '2026-02-14 19:27:51'),
(1195, 16, 'login', 'auth', 16, 'Laptop/Desktop', '2026-02-14 19:29:13'),
(1196, 1, 'create', 'ebook_request', 1, '{\"title\": \"DWADA\", \"author\": \"DWADWA\", \"requester_type\": \"staff\"}', '2026-02-14 19:29:22'),
(1197, 1, 'request', 'ebook_request', 1, '{\"title\":\"DWADA\",\"author\":\"DWADWA\",\"reason\":\"WQEQEWQ\",\"price\":3123}', '2026-02-14 19:29:22'),
(1198, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 19:36:22'),
(1199, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 19:36:59'),
(1200, 16, 'create', 'reservations', 164, 'Laptop/Desktop', '2026-02-14 19:40:59'),
(1201, 1, 'create', 'borrow_logs', 115, 'Laptop/Desktop', '2026-02-14 19:41:57'),
(1202, 1, 'update', 'reservations', 164, 'Laptop/Desktop', '2026-02-14 19:41:57'),
(1203, NULL, 'sync_student', 'users', 18, 'Laptop/Desktop', '2026-02-14 19:44:25'),
(1204, NULL, 'otp_sent', 'auth', 18, 'Laptop/Desktop', '2026-02-14 19:44:27'),
(1205, 18, 'login', 'auth', 18, 'Laptop/Desktop', '2026-02-14 19:44:56'),
(1206, 1, 'update', 'users', 18, 'Laptop/Desktop', '2026-02-14 19:45:23'),
(1207, NULL, 'sync_student', 'users', 19, 'Laptop/Desktop', '2026-02-14 19:46:13'),
(1208, NULL, 'otp_sent', 'auth', 19, 'Laptop/Desktop', '2026-02-14 19:46:15'),
(1209, 1, 'update', 'users', 19, 'Laptop/Desktop', '2026-02-14 19:46:28'),
(1210, NULL, 'sync_student', 'users', 20, 'Laptop/Desktop', '2026-02-14 19:46:38'),
(1211, NULL, 'otp_sent', 'auth', 20, 'Laptop/Desktop', '2026-02-14 19:46:40'),
(1212, 1, 'update', 'users', 20, 'Laptop/Desktop', '2026-02-14 19:47:03'),
(1213, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 19:47:09'),
(1214, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 19:47:27'),
(1215, 1, 'update', 'users', 20, 'Laptop/Desktop', '2026-02-14 19:47:35'),
(1216, NULL, 'otp_sent', 'auth', 18, 'Laptop/Desktop', '2026-02-14 19:48:30'),
(1217, 18, 'login', 'auth', 18, 'Laptop/Desktop', '2026-02-14 19:48:44'),
(1218, 16, 'create', 'ebook_requests', 10, '{\"ebook_title\":\"asdasdaaa\",\"access_type\":\"restricted\",\"reason\":\"dsadaw\"}', '2026-02-14 19:49:24'),
(1219, 1, 'approve', 'ebook_requests', 10, '{\"ebook_id\":30,\"ebook_title\":\"asdasdaaa\",\"patron_id\":15,\"patron_borrow_count\":0}', '2026-02-14 19:49:59'),
(1220, NULL, 'sync_student', 'users', 21, 'Laptop/Desktop', '2026-02-14 19:53:48'),
(1221, NULL, 'otp_sent', 'auth', 21, 'Laptop/Desktop', '2026-02-14 19:53:49'),
(1222, NULL, 'sync_student', 'users', 22, 'Laptop/Desktop', '2026-02-14 19:54:02'),
(1223, NULL, 'otp_sent', 'auth', 22, 'Laptop/Desktop', '2026-02-14 19:54:04'),
(1224, NULL, 'sync_student', 'users', 23, 'Laptop/Desktop', '2026-02-14 19:54:30'),
(1225, NULL, 'otp_sent', 'auth', 23, 'Laptop/Desktop', '2026-02-14 19:54:32'),
(1226, 16, 'create', 'clearances', 4, '{\"library_id\":\"\",\"action\":\"student_submitted\"}', '2026-02-14 19:54:56'),
(1227, NULL, 'sync_student', 'users', 24, 'Laptop/Desktop', '2026-02-14 19:55:33'),
(1228, NULL, 'otp_sent', 'auth', 24, 'Laptop/Desktop', '2026-02-14 19:55:34'),
(1229, NULL, 'sync_student', 'users', 25, 'Laptop/Desktop', '2026-02-14 19:55:42'),
(1230, NULL, 'otp_sent', 'auth', 25, 'Laptop/Desktop', '2026-02-14 19:55:43'),
(1231, NULL, 'approve', 'clearances', 4, 'Clearance approved by admin', '2026-02-14 19:55:46'),
(1232, NULL, 'sync_student', 'users', 26, 'Laptop/Desktop', '2026-02-14 19:56:50'),
(1233, NULL, 'otp_sent', 'auth', 26, 'Laptop/Desktop', '2026-02-14 19:56:52'),
(1234, NULL, 'sync_student', 'users', 27, 'Laptop/Desktop', '2026-02-14 19:57:03'),
(1235, NULL, 'otp_sent', 'auth', 27, 'Laptop/Desktop', '2026-02-14 19:57:04'),
(1236, NULL, 'sync_student', 'users', 28, 'Laptop/Desktop', '2026-02-14 19:57:18'),
(1237, NULL, 'otp_sent', 'auth', 28, 'Laptop/Desktop', '2026-02-14 19:57:20'),
(1238, 1, 'update', 'library_attendance', 0, 'Laptop/Desktop', '2026-02-14 19:59:22'),
(1239, 1, 'update', 'books', 64, 'Laptop/Desktop', '2026-02-14 20:07:18'),
(1240, 1, 'update', 'books', 65, 'Laptop/Desktop', '2026-02-14 20:07:32'),
(1241, 1, 'update', 'books', 53, 'Laptop/Desktop', '2026-02-14 20:08:10'),
(1242, 1, 'update', 'books', 54, 'Laptop/Desktop', '2026-02-14 20:09:15'),
(1243, 1, 'restore', 'ebooks', 21, '{\"restored\":true}', '2026-02-14 20:10:51'),
(1244, 1, 'restore', 'ebooks', 25, '{\"restored\":true}', '2026-02-14 20:10:55'),
(1245, 1, 'restore', 'ebooks', 27, '{\"restored\":true}', '2026-02-14 20:10:59'),
(1246, 1, 'restore', 'ebooks', 28, '{\"restored\":true}', '2026-02-14 20:11:04'),
(1247, 1, 'update', 'ebooks', 27, '{\"title\":\"Introduction to Computer Science1\"}', '2026-02-14 20:13:04'),
(1248, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 20:13:52'),
(1249, 1, 'update', 'ebooks', 25, '{\"title\":\"Fundamentals of Database Systems2\"}', '2026-02-14 20:13:53'),
(1250, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 20:14:06'),
(1251, 1, 'update', 'ebooks', 21, '{\"title\":\"Introduction to Computer Programming1\"}', '2026-02-14 20:17:11'),
(1252, 1, 'update', 'books', 59, 'Laptop/Desktop', '2026-02-14 20:21:49'),
(1253, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 20:26:03'),
(1254, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 20:26:44'),
(1255, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 20:42:28'),
(1256, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 20:42:35'),
(1257, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 20:55:10'),
(1258, NULL, 'create_request', 'storage', 14, '{\"request_id\":\"REQ-6990E23343E59\",\"type\":\"book\",\"title\":\"Cosmos\"}', '2026-02-14 20:59:31'),
(1259, NULL, 'otp_resend', 'auth', 1, 'Laptop/Desktop', '2026-02-14 21:07:00'),
(1260, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 21:07:37'),
(1261, 1, 'update', 'ebooks', 21, '{\"title\":\"The Wealth of Networks\"}', '2026-02-14 21:12:44'),
(1262, NULL, 'custodian_update', 'storage_request', 14, '{\"status\":\"approved\",\"reason\":\"\"}', '2026-02-14 21:13:01'),
(1263, NULL, 'import_approved', 'books', 67, '{\"request_id\":\"REQ-6990E23343E59\",\"title\":\"Cosmos\"}', '2026-02-14 21:13:07'),
(1264, NULL, 'create_request', 'storage', 15, '{\"request_id\":\"REQ-6990E5F3DD6CC\",\"type\":\"book\",\"title\":\"A Brief History of Time\"}', '2026-02-14 21:15:31'),
(1265, NULL, 'custodian_update', 'storage_request', 15, '{\"status\":\"approved\",\"reason\":\"\"}', '2026-02-14 21:15:43'),
(1266, NULL, 'import_approved', 'books', 64, '{\"request_id\":\"REQ-6990E5F3DD6CC\",\"title\":\"A Brief History of Time\"}', '2026-02-14 21:15:56'),
(1267, 1, 'delete', 'books', 64, 'Laptop/Desktop', '2026-02-14 21:16:34'),
(1268, NULL, 'create_request', 'storage', 16, '{\"request_id\":\"REQ-6990E66497FC5\",\"type\":\"book\",\"title\":\"The Art of Computer Programming, Volume 1\"}', '2026-02-14 21:17:24'),
(1269, NULL, 'custodian_update', 'storage_request', 16, '{\"status\":\"approved\",\"reason\":\"\"}', '2026-02-14 21:17:29'),
(1270, NULL, 'import_approved', 'books', 68, '{\"request_id\":\"REQ-6990E66497FC5\",\"title\":\"The Art of Computer Programming, Volume 1\"}', '2026-02-14 21:17:35'),
(1271, 1, 'update', 'books', 68, 'Laptop/Desktop', '2026-02-14 21:17:59'),
(1272, NULL, 'create_request', 'storage', 17, '{\"request_id\":\"REQ-6990E6B73F41B\",\"type\":\"ebook\",\"title\":\"Silent Light\"}', '2026-02-14 21:18:47'),
(1273, NULL, 'custodian_update', 'storage_request', 17, '{\"status\":\"approved\",\"reason\":\"\"}', '2026-02-14 21:18:54'),
(1274, 1, 'update', 'ebooks', 32, '{\"title\":\"The Open Revolution: Rewriting the rules of the information age\"}', '2026-02-14 21:20:25'),
(1275, 1, 'delete', 'books', 67, 'Laptop/Desktop', '2026-02-14 21:21:14'),
(1276, 1, 'delete', 'books', 68, 'Laptop/Desktop', '2026-02-14 21:21:25'),
(1277, 1, 'update', 'ebooks', 30, '{\"title\":\"On the Meaning of Sin\"}', '2026-02-14 21:24:14'),
(1278, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 21:26:53'),
(1279, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-14 21:29:02'),
(1280, 1, 'update', 'ebooks', 28, '{\"title\":\"An Introduction to the Corps of Marine Trained Messiahnists!\"}', '2026-02-14 21:31:24'),
(1281, 1, 'update', 'ebooks', 28, '{\"title\":\"An Introduction to the Corps of Marine Trained Messiahnists!\"}', '2026-02-14 21:32:06'),
(1282, 14, 'create', 'ebook_requests', 11, '{\"ebook_title\":\"The Wealth of Networks\",\"access_type\":\"restricted\",\"reason\":\"NEED TO READ THIS BOOK\"}', '2026-02-14 21:36:18'),
(1283, NULL, 'import_approved', 'ebooks', 33, '{\"request_id\":\"REQ-6990E6B73F41B\",\"title\":\"Silent Light\"}', '2026-02-14 21:36:28'),
(1284, 1, 'update', 'ebooks', 27, '{\"title\":\"Social Life and Economics\"}', '2026-02-14 21:36:37'),
(1285, 1, 'update', 'ebooks', 33, '{\"title\":\"System Engineering & Design Architecture\"}', '2026-02-14 21:42:09'),
(1286, 1, 'restore', 'books_archive', 10, '{\"title\":\"The Art of Computer Programming, Volume 1\",\"notes\":\"\"}', '2026-02-14 21:43:16'),
(1287, 1, 'delete', 'books', 69, 'Laptop/Desktop', '2026-02-14 21:43:33'),
(1288, 1, 'update', 'ebooks', 25, '{\"title\":\"The Mathematical Universe\"}', '2026-02-14 21:46:49'),
(1289, 1, 'approve', 'ebook_requests', 11, '{\"ebook_id\":21,\"ebook_title\":\"The Wealth of Networks\",\"patron_id\":13,\"patron_borrow_count\":0}', '2026-02-14 21:48:06'),
(1290, NULL, 'create_request', 'storage', 18, '{\"request_id\":\"REQ-6990EEE85F4F1\",\"type\":\"ebook\",\"title\":\"Three Wishes\"}', '2026-02-14 21:53:44'),
(1291, NULL, 'custodian_update', 'storage_request', 18, '{\"status\":\"approved\",\"reason\":\"\"}', '2026-02-14 21:53:54'),
(1292, NULL, 'import_approved', 'ebooks', 34, '{\"request_id\":\"REQ-6990EEE85F4F1\",\"title\":\"Three Wishes\"}', '2026-02-14 21:55:09'),
(1293, 1, 'update', 'ebooks', 34, '{\"title\":\"Three Wishes\"}', '2026-02-14 21:55:30'),
(1294, 1, 'update', 'ebooks', 34, '{\"title\":\"Three Wishes\"}', '2026-02-14 21:56:54'),
(1295, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 21:58:04'),
(1296, 1, 'delete', 'users', 13, 'Laptop/Desktop', '2026-02-14 21:59:44'),
(1297, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 22:00:14'),
(1298, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 22:00:42'),
(1299, 1, 'delete', 'books', 4, 'Laptop/Desktop', '2026-02-14 22:02:00'),
(1300, 1, 'restore', 'ebooks', 29, '{\"restored\":true}', '2026-02-14 22:03:01'),
(1301, 1, 'restore', 'ebooks', 31, '{\"restored\":true}', '2026-02-14 22:03:05'),
(1302, 1, 'update', 'ebooks', 25, '{\"title\":\"The Mathematical Universe\"}', '2026-02-14 22:06:42'),
(1303, 1, 'update', 'ebooks', 28, '{\"title\":\"An Introduction to the Corps of Marine Trained Messiahnists!\"}', '2026-02-14 22:07:00'),
(1304, 1, 'update', 'ebooks', 31, '{\"title\":\"Blockchain and Crypto Currency\"}', '2026-02-14 22:08:28'),
(1305, NULL, 'create_request', 'storage', 19, '{\"request_id\":\"REQ-6990F270393B9\",\"type\":\"book\",\"title\":\"Man\'s Search for Meaning\"}', '2026-02-14 22:08:48'),
(1306, NULL, 'custodian_update', 'storage_request', 19, '{\"status\":\"approved\",\"reason\":\"\"}', '2026-02-14 22:08:53'),
(1307, 1, 'update', 'ebooks', 29, '{\"title\":\"The Doomsday Plan\"}', '2026-02-14 22:10:30'),
(1308, 1, 'delete', 'books', 12, 'Laptop/Desktop', '2026-02-14 22:11:21'),
(1309, 1, 'restore', 'books_archive', 13, '{\"title\":\"The Lean Startup: How Today\'s Entrepreneurs Use Continuous Innovation to Create Radically Successful Businesses\",\"notes\":\"\"}', '2026-02-14 22:12:08'),
(1310, 1, 'delete', 'books', 1, 'Laptop/Desktop', '2026-02-14 22:13:05'),
(1311, 1, 'update', 'users', 1, 'Laptop/Desktop', '2026-02-14 22:13:09'),
(1312, 1, 'restore', 'books_archive', 14, '{\"title\":\"Database Management Systems\",\"notes\":\"\"}', '2026-02-14 22:13:13'),
(1313, 1, 'archive', 'ebooks', 34, '{\"title\":\"Three Wishes\"}', '2026-02-14 22:21:47'),
(1314, 1, 'restore', 'ebooks', 34, '{\"restored\":true}', '2026-02-14 22:21:51'),
(1315, 1, 'delete', 'books', 66, 'Laptop/Desktop', '2026-02-14 22:23:07'),
(1316, 1, 'restore', 'books_archive', 15, '{\"title\":\"1984\",\"notes\":\"\"}', '2026-02-14 22:23:12'),
(1317, 1, 'delete', 'books', 75, 'Laptop/Desktop', '2026-02-14 22:27:36'),
(1318, 1, 'restore', 'books_archive', 16, '{\"title\":\"1984\",\"notes\":\"\"}', '2026-02-14 22:27:45'),
(1319, 1, 'archive', 'ebooks', 34, '{\"title\":\"Three Wishes\"}', '2026-02-14 22:31:01'),
(1320, 1, 'restore', 'ebooks', 34, '{\"restored\":true}', '2026-02-14 22:31:05'),
(1321, 1, 'create', 'ebook_request', 2, '{\"title\": \"the great flood\", \"author\": \"flood\", \"requester_type\": \"staff\"}', '2026-02-14 22:32:57'),
(1322, 1, 'request', 'ebook_request', 2, '{\"title\":\"the great flood\",\"author\":\"flood\",\"reason\":\"demand\",\"price\":200}', '2026-02-14 22:32:57'),
(1323, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-14 22:39:14'),
(1324, NULL, 'otp_resend', 'auth', 14, 'Laptop/Desktop', '2026-02-14 22:39:42'),
(1325, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-14 22:39:57'),
(1326, 1, 'delete', 'books', 76, 'Laptop/Desktop', '2026-02-14 22:44:08'),
(1327, 1, 'restore', 'books_archive', 17, '{\"title\":\"1984\",\"notes\":\"\"}', '2026-02-14 22:44:23'),
(1328, 14, 'create', 'ebook_requests', 12, '{\"ebook_title\":\"Blockchain and Crypto Currency\",\"access_type\":\"restricted\",\"reason\":\"NEED TO READ THIS BOOK\"}', '2026-02-14 22:48:48'),
(1329, 1, 'approve', 'ebook_requests', 12, '{\"ebook_id\":31,\"ebook_title\":\"Blockchain and Crypto Currency\",\"patron_id\":13,\"patron_borrow_count\":0}', '2026-02-14 22:50:09'),
(1330, 1, 'archive', 'ebooks', 34, '{\"title\":\"Three Wishes\"}', '2026-02-14 22:51:07'),
(1331, 1, 'restore', 'ebooks', 34, '{\"restored\":true}', '2026-02-14 22:51:17'),
(1332, NULL, 'create_request', 'storage', 20, '{\"request_id\":\"REQ-6990FD3C7AECD\",\"type\":\"book\",\"title\":\"The Elements of Typographic Style\"}', '2026-02-14 22:54:52'),
(1333, NULL, 'import_approved', 'books', 53, '{\"request_id\":\"REQ-6990F270393B9\",\"title\":\"Man\'s Search for Meaning\"}', '2026-02-14 22:55:11'),
(1334, NULL, 'create_request', 'storage', 21, '{\"request_id\":\"REQ-6990FD7E36035\",\"type\":\"ebook\",\"title\":\"Zero Revolution\"}', '2026-02-14 22:55:58'),
(1335, 14, 'create', 'reservations', 165, 'Laptop/Desktop', '2026-02-14 23:04:26'),
(1336, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 23:04:56'),
(1337, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 23:06:20'),
(1338, 1, 'create', 'borrow_logs', 116, 'Laptop/Desktop', '2026-02-14 23:06:59'),
(1339, 1, 'update', 'reservations', 165, 'Laptop/Desktop', '2026-02-14 23:06:59'),
(1340, 1, 'create', 'ebook_request', 3, '{\"title\": \"asdasd\", \"author\": \"asdasd\", \"requester_type\": \"staff\"}', '2026-02-14 23:08:34'),
(1341, 1, 'request', 'ebook_request', 3, '{\"title\":\"asdasd\",\"author\":\"asdasd\",\"reason\":\"asdasd\",\"price\":400}', '2026-02-14 23:08:34'),
(1342, 1, 'create', 'library_attendance', 9, 'Laptop/Desktop', '2026-02-14 23:10:13'),
(1343, 1, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 23:24:25'),
(1344, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 23:27:42'),
(1345, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-14 23:33:12'),
(1346, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-14 23:35:10'),
(1347, NULL, 'update', 'item_status', 14, '{\"item_name\":\"Study Table\",\"item_code\":\"LIB-FUR-002\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 23:42:48'),
(1348, NULL, 'update', 'item_status', 15, '{\"item_name\":\"Wooden Bookshelf\",\"item_code\":\"LIB-FUR-001\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 23:42:56'),
(1349, NULL, 'update', 'item_status', 13, '{\"item_name\":\"Office Chair\",\"item_code\":\"LIB-FUR-003\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 23:43:03'),
(1350, NULL, 'update', 'item_status', 12, '{\"item_name\":\"Magazine Rack\",\"item_code\":\"LIB-FUR-004\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 23:43:14'),
(1351, NULL, 'update', 'item_status', 11, '{\"item_name\":\"Book Cart\",\"item_code\":\"LIB-EQP-003\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 23:43:21'),
(1352, NULL, 'update', 'item_status', 11, '{\"item_name\":\"Book Cart\",\"item_code\":\"LIB-EQP-003\",\"old_status\":\"in_use\",\"new_status\":\"in_use\"}', '2026-02-14 23:43:23'),
(1353, NULL, 'update', 'item_status', 10, '{\"item_name\":\"Projector\",\"item_code\":\"LIB-ELEC-001\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-14 23:43:30'),
(1354, 1, 'delete', 'books', 77, 'Laptop/Desktop', '2026-02-14 23:46:42'),
(1355, 1, 'restore', 'books_archive', 18, '{\"title\":\"1984\",\"notes\":\"\"}', '2026-02-14 23:46:54'),
(1356, 14, 'create', 'reservations', 166, 'Laptop/Desktop', '2026-02-14 23:47:31'),
(1357, NULL, 'create_request', 'storage', 22, '{\"request_id\":\"REQ-69910AA12940F\",\"type\":\"item\",\"title\":\"Wooden Bookshelf\"}', '2026-02-14 23:52:01'),
(1358, 1, 'create', 'ebook_request', 4, '{\"title\": \"BOOK HISTORY\", \"author\": \"ALOG\", \"requester_type\": \"staff\"}', '2026-02-14 23:53:52'),
(1359, 1, 'request', 'ebook_request', 4, '{\"title\":\"BOOK HISTORY\",\"author\":\"ALOG\",\"reason\":\"REQUEST STUDENTS , HIGH DEMAND\",\"price\":200}', '2026-02-14 23:53:52'),
(1360, 14, 'create', 'ebook_requests', 13, '{\"ebook_title\":\"On the Meaning of Sin\",\"access_type\":\"restricted\",\"reason\":\"FOR RESEARCCCH PUROPOSE\"}', '2026-02-14 23:55:00'),
(1361, 1, 'approve', 'ebook_requests', 13, '{\"ebook_id\":30,\"ebook_title\":\"On the Meaning of Sin\",\"patron_id\":13,\"patron_borrow_count\":1}', '2026-02-14 23:55:46'),
(1362, 1, 'archive', 'ebooks', 34, '{\"title\":\"Three Wishes\"}', '2026-02-14 23:58:06'),
(1363, 1, 'restore', 'ebooks', 34, '{\"restored\":true}', '2026-02-14 23:58:12'),
(1364, NULL, 'custodian_update', 'storage_request', 22, '{\"status\":\"approved\",\"reason\":\"\"}', '2026-02-15 00:03:50'),
(1365, NULL, 'import_approved', 'item', 17, '{\"request_id\":\"REQ-69910AA12940F\",\"title\":\"Wooden Bookshelf\"}', '2026-02-15 00:20:45'),
(1366, 1, 'delete', 'books', 48, 'Laptop/Desktop', '2026-02-15 00:24:45'),
(1367, 1, 'restore', 'books_archive', 19, '{\"title\":\"Design Patterns: Elements of Reusable Object-Oriented Software\",\"notes\":\"\"}', '2026-02-15 00:24:55'),
(1368, NULL, 'create_request', 'storage', 23, '{\"request_id\":\"REQ-6991127FE4A96\",\"type\":\"item\",\"title\":\"Wooden Bookshelf\"}', '2026-02-15 00:25:35'),
(1369, NULL, 'custodian_update', 'storage_request', 23, '{\"status\":\"approved\",\"reason\":\"\"}', '2026-02-15 00:32:09'),
(1370, NULL, 'import_approved', 'item', 18, '{\"request_id\":\"REQ-6991127FE4A96\",\"title\":\"Wooden Bookshelf\"}', '2026-02-15 00:32:14'),
(1371, NULL, 'create_request', 'storage', 24, '{\"request_id\":\"REQ-6991166E64EA5\",\"type\":\"book\",\"title\":\"The Pragmatic Programmer: From Journeyman to Master\"}', '2026-02-15 00:42:22'),
(1372, NULL, 'custodian_update', 'storage_request', 24, '{\"status\":\"approved\",\"reason\":\"\"}', '2026-02-15 00:42:40'),
(1373, NULL, 'create_request', 'storage', 25, '{\"request_id\":\"REQ-69911712925AB\",\"type\":\"item\",\"title\":\"Wooden Bookshelf\"}', '2026-02-15 00:45:06'),
(1374, NULL, 'custodian_update', 'storage_request', 25, '{\"status\":\"approved\",\"reason\":\"\"}', '2026-02-15 00:45:20'),
(1375, NULL, 'import_approved', 'item', 19, '{\"request_id\":\"REQ-69911712925AB\",\"title\":\"Wooden Bookshelf\"}', '2026-02-15 00:45:34'),
(1376, NULL, 'update', 'item_status', 19, '{\"item_name\":\"Wooden Bookshelf\",\"item_code\":\"LIB-FUR-001\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-15 00:45:53'),
(1377, NULL, 'update', 'item_status', 9, '{\"item_name\":\"Desktop Computer\",\"item_code\":\"LIB-ELEC-002\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-15 00:46:19'),
(1378, NULL, 'update', 'item_status', 8, '{\"item_name\":\"Printer\",\"item_code\":\"LIB-ELEC-004\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-15 00:46:24'),
(1379, NULL, 'update', 'item_status', 7, '{\"item_name\":\"Whiteboard\",\"item_code\":\"LIB-OTHER-001\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-15 00:46:28'),
(1380, NULL, 'update', 'item_status', 6, '{\"item_name\":\"Book Display Stand\",\"item_code\":\"LIB-OTHER-002\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-15 00:46:32'),
(1381, NULL, 'update', 'item_status', 5, '{\"item_name\":\"Book Return Bin\",\"item_code\":\"LIB-OTHER-003\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-15 00:46:37'),
(1382, NULL, 'update', 'item_status', 4, '{\"item_name\":\"Bookend Set\",\"item_code\":\"LIB-OTHER-004\",\"old_status\":\"available\",\"new_status\":\"available\"}', '2026-02-15 00:46:40'),
(1383, NULL, 'update', 'item_status', 4, '{\"item_name\":\"Bookend Set\",\"item_code\":\"LIB-OTHER-004\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-15 00:46:44'),
(1384, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-15 00:53:52'),
(1385, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-15 00:53:57'),
(1386, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-15 00:58:56'),
(1387, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-15 01:00:02'),
(1388, 1, 'delete', 'books', 78, 'Laptop/Desktop', '2026-02-15 01:06:49'),
(1389, 1, 'restore', 'books_archive', 20, '{\"title\":\"1984\",\"notes\":\"sd\"}', '2026-02-15 01:06:57'),
(1390, 1, 'delete', 'books', 10, 'Laptop/Desktop', '2026-02-15 01:11:02'),
(1391, 1, 'restore', 'books_archive', 21, '{\"title\":\"The Design of Everyday Things\",\"notes\":\"\"}', '2026-02-15 01:11:15'),
(1392, 1, 'create', 'book_request', 544, '{\"title\":\"asdasd\",\"author\":\"asdsad\",\"copies\":\"5\"}', '2026-02-15 01:23:49'),
(1393, 1, 'delete', 'books', 80, 'Laptop/Desktop', '2026-02-15 01:24:05'),
(1394, 1, 'restore', 'books_archive', 22, '{\"title\":\"1984\",\"notes\":\"\"}', '2026-02-15 01:24:11'),
(1395, 1, 'create', 'book_request', 546, '{\"title\":\"asdasd\",\"author\":\"asdasd\",\"copies\":\"5\"}', '2026-02-15 01:24:26'),
(1396, 1, 'create', 'book_request', 548, '{\"title\":\"deta bes\",\"author\":\"yukki\",\"copies\":\"5\"}', '2026-02-15 01:26:39'),
(1397, 1, 'create', 'book_request', 549, '{\"title\":\"Test Book\",\"author\":\"Test Author\",\"copies\":5}', '2026-02-15 01:30:26'),
(1398, 1, 'create', 'book_request', 551, '{\"title\":\"111\",\"author\":\"111111\",\"copies\":\"5\"}', '2026-02-15 01:30:48'),
(1399, 1, 'create', 'book_request', 553, '{\"title\":\"deta bes\",\"author\":\"yukki\",\"copies\":\"5\"}', '2026-02-15 01:32:00'),
(1400, 1, 'create', 'book_request', 556, '{\"title\":\"asd\",\"author\":\"asd\",\"copies\":\"5\",\"requester_type\":\"staff\"}', '2026-02-15 01:37:32'),
(1401, 1, 'delete', 'books', 82, 'Laptop/Desktop', '2026-02-15 01:37:44'),
(1402, 1, 'restore', 'books_archive', 23, '{\"title\":\"1984\",\"notes\":\"\"}', '2026-02-15 01:37:50'),
(1403, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-15 04:18:15'),
(1404, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-15 04:18:28'),
(1405, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-15 04:19:48'),
(1406, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-15 04:20:07'),
(1407, NULL, 'custodian_update', 'storage_request', 21, '{\"status\":\"approved\",\"reason\":\"\"}', '2026-02-15 04:22:15'),
(1408, NULL, 'custodian_update', 'storage_request', 20, '{\"status\":\"approved\",\"reason\":\"\"}', '2026-02-15 04:22:20'),
(1409, NULL, 'custodian_update', 'storage_request', 20, '{\"status\":\"approved\",\"reason\":\"\"}', '2026-02-15 04:23:35'),
(1410, 1, 'create', 'ebook_request', 5, '{\"title\": \"introduction to modern world\", \"author\": \"mari\", \"requester_type\": \"staff\"}', '2026-02-15 04:25:24'),
(1411, 1, 'request', 'ebook_request', 5, '{\"title\":\"introduction to modern world\",\"author\":\"mari\",\"reason\":\"high demand\",\"price\":200}', '2026-02-15 04:25:24'),
(1412, NULL, 'create_request', 'storage', 26, '{\"request_id\":\"REQ-69914B2450123\",\"type\":\"book\",\"title\":\"Code: The Hidden Language of Computer Hardware and Software\"}', '2026-02-15 04:27:16'),
(1413, NULL, 'create_request', 'storage', 27, '{\"request_id\":\"REQ-69914B44B399E\",\"type\":\"ebook\",\"title\":\" Off the carousel\"}', '2026-02-15 04:27:48'),
(1414, 1, 'delete', 'books', 83, 'Laptop/Desktop', '2026-02-15 04:32:08'),
(1415, 1, 'restore', 'books_archive', 24, '{\"title\":\"1984\",\"notes\":\"\"}', '2026-02-15 04:32:20'),
(1416, 1, 'delete', 'books', 84, 'Laptop/Desktop', '2026-02-15 04:36:16'),
(1417, 1, 'restore', 'books_archive', 25, '{\"title\":\"1984\",\"notes\":\"\"}', '2026-02-15 04:36:37'),
(1418, 1, 'create', 'book_request', 560, '{\"title\":\"introduction to modern world\",\"author\":\"math\",\"copies\":\"5\",\"requester_type\":\"staff\"}', '2026-02-15 04:38:01'),
(1419, NULL, 'create_request', 'storage', 28, '{\"request_id\":\"REQ-69914EA5214E9\",\"type\":\"item\",\"title\":\"Projector\"}', '2026-02-15 04:42:13'),
(1420, NULL, 'update', 'item_status', 2, '{\"item_name\":\"Paper Shredder\",\"item_code\":\"LIB-EQP-004\",\"old_status\":\"available\",\"new_status\":\"in_use\"}', '2026-02-15 04:42:47'),
(1421, NULL, 'otp_sent', 'auth', 14, 'Laptop/Desktop', '2026-02-15 04:43:47'),
(1422, 14, 'login', 'auth', 14, 'Laptop/Desktop', '2026-02-15 04:44:06'),
(1423, NULL, 'import_approved', 'books', 54, '{\"request_id\":\"REQ-6991166E64EA5\",\"title\":\"The Pragmatic Programmer: From Journeyman to Master\"}', '2026-02-15 04:45:40'),
(1424, NULL, 'otp_sent', 'auth', 16, 'Laptop/Desktop', '2026-02-15 04:47:26'),
(1425, NULL, 'otp_resend', 'auth', 16, 'Laptop/Desktop', '2026-02-15 04:48:29'),
(1426, 16, 'login', 'auth', 16, 'Laptop/Desktop', '2026-02-15 04:49:26'),
(1427, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-15 04:50:03'),
(1428, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-15 04:50:29'),
(1429, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-15 05:24:36'),
(1430, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-15 05:59:01'),
(1431, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-15 06:00:13'),
(1432, 1, 'delete', 'books', 85, 'Laptop/Desktop', '2026-02-15 06:03:16'),
(1433, NULL, 'otp_sent', 'auth', 16, 'Laptop/Desktop', '2026-02-15 06:09:51'),
(1434, 16, 'login', 'auth', 16, 'Laptop/Desktop', '2026-02-15 06:10:27'),
(1435, 1, 'create', 'library_attendance', 10, 'Laptop/Desktop', '2026-02-15 06:24:02'),
(1436, 1, 'delete', 'users', 2, 'Laptop/Desktop', '2026-02-15 06:26:28'),
(1437, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-16 08:50:17'),
(1438, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-16 08:50:26'),
(1439, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-16 09:08:45'),
(1440, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-16 09:08:55'),
(1441, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-16 09:43:02'),
(1442, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-16 09:43:17'),
(1443, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-16 09:44:19'),
(1444, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-16 09:45:10'),
(1445, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-16 09:45:25'),
(1446, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-16 09:51:41'),
(1447, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-16 09:53:22'),
(1448, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-16 09:53:30'),
(1449, NULL, 'sync_student', 'users', 29, 'Laptop/Desktop', '2026-02-16 10:04:25'),
(1450, NULL, 'otp_sent', 'auth', 29, 'Laptop/Desktop', '2026-02-16 10:04:27'),
(1451, NULL, 'otp_sent', 'auth', 16, 'Phone', '2026-02-16 17:17:15'),
(1452, 16, 'login', 'auth', 16, 'Phone', '2026-02-16 17:18:12'),
(1453, NULL, 'otp_sent', 'auth', 16, 'Laptop/Desktop', '2026-02-16 17:18:57'),
(1454, 16, 'login', 'auth', 16, 'Laptop/Desktop', '2026-02-16 17:19:17'),
(1455, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-25 19:17:20'),
(1456, NULL, 'otp_sent', 'auth', 1, 'Laptop/Desktop', '2026-02-25 19:19:59'),
(1457, 1, 'login', 'auth', 1, 'Laptop/Desktop', '2026-02-25 19:20:11');

-- --------------------------------------------------------

--
-- Table structure for table `auth_tokens`
--

CREATE TABLE `auth_tokens` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `selector` char(16) NOT NULL,
  `validator_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `books`
--

CREATE TABLE `books` (
  `id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `author` varchar(255) NOT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `category` varchar(128) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `publisher` varchar(128) DEFAULT NULL,
  `year_published` int(11) DEFAULT NULL,
  `price` decimal(10,2) DEFAULT 0.00,
  `description` text DEFAULT NULL,
  `cover_image` varchar(255) DEFAULT NULL,
  `cover_image_cache` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `total_copies_cache` int(11) DEFAULT 0,
  `available_copies_cache` int(11) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `books`
--

INSERT INTO `books` (`id`, `title`, `author`, `isbn`, `category`, `category_id`, `publisher`, `year_published`, `price`, `description`, `cover_image`, `cover_image_cache`, `is_active`, `created_at`, `updated_at`, `total_copies_cache`, `available_copies_cache`) VALUES
(3, 'Introduction to Algorithms', 'Thomas H. Cormen', '978-0262033848', 'Information Technology', 1, 'MIT Press', 2009, 1800.00, 'Comprehensive guide to algorithms and data structures', 'book_cover_697739c8c31831.67478465.jpg', 'book_cover_697739c8c31831.67478465.jpg', 1, '2025-12-30 17:41:39', '2026-01-26 19:33:15', 8, 8),
(5, 'The Psychology of Money', 'Morgan Housel', '978-0857197689', 'Business', 5, 'Harriman House', 2020, 800.00, 'Timeless lessons on wealth, greed, and happiness', 'book_cover_69773a82538773.69767675.jpg', 'book_cover_69773a82538773.69767675.jpg', 1, '2025-12-30 17:41:39', '2026-01-27 18:17:24', 6, 6),
(7, 'The Art of War', 'Sun Tzu', '978-1590302255', 'Business', 5, 'Shambhala', 2005, 600.00, 'Ancient Chinese military treatise on strategy and tactics', 'book_cover_69773a4a6461a9.34154376.png', 'book_cover_69773a4a6461a9.34154376.png', 1, '2025-12-30 17:41:39', '2026-01-28 07:42:42', 4, 4),
(8, 'To Kill a Mockingbird', 'Harper Lee', '978-0446310789', 'Arts', 4, 'Grand Central Publishing', 1960, 700.00, 'Classic novel about racial injustice in the American South', 'book_cover_69773a92c12563.14038487.jpg', 'book_cover_69773a92c12563.14038487.jpg', 1, '2025-12-30 17:41:39', '2026-01-26 19:33:15', 7, 7),
(11, 'Pride and Prejudice', 'Jane Austen', '978-0141439518', 'Arts', 4, 'Penguin Classics', 1813, 650.00, 'Romantic novel of manners set in early 19th-century England', 'book_cover_69773a00b17cb9.18276271.jpg', 'book_cover_69773a00b17cb9.18276271.jpg', 1, '2025-12-30 17:41:39', '2026-01-26 21:24:12', 6, 6),
(39, 'The Pragmatic Programmer', 'Andrew Hunt, David Thomas', '978-0201616224', 'Information Technology', 1, 'Addison-Wesley', 1999, 1500.00, 'A practical guide to software development best practices', 'book_cover_6977e109800d17.26406358.jpg', 'book_cover_6977e109800d17.26406358.jpg', 1, '2026-01-26 21:43:46', '2026-01-26 21:47:53', 13, 13),
(40, 'Atomic Habits', 'James Clear', '978-0735211292', 'Business', 5, 'Avery', 2018, 750.00, 'An easy & proven way to build good habits & break bad ones', 'book_cover_6977e054422e99.03060100.jpg', 'book_cover_6977e054422e99.03060100.jpg', 1, '2026-01-26 21:43:46', '2026-01-28 07:47:10', 1, 1),
(42, 'The Great Gatsby', 'F. Scott Fitzgerald', '978-0743273565', 'Arts', 4, 'Scribner', 1925, 600.00, 'Novel about the American Dream in the Jazz Age', 'book_cover_6977e0d6b536e6.55403423.jpg', 'book_cover_6977e0d6b536e6.55403423.jpg', 1, '2026-01-26 21:43:46', '2026-02-01 09:24:35', 3, 3),
(43, 'Thinking, Fast and Slow', 'Daniel Kahneman', '978-0374533557', 'Business', 5, 'Farrar, Straus and Giroux', 2011, 1200.00, 'Explores the two systems that drive human thinking', 'book_cover_6977e1170267a4.01582192.jpg', 'book_cover_6977e1170267a4.01582192.jpg', 1, '2026-01-26 21:43:46', '2026-02-01 09:24:53', 2, 2),
(44, 'The C Programming Language', 'Brian W. Kernighan, Dennis M. Ritchie', '978-0131103627', 'Information Technology', 1, 'Prentice Hall', 1988, 1800.00, 'Classic textbook on the C programming language', 'book_cover_6977e0b3bcabe4.15620774.webp', 'book_cover_6977e0b3bcabe4.15620774.webp', 1, '2026-01-26 21:43:46', '2026-01-30 18:09:40', 5, 6),
(45, 'Sapiens: A Brief History of Humankind', 'Yuval Noah Harari', '978-0062316097', 'History', 2, 'Harper', 2015, 950.00, 'Explores the history of humankind from evolution to modern society', 'book_cover_6977e09cc6d7c0.82541317.jpg', 'book_cover_6977e09cc6d7c0.82541317.jpg', 1, '2026-01-26 21:43:46', '2026-02-01 08:50:17', 4, 4),
(46, 'The Hobbit', 'J.R.R. Tolkien', '978-0547928227', 'Arts', 4, 'Houghton Mifflin Harcourt', 1937, 850.00, 'Fantasy novel about Bilbo Baggins\' adventure', 'book_cover_6977e0f4f20627.04521865.jpg', 'book_cover_6977e0f4f20627.04521865.jpg', 1, '2026-01-26 21:43:46', '2026-02-01 09:24:41', 7, 7),
(47, 'Deep Work: Rules for Focused Success in a Distracted World', 'Cal Newport', '978-1455586691', 'Business', 5, 'Grand Central Publishing', 2016, 800.00, 'Guide to cultivating deep focus in professional work', 'book_cover_6977e06574bfb0.72514693.jpg', 'book_cover_6977e06574bfb0.72514693.jpg', 1, '2026-01-26 21:43:46', '2026-01-28 07:43:54', 3, 3),
(53, 'Man\'s Search for Meaning', 'Viktor E. Frankl', '9780807014295', NULL, 2, 'Beacon Press', 2006, 14.99, 'Psychiatrist Viktor Frankl\'s memoir of survival in Nazi concentration camps and his psychological insights.', 'book_cover_6990d62aea3473.83901140.jpg', 'book_cover_6990d62aea3473.83901140.jpg', 1, '2026-02-12 19:56:51', '2026-02-14 23:01:08', 14, 7),
(54, 'The Pragmatic Programmer: From Journeyman to Master', 'Andrew Hunt & David Thomas', '9780201616224', NULL, 1, 'Addison-Wesley', 1999, 49.99, 'A classic book on software development that covers topics from career advice to technical practices, helping programmers become more effective and pragmatic in their work.', 'book_cover_6990d66bdf09b0.73294290.jpg', 'book_cover_6990d66bdf09b0.73294290.jpg', 1, '2026-02-13 17:46:47', '2026-02-15 04:45:40', 7, 5),
(59, 'The Selfish Gene', 'Richard Dawkins', '9780199291151', NULL, 3, 'Oxford University Press', 2006, 16.95, 'Revolutionary work on evolutionary biology that introduced the gene-centered view of evolution.', 'book_cover_6990d95de525b9.70738131.jpg', 'book_cover_6990d95de525b9.70738131.jpg', 1, '2026-02-14 17:40:08', '2026-02-14 20:21:49', 5, 5),
(65, 'A Brief History of Time', 'Stephen Hawking', '9780553380163', NULL, 3, 'Bantam Books', 1998, 18.99, 'Groundbreaking exploration of cosmology, black holes, and the nature of the universe, written for non-scientists.', 'book_cover_6990d60426d019.06189924.jpg', 'book_cover_6990d60426d019.06189924.jpg', 1, '2026-02-14 18:25:35', '2026-02-14 20:07:32', 6, 5),
(73, 'The Lean Startup: How Today\'s Entrepreneurs Use Continuous Innovation to Create Radically Successful Businesses', 'Eric Ries', '978-0307887894', 'Business', 5, 'Crown Business', 2011, 900.00, 'Methodology for developing businesses and products', 'book_cover_69773a72aa0902.76656206.jpg', 'book_cover_69773a72aa0902.76656206.jpg', 1, '2026-02-14 22:12:08', '2026-02-14 22:12:08', 8, 8),
(74, 'Database Management Systems', 'Raghu Ramakrishnan', '978-0072465631', 'Information Technology', 1, 'McGraw-Hill', 2002, 2500.00, 'Comprehensive database textbook', 'book_cover_697739a1696481.30456319.jpg', 'book_cover_697739a1696481.30456319.jpg', 1, '2026-02-14 22:13:13', '2026-02-14 23:47:31', 10, 8),
(79, 'Design Patterns: Elements of Reusable Object-Oriented Software', 'Erich Gamma, Richard Helm, Ralph Johnson, John Vlissides', '978-0201633610', 'Information Technology', 1, 'Addison-Wesley', 1994, 2200.00, 'Catalog of object-oriented design patterns', 'book_cover_6977e083dced82.59606428.jpg', 'book_cover_6977e083dced82.59606428.jpg', 1, '2026-02-15 00:24:55', '2026-02-15 00:24:55', 1, 1),
(81, 'The Design of Everyday Things', 'Don Norman', '978-0465050659', 'Engineering', 6, 'Basic Books', 1988, 1500.00, 'Introduction to user-centered design principles', 'book_cover_69773a5fbdcb48.67005608.jpg', 'book_cover_69773a5fbdcb48.67005608.jpg', 1, '2026-02-15 01:11:15', '2026-02-15 01:11:15', 3, 3);

--
-- Triggers `books`
--
DELIMITER $$
CREATE TRIGGER `before_book_delete` BEFORE DELETE ON `books` FOR EACH ROW BEGIN
    DECLARE copies_json LONGTEXT;
    DECLARE total_copies_count INT DEFAULT 0;
    DECLARE available_copies_count INT DEFAULT 0;
    
    -- Get all copies data as JSON
    SELECT 
        COUNT(*),
        SUM(CASE WHEN status = 'available' THEN 1 ELSE 0 END),
        CONCAT('[',
            GROUP_CONCAT(
                JSON_OBJECT(
                    'copy_number', copy_number,
                    'barcode', barcode,
                    'status', status,
                    'current_section', current_section,
                    'current_shelf', current_shelf,
                    'current_row', current_row,
                    'current_slot', current_slot,
                    'acquisition_date', acquisition_date,
                    'purchase_price', purchase_price,
                    'book_condition', book_condition,
                    'notes', notes,
                    'is_active', is_active,
                    'created_at', created_at
                )
            ),
        ']')
    INTO total_copies_count, available_copies_count, copies_json
    FROM book_copies 
    WHERE book_id = OLD.id;
    
    -- Insert into archive with copies data
    INSERT INTO `books_archive` (
        `original_book_id`,
        `title`,
        `author`,
        `isbn`,
        `category`,
        `category_id`,
        `publisher`,
        `year_published`,
        `price`,
        `description`,
        `cover_image`,
        `cover_image_cache`,
        `total_copies_at_deletion`,
        `available_copies_at_deletion`,
        `copies_data`,
        `copies_count`,
        `available_copies_count`,
        `deleted_at`,
        `deleted_by`,
        `deletion_reason`,
        `archive_status`
    ) VALUES (
        OLD.id,
        OLD.title,
        OLD.author,
        OLD.isbn,
        OLD.category,
        OLD.category_id,
        OLD.publisher,
        OLD.year_published,
        OLD.price,
        OLD.description,
        OLD.cover_image,
        OLD.cover_image_cache,
        OLD.total_copies_cache,
        OLD.available_copies_cache,
        copies_json,
        total_copies_count,
        available_copies_count,
        NOW(),
        @current_user_id,
        @deletion_reason,
        'deleted'
    );
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `books_archive`
--

CREATE TABLE `books_archive` (
  `id` int(11) NOT NULL,
  `original_book_id` int(11) NOT NULL COMMENT 'Original book ID from books table',
  `title` varchar(255) NOT NULL,
  `author` varchar(255) NOT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `category` varchar(128) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `publisher` varchar(128) DEFAULT NULL,
  `year_published` int(11) DEFAULT NULL,
  `price` decimal(10,2) DEFAULT 0.00,
  `description` text DEFAULT NULL,
  `cover_image` varchar(255) DEFAULT NULL,
  `cover_image_cache` varchar(255) DEFAULT NULL,
  `total_copies_at_deletion` int(11) DEFAULT 0,
  `available_copies_at_deletion` int(11) DEFAULT 0,
  `copies_data` longtext DEFAULT NULL COMMENT 'JSON data of all copies',
  `copies_count` int(11) DEFAULT 0 COMMENT 'Total number of copies archived',
  `available_copies_count` int(11) DEFAULT 0 COMMENT 'Number of available copies at deletion',
  `deleted_at` datetime NOT NULL DEFAULT current_timestamp(),
  `deleted_by` int(11) DEFAULT NULL COMMENT 'User ID who deleted the book',
  `deletion_reason` varchar(255) DEFAULT NULL,
  `restored_at` datetime DEFAULT NULL,
  `restored_by` int(11) DEFAULT NULL,
  `restoration_notes` text DEFAULT NULL,
  `archive_status` enum('deleted','restored') NOT NULL DEFAULT 'deleted'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `books_archive`
--

INSERT INTO `books_archive` (`id`, `original_book_id`, `title`, `author`, `isbn`, `category`, `category_id`, `publisher`, `year_published`, `price`, `description`, `cover_image`, `cover_image_cache`, `total_copies_at_deletion`, `available_copies_at_deletion`, `copies_data`, `copies_count`, `available_copies_count`, `deleted_at`, `deleted_by`, `deletion_reason`, `restored_at`, `restored_by`, `restoration_notes`, `archive_status`) VALUES
(1, 41, '1984', 'George Orwell', '978-0451524935', 'Arts', 4, 'Signet Classics', 1949, 550.00, 'Dystopian social science fiction novel', 'book_cover_6977e03a4fa790.14241421.jpg', 'book_cover_6977e03a4fa790.14241421.jpg', 2, 2, NULL, 0, 0, '2026-02-13 03:36:06', NULL, NULL, '2026-02-13 03:43:28', 1, 'aaa', 'restored'),
(2, 41, '1984', 'George Orwell', '978-0451524935', 'Arts', 4, 'Signet Classics', 1949, 550.00, 'Dystopian social science fiction novel', 'book_cover_6977e03a4fa790.14241421.jpg', 'book_cover_6977e03a4fa790.14241421.jpg', 5, 5, '[{\"copy_number\": \"198001\", \"barcode\": \"LIB-41-001\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-13 03:53:46\"},{\"copy_number\": \"198002\", \"barcode\": \"LIB-41-002\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-13 03:53:46\"},{\"copy_number\": \"198003\", \"barcode\": \"LIB-41-003\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-13 03:53:46\"}]', 3, 3, '2026-02-13 03:54:04', NULL, NULL, '2026-02-13 03:54:12', 1, '11', 'restored'),
(3, 55, 'A Brief History of Time', 'Stephen Hawking', '9780553380163', NULL, 3, 'Bantam Books', 1998, 18.99, 'Groundbreaking exploration of cosmology, black holes, and the nature of the universe, written for non-scientists.', NULL, NULL, 6, 4, '[{\"copy_number\": \"000055-1\", \"barcode\": \"BC2026000055001\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_698f51259d6715.27867837\", \"is_active\": 1, \"created_at\": \"2026-02-14 03:12:28\"},{\"copy_number\": \"000055-2\", \"barcode\": \"BC2026000055002\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_698f51259d6715.27867837\", \"is_active\": 1, \"created_at\": \"2026-02-14 03:12:28\"},{\"copy_number\": \"000055-3\", \"barcode\": \"BC2026000055003\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_698f51259d6715.27867837\", \"is_active\": 1, \"created_at\": \"2026-02-14 03:12:28\"},{\"copy_number\": \"000055-4\", \"barcode\": \"BC2026000055004\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_698f51259d6715.27867837\", \"is_active\": 1, \"created_at\": \"2026-02-14 03:12:28\"},{\"copy_number\": \"000055-5\", \"barcode\": \"BC2026000055005\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_698f51259d6715.27867837\", \"is_active\": 1, \"created_at\": \"2026-02-14 03:12:28\"},{\"copy_number\": \"000055-6\", \"barcode\": \"BC2026000055006\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_698f51259d6715.27867837\", \"is_active\": 1, \"created_at\": \"2026-02-14 03:12:28\"}]', 6, 6, '2026-02-14 20:43:42', NULL, NULL, '2026-02-15 02:24:57', 1, 'XSSDAA', 'restored'),
(4, 55, 'The Selfish Gene', 'Richard Dawkins', '9780199291151', NULL, 3, 'Oxford University Press', 2006, 16.95, 'Revolutionary work on evolutionary biology that introduced the gene-centered view of evolution.', NULL, NULL, 10, 8, '[{\"copy_number\": \"000055-1\", \"barcode\": \"BC2026000055001\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005\", \"is_active\": 1, \"created_at\": \"2026-02-14 23:39:21\"},{\"copy_number\": \"000055-2\", \"barcode\": \"BC2026000055002\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005\", \"is_active\": 1, \"created_at\": \"2026-02-14 23:39:21\"},{\"copy_number\": \"000055-3\", \"barcode\": \"BC2026000055003\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005\", \"is_active\": 1, \"created_at\": \"2026-02-14 23:39:21\"},{\"copy_number\": \"000055-4\", \"barcode\": \"BC2026000055004\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005\", \"is_active\": 1, \"created_at\": \"2026-02-14 23:39:21\"},{\"copy_number\": \"000055-5\", \"barcode\": \"BC2026000055005\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005\", \"is_active\": 1, \"created_at\": \"2026-02-14 23:39:21\"}]', 5, 5, '2026-02-14 23:40:33', NULL, NULL, '2026-02-15 01:40:08', 1, 'SFSFISJIJDIW', 'restored'),
(5, 41, '1984', 'George Orwell', '978-0451524935', 'Arts', 4, 'Signet Classics', 1949, 550.00, 'Dystopian social science fiction novel', 'book_cover_6977e03a4fa790.14241421.jpg', 'book_cover_6977e03a4fa790.14241421.jpg', 16, 16, '[{\"copy_number\": \"198001\", \"barcode\": \"LIB-41-001\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"2\", \"acquisition_date\": \"0000-00-00\", \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-13 03:53:46\"},{\"copy_number\": \"198002\", \"barcode\": \"LIB-41-002\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"3\", \"acquisition_date\": \"0000-00-00\", \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-13 03:53:46\"},{\"copy_number\": \"198003\", \"barcode\": \"LIB-41-003\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"4\", \"acquisition_date\": \"0000-00-00\", \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-13 03:53:46\"},{\"copy_number\": \"198004\", \"barcode\": \"LIB-41-004\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-15 01:35:37\"},{\"copy_number\": \"198005\", \"barcode\": \"LIB-41-005\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-15 01:35:37\"},{\"copy_number\": \"198006\", \"barcode\": \"LIB-41-006\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-15 01:35:37\"},{\"copy_number\": \"198007\", \"barcode\": \"LIB-41-007\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-15 01:35:37\"},{\"copy_number\": \"198008\", \"barcode\": \"LIB-41-008\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"5\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-15 01:35:37\"},{\"copy_number\": \"198009\", \"barcode\": \"LIB-41-009\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"6\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-15 01:35:37\"},{\"copy_number\": \"198010\", \"barcode\": \"LIB-41-010\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"7\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-15 01:35:37\"},{\"copy_number\": \"198011\", \"barcode\": \"LIB-41-011\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"8\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-15 01:35:37\"},{\"copy_number\": \"198012\", \"barcode\": \"LIB-41-012\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"9\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-15 01:35:37\"},{\"copy_number\": \"198013\", \"barcode\": \"LIB-41-013\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"10\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"\", \"is_active\": 1, \"created_at\": \"2026-02-15 01:35:37\"}]', 13, 13, '2026-02-15 02:15:12', NULL, NULL, '2026-02-15 02:24:35', 1, 'SADA', 'restored'),
(6, 56, 'A Brief History of Time', 'Stephen Hawking', '9780553380163', NULL, 3, 'Bantam Books', 1998, 18.99, 'Groundbreaking exploration of cosmology, black holes, and the nature of the universe, written for non-scientists.', NULL, NULL, 6, 4, '[{\"copy_number\": \"000056-1\", \"barcode\": \"BC2026000056001\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005\", \"is_active\": 1, \"created_at\": \"2026-02-14 23:43:25\"},{\"copy_number\": \"000056-2\", \"barcode\": \"BC2026000056002\", \"status\": \"reserved\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005\", \"is_active\": 1, \"created_at\": \"2026-02-14 23:43:25\"},{\"copy_number\": \"000056-3\", \"barcode\": \"BC2026000056003\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005\", \"is_active\": 1, \"created_at\": \"2026-02-14 23:43:25\"},{\"copy_number\": \"000056-4\", \"barcode\": \"BC2026000056004\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005\", \"is_active\": 1, \"created_at\": \"2026-02-14 23:43:25\"},{\"copy_number\": \"000056-5\", \"barcode\": \"BC2026000056005\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005\", \"is_active\": 1, \"created_at\": \"2026-02-14 23:43:25\"},{\"copy_number\": \"000056-6\", \"barcode\": \"BC2026000056006\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005\", \"is_active\": 1, \"created_at\": \"2026-02-14 23:43:25\"}]', 6, 5, '2026-02-15 02:25:28', NULL, NULL, '2026-02-15 02:25:35', 1, '', 'restored'),
(7, 63, '1984', 'George Orwell', '978-0451524935', 'Arts', 4, 'Signet Classics', 1949, 550.00, 'Dystopian social science fiction novel', 'book_cover_6977e03a4fa790.14241421.jpg', 'book_cover_6977e03a4fa790.14241421.jpg', 13, 13, '[{\"copy_number\": \"198001\", \"barcode\": \"LIB-41-001\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:35\"},{\"copy_number\": \"198002\", \"barcode\": \"LIB-41-002\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:35\"},{\"copy_number\": \"198003\", \"barcode\": \"LIB-41-003\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:35\"},{\"copy_number\": \"198004\", \"barcode\": \"LIB-41-004\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:35\"},{\"copy_number\": \"198005\", \"barcode\": \"LIB-41-005\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:35\"},{\"copy_number\": \"198006\", \"barcode\": \"LIB-41-006\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:35\"},{\"copy_number\": \"198007\", \"barcode\": \"LIB-41-007\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:35\"},{\"copy_number\": \"198008\", \"barcode\": \"LIB-41-008\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"5\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:35\"},{\"copy_number\": \"198009\", \"barcode\": \"LIB-41-009\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"6\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:35\"},{\"copy_number\": \"198010\", \"barcode\": \"LIB-41-010\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"7\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:35\"},{\"copy_number\": \"198011\", \"barcode\": \"LIB-41-011\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"8\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:35\"},{\"copy_number\": \"198012\", \"barcode\": \"LIB-41-012\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"9\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:35\"},{\"copy_number\": \"198013\", \"barcode\": \"LIB-41-013\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"10\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:35\"}]', 13, 13, '2026-02-15 02:26:07', NULL, NULL, '2026-02-15 02:26:13', 1, 'DWADA', 'restored'),
(8, 64, 'A Brief History of Time', 'Stephen Hawking', '9780553380163', NULL, 3, 'Bantam Books', 1998, 18.99, 'Groundbreaking exploration of cosmology, black holes, and the nature of the universe, written for non-scientists.', 'book_cover_6990d5f68e7283.13724924.jpg', 'book_cover_6990d5f68e7283.13724924.jpg', 6, 6, '[{\"copy_number\": \"000055-1\", \"barcode\": \"BC2026000055001\", \"status\": \"available\", \"current_section\": \"C\", \"current_shelf\": \"1\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_698f51259d6715.27867837\", \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:57\"},{\"copy_number\": \"000055-2\", \"barcode\": \"BC2026000055002\", \"status\": \"available\", \"current_section\": \"C\", \"current_shelf\": \"1\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_698f51259d6715.27867837\", \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:57\"},{\"copy_number\": \"000055-3\", \"barcode\": \"BC2026000055003\", \"status\": \"available\", \"current_section\": \"C\", \"current_shelf\": \"1\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_698f51259d6715.27867837\", \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:57\"},{\"copy_number\": \"000055-4\", \"barcode\": \"BC2026000055004\", \"status\": \"available\", \"current_section\": \"C\", \"current_shelf\": \"1\", \"current_row\": \"2\", \"current_slot\": \"4\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_698f51259d6715.27867837\", \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:57\"},{\"copy_number\": \"000055-5\", \"barcode\": \"BC2026000055005\", \"status\": \"available\", \"current_section\": \"C\", \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"6\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_698f51259d6715.27867837\", \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:57\"},{\"copy_number\": \"000055-6\", \"barcode\": \"BC2026000055006\", \"status\": \"available\", \"current_section\": \"C\", \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"7\", \"acquisition_date\": \"2026-02-14\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from storage. Sync ID: sync_books_698f51259d6715.27867837\", \"is_active\": 1, \"created_at\": \"2026-02-15 02:24:57\"}]', 6, 6, '2026-02-15 05:16:34', NULL, NULL, NULL, NULL, NULL, 'deleted'),
(9, 67, 'Cosmos', 'Carl Sagan', '9780345539434', NULL, NULL, 'Ballantine Books', 2013, 19.99, 'Classic exploration of the universe and humanity\'s place within it, accompanying the award-winning TV series.', NULL, NULL, 2, 2, '[{\"copy_number\": \"000067-1\", \"barcode\": \"BC2026000067001\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-15\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from request ID: REQ-6990E23343E59\", \"is_active\": 1, \"created_at\": \"2026-02-15 05:13:07\"}]', 1, 1, '2026-02-15 05:21:14', NULL, NULL, NULL, NULL, NULL, 'deleted'),
(10, 68, 'The Art of Computer Programming, Volume 1', 'Donald E. Knuth', '9780201896831', NULL, 1, 'Addison-Wesley Professional', 1997, 79.99, 'The first volume of Knuth\'s comprehensive work on algorithms and programming techniques, covering fundamental algorithms.', 'book_cover_6990e6870ee0f4.96098344.jpg', 'book_cover_6990e6870ee0f4.96098344.jpg', 4, 4, '[{\"copy_number\": \"000068-1\", \"barcode\": \"BC2026000068001\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-15\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from request ID: REQ-6990E66497FC5\", \"is_active\": 1, \"created_at\": \"2026-02-15 05:17:35\"},{\"copy_number\": \"000068-2\", \"barcode\": \"BC2026000068002\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-15\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from request ID: REQ-6990E66497FC5\", \"is_active\": 1, \"created_at\": \"2026-02-15 05:17:35\"}]', 2, 2, '2026-02-15 05:21:25', NULL, NULL, '2026-02-15 05:43:16', 1, '', 'restored'),
(11, 69, 'The Art of Computer Programming, Volume 1', 'Donald E. Knuth', '9780201896831', NULL, 1, 'Addison-Wesley Professional', 1997, 79.99, 'The first volume of Knuth\'s comprehensive work on algorithms and programming techniques, covering fundamental algorithms.', 'book_cover_6990e6870ee0f4.96098344.jpg', 'book_cover_6990e6870ee0f4.96098344.jpg', 2, 2, '[{\"copy_number\": \"000068-1\", \"barcode\": \"BC2026000068001\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-15\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from request ID: REQ-6990E66497FC5\", \"is_active\": 1, \"created_at\": \"2026-02-15 05:43:16\"},{\"copy_number\": \"000068-2\", \"barcode\": \"BC2026000068002\", \"status\": \"available\", \"current_section\": null, \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": \"2026-02-15\", \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"Imported from request ID: REQ-6990E66497FC5\", \"is_active\": 1, \"created_at\": \"2026-02-15 05:43:16\"}]', 2, 2, '2026-02-15 05:43:33', NULL, NULL, NULL, NULL, NULL, 'deleted'),
(12, 4, 'Clean Code: A Handbook of Agile Software Craftsmanship', 'Robert C. Martin', '978-0132350884', 'Information Technology', 1, 'Prentice Hall', 2008, 1200.00, 'Best practices for writing clean, maintainable code', 'book_cover_697739539d25e4.14397470.jpg', 'book_cover_697739539d25e4.14397470.jpg', 5, 5, '[{\"copy_number\": \"CLEAN001\", \"barcode\": \"LIB-CLEAN-001\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"4\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"},{\"copy_number\": \"CLEAN002\", \"barcode\": \"LIB-CLEAN-002\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"4\", \"current_row\": \"1\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"new\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"},{\"copy_number\": \"CLEAN003\", \"barcode\": \"LIB-CLEAN-003\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"4\", \"current_row\": \"1\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"},{\"copy_number\": \"CLEAN004\", \"barcode\": \"LIB-CLEAN-004\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"4\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"},{\"copy_number\": \"CLEAN005\", \"barcode\": \"LIB-CLEAN-005\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"4\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"fair\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"}]', 5, 5, '2026-02-15 06:02:00', NULL, NULL, NULL, NULL, NULL, 'deleted'),
(13, 12, 'The Lean Startup: How Today\'s Entrepreneurs Use Continuous Innovation to Create Radically Successful Businesses', 'Eric Ries', '978-0307887894', 'Business', 5, 'Crown Business', 2011, 900.00, 'Methodology for developing businesses and products', 'book_cover_69773a72aa0902.76656206.jpg', 'book_cover_69773a72aa0902.76656206.jpg', 8, 8, '[{\"copy_number\": \"LEAN001\", \"barcode\": \"LIB-LEAN-001\", \"status\": \"available\", \"current_section\": \"E\", \"current_shelf\": \"3\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"},{\"copy_number\": \"LEAN002\", \"barcode\": \"LIB-LEAN-002\", \"status\": \"available\", \"current_section\": \"E\", \"current_shelf\": \"3\", \"current_row\": \"1\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"},{\"copy_number\": \"LEAN003\", \"barcode\": \"LIB-LEAN-003\", \"status\": \"available\", \"current_section\": \"E\", \"current_shelf\": \"3\", \"current_row\": \"1\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"new\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"},{\"copy_number\": \"LEAN004\", \"barcode\": \"LIB-LEAN-004\", \"status\": \"available\", \"current_section\": \"E\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"},{\"copy_number\": \"LEAN005\", \"barcode\": \"LIB-LEAN-005\", \"status\": \"available\", \"current_section\": \"E\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"},{\"copy_number\": \"LEAN006\", \"barcode\": \"LIB-LEAN-006\", \"status\": \"available\", \"current_section\": \"E\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"},{\"copy_number\": \"LEAN007\", \"barcode\": \"LIB-LEAN-007\", \"status\": \"available\", \"current_section\": \"E\", \"current_shelf\": \"3\", \"current_row\": \"3\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"},{\"copy_number\": \"LEAN008\", \"barcode\": \"LIB-LEAN-008\", \"status\": \"available\", \"current_section\": \"E\", \"current_shelf\": \"3\", \"current_row\": \"3\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"}]', 8, 8, '2026-02-15 06:11:21', NULL, NULL, '2026-02-15 06:12:08', 1, '', 'restored'),
(14, 1, 'Database Management Systems', 'Raghu Ramakrishnan', '978-0072465631', 'Information Technology', 1, 'McGraw-Hill', 2002, 2500.00, 'Comprehensive database textbook', 'book_cover_697739a1696481.30456319.jpg', 'book_cover_697739a1696481.30456319.jpg', 10, 10, '[{\"copy_number\": \"DB001\", \"barcode\": \"LIB-DB-001\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": \"test\", \"is_active\": 1, \"created_at\": \"2025-12-31 00:32:43\"},{\"copy_number\": \"DB002\", \"barcode\": \"LIB-DB-002\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 00:32:43\"},{\"copy_number\": \"DB003\", \"barcode\": \"LIB-DB-003\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"new\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 00:32:43\"},{\"copy_number\": \"DB004\", \"barcode\": \"LIB-DB-004\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"1\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 00:32:43\"},{\"copy_number\": \"DB005\", \"barcode\": \"LIB-DB-005\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"1\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"fair\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 00:32:43\"},{\"copy_number\": \"DB006\", \"barcode\": \"LIB-DB-006\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"2\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 00:32:43\"},{\"copy_number\": \"DB007\", \"barcode\": \"LIB-DB-007\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"2\", \"current_row\": \"1\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 00:32:43\"},{\"copy_number\": \"DB008\", \"barcode\": \"LIB-DB-008\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"2\", \"current_row\": \"1\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 00:32:43\"},{\"copy_number\": \"DB009\", \"barcode\": \"LIB-DB-009\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"2\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 00:32:43\"},{\"copy_number\": \"DB010\", \"barcode\": \"LIB-DB-010\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"2\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 00:32:43\"}]', 10, 10, '2026-02-15 06:13:05', NULL, NULL, '2026-02-15 06:13:13', 1, '', 'restored'),
(15, 66, '1984', 'George Orwell', '978-0451524935', 'Arts', 4, 'Signet Classics', 1949, 550.00, 'Dystopian social science fiction novel', 'book_cover_6977e03a4fa790.14241421.jpg', 'book_cover_6977e03a4fa790.14241421.jpg', 13, 11, '[{\"copy_number\": \"198001\", \"barcode\": \"LIB-41-001\", \"status\": \"reserved\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:26:13\"},{\"copy_number\": \"198002\", \"barcode\": \"LIB-41-002\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:26:13\"},{\"copy_number\": \"198003\", \"barcode\": \"LIB-41-003\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:26:13\"},{\"copy_number\": \"198004\", \"barcode\": \"LIB-41-004\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:26:13\"},{\"copy_number\": \"198005\", \"barcode\": \"LIB-41-005\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:26:13\"},{\"copy_number\": \"198006\", \"barcode\": \"LIB-41-006\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:26:13\"},{\"copy_number\": \"198007\", \"barcode\": \"LIB-41-007\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:26:13\"},{\"copy_number\": \"198008\", \"barcode\": \"LIB-41-008\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"5\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:26:13\"},{\"copy_number\": \"198009\", \"barcode\": \"LIB-41-009\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"6\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:26:13\"},{\"copy_number\": \"198010\", \"barcode\": \"LIB-41-010\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"7\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:26:13\"},{\"copy_number\": \"198011\", \"barcode\": \"LIB-41-011\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"8\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:26:13\"},{\"copy_number\": \"198012\", \"barcode\": \"LIB-41-012\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"9\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:26:13\"},{\"copy_number\": \"198013\", \"barcode\": \"LIB-41-013\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"10\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 02:26:13\"}]', 13, 11, '2026-02-15 06:23:07', NULL, NULL, '2026-02-15 06:23:12', 1, '', 'restored'),
(16, 75, '1984', 'George Orwell', '978-0451524935', 'Arts', 4, 'Signet Classics', 1949, 550.00, 'Dystopian social science fiction novel', 'book_cover_6977e03a4fa790.14241421.jpg', 'book_cover_6977e03a4fa790.14241421.jpg', 13, 11, '[{\"copy_number\": \"198001\", \"barcode\": \"LIB-41-001\", \"status\": \"reserved\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:23:12\"},{\"copy_number\": \"198002\", \"barcode\": \"LIB-41-002\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:23:12\"},{\"copy_number\": \"198003\", \"barcode\": \"LIB-41-003\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:23:12\"},{\"copy_number\": \"198004\", \"barcode\": \"LIB-41-004\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:23:12\"},{\"copy_number\": \"198005\", \"barcode\": \"LIB-41-005\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:23:12\"},{\"copy_number\": \"198006\", \"barcode\": \"LIB-41-006\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:23:12\"},{\"copy_number\": \"198007\", \"barcode\": \"LIB-41-007\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:23:12\"},{\"copy_number\": \"198008\", \"barcode\": \"LIB-41-008\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"5\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:23:12\"},{\"copy_number\": \"198009\", \"barcode\": \"LIB-41-009\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"6\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:23:12\"},{\"copy_number\": \"198010\", \"barcode\": \"LIB-41-010\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"7\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:23:12\"},{\"copy_number\": \"198011\", \"barcode\": \"LIB-41-011\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"8\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:23:12\"},{\"copy_number\": \"198012\", \"barcode\": \"LIB-41-012\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"9\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:23:12\"},{\"copy_number\": \"198013\", \"barcode\": \"LIB-41-013\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"10\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:23:12\"}]', 13, 11, '2026-02-15 06:27:36', NULL, NULL, '2026-02-15 06:27:45', 1, '', 'restored');
INSERT INTO `books_archive` (`id`, `original_book_id`, `title`, `author`, `isbn`, `category`, `category_id`, `publisher`, `year_published`, `price`, `description`, `cover_image`, `cover_image_cache`, `total_copies_at_deletion`, `available_copies_at_deletion`, `copies_data`, `copies_count`, `available_copies_count`, `deleted_at`, `deleted_by`, `deletion_reason`, `restored_at`, `restored_by`, `restoration_notes`, `archive_status`) VALUES
(17, 76, '1984', 'George Orwell', '978-0451524935', 'Arts', 4, 'Signet Classics', 1949, 550.00, 'Dystopian social science fiction novel', 'book_cover_6977e03a4fa790.14241421.jpg', 'book_cover_6977e03a4fa790.14241421.jpg', 13, 11, '[{\"copy_number\": \"198001\", \"barcode\": \"LIB-41-001\", \"status\": \"reserved\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:27:45\"},{\"copy_number\": \"198002\", \"barcode\": \"LIB-41-002\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:27:45\"},{\"copy_number\": \"198003\", \"barcode\": \"LIB-41-003\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:27:45\"},{\"copy_number\": \"198004\", \"barcode\": \"LIB-41-004\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:27:45\"},{\"copy_number\": \"198005\", \"barcode\": \"LIB-41-005\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:27:45\"},{\"copy_number\": \"198006\", \"barcode\": \"LIB-41-006\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:27:45\"},{\"copy_number\": \"198007\", \"barcode\": \"LIB-41-007\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:27:45\"},{\"copy_number\": \"198008\", \"barcode\": \"LIB-41-008\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"5\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:27:45\"},{\"copy_number\": \"198009\", \"barcode\": \"LIB-41-009\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"6\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:27:45\"},{\"copy_number\": \"198010\", \"barcode\": \"LIB-41-010\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"7\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:27:45\"},{\"copy_number\": \"198011\", \"barcode\": \"LIB-41-011\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"8\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:27:45\"},{\"copy_number\": \"198012\", \"barcode\": \"LIB-41-012\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"9\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:27:45\"},{\"copy_number\": \"198013\", \"barcode\": \"LIB-41-013\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"10\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:27:45\"}]', 13, 11, '2026-02-15 06:44:08', NULL, NULL, '2026-02-15 06:44:23', 1, '', 'restored'),
(18, 77, '1984', 'George Orwell', '978-0451524935', 'Arts', 4, 'Signet Classics', 1949, 550.00, 'Dystopian social science fiction novel', 'book_cover_6977e03a4fa790.14241421.jpg', 'book_cover_6977e03a4fa790.14241421.jpg', 13, 10, '[{\"copy_number\": \"198001\", \"barcode\": \"LIB-41-001\", \"status\": \"reserved\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:44:23\"},{\"copy_number\": \"198002\", \"barcode\": \"LIB-41-002\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:44:23\"},{\"copy_number\": \"198003\", \"barcode\": \"LIB-41-003\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:44:23\"},{\"copy_number\": \"198004\", \"barcode\": \"LIB-41-004\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:44:23\"},{\"copy_number\": \"198005\", \"barcode\": \"LIB-41-005\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:44:23\"},{\"copy_number\": \"198006\", \"barcode\": \"LIB-41-006\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:44:23\"},{\"copy_number\": \"198007\", \"barcode\": \"LIB-41-007\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:44:23\"},{\"copy_number\": \"198008\", \"barcode\": \"LIB-41-008\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"5\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:44:23\"},{\"copy_number\": \"198009\", \"barcode\": \"LIB-41-009\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"6\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:44:23\"},{\"copy_number\": \"198010\", \"barcode\": \"LIB-41-010\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"7\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:44:23\"},{\"copy_number\": \"198011\", \"barcode\": \"LIB-41-011\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"8\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:44:23\"},{\"copy_number\": \"198012\", \"barcode\": \"LIB-41-012\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"9\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:44:23\"},{\"copy_number\": \"198013\", \"barcode\": \"LIB-41-013\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"10\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 06:44:23\"}]', 13, 10, '2026-02-15 07:46:42', NULL, NULL, '2026-02-15 07:46:54', 1, '', 'restored'),
(19, 48, 'Design Patterns: Elements of Reusable Object-Oriented Software', 'Erich Gamma, Richard Helm, Ralph Johnson, John Vlissides', '978-0201633610', 'Information Technology', 1, 'Addison-Wesley', 1994, 2200.00, 'Catalog of object-oriented design patterns', 'book_cover_6977e083dced82.59606428.jpg', 'book_cover_6977e083dced82.59606428.jpg', 1, 1, '[{\"copy_number\": \"DES001\", \"barcode\": \"LIB-48-001\", \"status\": \"available\", \"current_section\": \"A\", \"current_shelf\": \"1\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-01-27 05:45:46\"}]', 1, 1, '2026-02-15 08:24:45', NULL, NULL, '2026-02-15 08:24:55', 1, '', 'restored'),
(20, 78, '1984', 'George Orwell', '978-0451524935', 'Arts', 4, 'Signet Classics', 1949, 550.00, 'Dystopian social science fiction novel', 'book_cover_6977e03a4fa790.14241421.jpg', 'book_cover_6977e03a4fa790.14241421.jpg', 13, 10, '[{\"copy_number\": \"198001\", \"barcode\": \"LIB-41-001\", \"status\": \"reserved\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 07:46:54\"},{\"copy_number\": \"198002\", \"barcode\": \"LIB-41-002\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 07:46:54\"},{\"copy_number\": \"198003\", \"barcode\": \"LIB-41-003\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 07:46:54\"},{\"copy_number\": \"198004\", \"barcode\": \"LIB-41-004\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 07:46:54\"},{\"copy_number\": \"198005\", \"barcode\": \"LIB-41-005\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 07:46:54\"},{\"copy_number\": \"198006\", \"barcode\": \"LIB-41-006\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 07:46:54\"},{\"copy_number\": \"198007\", \"barcode\": \"LIB-41-007\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 07:46:54\"},{\"copy_number\": \"198008\", \"barcode\": \"LIB-41-008\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"5\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 07:46:54\"},{\"copy_number\": \"198009\", \"barcode\": \"LIB-41-009\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"6\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 07:46:54\"},{\"copy_number\": \"198010\", \"barcode\": \"LIB-41-010\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"7\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 07:46:54\"},{\"copy_number\": \"198011\", \"barcode\": \"LIB-41-011\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"8\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 07:46:54\"},{\"copy_number\": \"198012\", \"barcode\": \"LIB-41-012\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"9\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 07:46:54\"},{\"copy_number\": \"198013\", \"barcode\": \"LIB-41-013\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"10\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 07:46:54\"}]', 13, 10, '2026-02-15 09:06:49', NULL, NULL, '2026-02-15 09:06:57', 1, 'sd', 'restored'),
(21, 10, 'The Design of Everyday Things', 'Don Norman', '978-0465050659', 'Engineering', 6, 'Basic Books', 1988, 1500.00, 'Introduction to user-centered design principles', 'book_cover_69773a5fbdcb48.67005608.jpg', 'book_cover_69773a5fbdcb48.67005608.jpg', 3, 3, '[{\"copy_number\": \"DESIGN001\", \"barcode\": \"LIB-DESIGN-001\", \"status\": \"available\", \"current_section\": \"F\", \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"},{\"copy_number\": \"DESIGN002\", \"barcode\": \"LIB-DESIGN-002\", \"status\": \"available\", \"current_section\": \"F\", \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"},{\"copy_number\": \"DESIGN003\", \"barcode\": \"LIB-DESIGN-003\", \"status\": \"available\", \"current_section\": \"F\", \"current_shelf\": \"1\", \"current_row\": \"1\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"fair\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2025-12-31 01:43:56\"}]', 3, 3, '2026-02-15 09:11:02', NULL, NULL, '2026-02-15 09:11:15', 1, '', 'restored'),
(22, 80, '1984', 'George Orwell', '978-0451524935', 'Arts', 4, 'Signet Classics', 1949, 550.00, 'Dystopian social science fiction novel', 'book_cover_6977e03a4fa790.14241421.jpg', 'book_cover_6977e03a4fa790.14241421.jpg', 13, 10, '[{\"copy_number\": \"198001\", \"barcode\": \"LIB-41-001\", \"status\": \"reserved\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:06:57\"},{\"copy_number\": \"198002\", \"barcode\": \"LIB-41-002\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:06:57\"},{\"copy_number\": \"198003\", \"barcode\": \"LIB-41-003\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:06:57\"},{\"copy_number\": \"198004\", \"barcode\": \"LIB-41-004\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:06:57\"},{\"copy_number\": \"198005\", \"barcode\": \"LIB-41-005\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:06:57\"},{\"copy_number\": \"198006\", \"barcode\": \"LIB-41-006\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:06:57\"},{\"copy_number\": \"198007\", \"barcode\": \"LIB-41-007\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:06:57\"},{\"copy_number\": \"198008\", \"barcode\": \"LIB-41-008\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"5\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:06:57\"},{\"copy_number\": \"198009\", \"barcode\": \"LIB-41-009\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"6\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:06:57\"},{\"copy_number\": \"198010\", \"barcode\": \"LIB-41-010\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"7\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:06:57\"},{\"copy_number\": \"198011\", \"barcode\": \"LIB-41-011\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"8\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:06:57\"},{\"copy_number\": \"198012\", \"barcode\": \"LIB-41-012\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"9\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:06:57\"},{\"copy_number\": \"198013\", \"barcode\": \"LIB-41-013\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"10\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:06:57\"}]', 13, 10, '2026-02-15 09:24:05', NULL, NULL, '2026-02-15 09:24:11', 1, '', 'restored'),
(23, 82, '1984', 'George Orwell', '978-0451524935', 'Arts', 4, 'Signet Classics', 1949, 550.00, 'Dystopian social science fiction novel', 'book_cover_6977e03a4fa790.14241421.jpg', 'book_cover_6977e03a4fa790.14241421.jpg', 13, 10, '[{\"copy_number\": \"198001\", \"barcode\": \"LIB-41-001\", \"status\": \"reserved\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:24:11\"},{\"copy_number\": \"198002\", \"barcode\": \"LIB-41-002\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:24:11\"},{\"copy_number\": \"198003\", \"barcode\": \"LIB-41-003\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:24:11\"},{\"copy_number\": \"198004\", \"barcode\": \"LIB-41-004\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:24:11\"},{\"copy_number\": \"198005\", \"barcode\": \"LIB-41-005\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:24:11\"},{\"copy_number\": \"198006\", \"barcode\": \"LIB-41-006\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:24:11\"},{\"copy_number\": \"198007\", \"barcode\": \"LIB-41-007\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:24:11\"},{\"copy_number\": \"198008\", \"barcode\": \"LIB-41-008\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"5\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:24:11\"},{\"copy_number\": \"198009\", \"barcode\": \"LIB-41-009\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"6\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:24:11\"},{\"copy_number\": \"198010\", \"barcode\": \"LIB-41-010\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"7\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:24:11\"},{\"copy_number\": \"198011\", \"barcode\": \"LIB-41-011\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"8\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:24:11\"},{\"copy_number\": \"198012\", \"barcode\": \"LIB-41-012\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"9\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:24:11\"},{\"copy_number\": \"198013\", \"barcode\": \"LIB-41-013\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"10\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:24:11\"}]', 13, 10, '2026-02-15 09:37:44', NULL, NULL, '2026-02-15 09:37:50', 1, '', 'restored'),
(24, 83, '1984', 'George Orwell', '978-0451524935', 'Arts', 4, 'Signet Classics', 1949, 550.00, 'Dystopian social science fiction novel', 'book_cover_6977e03a4fa790.14241421.jpg', 'book_cover_6977e03a4fa790.14241421.jpg', 13, 10, '[{\"copy_number\": \"198001\", \"barcode\": \"LIB-41-001\", \"status\": \"reserved\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:37:50\"},{\"copy_number\": \"198002\", \"barcode\": \"LIB-41-002\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:37:50\"},{\"copy_number\": \"198003\", \"barcode\": \"LIB-41-003\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:37:50\"},{\"copy_number\": \"198004\", \"barcode\": \"LIB-41-004\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:37:50\"},{\"copy_number\": \"198005\", \"barcode\": \"LIB-41-005\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:37:50\"},{\"copy_number\": \"198006\", \"barcode\": \"LIB-41-006\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:37:50\"},{\"copy_number\": \"198007\", \"barcode\": \"LIB-41-007\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:37:50\"},{\"copy_number\": \"198008\", \"barcode\": \"LIB-41-008\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"5\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:37:50\"},{\"copy_number\": \"198009\", \"barcode\": \"LIB-41-009\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"6\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:37:50\"},{\"copy_number\": \"198010\", \"barcode\": \"LIB-41-010\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"7\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:37:50\"},{\"copy_number\": \"198011\", \"barcode\": \"LIB-41-011\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"8\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:37:50\"},{\"copy_number\": \"198012\", \"barcode\": \"LIB-41-012\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"9\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:37:50\"},{\"copy_number\": \"198013\", \"barcode\": \"LIB-41-013\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"10\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 09:37:50\"}]', 13, 10, '2026-02-15 12:32:08', NULL, NULL, '2026-02-15 12:32:20', 1, '', 'restored'),
(25, 84, '1984', 'George Orwell', '978-0451524935', 'Arts', 4, 'Signet Classics', 1949, 550.00, 'Dystopian social science fiction novel', 'book_cover_6977e03a4fa790.14241421.jpg', 'book_cover_6977e03a4fa790.14241421.jpg', 13, 10, '[{\"copy_number\": \"198001\", \"barcode\": \"LIB-41-001\", \"status\": \"reserved\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:32:20\"},{\"copy_number\": \"198002\", \"barcode\": \"LIB-41-002\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:32:20\"},{\"copy_number\": \"198003\", \"barcode\": \"LIB-41-003\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:32:20\"},{\"copy_number\": \"198004\", \"barcode\": \"LIB-41-004\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:32:20\"},{\"copy_number\": \"198005\", \"barcode\": \"LIB-41-005\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:32:20\"},{\"copy_number\": \"198006\", \"barcode\": \"LIB-41-006\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:32:20\"},{\"copy_number\": \"198007\", \"barcode\": \"LIB-41-007\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:32:20\"},{\"copy_number\": \"198008\", \"barcode\": \"LIB-41-008\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"5\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:32:20\"},{\"copy_number\": \"198009\", \"barcode\": \"LIB-41-009\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"6\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:32:20\"},{\"copy_number\": \"198010\", \"barcode\": \"LIB-41-010\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"7\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:32:20\"},{\"copy_number\": \"198011\", \"barcode\": \"LIB-41-011\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"8\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:32:20\"},{\"copy_number\": \"198012\", \"barcode\": \"LIB-41-012\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"9\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:32:20\"},{\"copy_number\": \"198013\", \"barcode\": \"LIB-41-013\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"10\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:32:20\"}]', 13, 10, '2026-02-15 12:36:16', NULL, NULL, '2026-02-15 12:36:37', 1, '', 'restored'),
(26, 85, '1984', 'George Orwell', '978-0451524935', 'Arts', 4, 'Signet Classics', 1949, 550.00, 'Dystopian social science fiction novel', 'book_cover_6977e03a4fa790.14241421.jpg', 'book_cover_6977e03a4fa790.14241421.jpg', 13, 10, '[{\"copy_number\": \"198001\", \"barcode\": \"LIB-41-001\", \"status\": \"reserved\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:36:37\"},{\"copy_number\": \"198002\", \"barcode\": \"LIB-41-002\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:36:37\"},{\"copy_number\": \"198003\", \"barcode\": \"LIB-41-003\", \"status\": \"borrowed\", \"current_section\": \"D\", \"current_shelf\": \"1\", \"current_row\": \"3\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": 0.00, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:36:37\"},{\"copy_number\": \"198004\", \"barcode\": \"LIB-41-004\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"1\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:36:37\"},{\"copy_number\": \"198005\", \"barcode\": \"LIB-41-005\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"2\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:36:37\"},{\"copy_number\": \"198006\", \"barcode\": \"LIB-41-006\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"3\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:36:37\"},{\"copy_number\": \"198007\", \"barcode\": \"LIB-41-007\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"4\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:36:37\"},{\"copy_number\": \"198008\", \"barcode\": \"LIB-41-008\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"5\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:36:37\"},{\"copy_number\": \"198009\", \"barcode\": \"LIB-41-009\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"6\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:36:37\"},{\"copy_number\": \"198010\", \"barcode\": \"LIB-41-010\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"7\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:36:37\"},{\"copy_number\": \"198011\", \"barcode\": \"LIB-41-011\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"8\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:36:37\"},{\"copy_number\": \"198012\", \"barcode\": \"LIB-41-012\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"9\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:36:37\"},{\"copy_number\": \"198013\", \"barcode\": \"LIB-41-013\", \"status\": \"available\", \"current_section\": \"D\", \"current_shelf\": \"3\", \"current_row\": \"2\", \"current_slot\": \"10\", \"acquisition_date\": null, \"purchase_price\": null, \"book_condition\": \"good\", \"notes\": null, \"is_active\": 1, \"created_at\": \"2026-02-15 12:36:37\"}]', 13, 10, '2026-02-15 14:03:16', NULL, NULL, NULL, NULL, NULL, 'deleted');

-- --------------------------------------------------------

--
-- Table structure for table `book_copies`
--

CREATE TABLE `book_copies` (
  `id` int(11) NOT NULL,
  `book_id` int(11) NOT NULL,
  `copy_number` varchar(32) NOT NULL,
  `barcode` varchar(64) DEFAULT NULL,
  `status` enum('available','borrowed','reserved','lost','damaged','maintenance') NOT NULL DEFAULT 'available',
  `current_section` enum('A','B','C','D','E','F') DEFAULT NULL,
  `current_shelf` varchar(2) DEFAULT '1' CHECK (`current_shelf` regexp '^[1-5]$'),
  `current_row` varchar(2) DEFAULT '1' CHECK (`current_row` regexp '^[1-6]$'),
  `current_slot` varchar(2) DEFAULT '1' CHECK (`current_slot` regexp '^([1-9]|1[0-2])$'),
  `acquisition_date` date DEFAULT NULL,
  `purchase_price` decimal(10,2) DEFAULT NULL,
  `book_condition` enum('new','good','fair','poor','damaged','lost') DEFAULT 'good',
  `notes` text DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `book_copies`
--

INSERT INTO `book_copies` (`id`, `book_id`, `copy_number`, `barcode`, `status`, `current_section`, `current_shelf`, `current_row`, `current_slot`, `acquisition_date`, `purchase_price`, `book_condition`, `notes`, `is_active`, `created_at`, `updated_at`) VALUES
(1, 1, 'DB001', 'LIB-DB-001', 'available', 'A', '1', '1', '1', NULL, NULL, 'good', 'test', 1, '2025-12-30 16:32:43', '2026-01-05 12:37:31'),
(2, 1, 'DB002', 'LIB-DB-002', 'available', 'A', '1', '1', '2', NULL, NULL, 'good', NULL, 1, '2025-12-30 16:32:43', NULL),
(3, 1, 'DB003', 'LIB-DB-003', 'available', 'A', '1', '1', '3', NULL, NULL, 'new', NULL, 1, '2025-12-30 16:32:43', NULL),
(4, 1, 'DB004', 'LIB-DB-004', 'available', 'A', '1', '2', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 16:32:43', NULL),
(5, 1, 'DB005', 'LIB-DB-005', 'available', 'A', '1', '2', '2', NULL, NULL, 'fair', NULL, 1, '2025-12-30 16:32:43', NULL),
(6, 1, 'DB006', 'LIB-DB-006', 'available', 'A', '2', '1', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 16:32:43', NULL),
(7, 1, 'DB007', 'LIB-DB-007', 'available', 'A', '2', '1', '2', NULL, NULL, 'good', NULL, 1, '2025-12-30 16:32:43', NULL),
(8, 1, 'DB008', 'LIB-DB-008', 'available', 'A', '2', '1', '3', NULL, NULL, 'good', NULL, 1, '2025-12-30 16:32:43', NULL),
(9, 1, 'DB009', 'LIB-DB-009', 'available', 'A', '2', '2', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 16:32:43', NULL),
(10, 1, 'DB010', 'LIB-DB-010', 'available', 'A', '2', '2', '2', NULL, NULL, 'good', NULL, 1, '2025-12-30 16:32:43', NULL),
(29, 3, 'ALG001', 'LIB-ALG-001', 'available', 'A', '3', '1', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-03 12:18:59'),
(30, 3, 'ALG002', 'LIB-ALG-002', 'available', 'A', '3', '1', '2', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-03 12:19:08'),
(31, 3, 'ALG003', 'LIB-ALG-003', 'available', 'A', '3', '1', '3', NULL, NULL, 'new', NULL, 1, '2025-12-30 17:43:56', NULL),
(32, 3, 'ALG004', 'LIB-ALG-004', 'available', 'A', '3', '2', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', NULL),
(33, 3, 'ALG005', 'LIB-ALG-005', 'available', 'A', '3', '2', '2', NULL, NULL, 'fair', NULL, 1, '2025-12-30 17:43:56', NULL),
(34, 3, 'ALG006', 'LIB-ALG-006', 'available', 'A', '3', '2', '3', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', NULL),
(35, 3, 'ALG007', 'LIB-ALG-007', 'available', 'A', '3', '3', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-05 16:37:11'),
(36, 3, 'ALG008', 'LIB-ALG-008', 'available', 'A', '3', '3', '2', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-05 16:37:15'),
(37, 4, 'CLEAN001', 'LIB-CLEAN-001', 'available', 'A', '4', '1', '1', NULL, NULL, '', NULL, 1, '2025-12-30 17:43:56', '2026-01-26 19:58:29'),
(38, 4, 'CLEAN002', 'LIB-CLEAN-002', 'available', 'A', '4', '1', '2', NULL, NULL, 'new', NULL, 1, '2025-12-30 17:43:56', NULL),
(39, 4, 'CLEAN003', 'LIB-CLEAN-003', 'available', 'A', '4', '1', '3', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-03 12:18:51'),
(40, 4, 'CLEAN004', 'LIB-CLEAN-004', 'available', 'A', '4', '2', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', NULL),
(41, 4, 'CLEAN005', 'LIB-CLEAN-005', 'available', 'A', '4', '2', '2', NULL, NULL, 'fair', NULL, 1, '2025-12-30 17:43:56', NULL),
(42, 5, 'PSYM001', 'LIB-PSYM-001', 'available', 'E', '1', '1', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-26 17:46:01'),
(43, 5, 'PSYM002', 'LIB-PSYM-002', 'available', 'E', '1', '1', '2', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-26 11:47:57'),
(44, 5, 'PSYM003', 'LIB-PSYM-003', 'available', 'E', '1', '1', '3', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-27 18:17:24'),
(45, 5, 'PSYM004', 'LIB-PSYM-004', 'available', 'E', '1', '2', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', NULL),
(46, 5, 'PSYM005', 'LIB-PSYM-005', 'available', 'E', '1', '2', '2', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', NULL),
(47, 5, 'PSYM006', 'LIB-PSYM-006', 'available', 'E', '1', '2', '3', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-05 12:38:01'),
(58, 7, 'ARTW001', 'LIB-ARTW-001', 'available', 'E', '2', '1', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-28 07:42:42'),
(59, 7, 'ARTW002', 'LIB-ARTW-002', 'available', 'E', '2', '1', '2', NULL, NULL, 'fair', NULL, 1, '2025-12-30 17:43:56', NULL),
(60, 7, 'ARTW003', 'LIB-ARTW-003', 'available', 'E', '2', '1', '3', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-03 12:20:04'),
(61, 7, 'ARTW004', 'LIB-ARTW-004', 'available', 'E', '2', '2', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', NULL),
(62, 8, 'MOCK001', 'LIB-MOCK-001', 'available', 'D', '1', '1', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-03 12:20:49'),
(63, 8, 'MOCK002', 'LIB-MOCK-002', 'available', 'D', '1', '1', '2', NULL, NULL, 'new', NULL, 1, '2025-12-30 17:43:56', NULL),
(64, 8, 'MOCK003', 'LIB-MOCK-003', 'available', 'D', '1', '1', '3', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-03 12:20:53'),
(65, 8, 'MOCK004', 'LIB-MOCK-004', 'available', 'D', '1', '2', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', NULL),
(66, 8, 'MOCK005', 'LIB-MOCK-005', 'available', 'D', '1', '2', '2', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', NULL),
(67, 8, 'MOCK006', 'LIB-MOCK-006', 'available', 'D', '1', '2', '3', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', NULL),
(68, 8, 'MOCK007', 'LIB-MOCK-007', 'available', 'D', '1', '3', '1', NULL, NULL, 'fair', NULL, 1, '2025-12-30 17:43:56', NULL),
(74, 10, 'DESIGN001', 'LIB-DESIGN-001', 'available', 'F', '1', '1', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-26 20:41:38'),
(75, 10, 'DESIGN002', 'LIB-DESIGN-002', 'available', 'F', '1', '1', '2', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-26 18:43:47'),
(76, 10, 'DESIGN003', 'LIB-DESIGN-003', 'available', 'F', '1', '1', '3', NULL, NULL, 'fair', NULL, 1, '2025-12-30 17:43:56', NULL),
(77, 11, 'PRIDE001', 'LIB-PRIDE-001', 'available', 'D', '2', '1', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-26 21:23:50'),
(78, 11, 'PRIDE002', 'LIB-PRIDE-002', 'available', 'D', '2', '1', '2', NULL, NULL, 'new', NULL, 1, '2025-12-30 17:43:56', '2026-01-26 21:23:54'),
(79, 11, 'PRIDE003', 'LIB-PRIDE-003', 'available', 'D', '2', '1', '3', NULL, NULL, '', NULL, 1, '2025-12-30 17:43:56', '2026-01-26 21:23:58'),
(80, 11, 'PRIDE004', 'LIB-PRIDE-004', 'available', 'D', '2', '2', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-26 21:24:02'),
(81, 11, 'PRIDE005', 'LIB-PRIDE-005', 'available', 'D', '2', '2', '2', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-26 21:24:05'),
(82, 11, 'PRIDE006', 'LIB-PRIDE-006', 'available', 'D', '2', '2', '3', NULL, NULL, 'fair', NULL, 1, '2025-12-30 17:43:56', '2026-01-26 21:24:12'),
(83, 12, 'LEAN001', 'LIB-LEAN-001', 'available', 'E', '3', '1', '1', NULL, NULL, '', NULL, 1, '2025-12-30 17:43:56', '2026-02-01 08:50:31'),
(84, 12, 'LEAN002', 'LIB-LEAN-002', 'available', 'E', '3', '1', '2', NULL, NULL, '', NULL, 1, '2025-12-30 17:43:56', '2026-02-01 08:50:34'),
(85, 12, 'LEAN003', 'LIB-LEAN-003', 'available', 'E', '3', '1', '3', NULL, NULL, 'new', NULL, 1, '2025-12-30 17:43:56', '2026-01-03 12:20:24'),
(86, 12, 'LEAN004', 'LIB-LEAN-004', 'available', 'E', '3', '2', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-26 21:24:49'),
(87, 12, 'LEAN005', 'LIB-LEAN-005', 'available', 'E', '3', '2', '2', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-26 21:24:54'),
(88, 12, 'LEAN006', 'LIB-LEAN-006', 'available', 'E', '3', '2', '3', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-03 12:20:34'),
(89, 12, 'LEAN007', 'LIB-LEAN-007', 'available', 'E', '3', '3', '1', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', NULL),
(90, 12, 'LEAN008', 'LIB-LEAN-008', 'available', 'E', '3', '3', '2', NULL, NULL, 'good', NULL, 1, '2025-12-30 17:43:56', '2026-01-26 21:40:01'),
(191, 40, 'ATO001', 'LIB-40-001', 'available', 'E', '2', '2', '2', NULL, NULL, '', NULL, 1, '2026-01-26 21:45:13', '2026-01-28 07:47:10'),
(192, 47, 'DEE001', 'LIB-47-001', 'available', 'E', '1', '3', '1', NULL, NULL, 'good', '', 1, '2026-01-26 21:45:24', '2026-01-28 07:43:54'),
(193, 47, 'DEE002', 'LIB-47-002', 'available', 'E', '1', '3', '2', NULL, NULL, 'good', '', 1, '2026-01-26 21:45:24', NULL),
(194, 47, 'DEE003', 'LIB-47-003', 'available', 'E', '1', '3', '3', NULL, NULL, 'good', '', 1, '2026-01-26 21:45:24', NULL),
(195, 48, 'DES001', 'LIB-48-001', 'available', 'A', '1', '2', '3', NULL, NULL, 'good', NULL, 1, '2026-01-26 21:45:46', '2026-02-14 18:53:05'),
(196, 45, 'SAP001', 'LIB-45-001', 'available', 'B', '1', '1', '1', NULL, NULL, 'good', NULL, 1, '2026-01-26 21:46:13', '2026-02-01 08:50:17'),
(197, 45, 'SAP002', 'LIB-45-002', 'available', 'B', '1', '1', '2', NULL, NULL, 'good', '', 1, '2026-01-26 21:46:13', NULL),
(198, 45, 'SAP003', 'LIB-45-003', 'available', 'B', '1', '1', '3', NULL, NULL, 'good', '', 1, '2026-01-26 21:46:13', NULL),
(199, 45, 'SAP004', 'LIB-45-004', 'available', 'B', '1', '1', '4', NULL, NULL, 'good', '', 1, '2026-01-26 21:46:13', NULL),
(200, 44, 'THE001', 'LIB-44-001', 'available', 'A', '1', '3', '1', NULL, NULL, 'good', '', 1, '2026-01-26 21:46:34', '2026-01-30 18:09:40'),
(201, 44, 'THE002', 'LIB-44-002', 'available', 'A', '1', '3', '2', NULL, NULL, 'good', '', 1, '2026-01-26 21:46:34', NULL),
(202, 44, 'THE003', 'LIB-44-003', 'available', 'A', '1', '3', '3', NULL, NULL, 'good', '', 1, '2026-01-26 21:46:34', NULL),
(203, 44, 'THE004', 'LIB-44-004', 'available', 'A', '1', '3', '4', NULL, NULL, 'good', '', 1, '2026-01-26 21:46:34', NULL),
(204, 44, 'THE005', 'LIB-44-005', 'available', 'A', '1', '3', '5', NULL, NULL, 'good', '', 1, '2026-01-26 21:46:34', NULL),
(205, 42, 'THE001', 'LIB-42-001', 'available', 'D', '2', '3', '1', NULL, NULL, 'good', '', 1, '2026-01-26 21:47:09', NULL),
(206, 42, 'THE002', 'LIB-42-002', 'available', 'D', '2', '3', '2', NULL, NULL, 'good', '', 1, '2026-01-26 21:47:09', NULL),
(207, 42, 'THE003', 'LIB-42-003', 'available', 'D', '2', '3', '3', NULL, NULL, 'good', '', 1, '2026-01-26 21:47:09', '2026-02-01 09:24:35'),
(208, 46, 'THE001', 'LIB-46-001', 'available', 'D', '3', '1', '1', NULL, NULL, 'good', NULL, 1, '2026-01-26 21:47:18', '2026-02-01 09:24:41'),
(209, 46, 'THE002', 'LIB-46-002', 'available', 'D', '3', '1', '2', NULL, NULL, 'good', '', 1, '2026-01-26 21:47:18', NULL),
(210, 46, 'THE003', 'LIB-46-003', 'available', 'D', '3', '1', '3', NULL, NULL, 'good', '', 1, '2026-01-26 21:47:18', NULL),
(211, 46, 'THE004', 'LIB-46-004', 'available', 'D', '3', '1', '4', NULL, NULL, 'good', '', 1, '2026-01-26 21:47:18', NULL),
(212, 46, 'THE005', 'LIB-46-005', 'available', 'D', '3', '1', '5', NULL, NULL, 'good', '', 1, '2026-01-26 21:47:18', NULL),
(213, 46, 'THE006', 'LIB-46-006', 'available', 'D', '3', '1', '6', NULL, NULL, 'good', '', 1, '2026-01-26 21:47:18', NULL),
(214, 46, 'THE007', 'LIB-46-007', 'available', 'D', '3', '1', '7', NULL, NULL, 'good', '', 1, '2026-01-26 21:47:18', NULL),
(215, 39, 'THE001', 'LIB-39-001', 'available', 'A', '2', '2', '3', NULL, NULL, 'good', '', 1, '2026-01-26 21:47:38', NULL),
(216, 43, 'THI001', 'LIB-43-001', 'available', 'E', '2', '2', '3', NULL, NULL, 'good', '', 1, '2026-01-26 21:48:11', '2026-02-01 09:24:53'),
(217, 43, 'THI002', 'LIB-43-002', 'available', 'E', '2', '2', '4', NULL, NULL, 'good', '', 1, '2026-01-26 21:48:11', NULL),
(233, 41, '198001', 'LIB-41-001', 'available', 'D', '1', '3', '2', '0000-00-00', 0.00, 'good', '', 1, '2026-02-12 19:53:46', '2026-02-12 19:54:12'),
(234, 41, '198002', 'LIB-41-002', 'available', 'D', '1', '3', '3', '0000-00-00', 0.00, 'good', '', 1, '2026-02-12 19:53:46', '2026-02-12 19:54:12'),
(235, 41, '198003', 'LIB-41-003', 'available', 'D', '1', '3', '4', '0000-00-00', 0.00, 'good', '', 1, '2026-02-12 19:53:46', '2026-02-12 19:54:12'),
(236, 53, '000053-1', 'BC2026000053001', 'available', 'B', '1', '2', '1', '2026-02-13', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698db969590144.72054064', 1, '2026-02-12 19:56:51', '2026-02-14 20:05:20'),
(237, 53, '000053-2', 'BC2026000053002', 'available', 'B', '1', '2', '2', '2026-02-13', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698db969590144.72054064', 1, '2026-02-12 19:56:51', '2026-02-14 20:05:20'),
(238, 53, '000053-3', 'BC2026000053003', 'available', 'B', '1', '2', '3', '2026-02-13', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698db969590144.72054064', 1, '2026-02-12 19:56:51', '2026-02-14 20:05:20'),
(239, 53, '000053-4', 'BC2026000053004', 'available', 'B', '1', '1', '5', '2026-02-13', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698db969590144.72054064', 1, '2026-02-12 19:56:51', '2026-02-14 20:05:21'),
(240, 53, '000053-5', 'BC2026000053005', 'available', 'B', '1', '1', '6', '2026-02-13', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698db969590144.72054064', 1, '2026-02-12 19:56:51', '2026-02-14 20:05:21'),
(241, 53, '000053-6', 'BC2026000053006', 'available', 'B', '1', '1', '7', '2026-02-13', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698db969590144.72054064', 1, '2026-02-12 19:56:51', '2026-02-14 20:05:21'),
(242, 54, '000054-1', 'BC2026000054001', 'available', 'A', '1', '1', '4', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698f51259d6715.27867837', 1, '2026-02-13 17:46:47', '2026-02-14 12:43:29'),
(243, 54, '000054-2', 'BC2026000054002', 'available', 'A', '1', '1', '5', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698f51259d6715.27867837', 1, '2026-02-13 17:46:47', '2026-02-14 12:43:29'),
(244, 54, '000054-3', 'BC2026000054003', 'available', 'A', '1', '2', '4', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698f51259d6715.27867837', 1, '2026-02-13 17:46:47', '2026-02-14 12:43:29'),
(245, 54, '000054-4', 'BC2026000054004', 'available', 'A', '2', '1', '4', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698f51259d6715.27867837', 1, '2026-02-13 17:46:47', '2026-02-14 12:43:29'),
(246, 54, '000054-5', 'BC2026000054005', 'available', 'A', '1', '1', '6', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698f51259d6715.27867837', 1, '2026-02-13 17:46:47', '2026-02-14 12:43:29'),
(247, 55, '000055-1', 'BC2026000055001', 'available', NULL, '1', '1', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 15:39:21', NULL),
(248, 55, '000055-2', 'BC2026000055002', 'available', NULL, '1', '1', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 15:39:21', NULL),
(249, 55, '000055-3', 'BC2026000055003', 'available', NULL, '1', '1', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 15:39:21', NULL),
(250, 55, '000055-4', 'BC2026000055004', 'available', NULL, '1', '1', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 15:39:21', NULL),
(251, 55, '000055-5', 'BC2026000055005', 'available', NULL, '1', '1', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 15:39:21', NULL),
(252, 56, '000056-1', 'BC2026000056001', 'available', NULL, '1', '1', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 15:43:25', NULL),
(253, 56, '000056-2', 'BC2026000056002', 'reserved', NULL, '1', '1', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 15:43:25', '2026-02-14 17:07:09'),
(254, 56, '000056-3', 'BC2026000056003', 'available', NULL, '1', '1', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 15:43:25', NULL),
(255, 56, '000056-4', 'BC2026000056004', 'available', NULL, '1', '1', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 15:43:25', '2026-02-14 17:03:25'),
(256, 56, '000056-5', 'BC2026000056005', 'available', NULL, '1', '1', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 15:43:25', NULL),
(257, 56, '000056-6', 'BC2026000056006', 'available', NULL, '1', '1', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 15:43:25', NULL),
(258, 41, '198004', 'LIB-41-004', 'available', 'D', '3', '2', '1', NULL, NULL, 'good', '', 1, '2026-02-14 17:35:37', NULL),
(259, 41, '198005', 'LIB-41-005', 'available', 'D', '3', '2', '2', NULL, NULL, 'good', '', 1, '2026-02-14 17:35:37', NULL),
(260, 41, '198006', 'LIB-41-006', 'available', 'D', '3', '2', '3', NULL, NULL, 'good', '', 1, '2026-02-14 17:35:37', NULL),
(261, 41, '198007', 'LIB-41-007', 'available', 'D', '3', '2', '4', NULL, NULL, 'good', '', 1, '2026-02-14 17:35:37', NULL),
(262, 41, '198008', 'LIB-41-008', 'available', 'D', '3', '2', '5', NULL, NULL, 'good', '', 1, '2026-02-14 17:35:37', NULL),
(263, 41, '198009', 'LIB-41-009', 'available', 'D', '3', '2', '6', NULL, NULL, 'good', '', 1, '2026-02-14 17:35:37', NULL),
(264, 41, '198010', 'LIB-41-010', 'available', 'D', '3', '2', '7', NULL, NULL, 'good', '', 1, '2026-02-14 17:35:37', NULL),
(265, 41, '198011', 'LIB-41-011', 'available', 'D', '3', '2', '8', NULL, NULL, 'good', '', 1, '2026-02-14 17:35:37', NULL),
(266, 41, '198012', 'LIB-41-012', 'available', 'D', '3', '2', '9', NULL, NULL, 'good', '', 1, '2026-02-14 17:35:37', NULL),
(267, 41, '198013', 'LIB-41-013', 'available', 'D', '3', '2', '10', NULL, NULL, 'good', '', 1, '2026-02-14 17:35:37', NULL),
(268, 59, '000055-1', 'BC2026000055001', 'available', 'C', '1', '1', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 17:40:08', '2026-02-14 20:05:22'),
(269, 59, '000055-2', 'BC2026000055002', 'available', 'C', '1', '1', '2', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 17:40:08', '2026-02-14 20:05:22'),
(270, 59, '000055-3', 'BC2026000055003', 'available', 'C', '1', '1', '3', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 17:40:08', '2026-02-14 20:05:22'),
(271, 59, '000055-4', 'BC2026000055004', 'available', 'C', '1', '1', '4', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 17:40:08', '2026-02-14 20:05:22'),
(272, 59, '000055-5', 'BC2026000055005', 'available', 'C', '1', '1', '5', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 17:40:08', '2026-02-14 20:05:23'),
(282, 63, '198001', 'LIB-41-001', 'available', 'D', '1', '3', '2', NULL, 0.00, 'good', NULL, 1, '2026-02-14 18:24:35', NULL),
(283, 63, '198002', 'LIB-41-002', 'available', 'D', '1', '3', '3', NULL, 0.00, 'good', NULL, 1, '2026-02-14 18:24:35', NULL),
(284, 63, '198003', 'LIB-41-003', 'available', 'D', '1', '3', '4', NULL, 0.00, 'good', NULL, 1, '2026-02-14 18:24:35', NULL),
(285, 63, '198004', 'LIB-41-004', 'available', 'D', '3', '2', '1', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:24:35', NULL),
(286, 63, '198005', 'LIB-41-005', 'available', 'D', '3', '2', '2', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:24:35', NULL),
(287, 63, '198006', 'LIB-41-006', 'available', 'D', '3', '2', '3', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:24:35', NULL),
(288, 63, '198007', 'LIB-41-007', 'available', 'D', '3', '2', '4', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:24:35', NULL),
(289, 63, '198008', 'LIB-41-008', 'available', 'D', '3', '2', '5', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:24:35', NULL),
(290, 63, '198009', 'LIB-41-009', 'available', 'D', '3', '2', '6', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:24:35', NULL),
(291, 63, '198010', 'LIB-41-010', 'available', 'D', '3', '2', '7', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:24:35', NULL),
(292, 63, '198011', 'LIB-41-011', 'available', 'D', '3', '2', '8', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:24:35', NULL),
(293, 63, '198012', 'LIB-41-012', 'available', 'D', '3', '2', '9', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:24:35', NULL),
(294, 63, '198013', 'LIB-41-013', 'available', 'D', '3', '2', '10', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:24:35', NULL),
(295, 64, '000055-1', 'BC2026000055001', 'available', 'C', '1', '2', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698f51259d6715.27867837', 1, '2026-02-14 18:24:57', '2026-02-14 20:05:26'),
(296, 64, '000055-2', 'BC2026000055002', 'available', 'C', '1', '2', '2', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698f51259d6715.27867837', 1, '2026-02-14 18:24:57', '2026-02-14 20:05:27'),
(297, 64, '000055-3', 'BC2026000055003', 'available', 'C', '1', '2', '3', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698f51259d6715.27867837', 1, '2026-02-14 18:24:57', '2026-02-14 20:05:27'),
(298, 64, '000055-4', 'BC2026000055004', 'available', 'C', '1', '2', '4', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698f51259d6715.27867837', 1, '2026-02-14 18:24:57', '2026-02-14 20:05:27'),
(299, 64, '000055-5', 'BC2026000055005', 'available', 'C', '1', '1', '6', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698f51259d6715.27867837', 1, '2026-02-14 18:24:57', '2026-02-14 20:05:27'),
(300, 64, '000055-6', 'BC2026000055006', 'available', 'C', '1', '1', '7', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_698f51259d6715.27867837', 1, '2026-02-14 18:24:57', '2026-02-14 20:05:28'),
(301, 65, '000056-1', 'BC2026000056001', 'available', 'C', '2', '1', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 18:25:35', '2026-02-14 20:05:29'),
(302, 65, '000056-2', 'BC2026000056002', 'reserved', 'C', '2', '1', '2', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 18:25:35', '2026-02-14 20:05:29'),
(303, 65, '000056-3', 'BC2026000056003', 'available', 'C', '2', '1', '3', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 18:25:35', '2026-02-14 20:05:29'),
(304, 65, '000056-4', 'BC2026000056004', 'available', 'C', '2', '1', '4', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 18:25:35', '2026-02-14 20:05:29'),
(305, 65, '000056-5', 'BC2026000056005', 'available', 'C', '1', '2', '5', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 18:25:35', '2026-02-14 20:05:30'),
(306, 65, '000056-6', 'BC2026000056006', 'available', 'C', '1', '3', '1', '2026-02-14', NULL, 'good', 'Imported from storage. Sync ID: sync_books_699010b6f05b03.53039005', 1, '2026-02-14 18:25:35', '2026-02-14 20:05:33'),
(307, 66, '198001', 'LIB-41-001', 'reserved', 'D', '1', '3', '2', NULL, 0.00, 'good', NULL, 1, '2026-02-14 18:26:13', '2026-02-14 18:52:17'),
(308, 66, '198002', 'LIB-41-002', 'borrowed', 'D', '1', '3', '3', NULL, 0.00, 'good', NULL, 1, '2026-02-14 18:26:13', '2026-02-14 19:41:57'),
(309, 66, '198003', 'LIB-41-003', 'available', 'D', '1', '3', '4', NULL, 0.00, 'good', NULL, 1, '2026-02-14 18:26:13', NULL),
(310, 66, '198004', 'LIB-41-004', 'available', 'D', '3', '2', '1', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:26:13', NULL),
(311, 66, '198005', 'LIB-41-005', 'available', 'D', '3', '2', '2', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:26:13', NULL),
(312, 66, '198006', 'LIB-41-006', 'available', 'D', '3', '2', '3', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:26:13', NULL),
(313, 66, '198007', 'LIB-41-007', 'available', 'D', '3', '2', '4', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:26:13', NULL),
(314, 66, '198008', 'LIB-41-008', 'available', 'D', '3', '2', '5', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:26:13', NULL),
(315, 66, '198009', 'LIB-41-009', 'available', 'D', '3', '2', '6', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:26:13', NULL),
(316, 66, '198010', 'LIB-41-010', 'available', 'D', '3', '2', '7', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:26:13', NULL),
(317, 66, '198011', 'LIB-41-011', 'available', 'D', '3', '2', '8', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:26:13', NULL),
(318, 66, '198012', 'LIB-41-012', 'available', 'D', '3', '2', '9', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:26:13', NULL),
(319, 66, '198013', 'LIB-41-013', 'available', 'D', '3', '2', '10', NULL, NULL, 'good', NULL, 1, '2026-02-14 18:26:13', NULL),
(320, 67, '000067-1', 'BC2026000067001', 'available', NULL, '1', '1', '1', '2026-02-15', NULL, 'good', 'Imported from request ID: REQ-6990E23343E59', 1, '2026-02-14 21:13:07', NULL),
(321, 68, '000068-1', 'BC2026000068001', 'available', NULL, '1', '1', '1', '2026-02-15', NULL, 'good', 'Imported from request ID: REQ-6990E66497FC5', 1, '2026-02-14 21:17:35', NULL),
(322, 68, '000068-2', 'BC2026000068002', 'available', NULL, '1', '1', '1', '2026-02-15', NULL, 'good', 'Imported from request ID: REQ-6990E66497FC5', 1, '2026-02-14 21:17:35', NULL),
(323, 69, '000068-1', 'BC2026000068001', 'available', NULL, '1', '1', '1', '2026-02-15', NULL, 'good', 'Imported from request ID: REQ-6990E66497FC5', 1, '2026-02-14 21:43:16', NULL),
(324, 69, '000068-2', 'BC2026000068002', 'available', NULL, '1', '1', '1', '2026-02-15', NULL, 'good', 'Imported from request ID: REQ-6990E66497FC5', 1, '2026-02-14 21:43:16', NULL),
(325, 73, 'LEAN001', 'LIB-LEAN-001', 'available', 'E', '3', '1', '1', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:12:08', NULL),
(326, 73, 'LEAN002', 'LIB-LEAN-002', 'available', 'E', '3', '1', '2', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:12:08', NULL),
(327, 73, 'LEAN003', 'LIB-LEAN-003', 'available', 'E', '3', '1', '3', NULL, NULL, 'new', NULL, 1, '2026-02-14 22:12:08', NULL),
(328, 73, 'LEAN004', 'LIB-LEAN-004', 'available', 'E', '3', '2', '1', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:12:08', NULL),
(329, 73, 'LEAN005', 'LIB-LEAN-005', 'available', 'E', '3', '2', '2', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:12:08', NULL),
(330, 73, 'LEAN006', 'LIB-LEAN-006', 'available', 'E', '3', '2', '3', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:12:08', NULL),
(331, 73, 'LEAN007', 'LIB-LEAN-007', 'available', 'E', '3', '3', '1', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:12:08', NULL),
(332, 73, 'LEAN008', 'LIB-LEAN-008', 'available', 'E', '3', '3', '2', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:12:08', NULL),
(333, 74, 'DB001', 'LIB-DB-001', 'reserved', 'A', '1', '1', '1', NULL, NULL, 'good', 'test', 1, '2026-02-14 22:13:13', '2026-02-14 23:47:31'),
(334, 74, 'DB002', 'LIB-DB-002', 'available', 'A', '1', '1', '2', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:13:13', NULL),
(335, 74, 'DB003', 'LIB-DB-003', 'available', 'A', '1', '1', '3', NULL, NULL, 'new', NULL, 1, '2026-02-14 22:13:13', NULL),
(336, 74, 'DB004', 'LIB-DB-004', 'available', 'A', '1', '2', '1', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:13:13', NULL),
(337, 74, 'DB005', 'LIB-DB-005', 'available', 'A', '1', '2', '2', NULL, NULL, 'fair', NULL, 1, '2026-02-14 22:13:13', NULL),
(338, 74, 'DB006', 'LIB-DB-006', 'available', 'A', '2', '1', '1', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:13:13', NULL),
(339, 74, 'DB007', 'LIB-DB-007', 'available', 'A', '2', '1', '2', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:13:13', NULL),
(340, 74, 'DB008', 'LIB-DB-008', 'available', 'A', '2', '1', '3', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:13:13', NULL),
(341, 74, 'DB009', 'LIB-DB-009', 'available', 'A', '2', '2', '1', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:13:13', NULL),
(342, 74, 'DB010', 'LIB-DB-010', 'available', 'A', '2', '2', '2', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:13:13', NULL),
(343, 75, '198001', 'LIB-41-001', 'reserved', 'D', '1', '3', '2', NULL, 0.00, 'good', NULL, 1, '2026-02-14 22:23:12', NULL),
(344, 75, '198002', 'LIB-41-002', 'borrowed', 'D', '1', '3', '3', NULL, 0.00, 'good', NULL, 1, '2026-02-14 22:23:12', NULL),
(345, 75, '198003', 'LIB-41-003', 'available', 'D', '1', '3', '4', NULL, 0.00, 'good', NULL, 1, '2026-02-14 22:23:12', NULL),
(346, 75, '198004', 'LIB-41-004', 'available', 'D', '3', '2', '1', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:23:12', NULL),
(347, 75, '198005', 'LIB-41-005', 'available', 'D', '3', '2', '2', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:23:12', NULL),
(348, 75, '198006', 'LIB-41-006', 'available', 'D', '3', '2', '3', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:23:12', NULL),
(349, 75, '198007', 'LIB-41-007', 'available', 'D', '3', '2', '4', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:23:12', NULL),
(350, 75, '198008', 'LIB-41-008', 'available', 'D', '3', '2', '5', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:23:12', NULL),
(351, 75, '198009', 'LIB-41-009', 'available', 'D', '3', '2', '6', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:23:12', NULL),
(352, 75, '198010', 'LIB-41-010', 'available', 'D', '3', '2', '7', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:23:12', NULL),
(353, 75, '198011', 'LIB-41-011', 'available', 'D', '3', '2', '8', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:23:12', NULL),
(354, 75, '198012', 'LIB-41-012', 'available', 'D', '3', '2', '9', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:23:12', NULL),
(355, 75, '198013', 'LIB-41-013', 'available', 'D', '3', '2', '10', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:23:12', NULL),
(356, 76, '198001', 'LIB-41-001', 'reserved', 'D', '1', '3', '2', NULL, 0.00, 'good', NULL, 1, '2026-02-14 22:27:45', NULL),
(357, 76, '198002', 'LIB-41-002', 'borrowed', 'D', '1', '3', '3', NULL, 0.00, 'good', NULL, 1, '2026-02-14 22:27:45', NULL),
(358, 76, '198003', 'LIB-41-003', 'available', 'D', '1', '3', '4', NULL, 0.00, 'good', NULL, 1, '2026-02-14 22:27:45', NULL),
(359, 76, '198004', 'LIB-41-004', 'available', 'D', '3', '2', '1', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:27:45', NULL),
(360, 76, '198005', 'LIB-41-005', 'available', 'D', '3', '2', '2', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:27:45', NULL),
(361, 76, '198006', 'LIB-41-006', 'available', 'D', '3', '2', '3', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:27:45', NULL),
(362, 76, '198007', 'LIB-41-007', 'available', 'D', '3', '2', '4', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:27:45', NULL),
(363, 76, '198008', 'LIB-41-008', 'available', 'D', '3', '2', '5', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:27:45', NULL),
(364, 76, '198009', 'LIB-41-009', 'available', 'D', '3', '2', '6', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:27:45', NULL),
(365, 76, '198010', 'LIB-41-010', 'available', 'D', '3', '2', '7', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:27:45', NULL),
(366, 76, '198011', 'LIB-41-011', 'available', 'D', '3', '2', '8', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:27:45', NULL),
(367, 76, '198012', 'LIB-41-012', 'available', 'D', '3', '2', '9', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:27:45', NULL),
(368, 76, '198013', 'LIB-41-013', 'available', 'D', '3', '2', '10', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:27:45', NULL),
(369, 77, '198001', 'LIB-41-001', 'reserved', 'D', '1', '3', '2', NULL, 0.00, 'good', NULL, 1, '2026-02-14 22:44:23', NULL),
(370, 77, '198002', 'LIB-41-002', 'borrowed', 'D', '1', '3', '3', NULL, 0.00, 'good', NULL, 1, '2026-02-14 22:44:23', NULL),
(371, 77, '198003', 'LIB-41-003', 'borrowed', 'D', '1', '3', '4', NULL, 0.00, 'good', NULL, 1, '2026-02-14 22:44:23', '2026-02-14 23:06:59'),
(372, 77, '198004', 'LIB-41-004', 'available', 'D', '3', '2', '1', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:44:23', NULL),
(373, 77, '198005', 'LIB-41-005', 'available', 'D', '3', '2', '2', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:44:23', NULL),
(374, 77, '198006', 'LIB-41-006', 'available', 'D', '3', '2', '3', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:44:23', NULL),
(375, 77, '198007', 'LIB-41-007', 'available', 'D', '3', '2', '4', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:44:23', NULL),
(376, 77, '198008', 'LIB-41-008', 'available', 'D', '3', '2', '5', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:44:23', NULL),
(377, 77, '198009', 'LIB-41-009', 'available', 'D', '3', '2', '6', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:44:23', NULL),
(378, 77, '198010', 'LIB-41-010', 'available', 'D', '3', '2', '7', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:44:23', NULL),
(379, 77, '198011', 'LIB-41-011', 'available', 'D', '3', '2', '8', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:44:23', NULL),
(380, 77, '198012', 'LIB-41-012', 'available', 'D', '3', '2', '9', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:44:23', NULL),
(381, 77, '198013', 'LIB-41-013', 'available', 'D', '3', '2', '10', NULL, NULL, 'good', NULL, 1, '2026-02-14 22:44:23', NULL),
(382, 53, '000053-7', 'BC2026000053007', 'available', 'B', '2', '1', '1', '2026-02-15', NULL, 'good', 'Imported from request ID: REQ-6990F270393B9', 1, '2026-02-14 22:55:11', '2026-02-14 23:01:08'),
(383, 78, '198001', 'LIB-41-001', 'reserved', 'D', '1', '3', '2', NULL, 0.00, 'good', NULL, 1, '2026-02-14 23:46:54', NULL),
(384, 78, '198002', 'LIB-41-002', 'borrowed', 'D', '1', '3', '3', NULL, 0.00, 'good', NULL, 1, '2026-02-14 23:46:54', NULL),
(385, 78, '198003', 'LIB-41-003', 'borrowed', 'D', '1', '3', '4', NULL, 0.00, 'good', NULL, 1, '2026-02-14 23:46:54', NULL),
(386, 78, '198004', 'LIB-41-004', 'available', 'D', '3', '2', '1', NULL, NULL, 'good', NULL, 1, '2026-02-14 23:46:54', NULL),
(387, 78, '198005', 'LIB-41-005', 'available', 'D', '3', '2', '2', NULL, NULL, 'good', NULL, 1, '2026-02-14 23:46:54', NULL),
(388, 78, '198006', 'LIB-41-006', 'available', 'D', '3', '2', '3', NULL, NULL, 'good', NULL, 1, '2026-02-14 23:46:54', NULL),
(389, 78, '198007', 'LIB-41-007', 'available', 'D', '3', '2', '4', NULL, NULL, 'good', NULL, 1, '2026-02-14 23:46:54', NULL),
(390, 78, '198008', 'LIB-41-008', 'available', 'D', '3', '2', '5', NULL, NULL, 'good', NULL, 1, '2026-02-14 23:46:54', NULL),
(391, 78, '198009', 'LIB-41-009', 'available', 'D', '3', '2', '6', NULL, NULL, 'good', NULL, 1, '2026-02-14 23:46:54', NULL),
(392, 78, '198010', 'LIB-41-010', 'available', 'D', '3', '2', '7', NULL, NULL, 'good', NULL, 1, '2026-02-14 23:46:54', NULL),
(393, 78, '198011', 'LIB-41-011', 'available', 'D', '3', '2', '8', NULL, NULL, 'good', NULL, 1, '2026-02-14 23:46:54', NULL),
(394, 78, '198012', 'LIB-41-012', 'available', 'D', '3', '2', '9', NULL, NULL, 'good', NULL, 1, '2026-02-14 23:46:54', NULL),
(395, 78, '198013', 'LIB-41-013', 'available', 'D', '3', '2', '10', NULL, NULL, 'good', NULL, 1, '2026-02-14 23:46:54', NULL),
(396, 79, 'DES001', 'LIB-48-001', 'available', 'A', '1', '2', '3', NULL, NULL, 'good', NULL, 1, '2026-02-15 00:24:55', NULL),
(397, 80, '198001', 'LIB-41-001', 'reserved', 'D', '1', '3', '2', NULL, 0.00, 'good', NULL, 1, '2026-02-15 01:06:57', NULL),
(398, 80, '198002', 'LIB-41-002', 'borrowed', 'D', '1', '3', '3', NULL, 0.00, 'good', NULL, 1, '2026-02-15 01:06:57', NULL),
(399, 80, '198003', 'LIB-41-003', 'borrowed', 'D', '1', '3', '4', NULL, 0.00, 'good', NULL, 1, '2026-02-15 01:06:57', NULL),
(400, 80, '198004', 'LIB-41-004', 'available', 'D', '3', '2', '1', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:06:57', NULL),
(401, 80, '198005', 'LIB-41-005', 'available', 'D', '3', '2', '2', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:06:57', NULL),
(402, 80, '198006', 'LIB-41-006', 'available', 'D', '3', '2', '3', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:06:57', NULL),
(403, 80, '198007', 'LIB-41-007', 'available', 'D', '3', '2', '4', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:06:57', NULL),
(404, 80, '198008', 'LIB-41-008', 'available', 'D', '3', '2', '5', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:06:57', NULL),
(405, 80, '198009', 'LIB-41-009', 'available', 'D', '3', '2', '6', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:06:57', NULL),
(406, 80, '198010', 'LIB-41-010', 'available', 'D', '3', '2', '7', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:06:57', NULL),
(407, 80, '198011', 'LIB-41-011', 'available', 'D', '3', '2', '8', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:06:57', NULL),
(408, 80, '198012', 'LIB-41-012', 'available', 'D', '3', '2', '9', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:06:57', NULL),
(409, 80, '198013', 'LIB-41-013', 'available', 'D', '3', '2', '10', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:06:57', NULL),
(410, 81, 'DESIGN001', 'LIB-DESIGN-001', 'available', 'F', '1', '1', '1', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:11:15', NULL),
(411, 81, 'DESIGN002', 'LIB-DESIGN-002', 'available', 'F', '1', '1', '2', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:11:15', NULL),
(412, 81, 'DESIGN003', 'LIB-DESIGN-003', 'available', 'F', '1', '1', '3', NULL, NULL, 'fair', NULL, 1, '2026-02-15 01:11:15', NULL),
(413, 82, '198001', 'LIB-41-001', 'reserved', 'D', '1', '3', '2', NULL, 0.00, 'good', NULL, 1, '2026-02-15 01:24:11', NULL),
(414, 82, '198002', 'LIB-41-002', 'borrowed', 'D', '1', '3', '3', NULL, 0.00, 'good', NULL, 1, '2026-02-15 01:24:11', NULL),
(415, 82, '198003', 'LIB-41-003', 'borrowed', 'D', '1', '3', '4', NULL, 0.00, 'good', NULL, 1, '2026-02-15 01:24:11', NULL),
(416, 82, '198004', 'LIB-41-004', 'available', 'D', '3', '2', '1', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:24:11', NULL),
(417, 82, '198005', 'LIB-41-005', 'available', 'D', '3', '2', '2', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:24:11', NULL),
(418, 82, '198006', 'LIB-41-006', 'available', 'D', '3', '2', '3', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:24:11', NULL),
(419, 82, '198007', 'LIB-41-007', 'available', 'D', '3', '2', '4', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:24:11', NULL),
(420, 82, '198008', 'LIB-41-008', 'available', 'D', '3', '2', '5', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:24:11', NULL),
(421, 82, '198009', 'LIB-41-009', 'available', 'D', '3', '2', '6', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:24:11', NULL),
(422, 82, '198010', 'LIB-41-010', 'available', 'D', '3', '2', '7', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:24:11', NULL),
(423, 82, '198011', 'LIB-41-011', 'available', 'D', '3', '2', '8', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:24:11', NULL),
(424, 82, '198012', 'LIB-41-012', 'available', 'D', '3', '2', '9', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:24:11', NULL),
(425, 82, '198013', 'LIB-41-013', 'available', 'D', '3', '2', '10', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:24:11', NULL),
(426, 83, '198001', 'LIB-41-001', 'reserved', 'D', '1', '3', '2', NULL, 0.00, 'good', NULL, 1, '2026-02-15 01:37:50', NULL),
(427, 83, '198002', 'LIB-41-002', 'borrowed', 'D', '1', '3', '3', NULL, 0.00, 'good', NULL, 1, '2026-02-15 01:37:50', NULL),
(428, 83, '198003', 'LIB-41-003', 'borrowed', 'D', '1', '3', '4', NULL, 0.00, 'good', NULL, 1, '2026-02-15 01:37:50', NULL),
(429, 83, '198004', 'LIB-41-004', 'available', 'D', '3', '2', '1', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:37:50', NULL),
(430, 83, '198005', 'LIB-41-005', 'available', 'D', '3', '2', '2', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:37:50', NULL),
(431, 83, '198006', 'LIB-41-006', 'available', 'D', '3', '2', '3', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:37:50', NULL),
(432, 83, '198007', 'LIB-41-007', 'available', 'D', '3', '2', '4', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:37:50', NULL),
(433, 83, '198008', 'LIB-41-008', 'available', 'D', '3', '2', '5', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:37:50', NULL),
(434, 83, '198009', 'LIB-41-009', 'available', 'D', '3', '2', '6', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:37:50', NULL),
(435, 83, '198010', 'LIB-41-010', 'available', 'D', '3', '2', '7', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:37:50', NULL),
(436, 83, '198011', 'LIB-41-011', 'available', 'D', '3', '2', '8', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:37:50', NULL),
(437, 83, '198012', 'LIB-41-012', 'available', 'D', '3', '2', '9', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:37:50', NULL),
(438, 83, '198013', 'LIB-41-013', 'available', 'D', '3', '2', '10', NULL, NULL, 'good', NULL, 1, '2026-02-15 01:37:50', NULL),
(439, 84, '198001', 'LIB-41-001', 'reserved', 'D', '1', '3', '2', NULL, 0.00, 'good', NULL, 1, '2026-02-15 04:32:20', NULL),
(440, 84, '198002', 'LIB-41-002', 'borrowed', 'D', '1', '3', '3', NULL, 0.00, 'good', NULL, 1, '2026-02-15 04:32:20', NULL),
(441, 84, '198003', 'LIB-41-003', 'borrowed', 'D', '1', '3', '4', NULL, 0.00, 'good', NULL, 1, '2026-02-15 04:32:20', NULL),
(442, 84, '198004', 'LIB-41-004', 'available', 'D', '3', '2', '1', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:32:20', NULL),
(443, 84, '198005', 'LIB-41-005', 'available', 'D', '3', '2', '2', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:32:20', NULL),
(444, 84, '198006', 'LIB-41-006', 'available', 'D', '3', '2', '3', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:32:20', NULL),
(445, 84, '198007', 'LIB-41-007', 'available', 'D', '3', '2', '4', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:32:20', NULL),
(446, 84, '198008', 'LIB-41-008', 'available', 'D', '3', '2', '5', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:32:20', NULL),
(447, 84, '198009', 'LIB-41-009', 'available', 'D', '3', '2', '6', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:32:20', NULL),
(448, 84, '198010', 'LIB-41-010', 'available', 'D', '3', '2', '7', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:32:20', NULL),
(449, 84, '198011', 'LIB-41-011', 'available', 'D', '3', '2', '8', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:32:20', NULL),
(450, 84, '198012', 'LIB-41-012', 'available', 'D', '3', '2', '9', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:32:20', NULL),
(451, 84, '198013', 'LIB-41-013', 'available', 'D', '3', '2', '10', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:32:20', NULL),
(452, 85, '198001', 'LIB-41-001', 'reserved', 'D', '1', '3', '2', NULL, 0.00, 'good', NULL, 1, '2026-02-15 04:36:37', NULL),
(453, 85, '198002', 'LIB-41-002', 'borrowed', 'D', '1', '3', '3', NULL, 0.00, 'good', NULL, 1, '2026-02-15 04:36:37', NULL),
(454, 85, '198003', 'LIB-41-003', 'borrowed', 'D', '1', '3', '4', NULL, 0.00, 'good', NULL, 1, '2026-02-15 04:36:37', NULL),
(455, 85, '198004', 'LIB-41-004', 'available', 'D', '3', '2', '1', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:36:37', NULL),
(456, 85, '198005', 'LIB-41-005', 'available', 'D', '3', '2', '2', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:36:37', NULL),
(457, 85, '198006', 'LIB-41-006', 'available', 'D', '3', '2', '3', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:36:37', NULL),
(458, 85, '198007', 'LIB-41-007', 'available', 'D', '3', '2', '4', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:36:37', NULL),
(459, 85, '198008', 'LIB-41-008', 'available', 'D', '3', '2', '5', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:36:37', NULL),
(460, 85, '198009', 'LIB-41-009', 'available', 'D', '3', '2', '6', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:36:37', NULL),
(461, 85, '198010', 'LIB-41-010', 'available', 'D', '3', '2', '7', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:36:37', NULL),
(462, 85, '198011', 'LIB-41-011', 'available', 'D', '3', '2', '8', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:36:37', NULL),
(463, 85, '198012', 'LIB-41-012', 'available', 'D', '3', '2', '9', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:36:37', NULL),
(464, 85, '198013', 'LIB-41-013', 'available', 'D', '3', '2', '10', NULL, NULL, 'good', NULL, 1, '2026-02-15 04:36:37', NULL),
(465, 54, '000054-6', 'BC2026000054006', 'available', NULL, '1', '1', '1', '2026-02-15', NULL, 'good', 'Imported from request ID: REQ-6991166E64EA5', 1, '2026-02-15 04:45:40', NULL);

--
-- Triggers `book_copies`
--
DELIMITER $$
CREATE TRIGGER `after_book_copy_delete` AFTER DELETE ON `book_copies` FOR EACH ROW BEGIN
    UPDATE books 
    SET total_copies_cache = total_copies_cache - 1,
        available_copies_cache = available_copies_cache - IF(OLD.status = 'available', 1, 0)
    WHERE id = OLD.book_id;
    
    -- Log the deletion
    INSERT INTO copy_transactions (book_copy_id, transaction_type, from_status, to_status, notes)
    VALUES (OLD.id, 'withdrawn', OLD.status, NULL, 'Copy removed from inventory');
END
$$
DELIMITER ;
DELIMITER $$
CREATE TRIGGER `after_book_copy_insert` AFTER INSERT ON `book_copies` FOR EACH ROW BEGIN
    UPDATE books 
    SET total_copies_cache = total_copies_cache + 1,
        available_copies_cache = available_copies_cache + IF(NEW.status = 'available', 1, 0)
    WHERE id = NEW.book_id;
    
    -- Log the transaction
    INSERT INTO copy_transactions (book_copy_id, transaction_type, from_status, to_status, notes)
    VALUES (NEW.id, 'acquired', NULL, NEW.status, 'New copy added to inventory');
END
$$
DELIMITER ;
DELIMITER $$
CREATE TRIGGER `after_book_copy_update` AFTER UPDATE ON `book_copies` FOR EACH ROW BEGIN
    -- Update book copy counts in books table
    UPDATE books 
    SET available_copies_cache = (
        SELECT COUNT(*) 
        FROM book_copies 
        WHERE book_id = NEW.book_id 
        AND status = 'available'
        AND is_active = 1
    )
    WHERE id = NEW.book_id;
    
    -- Log the status change transaction
    IF OLD.status != NEW.status THEN
        INSERT INTO copy_transactions (book_copy_id, transaction_type, from_status, to_status, notes)
        VALUES (NEW.id, 'status_change', OLD.status, NEW.status, 
                CONCAT('Copy status changed from ', OLD.status, ' to ', NEW.status));
    END IF;
    
    -- Log condition changes
    IF OLD.book_condition != NEW.book_condition THEN
        INSERT INTO copy_transactions (book_copy_id, transaction_type, from_status, to_status, notes)
        VALUES (NEW.id, 'condition_change', OLD.book_condition, NEW.book_condition, 
                CONCAT('Book condition changed from ', OLD.book_condition, ' to ', NEW.book_condition));
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `book_locations`
--

CREATE TABLE `book_locations` (
  `id` int(11) NOT NULL,
  `book_id` int(11) NOT NULL,
  `section` enum('A','B','C','D','E','F') NOT NULL,
  `shelf` varchar(2) NOT NULL CHECK (`shelf` regexp '^[1-5]$'),
  `row_number` varchar(2) NOT NULL CHECK (`row_number` regexp '^[1-6]$'),
  `slot` varchar(2) NOT NULL CHECK (`slot` regexp '^([1-9]|1[0-2])$'),
  `location_code` varchar(64) GENERATED ALWAYS AS (concat(`section`,'-S',`shelf`,'-R',`row_number`,'-P',`slot`)) STORED,
  `is_active` tinyint(1) DEFAULT 1,
  `last_verified_date` date DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `book_requests`
--

CREATE TABLE `book_requests` (
  `id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `author` varchar(255) NOT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `category` varchar(128) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `publisher` varchar(128) DEFAULT NULL,
  `year_published` int(11) DEFAULT NULL,
  `price` decimal(10,2) DEFAULT 0.00,
  `description` text DEFAULT NULL,
  `reason` text DEFAULT NULL,
  `requested_by` int(11) DEFAULT NULL,
  `requested_by_type` enum('patron','staff') NOT NULL DEFAULT 'patron',
  `requested_by_name` varchar(128) DEFAULT NULL,
  `requested_by_user` int(11) DEFAULT NULL COMMENT 'user_id for tracking',
  `status` enum('pending','approved','rejected','completed') NOT NULL DEFAULT 'pending',
  `approved_by` int(11) DEFAULT NULL COMMENT 'admin user_id',
  `approved_at` datetime DEFAULT NULL,
  `rejection_reason` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `book_id` int(11) DEFAULT NULL COMMENT 'if request becomes an actual book',
  `copies_added` int(11) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `book_requests`
--

INSERT INTO `book_requests` (`id`, `title`, `author`, `isbn`, `category`, `category_id`, `publisher`, `year_published`, `price`, `description`, `reason`, `requested_by`, `requested_by_type`, `requested_by_name`, `requested_by_user`, `status`, `approved_by`, `approved_at`, `rejection_reason`, `created_at`, `updated_at`, `book_id`, `copies_added`) VALUES
(1, 'asd', 'asd', 'asd', 'Engineering', 6, 'faye', 1999, 400.00, 'asd', 'asd', 1, 'staff', 'System Admin', 1, 'pending', NULL, NULL, NULL, '2026-02-15 01:37:32', NULL, NULL, 5),
(2, 'introduction to modern world', 'math', NULL, 'mathemathics', NULL, 'thejoe', 1999, 200.00, 'introduction to math', 'in demand , looking for some students', 1, 'staff', 'System Admin', 1, 'pending', NULL, NULL, NULL, '2026-02-15 04:38:01', NULL, NULL, 5);

-- --------------------------------------------------------

--
-- Table structure for table `borrow_logs`
--

CREATE TABLE `borrow_logs` (
  `id` int(11) NOT NULL,
  `book_id` int(11) NOT NULL,
  `book_copy_id` int(11) DEFAULT NULL,
  `borrow_location` varchar(64) DEFAULT NULL,
  `patron_id` int(11) NOT NULL,
  `borrowed_at` datetime NOT NULL,
  `due_date` datetime NOT NULL,
  `returned_at` datetime DEFAULT NULL,
  `actual_return_date` datetime DEFAULT NULL,
  `return_location` varchar(64) DEFAULT NULL,
  `status` enum('borrowed','returned','overdue') NOT NULL DEFAULT 'borrowed',
  `late_fee` decimal(10,2) NOT NULL DEFAULT 0.00,
  `penalty_fee` decimal(10,2) DEFAULT 0.00,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `damage_type` enum('none','paper_torn','general_damage','pages_missing','cover_damage','multiple') DEFAULT 'none',
  `damage_description` text DEFAULT NULL,
  `return_damage_type` varchar(50) DEFAULT NULL,
  `return_damage_description` text DEFAULT NULL,
  `return_condition` enum('new','good','fair','poor','damaged') DEFAULT NULL,
  `return_status` enum('available','damaged','lost','maintenance') DEFAULT 'available',
  `return_book_condition` enum('new','good','fair','poor','damaged') DEFAULT NULL,
  `damage_types` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT '[]' CHECK (json_valid(`damage_types`)),
  `fee_paid` tinyint(1) DEFAULT 0,
  `extension_attempts` int(11) DEFAULT 0,
  `last_extension_date` date DEFAULT NULL,
  `lost_status` enum('not_lost','presumed_lost','confirmed_lost') DEFAULT 'not_lost',
  `lost_date` date DEFAULT NULL,
  `lost_fee` decimal(10,2) DEFAULT 0.00
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `borrow_logs`
--

INSERT INTO `borrow_logs` (`id`, `book_id`, `book_copy_id`, `borrow_location`, `patron_id`, `borrowed_at`, `due_date`, `returned_at`, `actual_return_date`, `return_location`, `status`, `late_fee`, `penalty_fee`, `notes`, `created_at`, `updated_at`, `damage_type`, `damage_description`, `return_damage_type`, `return_damage_description`, `return_condition`, `return_status`, `return_book_condition`, `damage_types`, `fee_paid`, `extension_attempts`, `last_extension_date`, `lost_status`, `lost_date`, `lost_fee`) VALUES
(116, 77, 371, NULL, 13, '2026-02-15 00:00:00', '2026-02-27 00:00:00', NULL, NULL, NULL, 'borrowed', 0.00, 0.00, 'Reservation ID 165', '2026-02-14 23:06:59', '2026-02-14 23:08:05', 'none', NULL, NULL, NULL, NULL, 'available', NULL, '[]', 0, 2, '2026-02-15', 'not_lost', NULL, 0.00);

--
-- Triggers `borrow_logs`
--
DELIMITER $$
CREATE TRIGGER `before_borrow_log_insert` BEFORE INSERT ON `borrow_logs` FOR EACH ROW BEGIN
    DECLARE duplicate_count INT;
    
    -- Check ONLY for duplicate active borrow for the SAME PHYSICAL COPY
    -- This prevents the SAME PHYSICAL COPY from being borrowed twice
    IF NEW.book_copy_id IS NOT NULL THEN
        SELECT COUNT(*) INTO duplicate_count 
        FROM borrow_logs 
        WHERE book_copy_id = NEW.book_copy_id 
          AND status IN ('borrowed', 'overdue');
        
        IF duplicate_count > 0 THEN
            SIGNAL SQLSTATE '45000' 
            SET MESSAGE_TEXT = 'This specific book copy is already borrowed';
        END IF;
    END IF;
    
    -- IMPORTANT: We DO NOT check for duplicate book_id
    -- This allows a patron to borrow MULTIPLE DIFFERENT COPIES of the same book
END
$$
DELIMITER ;
DELIMITER $$
CREATE TRIGGER `check_lost_books` BEFORE UPDATE ON `borrow_logs` FOR EACH ROW BEGIN
    DECLARE lost_threshold INT;
    DECLARE book_price DECIMAL(10,2);
    
    -- Get lost book threshold from settings (default 60 days)
    SELECT COALESCE(CAST(`value` AS UNSIGNED), 60) INTO lost_threshold 
    FROM `settings` 
    WHERE `key` = 'lost_book_threshold_days' 
    LIMIT 1;
    
    -- Get book price
    SELECT COALESCE(`price`, 0) INTO book_price 
    FROM `books` 
    WHERE `id` = NEW.book_id 
    LIMIT 1;
    
    -- Check if book should be marked as lost
    IF NEW.status = 'borrowed' OR NEW.status = 'overdue' THEN
        -- If book is overdue for more than threshold days, mark as presumed lost
        IF DATEDIFF(CURDATE(), NEW.due_date) > lost_threshold THEN
            SET NEW.lost_status = 'presumed_lost';
            SET NEW.lost_date = CURDATE();
            SET NEW.lost_fee = book_price * 1.5; -- 150% of book price as lost fee
            
            -- Also update the book copy status
            UPDATE `book_copies` 
            SET `status` = 'lost', 
                `book_condition` = 'lost',
                `updated_at` = NOW()
            WHERE `id` = NEW.book_copy_id;
        END IF;
    END IF;
    
    -- If book is returned, reset lost status
    IF NEW.status = 'returned' AND NEW.returned_at IS NOT NULL THEN
        SET NEW.lost_status = 'not_lost';
        SET NEW.lost_date = NULL;
        SET NEW.lost_fee = 0.00;
    END IF;
END
$$
DELIMITER ;
DELIMITER $$
CREATE TRIGGER `trg_prevent_duplicate_copy_borrow` BEFORE INSERT ON `borrow_logs` FOR EACH ROW BEGIN
    DECLARE copy_already_borrowed INT DEFAULT 0;
    
    -- Only check if book_copy_id is provided
    IF NEW.book_copy_id IS NOT NULL THEN
        -- Check if this specific book copy is already borrowed (by anyone)
        SELECT COUNT(*) INTO copy_already_borrowed
        FROM borrow_logs
        WHERE book_copy_id = NEW.book_copy_id
          AND status IN ('borrowed', 'overdue');
        
        IF copy_already_borrowed > 0 THEN
            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'This specific book copy is already borrowed';
        END IF;
    END IF;
END
$$
DELIMITER ;
DELIMITER $$
CREATE TRIGGER `update_overdue_status` BEFORE UPDATE ON `borrow_logs` FOR EACH ROW BEGIN
    -- Automatically set status to overdue if due date has passed
    IF NEW.status = 'borrowed' AND NEW.due_date < NOW() THEN
        SET NEW.status = 'overdue';
    END IF;
    
    -- Calculate automatic overdue fee
    IF NEW.returned_at IS NOT NULL AND NEW.due_date < NEW.returned_at THEN
        SET NEW.late_fee = DATEDIFF(NEW.returned_at, NEW.due_date) * 30;
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `categories`
--

CREATE TABLE `categories` (
  `id` int(11) NOT NULL,
  `name` varchar(128) NOT NULL,
  `description` text DEFAULT NULL,
  `section_code` varchar(16) NOT NULL,
  `default_section` char(1) NOT NULL DEFAULT 'A',
  `shelf_recommendation` tinyint(4) DEFAULT 1,
  `row_recommendation` tinyint(4) DEFAULT 1,
  `slot_recommendation` tinyint(4) DEFAULT 1,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `categories`
--

INSERT INTO `categories` (`id`, `name`, `description`, `section_code`, `default_section`, `shelf_recommendation`, `row_recommendation`, `slot_recommendation`, `is_active`, `created_at`, `updated_at`) VALUES
(1, 'Information Technology', 'Computer science, programming, databases', 'A', 'A', 1, 1, 1, 1, '2025-12-30 16:32:43', '2026-02-11 14:55:21'),
(2, 'Psychology', 'Psychology and behavioral sciences', 'B', 'B', 1, 1, 1, 1, '2025-12-30 16:32:43', '2025-12-31 02:54:07'),
(3, 'Science', 'Physics, chemistry, biology', 'C', 'C', 1, 1, 1, 1, '2025-12-30 16:32:43', '2025-12-31 02:54:07'),
(4, 'Arts', 'Fine arts, music, literature', 'D', 'D', 1, 1, 1, 1, '2025-12-30 16:32:43', '2025-12-31 02:54:07'),
(5, 'Business', 'Management, finance, economics', 'E', 'E', 1, 1, 1, 1, '2025-12-30 16:32:43', '2025-12-31 02:54:07'),
(6, 'Engineering', 'Mechanical, electrical, civil engineering', 'F', 'F', 1, 1, 1, 1, '2025-12-30 16:32:43', '2025-12-31 02:54:07');

--
-- Triggers `categories`
--
DELIMITER $$
CREATE TRIGGER `after_category_update` AFTER UPDATE ON `categories` FOR EACH ROW BEGIN
    -- Update AI recommendations when category defaults change
    IF OLD.default_section != NEW.default_section OR 
       OLD.shelf_recommendation != NEW.shelf_recommendation OR
       OLD.row_recommendation != NEW.row_recommendation OR
       OLD.slot_recommendation != NEW.slot_recommendation THEN
       
        -- Update pending AI recommendations
        UPDATE ai_placement_history aph
        JOIN books b ON aph.book_id = b.id
        SET aph.recommended_section = NEW.default_section,
            aph.recommended_shelf = NEW.shelf_recommendation,
            aph.recommended_row = NEW.row_recommendation,
            aph.recommended_slot = NEW.slot_recommendation,
            aph.confidence_score = aph.confidence_score * 0.95  -- Slight penalty for change
        WHERE b.category_id = NEW.id 
          AND aph.actual_section IS NULL;  -- Only update pending placements
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `clearances`
--

CREATE TABLE `clearances` (
  `id` int(11) NOT NULL,
  `patron_id` int(11) NOT NULL,
  `clearance_date` date NOT NULL,
  `status` enum('pending','cleared','blocked') NOT NULL DEFAULT 'pending',
  `notes` text DEFAULT NULL,
  `certificate_path` varchar(255) DEFAULT NULL,
  `certificate_generated_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `clearances`
--

INSERT INTO `clearances` (`id`, `patron_id`, `clearance_date`, `status`, `notes`, `certificate_path`, `certificate_generated_at`, `created_at`, `updated_at`) VALUES
(3, 11, '2026-02-01', 'cleared', 'Student requested library clearance | Approved on 2026-02-01 13:52:27: iky', 'clearance_certificates/clearance_certificate_123123123_20260201_135227.pdf', '2026-02-01 20:52:27', '2026-02-01 12:52:22', '2026-02-01 12:52:27'),
(4, 15, '2026-02-15', 'cleared', 'Student requested library clearance | Approved on 2026-02-14 19:55:46: ', 'clearance_certificates/clearance_certificate_22016133_20260214_195546.pdf', '2026-02-15 03:55:46', '2026-02-14 19:54:56', '2026-02-14 19:55:46');

-- --------------------------------------------------------

--
-- Table structure for table `copy_transactions`
--

CREATE TABLE `copy_transactions` (
  `id` int(11) NOT NULL,
  `book_copy_id` int(11) NOT NULL,
  `transaction_type` enum('acquired','borrowed','returned','reserved','cancelled','lost','damaged','repaired','relocated','withdrawn') NOT NULL,
  `patron_id` int(11) DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL,
  `from_status` varchar(32) DEFAULT NULL,
  `to_status` varchar(32) DEFAULT NULL,
  `from_location` varchar(255) DEFAULT NULL,
  `to_location` varchar(255) DEFAULT NULL,
  `damage_assessment` text DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `copy_transactions`
--

INSERT INTO `copy_transactions` (`id`, `book_copy_id`, `transaction_type`, `patron_id`, `user_id`, `from_status`, `to_status`, `from_location`, `to_location`, `damage_assessment`, `notes`, `created_at`) VALUES
(1, 247, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 15:39:21'),
(2, 248, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 15:39:21'),
(3, 249, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 15:39:21'),
(4, 250, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 15:39:21'),
(5, 251, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 15:39:21'),
(6, 252, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 15:43:25'),
(7, 253, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 15:43:25'),
(8, 254, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 15:43:25'),
(9, 255, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 15:43:25'),
(10, 256, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 15:43:25'),
(11, 257, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 15:43:25'),
(12, 255, '', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Copy status changed from available to reserved', '2026-02-14 17:02:12'),
(13, 255, 'reserved', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Reserved by patron #13 (Reservation ID: 159)', '2026-02-14 17:02:12'),
(14, 255, '', NULL, NULL, 'reserved', 'available', NULL, NULL, NULL, 'Copy status changed from reserved to available', '2026-02-14 17:03:25'),
(15, 255, 'cancelled', NULL, NULL, 'reserved', 'available', NULL, NULL, NULL, 'Reservation cancelled (ID: 159)', '2026-02-14 17:03:25'),
(16, 253, '', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Copy status changed from available to reserved', '2026-02-14 17:07:09'),
(17, 253, 'reserved', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Reserved by patron #13 (Reservation ID: 160)', '2026-02-14 17:07:09'),
(18, 258, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:35:37'),
(19, 258, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added: ', '2026-02-14 17:35:37'),
(20, 259, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:35:37'),
(21, 259, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added: ', '2026-02-14 17:35:37'),
(22, 260, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:35:37'),
(23, 260, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added: ', '2026-02-14 17:35:37'),
(24, 261, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:35:37'),
(25, 261, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added: ', '2026-02-14 17:35:37'),
(26, 262, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:35:37'),
(27, 262, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added: ', '2026-02-14 17:35:37'),
(28, 263, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:35:37'),
(29, 263, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added: ', '2026-02-14 17:35:37'),
(30, 264, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:35:37'),
(31, 264, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added: ', '2026-02-14 17:35:37'),
(32, 265, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:35:37'),
(33, 265, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added: ', '2026-02-14 17:35:37'),
(34, 266, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:35:37'),
(35, 266, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added: ', '2026-02-14 17:35:37'),
(36, 267, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:35:37'),
(37, 267, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added: ', '2026-02-14 17:35:37'),
(38, 268, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:40:08'),
(39, 269, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:40:08'),
(40, 270, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:40:08'),
(41, 271, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:40:08'),
(42, 272, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 17:40:08'),
(52, 282, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:35'),
(53, 283, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:35'),
(54, 284, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:35'),
(55, 285, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:35'),
(56, 286, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:35'),
(57, 287, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:35'),
(58, 288, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:35'),
(59, 289, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:35'),
(60, 290, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:35'),
(61, 291, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:35'),
(62, 292, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:35'),
(63, 293, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:35'),
(64, 294, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:35'),
(65, 295, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:57'),
(66, 296, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:57'),
(67, 297, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:57'),
(68, 298, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:57'),
(69, 299, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:57'),
(70, 300, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:24:57'),
(71, 301, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:25:35'),
(72, 302, 'acquired', NULL, NULL, NULL, 'reserved', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:25:35'),
(73, 303, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:25:35'),
(74, 304, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:25:35'),
(75, 305, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:25:35'),
(76, 306, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:25:35'),
(77, 307, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:26:13'),
(78, 308, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:26:13'),
(79, 309, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:26:13'),
(80, 310, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:26:13'),
(81, 311, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:26:13'),
(82, 312, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:26:13'),
(83, 313, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:26:13'),
(84, 314, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:26:13'),
(85, 315, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:26:13'),
(86, 316, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:26:13'),
(87, 317, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:26:13'),
(88, 318, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:26:13'),
(89, 319, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 18:26:13'),
(90, 307, '', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Copy status changed from available to reserved', '2026-02-14 18:44:51'),
(91, 307, 'reserved', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Reserved by patron #13 (Reservation ID: 161)', '2026-02-14 18:44:51'),
(92, 307, '', NULL, NULL, 'reserved', 'borrowed', NULL, NULL, NULL, 'Copy status changed from reserved to borrowed', '2026-02-14 18:45:45'),
(93, 307, '', NULL, NULL, 'Due: 2026-02-22', 'Extended to: 2026-02-26', NULL, NULL, NULL, 'Extension approved. Days: 4. Fee: 40.00', '2026-02-14 18:48:21'),
(94, 307, '', NULL, NULL, 'borrowed', 'available', NULL, NULL, NULL, 'Copy status changed from borrowed to available', '2026-02-14 18:51:10'),
(95, 307, 'returned', NULL, NULL, 'borrowed', 'available', NULL, NULL, NULL, 'Book returned - Copy #307 marked as available', '2026-02-14 18:51:10'),
(96, 307, '', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Copy status changed from available to reserved', '2026-02-14 18:52:17'),
(97, 307, 'reserved', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Reserved by patron #13 (Reservation ID: 162)', '2026-02-14 18:52:17'),
(98, 195, '', NULL, NULL, 'borrowed', 'available', NULL, NULL, NULL, 'Copy status changed from borrowed to available', '2026-02-14 18:53:05'),
(99, 305, '', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Copy status changed from available to reserved', '2026-02-14 18:57:14'),
(100, 305, 'reserved', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Reserved by patron #13 (Reservation ID: 163)', '2026-02-14 18:57:14'),
(101, 305, '', NULL, NULL, 'reserved', 'borrowed', NULL, NULL, NULL, 'Copy status changed from reserved to borrowed', '2026-02-14 18:59:21'),
(102, 305, '', NULL, NULL, 'borrowed', 'available', NULL, NULL, NULL, 'Copy status changed from borrowed to available', '2026-02-14 19:24:29'),
(103, 308, '', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Copy status changed from available to reserved', '2026-02-14 19:40:59'),
(104, 308, 'reserved', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Reserved by patron #15 (Reservation ID: 164)', '2026-02-14 19:40:59'),
(105, 308, '', NULL, NULL, 'reserved', 'borrowed', NULL, NULL, NULL, 'Copy status changed from reserved to borrowed', '2026-02-14 19:41:57'),
(106, 320, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 21:13:07'),
(107, 321, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 21:17:35'),
(108, 322, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 21:17:35'),
(109, 323, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 21:43:16'),
(110, 324, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 21:43:16'),
(111, 325, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:12:08'),
(112, 326, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:12:08'),
(113, 327, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:12:08'),
(114, 328, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:12:08'),
(115, 329, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:12:08'),
(116, 330, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:12:08'),
(117, 331, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:12:08'),
(118, 332, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:12:08'),
(119, 333, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:13:13'),
(120, 334, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:13:13'),
(121, 335, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:13:13'),
(122, 336, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:13:13'),
(123, 337, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:13:13'),
(124, 338, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:13:13'),
(125, 339, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:13:13'),
(126, 340, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:13:13'),
(127, 341, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:13:13'),
(128, 342, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:13:13'),
(129, 343, 'acquired', NULL, NULL, NULL, 'reserved', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:23:12'),
(130, 344, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:23:12'),
(131, 345, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:23:12'),
(132, 346, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:23:12'),
(133, 347, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:23:12'),
(134, 348, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:23:12'),
(135, 349, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:23:12'),
(136, 350, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:23:12'),
(137, 351, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:23:12'),
(138, 352, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:23:12'),
(139, 353, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:23:12'),
(140, 354, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:23:12'),
(141, 355, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:23:12'),
(142, 356, 'acquired', NULL, NULL, NULL, 'reserved', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:27:45'),
(143, 357, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:27:45'),
(144, 358, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:27:45'),
(145, 359, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:27:45'),
(146, 360, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:27:45'),
(147, 361, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:27:45'),
(148, 362, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:27:45'),
(149, 363, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:27:45'),
(150, 364, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:27:45'),
(151, 365, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:27:45'),
(152, 366, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:27:45'),
(153, 367, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:27:45'),
(154, 368, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:27:45'),
(155, 369, 'acquired', NULL, NULL, NULL, 'reserved', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:44:23'),
(156, 370, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:44:23'),
(157, 371, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:44:23'),
(158, 372, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:44:23'),
(159, 373, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:44:23'),
(160, 374, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:44:23'),
(161, 375, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:44:23'),
(162, 376, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:44:23'),
(163, 377, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:44:23'),
(164, 378, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:44:23'),
(165, 379, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:44:23'),
(166, 380, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:44:23'),
(167, 381, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:44:23'),
(168, 382, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 22:55:11'),
(169, 371, '', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Copy status changed from available to reserved', '2026-02-14 23:04:26'),
(170, 371, 'reserved', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Reserved by patron #13 (Reservation ID: 165)', '2026-02-14 23:04:26'),
(171, 371, '', NULL, NULL, 'reserved', 'borrowed', NULL, NULL, NULL, 'Copy status changed from reserved to borrowed', '2026-02-14 23:06:59'),
(172, 371, '', NULL, NULL, 'Due: 2026-02-22', 'Extended to: 2026-02-27', NULL, NULL, NULL, 'Extension approved. Days: 5. Fee: 50.00', '2026-02-14 23:08:05'),
(173, 383, 'acquired', NULL, NULL, NULL, 'reserved', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 23:46:54'),
(174, 384, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 23:46:54'),
(175, 385, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 23:46:54'),
(176, 386, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 23:46:54'),
(177, 387, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 23:46:54'),
(178, 388, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 23:46:54'),
(179, 389, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 23:46:54'),
(180, 390, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 23:46:54'),
(181, 391, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 23:46:54'),
(182, 392, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 23:46:54'),
(183, 393, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 23:46:54'),
(184, 394, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 23:46:54'),
(185, 395, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-14 23:46:54'),
(186, 333, '', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Copy status changed from available to reserved', '2026-02-14 23:47:31'),
(187, 333, 'reserved', NULL, NULL, 'available', 'reserved', NULL, NULL, NULL, 'Reserved by patron #13 (Reservation ID: 166)', '2026-02-14 23:47:31'),
(188, 396, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 00:24:55'),
(189, 397, 'acquired', NULL, NULL, NULL, 'reserved', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:06:57'),
(190, 398, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:06:57'),
(191, 399, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:06:57'),
(192, 400, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:06:57'),
(193, 401, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:06:57'),
(194, 402, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:06:57'),
(195, 403, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:06:57'),
(196, 404, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:06:57'),
(197, 405, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:06:57'),
(198, 406, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:06:57'),
(199, 407, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:06:57'),
(200, 408, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:06:57'),
(201, 409, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:06:57'),
(202, 410, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:11:15'),
(203, 411, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:11:15'),
(204, 412, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:11:15'),
(205, 413, 'acquired', NULL, NULL, NULL, 'reserved', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:24:11'),
(206, 414, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:24:11'),
(207, 415, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:24:11'),
(208, 416, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:24:11'),
(209, 417, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:24:11'),
(210, 418, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:24:11'),
(211, 419, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:24:11'),
(212, 420, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:24:11'),
(213, 421, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:24:11'),
(214, 422, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:24:11'),
(215, 423, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:24:11'),
(216, 424, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:24:11'),
(217, 425, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:24:11'),
(218, 426, 'acquired', NULL, NULL, NULL, 'reserved', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:37:50'),
(219, 427, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:37:50'),
(220, 428, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:37:50'),
(221, 429, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:37:50'),
(222, 430, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:37:50'),
(223, 431, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:37:50'),
(224, 432, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:37:50'),
(225, 433, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:37:50'),
(226, 434, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:37:50'),
(227, 435, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:37:50'),
(228, 436, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:37:50'),
(229, 437, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:37:50'),
(230, 438, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 01:37:50'),
(231, 439, 'acquired', NULL, NULL, NULL, 'reserved', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:32:20'),
(232, 440, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:32:20'),
(233, 441, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:32:20'),
(234, 442, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:32:20'),
(235, 443, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:32:20'),
(236, 444, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:32:20'),
(237, 445, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:32:20'),
(238, 446, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:32:20'),
(239, 447, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:32:20'),
(240, 448, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:32:20'),
(241, 449, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:32:20'),
(242, 450, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:32:20'),
(243, 451, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:32:20'),
(244, 452, 'acquired', NULL, NULL, NULL, 'reserved', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:36:37'),
(245, 453, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:36:37'),
(246, 454, 'acquired', NULL, NULL, NULL, 'borrowed', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:36:37'),
(247, 455, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:36:37'),
(248, 456, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:36:37'),
(249, 457, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:36:37'),
(250, 458, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:36:37'),
(251, 459, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:36:37'),
(252, 460, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:36:37'),
(253, 461, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:36:37'),
(254, 462, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:36:37'),
(255, 463, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:36:37'),
(256, 464, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:36:37'),
(257, 465, 'acquired', NULL, NULL, NULL, 'available', NULL, NULL, NULL, 'New copy added to inventory', '2026-02-15 04:45:40');

-- --------------------------------------------------------

--
-- Table structure for table `damage_types`
--

CREATE TABLE `damage_types` (
  `id` int(11) NOT NULL,
  `name` varchar(64) NOT NULL,
  `description` text DEFAULT NULL,
  `fee_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `is_active` tinyint(1) DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `damage_types`
--

INSERT INTO `damage_types` (`id`, `name`, `description`, `fee_amount`, `is_active`) VALUES
(1, 'paper_torn', 'Pages are torn or ripped', 500.00, 1),
(2, 'general_damage', 'General book damage', 300.00, 1),
(3, 'pages_missing', 'Pages are missing from the book', 500.00, 1),
(4, 'cover_damage', 'Cover is damaged or torn', 300.00, 1),
(5, 'water_damage', 'Book has water damage', 1000.00, 1),
(6, 'stains', 'Book has stains or markings', 200.00, 1),
(7, 'binding_damage', 'Binding is loose or damaged', 400.00, 1),
(8, 'multiple', 'Multiple types of damage', 800.00, 1),
(9, 'broken', 'Item is broken and needs repair', 0.00, 1),
(10, 'cracked', 'Item has cracks', 0.00, 1),
(11, 'missing_parts', 'Parts are missing from the item', 0.00, 1),
(12, 'stained', 'Item has stains', 0.00, 1),
(13, 'electronic_failure', 'Electronic component failure', 0.00, 1),
(14, 'other', 'Other types of damage', 0.00, 1);

-- --------------------------------------------------------

--
-- Table structure for table `ebooks`
--

CREATE TABLE `ebooks` (
  `id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `author` varchar(255) NOT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `publisher` varchar(128) DEFAULT NULL,
  `year_published` int(11) DEFAULT NULL,
  `price` decimal(10,2) DEFAULT 0.00,
  `description` text DEFAULT NULL,
  `cover_image` varchar(255) DEFAULT NULL,
  `file_path` varchar(255) NOT NULL,
  `file_format` enum('pdf','epub','mobi','doc','txt') DEFAULT 'pdf',
  `file_size` int(11) DEFAULT NULL COMMENT 'in bytes',
  `access_type` enum('free','restricted') NOT NULL DEFAULT 'restricted',
  `access_duration_days` int(11) NOT NULL DEFAULT 7,
  `view_only` tinyint(1) DEFAULT 0,
  `allow_download` tinyint(1) DEFAULT 1,
  `download_count` int(11) DEFAULT 0,
  `view_count` int(11) DEFAULT 0,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `uploaded_by` int(11) DEFAULT NULL COMMENT 'user_id of uploader',
  `is_requested` tinyint(1) DEFAULT 0,
  `request_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `ebooks`
--

INSERT INTO `ebooks` (`id`, `title`, `author`, `isbn`, `category_id`, `publisher`, `year_published`, `price`, `description`, `cover_image`, `file_path`, `file_format`, `file_size`, `access_type`, `access_duration_days`, `view_only`, `allow_download`, `download_count`, `view_count`, `is_active`, `created_at`, `updated_at`, `uploaded_by`, `is_requested`, `request_id`) VALUES
(21, 'The Wealth of Networks', 'Yochai Benkler', '979-8848271577', 1, 'thegreatYochai', 2012, 5000.00, 'A Practical Introduction to Python Programming is a beginner-friendly textbook written by Brian Heinold to teach students how to program using the Python language. It was originally created as lecture notes for an introductory programming class and later expanded into a full textbook.\r\n\r\nThe book is designed to be part tutorial and part reference guide, helping readers quickly start writing programs while also serving as a resource they can return to later. It explains concepts using simple language, summary tables, and many short example programs.', '6990e54c787f0_wealth-of-networks-yochai-benkler.jpg', '6990e54c78978_WealthOfNetworks-obooko-comp0007.pdf', 'pdf', 2180774, 'restricted', 7, 1, 0, 0, 5, 1, '2026-01-30 16:07:48', '2026-02-14 21:12:44', 1, 0, NULL),
(25, 'The Mathematical Universe', 'Manjunath.R', '978-0321210258', 2, 'Addison-Wesley (Pearson Education)', 2004, 0.00, 'We become more aware of how little we know about how the cosmos functions as we learn more about it. The Universe is full of secrets, from the doorstep of our own Solar System to the far-off shores of the intergalactic ocean. With the help of a large number of telescopes and satellites, we have increased our understanding of the universe.', '6990ed49c9d4a_mathematical-universe-manjunath-r-obooko-ebook-6c1c0122a5456d3ec5a55a0002c5df5f.jpg', '6990ed49c9e73_the-mathematical-universe-obooko__1_.pdf', 'pdf', 3604868, 'free', 7, 0, 1, 0, 6, 1, '2026-01-30 16:13:14', '2026-02-14 22:06:42', 1, 0, NULL),
(27, 'Social Life and Economics', 'Sumeet Kumar', '978-1961584587', 5, 'OpenStax (Rice University)', 2024, 200.00, 'Introducing the concept of Nonprofit Economy, Social Life and Economics is about economics, education, ethics, values, culture and society.', '6990eae5cf1c7_social-economics-kumar.jpg', '6990eae5cf338_SocialLifeEconomics-obooko-soc0010.pdf', 'pdf', 1424041, 'restricted', 7, 0, 0, 0, 2, 1, '2026-01-30 17:06:38', '2026-02-14 21:36:37', 1, 0, NULL),
(28, 'An Introduction to the Corps of Marine Trained Messiahnists!', 'Mike Knowles', '8775544445', 3, 'science the great', 2019, 0.00, 'Messiahnism is not just for the computer generation. This religion is aimed squarely at atheists and agnostics.', '6990e9d631d93_messiahnists-knowles.jpg', '6990e9acde25b_CMTM-obooko-comp0005.pdf', 'pdf', 1945956, 'free', 7, 1, 0, 0, 7, 1, '2026-02-01 14:03:48', '2026-02-14 22:07:00', 1, 0, NULL),
(29, 'The Doomsday Plan', 'John Francis Kinsella', '8837718823', 5, 'Dumberman', 2020, 0.00, 'aConcerned by sombre visions of the future, Pat Kennedy had increasingly sought the experience and advice of his friend as to the future, not markets and economics, but the future of humanity.\r\n\r\n\"Near the gates and within the two cities, there will be two scourges the like of which was never seen. Famine within plague, people put out by steel, crying to the immortal God for relief.\" Nostradamus', '6990f2d692af7_doomsday-plan-john-francis-kinsella-c27bd4004abff6bf524c55f155b208d5.jpg', '6990f2d692c09_the-doomsday-plan-obooko.pdf', 'pdf', 1484653, 'free', 7, 0, 1, 0, 2, 1, '2026-02-08 15:40:25', '2026-02-14 22:10:30', 1, 0, NULL),
(30, 'On the Meaning of Sin', 'Christopher Stewart', '938724873432', 4, 'thegreatalog', 2007, 200.00, 'Proposes a different take on the mechanics of sin and rebirth in hell, coming from the perspective of an unorthodox trajectory in the worlds of arts, science, and Oriental philosophy.', '6990e7fe88b3e_download-meaning-of-sin-stewart.jpg', '6990e7fe88c91_MeaningofSin-obooko-mind0035.pdf', 'pdf', 2453444, 'restricted', 7, 1, 0, 0, 10, 1, '2026-02-08 16:05:17', '2026-02-14 23:55:54', 1, 0, NULL),
(31, 'Blockchain and Crypto Currency', 'Makoto Yano, Chris Dai, Kenichi Masuda, Yoshio Kishimoto', '9828317237', 1, 'makoto', 1999, 800.00, 'This open access book contributes to the creation of a cyber ecosystem supported by blockchain technology in which technology and people can coexist in harmony. Blockchains have shown that trusted records, or ledgers, of permanent data can be stored on the Internet in a decentralized manner. The decentralization of the recording process is expected to significantly economize the cost of transactions. Creating a ledger on data, a blockchain makes it possible to designate the owner of each piece of data, to trade data pieces, and to market them. This book examines the formation of markets for various types of data from the theory of market quality proposed and developed by M. Yano. Blockchains are expected to give data itself the status of a new production factor. Bringing ownership of data to the hands of data producers, blockchains can reduce the possibility of information leakage, enhance the sharing and use of IoT data, and prevent data monopoly and misuse. The industry will have a bright future as soon as better technology is developed and when a healthy infrastructure is created to support the blockchain market.', '6990f25c9622e_blockchain-and-crypto-currency-ebook-fb30e057f2460772d2d6916bce139331.jpg', '6990f25c963e1_blockchain-and-crypto-currency-obooko.pdf', 'pdf', 2094843, 'restricted', 7, 0, 1, 1, 1, 1, '2026-02-12 17:37:36', '2026-02-15 00:19:47', 1, 0, NULL),
(32, 'The Open Revolution: Rewriting the rules of the information age', 'Rufus Pollock', '9892138912', 1, 'everyonelovesyou', 1991, 200.00, 'Today, information is everywhere. From your DNA to the latest blockbusters, from lifesaving drugs to the app on your phone, from big data to algorithms. Our entire global economy is built on it ...', '6990e7193d477_open-revolution-pollock.jpg', '6990e7193d5b9_the-open-revolution-obooko.pdf', 'pdf', 567126, 'restricted', 7, 1, 0, 0, 0, 1, '2026-02-14 15:46:51', '2026-02-14 21:20:25', NULL, 0, NULL),
(33, 'System Engineering & Design Architecture', 'Sander R.B.E. Beals', '9879786876', 6, 'adam', 2002, 700.00, 'A further expansion of the trilogy published earlier, in which Everything is seen as a System. It clearly shows that some mechanisms are seen on various levels in our everyday world, making the Grand Overall Design a thing of extreme Beauty...', '6990ec312b201_system-engineering-beals.jpg', 'uploads/ebooks/imported/Silent_Light_6990eadc6f873.pdf', 'pdf', 251, 'restricted', 7, 0, 0, 0, 0, 1, '2026-02-14 21:36:28', '2026-02-14 21:42:09', NULL, 0, NULL),
(34, 'Three Wishes', 'Bradley Pearce', '98769864434', NULL, 'adam the great', 1998, 600.00, 'A Jinn grants three wishes to The Ravens sound engineer and manager, Terry. But they that go awry, as all wishes do. A free download from Obooko.\r\n\r\nThe Ravens, a rock band on the verge of discovery, have a performance that ends in a complete train wreck. Crushing the hopes and dreams of their sound engineer and manager, Terry. A Jinn grants him three wishes that go awry, as all wishes do. And he finds himself stubbornly reliving the past four weeks over, and over, and over again. Julie busks in the Waterloo Underground with vague memories of a strange recurring dream. It’s a love story, but it’s complicated. Card players trapped in purgatory. One waiting for a way out. Terry appears at the door. You have to be in to win. So, are you in, or are you out?\r\n\r\nExcerpt:\r\n\r\nLarge rectangle glass eyes blinked music from inside the Clissold Arms. Spilling its colored tears over the sidewalk outside.\r\n\r\nBoom! Boom! Boom! Boom! Inadequate speakers pounded at glazed eyed ravens twitching to the rock anthem.\r\n\r\nTerry presses a hand against a headset, frantically trying to balance the sounds flooding his senses. Without warning a feedback shrieks from the speakers causing some ravens to shriek back in protest.\r\nGareth looks up from a guitar riff to the Terry behind the console.', '6990efa678d68_download.jpg', 'uploads/ebooks/imported/Three_Wishes_6990ef3d2b48d.pdf', 'pdf', 266, 'restricted', 7, 1, 0, 0, 0, 1, '2026-02-14 21:55:09', '2026-02-14 23:58:12', NULL, 0, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `ebooks_archive`
--

CREATE TABLE `ebooks_archive` (
  `id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `author` varchar(255) NOT NULL,
  `isbn` varchar(20) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `publisher` varchar(255) DEFAULT NULL,
  `year_published` year(4) DEFAULT NULL,
  `price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `description` text DEFAULT NULL,
  `cover_image` varchar(255) DEFAULT NULL,
  `file_path` varchar(255) NOT NULL,
  `file_format` varchar(10) NOT NULL,
  `file_size` bigint(20) DEFAULT NULL,
  `access_type` enum('free','restricted') NOT NULL DEFAULT 'restricted',
  `access_duration_days` int(11) NOT NULL DEFAULT 7,
  `view_only` tinyint(1) NOT NULL DEFAULT 0,
  `allow_download` tinyint(1) NOT NULL DEFAULT 1,
  `download_count` int(11) NOT NULL DEFAULT 0,
  `view_count` int(11) NOT NULL DEFAULT 0,
  `uploaded_by` int(11) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL,
  `updated_at` datetime DEFAULT NULL,
  `archived_at` datetime NOT NULL,
  `archived_by` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ebook_access_logs`
--

CREATE TABLE `ebook_access_logs` (
  `id` int(11) NOT NULL,
  `ebook_id` int(11) NOT NULL,
  `patron_id` int(11) NOT NULL,
  `access_type` enum('view','download','access_expired') NOT NULL,
  `access_date` datetime NOT NULL DEFAULT current_timestamp(),
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `session_id` varchar(64) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `ebook_access_logs`
--

INSERT INTO `ebook_access_logs` (`id`, `ebook_id`, `patron_id`, `access_type`, `access_date`, `ip_address`, `user_agent`, `session_id`, `created_at`) VALUES
(86, 21, 11, 'view', '2026-01-31 00:08:55', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'otqcfc1t0i90ges5b1psa7lhqd', '2026-01-30 16:08:55'),
(87, 21, 11, '', '2026-01-31 00:08:55', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'otqcfc1t0i90ges5b1psa7lhqd', '2026-01-30 16:08:55'),
(88, 25, 11, 'view', '2026-01-31 00:13:21', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'otqcfc1t0i90ges5b1psa7lhqd', '2026-01-30 16:13:21'),
(89, 25, 11, '', '2026-01-31 00:13:21', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'otqcfc1t0i90ges5b1psa7lhqd', '2026-01-30 16:13:21'),
(90, 21, 11, 'view', '2026-01-31 00:32:02', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'otqcfc1t0i90ges5b1psa7lhqd', '2026-01-30 16:32:02'),
(91, 21, 11, '', '2026-01-31 00:32:02', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'otqcfc1t0i90ges5b1psa7lhqd', '2026-01-30 16:32:02'),
(92, 21, 11, 'view', '2026-01-31 02:55:11', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'otqcfc1t0i90ges5b1psa7lhqd', '2026-01-30 18:55:11'),
(93, 21, 11, '', '2026-01-31 02:55:11', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'otqcfc1t0i90ges5b1psa7lhqd', '2026-01-30 18:55:11'),
(94, 25, 11, 'view', '2026-02-01 15:06:24', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '8hncfmuv9hcsb5mv7u6cjelg8b', '2026-02-01 07:06:24'),
(95, 25, 11, '', '2026-02-01 15:06:24', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '8hncfmuv9hcsb5mv7u6cjelg8b', '2026-02-01 07:06:24'),
(96, 21, 11, 'view', '2026-02-01 15:06:29', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '8hncfmuv9hcsb5mv7u6cjelg8b', '2026-02-01 07:06:29'),
(97, 21, 11, '', '2026-02-01 15:06:29', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '8hncfmuv9hcsb5mv7u6cjelg8b', '2026-02-01 07:06:29'),
(98, 25, 11, 'view', '2026-02-01 17:25:08', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '8hncfmuv9hcsb5mv7u6cjelg8b', '2026-02-01 09:25:08'),
(99, 25, 11, '', '2026-02-01 17:25:08', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '8hncfmuv9hcsb5mv7u6cjelg8b', '2026-02-01 09:25:08'),
(100, 21, 11, 'view', '2026-02-01 21:07:57', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '8hncfmuv9hcsb5mv7u6cjelg8b', '2026-02-01 13:07:57'),
(101, 21, 11, '', '2026-02-01 21:07:57', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '8hncfmuv9hcsb5mv7u6cjelg8b', '2026-02-01 13:07:57'),
(102, 27, 11, 'view', '2026-02-01 21:21:38', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '8hncfmuv9hcsb5mv7u6cjelg8b', '2026-02-01 13:21:38'),
(103, 27, 11, '', '2026-02-01 21:21:38', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '8hncfmuv9hcsb5mv7u6cjelg8b', '2026-02-01 13:21:38'),
(104, 27, 11, 'view', '2026-02-01 22:03:08', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '25fkisnqcs6de7bevc8lkt0s6q', '2026-02-01 14:03:08'),
(105, 28, 11, 'view', '2026-02-01 22:04:09', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'm6iau6lha2kuke7s967cthiecb', '2026-02-01 14:04:09'),
(106, 28, 11, '', '2026-02-01 22:04:10', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'm6iau6lha2kuke7s967cthiecb', '2026-02-01 14:04:10'),
(107, 25, 11, 'view', '2026-02-08 23:37:32', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '39co4vs0rdldc1n0nh2hbhn396', '2026-02-08 15:37:32'),
(108, 28, 11, 'view', '2026-02-08 23:37:38', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '39co4vs0rdldc1n0nh2hbhn396', '2026-02-08 15:37:38'),
(109, 28, 11, '', '2026-02-08 23:37:39', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '39co4vs0rdldc1n0nh2hbhn396', '2026-02-08 15:37:39'),
(110, 28, 11, 'view', '2026-02-08 23:38:10', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '39co4vs0rdldc1n0nh2hbhn396', '2026-02-08 15:38:10'),
(111, 25, 11, 'view', '2026-02-08 23:39:23', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '39co4vs0rdldc1n0nh2hbhn396', '2026-02-08 15:39:23'),
(112, 28, 11, 'view', '2026-02-08 23:39:26', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '39co4vs0rdldc1n0nh2hbhn396', '2026-02-08 15:39:26'),
(113, 29, 11, 'view', '2026-02-09 01:03:34', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '39co4vs0rdldc1n0nh2hbhn396', '2026-02-08 17:03:34'),
(114, 30, 11, 'view', '2026-02-13 02:18:07', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 's0mvpi5fgles67s1b4josikg73', '2026-02-12 18:18:07'),
(115, 29, 11, 'view', '2026-02-14 21:02:40', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'pkkq5p6ho783movi92gbt0dl67', '2026-02-14 13:02:40'),
(116, 30, 11, 'view', '2026-02-14 21:02:51', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'pkkq5p6ho783movi92gbt0dl67', '2026-02-14 13:02:51'),
(117, 30, 11, 'view', '2026-02-14 21:56:44', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'pkkq5p6ho783movi92gbt0dl67', '2026-02-14 13:56:44'),
(118, 30, 11, 'view', '2026-02-14 21:59:54', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'pkkq5p6ho783movi92gbt0dl67', '2026-02-14 13:59:54'),
(119, 30, 11, 'view', '2026-02-14 22:25:44', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'pkkq5p6ho783movi92gbt0dl67', '2026-02-14 14:25:44'),
(120, 30, 13, 'view', '2026-02-14 23:50:39', '136.158.40.242', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'h6kujak8v6iupvrqncng4rns4v', '2026-02-14 15:50:39'),
(121, 30, 15, 'view', '2026-02-15 03:50:17', '136.158.40.242', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'sstd9advcndebsrgsaa4amq6gq', '2026-02-14 19:50:17'),
(122, 25, 15, 'view', '2026-02-15 04:54:21', '136.158.40.242', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'sstd9advcndebsrgsaa4amq6gq', '2026-02-14 20:54:21'),
(123, 30, 13, 'view', '2026-02-15 05:29:10', '136.158.40.242', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'eohp6cbrgchdgpk040fdn0gjhe', '2026-02-14 21:29:10'),
(124, 28, 13, 'view', '2026-02-15 05:29:33', '136.158.40.242', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'eohp6cbrgchdgpk040fdn0gjhe', '2026-02-14 21:29:33'),
(125, 30, 13, 'view', '2026-02-15 05:29:36', '136.158.40.242', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'eohp6cbrgchdgpk040fdn0gjhe', '2026-02-14 21:29:36'),
(126, 28, 13, 'view', '2026-02-15 05:32:22', '136.158.40.242', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'eohp6cbrgchdgpk040fdn0gjhe', '2026-02-14 21:32:22'),
(127, 28, 13, 'view', '2026-02-15 05:35:59', '136.158.40.242', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', 'eohp6cbrgchdgpk040fdn0gjhe', '2026-02-14 21:35:59'),
(128, 31, 13, 'view', '2026-02-15 07:34:16', '136.158.40.242', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '68gkit8vve5rad8a03k2ajs7a2', '2026-02-14 23:34:16'),
(129, 30, 13, 'view', '2026-02-15 07:55:54', '136.158.40.242', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '68gkit8vve5rad8a03k2ajs7a2', '2026-02-14 23:55:54'),
(130, 31, 13, 'download', '2026-02-15 08:19:47', '136.158.40.242', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.0.0.0 Safari/537.36', '68gkit8vve5rad8a03k2ajs7a2', '2026-02-15 00:19:47');

--
-- Triggers `ebook_access_logs`
--
DELIMITER $$
CREATE TRIGGER `trg_update_ebook_stats` AFTER INSERT ON `ebook_access_logs` FOR EACH ROW BEGIN
    IF NEW.access_type = 'view' THEN
        UPDATE ebooks SET view_count = view_count + 1 WHERE id = NEW.ebook_id;
    ELSEIF NEW.access_type = 'download' THEN
        UPDATE ebooks SET download_count = download_count + 1 WHERE id = NEW.ebook_id;
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `ebook_categories`
--

CREATE TABLE `ebook_categories` (
  `id` int(11) NOT NULL,
  `name` varchar(128) NOT NULL,
  `description` text DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `ebook_categories`
--

INSERT INTO `ebook_categories` (`id`, `name`, `description`, `is_active`, `created_at`) VALUES
(1, 'Information Technology', 'Computer science, programming, databases', 1, '2026-01-29 19:23:35'),
(2, 'Mathematics', 'Mathematics and statistics', 1, '2026-01-29 19:23:35'),
(3, 'Science', 'Physics, chemistry, biology', 1, '2026-01-29 19:23:35'),
(4, 'Arts & Literature', 'Fine arts, music, literature', 1, '2026-01-29 19:23:35'),
(5, 'Business & Economics', 'Management, finance, economics', 1, '2026-01-29 19:23:35'),
(6, 'Engineering', 'Mechanical, electrical, civil engineering', 1, '2026-01-29 19:23:35');

-- --------------------------------------------------------

--
-- Table structure for table `ebook_request`
--

CREATE TABLE `ebook_request` (
  `id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `author` varchar(255) NOT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `publisher` varchar(128) DEFAULT NULL,
  `year_published` int(11) DEFAULT NULL,
  `price` decimal(10,2) DEFAULT 0.00,
  `description` text DEFAULT NULL,
  `reason` text DEFAULT NULL,
  `requested_by` int(11) DEFAULT NULL,
  `requested_by_type` enum('patron','staff') NOT NULL DEFAULT 'patron',
  `requested_by_name` varchar(128) DEFAULT NULL,
  `requested_by_user` int(11) DEFAULT NULL COMMENT 'user_id for tracking',
  `status` enum('pending','approved','rejected','completed') NOT NULL DEFAULT 'pending',
  `approved_by` int(11) DEFAULT NULL COMMENT 'admin/financial department user_id',
  `approved_at` datetime DEFAULT NULL,
  `rejection_reason` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `ebook_id` int(11) DEFAULT NULL COMMENT 'if request becomes an actual ebook',
  `notified` tinyint(1) DEFAULT 0 COMMENT 'Whether notification was sent',
  `notification_date` datetime DEFAULT NULL,
  `financial_dept_notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `ebook_request`
--

INSERT INTO `ebook_request` (`id`, `title`, `author`, `isbn`, `category_id`, `publisher`, `year_published`, `price`, `description`, `reason`, `requested_by`, `requested_by_type`, `requested_by_name`, `requested_by_user`, `status`, `approved_by`, `approved_at`, `rejection_reason`, `created_at`, `updated_at`, `ebook_id`, `notified`, `notification_date`, `financial_dept_notes`) VALUES
(1, 'DWADA', 'DWADWA', 'DWDAWDW', 5, 'DWDWA', 2026, 3123.00, 'WDQWWQDQ', 'WQEQEWQ', NULL, 'staff', 'System Admin', 1, 'pending', NULL, NULL, NULL, '2026-02-14 19:29:22', NULL, NULL, 0, NULL, NULL),
(2, 'the great flood', 'flood', NULL, 6, 'flood', 2005, 200.00, 'flood', 'demand', NULL, 'staff', 'System Admin', 1, 'pending', NULL, NULL, NULL, '2026-02-14 22:32:57', NULL, NULL, 0, NULL, NULL),
(4, 'BOOK HISTORY', 'ALOG', NULL, 4, 'ALOG', 2005, 200.00, 'HSIATORY', 'REQUEST STUDENTS , HIGH DEMAND', NULL, 'staff', 'System Admin', 1, 'pending', NULL, NULL, NULL, '2026-02-14 23:53:52', NULL, NULL, 0, NULL, NULL),
(5, 'introduction to modern world', 'mari', NULL, 2, 'the joe', 2005, 200.00, 'introduction to modern world', 'high demand', NULL, 'staff', 'System Admin', 1, 'pending', NULL, NULL, NULL, '2026-02-15 04:25:24', NULL, NULL, 0, NULL, NULL);

--
-- Triggers `ebook_request`
--
DELIMITER $$
CREATE TRIGGER `after_ebook_request_approve` AFTER UPDATE ON `ebook_request` FOR EACH ROW BEGIN
    IF OLD.status = 'pending' AND NEW.status = 'approved' THEN
        -- Create notification for requester
        INSERT INTO notifications (user_id, type, message, meta, is_read, created_at)
        VALUES (NEW.requested_by_user, 'ebook_request_approved',
                CONCAT('Your ebook request has been approved: ', NEW.title),
                JSON_OBJECT(
                    'request_id', NEW.id,
                    'title', NEW.title,
                    'author', NEW.author,
                    'ebook_id', NEW.ebook_id
                ),
                0, NOW());
        
        -- Mark as notified
        UPDATE ebook_request SET notified = 1, notification_date = NOW() WHERE id = NEW.id;
    END IF;
    
    IF OLD.status = 'pending' AND NEW.status = 'rejected' THEN
        -- Create notification for requester
        INSERT INTO notifications (user_id, type, message, meta, is_read, created_at)
        VALUES (NEW.requested_by_user, 'ebook_request_rejected',
                CONCAT('Your ebook request has been rejected: ', NEW.title),
                JSON_OBJECT(
                    'request_id', NEW.id,
                    'title', NEW.title,
                    'author', NEW.author,
                    'rejection_reason', NEW.rejection_reason
                ),
                0, NOW());
        
        -- Mark as notified
        UPDATE ebook_request SET notified = 1, notification_date = NOW() WHERE id = NEW.id;
    END IF;
END
$$
DELIMITER ;
DELIMITER $$
CREATE TRIGGER `after_ebook_request_insert` AFTER INSERT ON `ebook_request` FOR EACH ROW BEGIN
    -- Create notification for financial department
    INSERT INTO notifications (role_target, type, message, meta, is_read, created_at)
    VALUES ('admin', 'ebook_request', 
            CONCAT('New ebook request submitted: ', NEW.title),
            JSON_OBJECT(
                'request_id', NEW.id,
                'title', NEW.title,
                'author', NEW.author,
                'requester_name', NEW.requested_by_name,
                'requester_type', NEW.requested_by_type
            ),
            0, NOW());
    
    -- If requested by user, create notification for them
    IF NEW.requested_by_user IS NOT NULL THEN
        INSERT INTO notifications (user_id, type, message, meta, is_read, created_at)
        VALUES (NEW.requested_by_user, 'ebook_request_submitted',
                CONCAT('Your ebook request has been submitted: ', NEW.title),
                JSON_OBJECT(
                    'request_id', NEW.id,
                    'title', NEW.title,
                    'author', NEW.author
                ),
                0, NOW());
    END IF;
    
    -- Log the action
    INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
    VALUES (NEW.requested_by_user, 'create', 'ebook_request', NEW.id,
            JSON_OBJECT(
                'title', NEW.title,
                'author', NEW.author,
                'requester_type', NEW.requested_by_type
            ), NOW());
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `ebook_requests`
--

CREATE TABLE `ebook_requests` (
  `id` int(11) NOT NULL,
  `ebook_id` int(11) NOT NULL,
  `patron_id` int(11) DEFAULT NULL,
  `reason` text DEFAULT NULL,
  `username` varchar(64) NOT NULL COMMENT 'For quick lookup',
  `request_date` datetime NOT NULL DEFAULT current_timestamp(),
  `status` enum('pending','approved','rejected','expired') NOT NULL DEFAULT 'pending',
  `approved_by` int(11) DEFAULT NULL COMMENT 'admin/librarian user_id',
  `approved_at` datetime DEFAULT NULL,
  `access_start_date` date DEFAULT NULL,
  `access_expiry_date` date DEFAULT NULL,
  `rejection_reason` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `terms_agreed` tinyint(1) DEFAULT 0,
  `agreed_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `ebook_requests`
--

INSERT INTO `ebook_requests` (`id`, `ebook_id`, `patron_id`, `reason`, `username`, `request_date`, `status`, `approved_by`, `approved_at`, `access_start_date`, `access_expiry_date`, `rejection_reason`, `created_at`, `updated_at`, `terms_agreed`, `agreed_at`) VALUES
(3, 21, 11, NULL, '123123123', '2026-01-31 00:08:26', 'approved', 1, '2026-01-31 00:08:50', '2026-01-30', '2026-02-06', NULL, '2026-01-30 16:08:26', '2026-01-30 16:08:50', 0, NULL),
(4, 27, 11, NULL, '123123123', '2026-01-31 01:06:57', 'approved', 1, '2026-02-01 21:21:32', '2026-02-01', '2026-02-08', NULL, '2026-01-30 17:06:57', '2026-02-01 13:21:32', 0, NULL),
(5, 29, 11, NULL, '123123123', '2026-02-09 00:03:13', 'approved', 1, '2026-02-09 00:04:40', '2026-02-08', '2026-02-15', NULL, '2026-02-08 16:03:13', '2026-02-08 16:04:40', 0, NULL),
(6, 30, 11, 'dsadasd', '123123123', '2026-02-09 00:19:42', 'rejected', 1, '2026-02-14 21:03:54', NULL, NULL, 'asd', '2026-02-08 16:19:42', '2026-02-14 13:03:54', 0, NULL),
(7, 30, 11, NULL, '123123123', '2026-02-14 21:04:03', 'rejected', 1, '2026-02-14 21:05:42', NULL, NULL, 'asd', '2026-02-14 13:04:03', '2026-02-14 13:05:42', 0, NULL),
(10, 30, 15, 'dsadaw', '22016133', '2026-02-15 03:49:24', 'approved', 1, '2026-02-15 03:49:59', '2026-02-14', '2026-02-21', NULL, '2026-02-14 19:49:24', '2026-02-14 19:49:59', 0, NULL),
(11, 21, 13, 'NEED TO READ THIS BOOK', '22016112', '2026-02-15 05:36:18', 'approved', 1, '2026-02-15 05:48:06', '2026-02-14', '2026-02-21', NULL, '2026-02-14 21:36:18', '2026-02-14 21:48:06', 0, NULL),
(12, 31, 13, 'NEED TO READ THIS BOOK', '22016112', '2026-02-15 06:48:48', 'approved', 1, '2026-02-15 06:50:09', '2026-02-14', '2026-02-21', NULL, '2026-02-14 22:48:48', '2026-02-14 22:50:09', 0, NULL),
(13, 30, 13, 'FOR RESEARCCCH PUROPOSE', '22016112', '2026-02-15 07:55:00', 'approved', 1, '2026-02-15 07:55:46', '2026-02-14', '2026-02-21', NULL, '2026-02-14 23:55:00', '2026-02-14 23:55:46', 0, NULL);

--
-- Triggers `ebook_requests`
--
DELIMITER $$
CREATE TRIGGER `trg_auto_expire_ebook_access` BEFORE UPDATE ON `ebook_requests` FOR EACH ROW BEGIN
    -- Auto-expire access if expiry date has passed
    IF NEW.access_expiry_date IS NOT NULL AND NEW.access_expiry_date < CURDATE() THEN
        SET NEW.status = 'expired';
    END IF;
    
    -- Log access expiration
    IF OLD.status = 'approved' AND NEW.status = 'expired' THEN
        INSERT INTO ebook_access_logs (ebook_id, patron_id, access_type, access_date)
        VALUES (NEW.ebook_id, NEW.patron_id, 'access_expired', NOW());
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `extension_requests`
--

CREATE TABLE `extension_requests` (
  `id` int(11) NOT NULL,
  `borrow_log_id` int(11) NOT NULL,
  `patron_id` int(11) NOT NULL,
  `book_copy_id` int(11) NOT NULL,
  `current_due_date` date NOT NULL,
  `requested_extension_date` date NOT NULL,
  `extension_days` int(11) NOT NULL,
  `reason` text DEFAULT NULL,
  `status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `admin_notes` text DEFAULT NULL,
  `extension_fee` decimal(10,2) DEFAULT 0.00,
  `receipt_number` varchar(32) DEFAULT NULL,
  `receipt_pdf` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `approved_by` int(11) DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `extension_requests`
--

INSERT INTO `extension_requests` (`id`, `borrow_log_id`, `patron_id`, `book_copy_id`, `current_due_date`, `requested_extension_date`, `extension_days`, `reason`, `status`, `admin_notes`, `extension_fee`, `receipt_number`, `receipt_pdf`, `created_at`, `updated_at`, `approved_by`, `approved_at`) VALUES
(21, 111, 11, 195, '2026-02-16', '2026-02-23', 7, 'sdf', 'approved', 'sadz', 70.00, 'BCP202602011089', NULL, '2026-02-01 13:19:52', '2026-02-01 13:20:05', 1, '2026-02-01 21:20:05'),
(22, 112, 11, 195, '2026-02-26', '2026-03-05', 7, 'asdasd', 'approved', 'sad', 70.00, 'BCP202602133907', NULL, '2026-02-13 20:11:01', '2026-02-13 20:11:06', 1, '2026-02-14 04:11:06'),
(23, 113, 13, 307, '2026-02-22', '2026-02-26', 4, 'need to read this book', 'approved', '', 40.00, 'BCP202602144693', NULL, '2026-02-14 18:46:55', '2026-02-14 18:48:21', 1, '2026-02-15 02:48:21'),
(24, 116, 13, 371, '2026-02-22', '2026-02-27', 5, '', 'approved', '', 50.00, 'BCP202602149241', NULL, '2026-02-14 23:07:18', '2026-02-14 23:08:05', 1, '2026-02-15 07:08:05');

--
-- Triggers `extension_requests`
--
DELIMITER $$
CREATE TRIGGER `after_extension_approval` AFTER UPDATE ON `extension_requests` FOR EACH ROW BEGIN
    IF OLD.status != 'approved' AND NEW.status = 'approved' THEN
        -- Update the borrow log's due date
        UPDATE borrow_logs 
        SET due_date = NEW.requested_extension_date,
            extension_attempts = extension_attempts + 1,
            last_extension_date = CURDATE(),
            updated_at = NOW()
        WHERE id = NEW.borrow_log_id;
        
        -- Log the transaction
        INSERT INTO copy_transactions (book_copy_id, transaction_type, from_status, to_status, notes)
        VALUES (NEW.book_copy_id, 'extension_approved', 
                CONCAT('Due: ', OLD.current_due_date), 
                CONCAT('Extended to: ', NEW.requested_extension_date),
                CONCAT('Extension approved. Days: ', NEW.extension_days, '. Fee: ', NEW.extension_fee));
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `import_logs`
--

CREATE TABLE `import_logs` (
  `id` int(11) NOT NULL,
  `import_id` varchar(64) NOT NULL,
  `sync_id` varchar(64) DEFAULT NULL,
  `import_type` enum('books','ebooks','items','mixed') NOT NULL,
  `status` enum('pending','in_progress','completed','failed','partial') NOT NULL DEFAULT 'pending',
  `records_selected` int(11) DEFAULT 0,
  `books_selected` int(11) DEFAULT 0,
  `ebooks_selected` int(11) DEFAULT 0,
  `items_selected` int(11) DEFAULT 0,
  `records_imported` int(11) DEFAULT 0,
  `books_imported` int(11) DEFAULT 0,
  `ebooks_imported` int(11) DEFAULT 0,
  `items_imported` int(11) DEFAULT 0,
  `records_skipped` int(11) DEFAULT 0,
  `error_message` text DEFAULT NULL,
  `started_at` datetime NOT NULL DEFAULT current_timestamp(),
  `completed_at` datetime DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `item_categories`
--

CREATE TABLE `item_categories` (
  `id` int(11) NOT NULL,
  `category_name` varchar(128) NOT NULL,
  `category_code` varchar(16) NOT NULL,
  `description` text DEFAULT NULL,
  `default_location_section` enum('A','B','C','D','E','F','G','H','I','J','K','L') DEFAULT NULL,
  `depreciation_rate` decimal(5,2) DEFAULT 10.00 COMMENT 'annual depreciation percentage',
  `maintenance_interval_days` int(11) DEFAULT 365 COMMENT 'days between maintenance',
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `item_categories`
--

INSERT INTO `item_categories` (`id`, `category_name`, `category_code`, `description`, `default_location_section`, `depreciation_rate`, `maintenance_interval_days`, `is_active`, `created_at`) VALUES
(1, 'Study Tables', 'TBL', 'Study tables and desks for library use', 'A', 15.00, 180, 1, '2026-02-09 08:49:44'),
(2, 'Chairs', 'CHAIR', 'Various types of chairs', 'B', 20.00, 180, 1, '2026-02-09 08:49:44'),
(3, 'Computer Equipment', 'COMP', 'Computers, monitors, keyboards', 'C', 30.00, 90, 1, '2026-02-09 08:49:44'),
(4, 'Audio-Visual', 'AV', 'Projectors, screens, speakers', 'D', 25.00, 120, 1, '2026-02-09 08:49:44'),
(5, 'Storage', 'STOR', 'Cabinets, shelves, lockers', 'E', 10.00, 365, 1, '2026-02-09 08:49:44'),
(6, 'Lighting', 'LIGHT', 'Desk lamps, reading lights', 'F', 15.00, 180, 1, '2026-02-09 08:49:44'),
(7, 'Whiteboards', 'WB', 'Whiteboards and markers', 'G', 20.00, 90, 1, '2026-02-09 08:49:44'),
(8, 'Study Carrels', 'CARREL', 'Individual study carrels', 'H', 10.00, 365, 1, '2026-02-09 08:49:44');

-- --------------------------------------------------------

--
-- Table structure for table `item_damage_reports`
--

CREATE TABLE `item_damage_reports` (
  `id` int(11) NOT NULL,
  `synced_item_id` int(11) NOT NULL,
  `patron_id` int(11) NOT NULL,
  `damage_type` varchar(100) NOT NULL,
  `severity` enum('minor','moderate','severe','total_loss') NOT NULL,
  `description` text NOT NULL,
  `item_value` decimal(10,2) NOT NULL,
  `fee_charged` decimal(10,2) NOT NULL,
  `receipt_number` varchar(64) NOT NULL,
  `receipt_path` varchar(255) DEFAULT NULL,
  `payment_method` varchar(50) DEFAULT NULL,
  `payment_date` datetime DEFAULT NULL,
  `status` enum('pending','paid','waived') NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `library_attendance`
--

CREATE TABLE `library_attendance` (
  `id` int(11) NOT NULL,
  `patron_id` int(11) NOT NULL,
  `library_id` varchar(32) NOT NULL,
  `entry_time` datetime NOT NULL DEFAULT current_timestamp(),
  `exit_time` datetime DEFAULT NULL,
  `status` enum('in_library','left') DEFAULT 'in_library',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `library_attendance`
--

INSERT INTO `library_attendance` (`id`, `patron_id`, `library_id`, `entry_time`, `exit_time`, `status`, `created_at`, `updated_at`) VALUES
(1, 11, '123123123', '2026-01-07 17:37:17', '2026-01-07 17:39:19', 'left', '2026-01-07 09:37:17', '2026-01-07 09:39:19'),
(2, 11, '123123123', '2026-01-07 17:40:11', '2026-01-07 19:09:20', 'left', '2026-01-07 09:40:11', '2026-01-07 11:09:20'),
(3, 11, '123123123', '2026-01-07 19:13:59', '2026-01-26 02:12:02', 'left', '2026-01-07 11:13:59', '2026-01-25 18:12:02'),
(4, 11, '123123123', '2026-01-26 18:10:38', '2026-01-26 18:13:32', 'left', '2026-01-26 10:10:38', '2026-01-26 10:13:32'),
(5, 11, '123123123', '2026-01-26 18:13:37', '2026-01-26 19:46:25', 'left', '2026-01-26 10:13:37', '2026-01-26 11:46:25'),
(6, 12, '22018244', '2026-01-26 18:37:08', '2026-01-26 19:46:23', 'left', '2026-01-26 10:37:08', '2026-01-26 11:46:23'),
(7, 11, '123123123', '2026-01-26 20:01:59', '2026-01-31 02:07:11', 'left', '2026-01-26 12:01:59', '2026-01-30 18:07:11'),
(8, 11, '123123123', '2026-01-31 02:07:17', '2026-02-15 03:59:22', 'left', '2026-01-30 18:07:17', '2026-02-14 19:59:22'),
(9, 13, '22016112', '2026-02-15 07:10:13', NULL, 'in_library', '2026-02-14 23:10:13', NULL),
(10, 15, '22016133', '2026-02-15 14:24:02', NULL, 'in_library', '2026-02-15 06:24:02', NULL);

--
-- Triggers `library_attendance`
--
DELIMITER $$
CREATE TRIGGER `after_library_attendance_insert` AFTER INSERT ON `library_attendance` FOR EACH ROW BEGIN
    DECLARE v_tokens_per_day INT;
    DECLARE v_max_daily_tokens INT;
    DECLARE v_last_token_date DATE;
    DECLARE v_current_tokens INT;
    DECLARE v_today DATE;
    
    -- Get settings
    SELECT CAST(value AS UNSIGNED) INTO v_tokens_per_day 
    FROM token_settings WHERE `key` = 'tokens_per_day' LIMIT 1;
    
    SELECT CAST(value AS UNSIGNED) INTO v_max_daily_tokens 
    FROM token_settings WHERE `key` = 'max_daily_tokens' LIMIT 1;
    
    SET v_tokens_per_day = COALESCE(v_tokens_per_day, 1);
    SET v_max_daily_tokens = COALESCE(v_max_daily_tokens, 1);
    SET v_today = CURDATE();
    
    -- Check if student exists in tokens table
    IF EXISTS (SELECT 1 FROM student_tokens WHERE patron_id = NEW.patron_id) THEN
        -- Get last token date and current tokens
        SELECT last_token_date, tokens INTO v_last_token_date, v_current_tokens
        FROM student_tokens WHERE patron_id = NEW.patron_id;
        
        -- Award tokens if last token date is not today
        IF v_last_token_date IS NULL OR v_last_token_date < v_today THEN
            -- Update tokens
            UPDATE student_tokens 
            SET tokens = tokens + LEAST(v_tokens_per_day, v_max_daily_tokens),
                last_token_date = v_today,
                updated_at = NOW()
            WHERE patron_id = NEW.patron_id;
            
            -- Record transaction
            INSERT INTO token_transactions 
            (patron_id, transaction_type, amount, description, reference_id, reference_type, balance_after)
            VALUES (
                NEW.patron_id,
                'earn',
                LEAST(v_tokens_per_day, v_max_daily_tokens),
                CONCAT('Library visit on ', DATE_FORMAT(v_today, '%Y-%m-%d')),
                NEW.id,
                'attendance',
                v_current_tokens + LEAST(v_tokens_per_day, v_max_daily_tokens)
            );
        END IF;
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `library_map_config`
--

CREATE TABLE `library_map_config` (
  `id` int(11) NOT NULL,
  `section` char(1) NOT NULL,
  `shelf_count` tinyint(4) NOT NULL DEFAULT 5,
  `rows_per_shelf` tinyint(4) NOT NULL DEFAULT 6,
  `slots_per_row` tinyint(4) NOT NULL DEFAULT 12,
  `x_position` int(11) DEFAULT NULL,
  `y_position` int(11) DEFAULT NULL,
  `color` varchar(7) DEFAULT '#3B82F6',
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `library_map_config`
--

INSERT INTO `library_map_config` (`id`, `section`, `shelf_count`, `rows_per_shelf`, `slots_per_row`, `x_position`, `y_position`, `color`, `is_active`, `created_at`) VALUES
(1, 'A', 5, 6, 12, 100, 100, '#3B82F6', 1, '2025-12-31 02:54:08'),
(2, 'B', 5, 6, 12, 300, 100, '#10B981', 1, '2025-12-31 02:54:08'),
(3, 'C', 5, 6, 12, 500, 100, '#EF4444', 1, '2025-12-31 02:54:08'),
(4, 'D', 5, 6, 12, 100, 300, '#8B5CF6', 1, '2025-12-31 02:54:08'),
(5, 'E', 5, 6, 12, 300, 300, '#F59E0B', 1, '2025-12-31 02:54:08'),
(6, 'F', 5, 6, 12, 500, 300, '#EC4899', 1, '2025-12-31 02:54:08');

-- --------------------------------------------------------

--
-- Table structure for table `lost_damaged_reports`
--

CREATE TABLE `lost_damaged_reports` (
  `id` int(11) NOT NULL,
  `item_id` int(11) DEFAULT NULL,
  `book_copy_id` int(11) DEFAULT NULL,
  `book_id` int(11) NOT NULL,
  `patron_id` int(11) NOT NULL,
  `report_date` date NOT NULL,
  `report_type` enum('lost','damaged') NOT NULL,
  `severity` enum('minor','moderate','severe') NOT NULL DEFAULT 'minor',
  `damage_types` longtext DEFAULT NULL,
  `description` text DEFAULT NULL,
  `fee_charged` decimal(10,2) DEFAULT 0.00,
  `damage_types_fees` longtext DEFAULT NULL,
  `status` enum('pending','resolved') NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `lost_damaged_reports`
--

INSERT INTO `lost_damaged_reports` (`id`, `item_id`, `book_copy_id`, `book_id`, `patron_id`, `report_date`, `report_type`, `severity`, `damage_types`, `description`, `fee_charged`, `damage_types_fees`, `status`, `created_at`, `updated_at`) VALUES
(18, NULL, 195, 48, 11, '2026-02-01', 'damaged', 'minor', NULL, 'teas', 400.00, '[]', 'resolved', '2026-02-01 13:19:44', '2026-02-01 13:20:15');

-- --------------------------------------------------------

--
-- Table structure for table `messages`
--

CREATE TABLE `messages` (
  `id` int(11) NOT NULL,
  `sender_id` int(11) NOT NULL,
  `receiver_id` int(11) NOT NULL,
  `content` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `messages`
--

INSERT INTO `messages` (`id`, `sender_id`, `receiver_id`, `content`, `created_at`) VALUES
(15, 13, 1, 'How do I borrow a book?', '2026-02-01 13:18:47');

-- --------------------------------------------------------

--
-- Table structure for table `misplacement_logs`
--

CREATE TABLE `misplacement_logs` (
  `id` int(11) NOT NULL,
  `book_id` int(11) NOT NULL,
  `book_copy_id` int(11) NOT NULL,
  `current_section` char(1) DEFAULT NULL,
  `current_shelf` tinyint(4) DEFAULT NULL,
  `current_row` tinyint(4) DEFAULT NULL,
  `current_slot` tinyint(4) DEFAULT NULL,
  `correct_section` char(1) NOT NULL,
  `correct_shelf` tinyint(4) DEFAULT NULL,
  `correct_row` tinyint(4) DEFAULT NULL,
  `correct_slot` tinyint(4) DEFAULT NULL,
  `misplacement_type` enum('wrong_section','wrong_shelf','wrong_row','wrong_slot','multiple') NOT NULL,
  `confidence_score` decimal(5,4) DEFAULT 0.9000,
  `status` enum('detected','reviewed','corrected','ignored') NOT NULL DEFAULT 'detected',
  `detected_at` datetime NOT NULL DEFAULT current_timestamp(),
  `corrected_at` datetime DEFAULT NULL,
  `notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `role_target` enum('admin','librarian','assistant','student','non_staff') DEFAULT NULL,
  `type` varchar(32) NOT NULL,
  `message` text NOT NULL,
  `meta` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`meta`)),
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `notifications`
--

INSERT INTO `notifications` (`id`, `user_id`, `role_target`, `type`, `message`, `meta`, `is_read`, `created_at`) VALUES
(484, NULL, 'admin', 'ebook_request', 'New ebook request submitted: tttttt', '{\"request_id\": 1, \"title\": \"tttttt\", \"author\": \"tttttttttt\", \"requester_name\": \"System Admin\", \"requester_type\": \"staff\"}', 1, '2026-02-09 08:23:34'),
(485, 1, NULL, 'ebook_request_submitted', 'Your ebook request has been submitted: tttttt', '{\"request_id\": 1, \"title\": \"tttttt\", \"author\": \"tttttttttt\"}', 1, '2026-02-09 08:23:34'),
(486, NULL, 'admin', 'reservation', 'New reservation pending approval', '{\"reservation_id\":158,\"patron_id\":11,\"book_id\":48}', 1, '2026-02-11 14:42:30'),
(487, 13, NULL, 'reservation_approved', 'Your reservation has been approved', '{\"reservation_id\":158,\"book_id\":48,\"book_copy_id\":195}', 1, '2026-02-11 14:42:36'),
(488, 13, NULL, 'borrow_created', 'Your reservation has been approved and recorded as a borrow', '{\"borrow_log_id\":112,\"reservation_id\":158,\"book_id\":48,\"book_copy_id\":195,\"borrowed_at\":\"2026-02-12 00:00:00\",\"due_date\":\"2026-02-26 23:59:59\"}', 1, '2026-02-11 14:42:36'),
(489, 13, NULL, 'extension_approved', 'Your extension request has been approved', '{\"extension_request_id\":\"22\",\"borrow_log_id\":112,\"book_copy_id\":195,\"extension_days\":7,\"extension_fee\":\"70.00\",\"new_due_date\":\"2026-03-05\",\"receipt_number\":\"BCP202602133907\",\"pdf_path\":\"..\\/receipts\\/bcp_receipt_extension_BCP202602133907_20260213_211106.pdf\"}', 1, '2026-02-13 20:11:06'),
(490, NULL, 'admin', 'sync_completed', 'Successfully synced 15 items from external API', '{\"sync_id\":\"sync_items_699044f3612703.55385740\",\"items_imported\":15,\"items_fetched\":15}', 1, '2026-02-14 09:48:36'),
(491, NULL, 'admin', 'sync_completed', 'Successfully synced 15 items from external API', '{\"sync_id\":\"sync_items_69905836bef4c0.35525918\",\"items_imported\":15,\"items_fetched\":15}', 1, '2026-02-14 11:10:47'),
(492, NULL, 'admin', 'sync_completed', 'Successfully synced 16 items from external API', '{\"sync_id\":\"sync_items_699058a9f288a2.73263653\",\"items_imported\":16,\"items_fetched\":16}', 1, '2026-02-14 11:12:42'),
(493, 13, NULL, 'ebook_request_rejected', 'Your ebook access request has been rejected', '{\"request_id\":6,\"ebook_id\":30,\"ebook_title\":\"asdasdaa\",\"rejection_reason\":\"asd\"}', 1, '2026-02-14 13:03:54'),
(494, NULL, 'admin', 'ebook_request', 'New ebook access request from stephen kylasdasdasde viray', '{\"request_id\":\"7\",\"patron_id\":11,\"ebook_id\":30,\"ebook_title\":\"asdasdaa\"}', 1, '2026-02-14 13:04:03'),
(495, 13, NULL, 'ebook_request_rejected', 'Your ebook access request has been rejected', '{\"request_id\":7,\"ebook_id\":30,\"ebook_title\":\"asdasdaa\",\"rejection_reason\":\"asd\"}', 1, '2026-02-14 13:05:42'),
(496, NULL, 'admin', 'ebook_request', 'New ebook access request from stephen kylasdasdasde viray', '{\"request_id\":\"8\",\"patron_id\":11,\"ebook_id\":30,\"ebook_title\":\"asdasdaa\",\"reason\":\"asdasd\"}', 1, '2026-02-14 13:28:06'),
(497, 13, NULL, 'ebook_request_approved', 'Your ebook access request has been approved', '{\"request_id\":8,\"ebook_id\":30,\"ebook_title\":\"asdasdaaa\",\"access_start_date\":\"2026-02-14\",\"access_expiry_date\":\"2026-02-21\",\"duration_days\":7}', 1, '2026-02-14 13:56:27'),
(498, NULL, 'admin', 'ebook_request', 'New ebook access request from kael', '{\"request_id\":\"9\",\"patron_id\":13,\"ebook_id\":30,\"ebook_title\":\"asdasdaaa\",\"reason\":\"asdasd\"}', 1, '2026-02-14 15:49:52'),
(499, 14, NULL, 'ebook_request_approved', 'Your ebook access request has been approved', '{\"request_id\":9,\"ebook_id\":30,\"ebook_title\":\"asdasdaaa\",\"access_start_date\":\"2026-02-14\",\"access_expiry_date\":\"2026-02-21\",\"duration_days\":7}', 1, '2026-02-14 15:50:27'),
(500, NULL, 'admin', 'sync_completed', 'Successfully synced 15 items from external API', '{\"sync_id\":\"sync_items_69909a867a2572.68459045\",\"items_imported\":15,\"items_fetched\":15}', 1, '2026-02-14 15:53:42'),
(501, NULL, 'admin', 'reservation', 'New reservation pending approval', '{\"reservation_id\":159,\"patron_id\":13,\"book_id\":56}', 1, '2026-02-14 17:02:12'),
(502, 14, NULL, 'reservation_declined', 'Your reservation has been declined: Reservation Expired', '{\"reservation_id\":159,\"book_id\":56,\"reason\":\"Reservation Expired\"}', 1, '2026-02-14 17:03:25'),
(503, NULL, 'admin', 'reservation', 'New reservation pending approval', '{\"reservation_id\":160,\"patron_id\":13,\"book_id\":56}', 1, '2026-02-14 17:07:09'),
(504, NULL, 'admin', 'reservation', 'New reservation pending approval', '{\"reservation_id\":161,\"patron_id\":13,\"book_id\":66}', 1, '2026-02-14 18:44:51'),
(505, 14, NULL, 'reservation_approved', 'Your reservation has been approved', '{\"reservation_id\":161,\"book_id\":66,\"book_copy_id\":307}', 1, '2026-02-14 18:45:45'),
(506, 14, NULL, 'borrow_created', 'Your reservation has been approved and recorded as a borrow', '{\"borrow_log_id\":113,\"reservation_id\":161,\"book_id\":66,\"book_copy_id\":307,\"borrowed_at\":\"2026-02-15 00:00:00\",\"due_date\":\"2026-02-22 23:59:59\"}', 1, '2026-02-14 18:45:45'),
(507, NULL, 'admin', 'extension_request', 'New extension request pending approval', '{\"extension_request_id\":\"23\",\"borrow_log_id\":113,\"patron_id\":13,\"book_copy_id\":307,\"extension_days\":4,\"extension_fee\":40}', 1, '2026-02-14 18:46:55'),
(508, NULL, 'admin', 'reservation', 'New reservation pending approval', '{\"reservation_id\":162,\"patron_id\":13,\"book_id\":66}', 1, '2026-02-14 18:52:17'),
(509, 14, NULL, 'reservation_approved', 'Your reservation has been approved', '{\"reservation_id\":162,\"book_id\":66,\"book_copy_id\":307}', 1, '2026-02-14 18:52:23'),
(510, NULL, 'librarian', 'returned', 'A book was returned', '{\"borrow_log_id\":112,\"late_fee\":0}', 1, '2026-02-14 18:53:05'),
(511, NULL, 'admin', 'reservation', 'New reservation pending approval', '{\"reservation_id\":163,\"patron_id\":13,\"book_id\":65}', 1, '2026-02-14 18:57:14'),
(512, 14, NULL, 'reservation_approved', 'Your reservation has been approved', '{\"reservation_id\":163,\"book_id\":65,\"book_copy_id\":305}', 1, '2026-02-14 18:59:21'),
(513, 14, NULL, 'borrow_created', 'Your reservation has been approved and recorded as a borrow', '{\"borrow_log_id\":114,\"reservation_id\":163,\"book_id\":65,\"book_copy_id\":305,\"borrowed_at\":\"2026-02-15 00:00:00\",\"due_date\":\"2026-02-22 23:59:59\"}', 1, '2026-02-14 18:59:21'),
(514, NULL, 'librarian', 'returned', 'A book was returned', '{\"borrow_log_id\":114,\"late_fee\":0}', 0, '2026-02-14 19:24:29'),
(515, NULL, 'admin', 'ebook_request', 'New ebook request submitted: DWADA', '{\"request_id\": 1, \"title\": \"DWADA\", \"author\": \"DWADWA\", \"requester_name\": \"System Admin\", \"requester_type\": \"staff\"}', 0, '2026-02-14 19:29:22'),
(516, 1, NULL, 'ebook_request_submitted', 'Your ebook request has been submitted: DWADA', '{\"request_id\": 1, \"title\": \"DWADA\", \"author\": \"DWADWA\"}', 0, '2026-02-14 19:29:22'),
(517, NULL, 'admin', 'reservation', 'New reservation pending approval', '{\"reservation_id\":164,\"patron_id\":15,\"book_id\":66}', 0, '2026-02-14 19:40:59'),
(518, 16, NULL, 'reservation_approved', 'Your reservation has been approved', '{\"reservation_id\":164,\"book_id\":66,\"book_copy_id\":308}', 0, '2026-02-14 19:41:57'),
(519, 16, NULL, 'borrow_created', 'Your reservation has been approved and recorded as a borrow', '{\"borrow_log_id\":115,\"reservation_id\":164,\"book_id\":66,\"book_copy_id\":308,\"borrowed_at\":\"2026-02-15 00:00:00\",\"due_date\":\"2026-02-22 23:59:59\"}', 0, '2026-02-14 19:41:57'),
(520, NULL, 'admin', 'ebook_request', 'New ebook access request from John Mullen C. Ganitano', '{\"request_id\":\"10\",\"patron_id\":15,\"ebook_id\":30,\"ebook_title\":\"asdasdaaa\",\"reason\":\"dsadaw\"}', 0, '2026-02-14 19:49:24'),
(521, 16, NULL, 'ebook_request_approved', 'Your ebook access request has been approved', '{\"request_id\":10,\"ebook_id\":30,\"ebook_title\":\"asdasdaaa\",\"access_start_date\":\"2026-02-14\",\"access_expiry_date\":\"2026-02-21\",\"duration_days\":7}', 0, '2026-02-14 19:49:59'),
(522, NULL, 'admin', 'clearance_request', 'New library clearance request submitted', '{\"patron_id\":15,\"library_id\":\"\",\"student_name\":\"John Mullen C. Ganitano\",\"clearance_id\":\"4\"}', 0, '2026-02-14 19:54:56'),
(523, 16, NULL, 'clearance_submitted', 'Your library clearance request has been submitted', '{\"clearance_id\":\"4\"}', 0, '2026-02-14 19:54:56'),
(524, NULL, 'admin', 'ebook_request', 'New ebook access request from Michael Angelo C. Vargas', '{\"request_id\":\"11\",\"patron_id\":13,\"ebook_id\":21,\"ebook_title\":\"The Wealth of Networks\",\"reason\":\"NEED TO READ THIS BOOK\"}', 0, '2026-02-14 21:36:18'),
(525, 14, NULL, 'ebook_request_approved', 'Your ebook access request has been approved', '{\"request_id\":11,\"ebook_id\":21,\"ebook_title\":\"The Wealth of Networks\",\"access_start_date\":\"2026-02-14\",\"access_expiry_date\":\"2026-02-21\",\"duration_days\":7}', 0, '2026-02-14 21:48:06'),
(526, NULL, 'admin', 'ebook_request', 'New ebook request submitted: the great flood', '{\"request_id\": 2, \"title\": \"the great flood\", \"author\": \"flood\", \"requester_name\": \"System Admin\", \"requester_type\": \"staff\"}', 0, '2026-02-14 22:32:57'),
(527, 1, NULL, 'ebook_request_submitted', 'Your ebook request has been submitted: the great flood', '{\"request_id\": 2, \"title\": \"the great flood\", \"author\": \"flood\"}', 0, '2026-02-14 22:32:57'),
(528, NULL, 'admin', 'ebook_request', 'New ebook access request from Michael Angelo C. Vargas', '{\"request_id\":\"12\",\"patron_id\":13,\"ebook_id\":31,\"ebook_title\":\"Blockchain and Crypto Currency\",\"reason\":\"NEED TO READ THIS BOOK\"}', 0, '2026-02-14 22:48:48'),
(529, 14, NULL, 'ebook_request_approved', 'Your ebook access request has been approved', '{\"request_id\":12,\"ebook_id\":31,\"ebook_title\":\"Blockchain and Crypto Currency\",\"access_start_date\":\"2026-02-14\",\"access_expiry_date\":\"2026-02-21\",\"duration_days\":7}', 0, '2026-02-14 22:50:09'),
(530, NULL, 'admin', 'sync_completed', 'Successfully synced 15 items from external API', '{\"sync_id\":\"sync_items_6990fdc0ed4087.75807560\",\"items_imported\":15,\"items_fetched\":15}', 0, '2026-02-14 22:57:05'),
(531, NULL, 'admin', 'reservation', 'New reservation pending approval', '{\"reservation_id\":165,\"patron_id\":13,\"book_id\":77}', 0, '2026-02-14 23:04:26'),
(532, 14, NULL, 'reservation_approved', 'Your reservation has been approved', '{\"reservation_id\":165,\"book_id\":77,\"book_copy_id\":371}', 0, '2026-02-14 23:06:59'),
(533, 14, NULL, 'borrow_created', 'Your reservation has been approved and recorded as a borrow', '{\"borrow_log_id\":116,\"reservation_id\":165,\"book_id\":77,\"book_copy_id\":371,\"borrowed_at\":\"2026-02-15 00:00:00\",\"due_date\":\"2026-02-22 23:59:59\"}', 0, '2026-02-14 23:06:59'),
(534, NULL, 'admin', 'extension_request', 'New extension request pending approval', '{\"extension_request_id\":\"24\",\"borrow_log_id\":116,\"patron_id\":13,\"book_copy_id\":371,\"extension_days\":5,\"extension_fee\":50}', 0, '2026-02-14 23:07:18'),
(535, NULL, 'admin', 'ebook_request', 'New ebook request submitted: asdasd', '{\"request_id\": 3, \"title\": \"asdasd\", \"author\": \"asdasd\", \"requester_name\": \"System Admin\", \"requester_type\": \"staff\"}', 0, '2026-02-14 23:08:34'),
(536, 1, NULL, 'ebook_request_submitted', 'Your ebook request has been submitted: asdasd', '{\"request_id\": 3, \"title\": \"asdasd\", \"author\": \"asdasd\"}', 0, '2026-02-14 23:08:34'),
(537, NULL, 'admin', 'reservation', 'New reservation pending approval', '{\"reservation_id\":166,\"patron_id\":13,\"book_id\":74}', 0, '2026-02-14 23:47:31'),
(538, NULL, 'admin', 'ebook_request', 'New ebook request submitted: BOOK HISTORY', '{\"request_id\": 4, \"title\": \"BOOK HISTORY\", \"author\": \"ALOG\", \"requester_name\": \"System Admin\", \"requester_type\": \"staff\"}', 0, '2026-02-14 23:53:52'),
(539, 1, NULL, 'ebook_request_submitted', 'Your ebook request has been submitted: BOOK HISTORY', '{\"request_id\": 4, \"title\": \"BOOK HISTORY\", \"author\": \"ALOG\"}', 0, '2026-02-14 23:53:52'),
(540, NULL, 'admin', 'ebook_request', 'New ebook access request from Michael Angelo C. Vargas', '{\"request_id\":\"13\",\"patron_id\":13,\"ebook_id\":30,\"ebook_title\":\"On the Meaning of Sin\",\"reason\":\"FOR RESEARCCCH PUROPOSE\"}', 0, '2026-02-14 23:55:00'),
(541, 14, NULL, 'ebook_request_approved', 'Your ebook access request has been approved', '{\"request_id\":13,\"ebook_id\":30,\"ebook_title\":\"On the Meaning of Sin\",\"access_start_date\":\"2026-02-14\",\"access_expiry_date\":\"2026-02-21\",\"duration_days\":7}', 0, '2026-02-14 23:55:46'),
(542, NULL, 'admin', 'book_request', 'System Admin (admin) requested a new book: asdasdasd by asdasda', '{\"url\":\"\",\"requester_id\":1,\"requester_name\":\"System Admin\",\"requester_role\":\"admin\",\"title\":\"asdasdasd\",\"author\":\"asdasda\",\"isbn\":\"sd123\",\"publisher\":\"asdasdasd\",\"year_published\":\"1999\",\"price\":\"400\",\"category\":null,\"category_id\":\"5\",\"description\":\"asdasdas\",\"reason\":\"dasdasda\",\"copies\":\"5\"}', 0, '2026-02-15 01:17:38'),
(543, NULL, 'admin', 'book_request', 'System Admin (admin) requested a new book: asdasd by asdsad', '{\"url\":\"\",\"requester_id\":1,\"requester_name\":\"System Admin\",\"requester_role\":\"admin\",\"title\":\"asdasd\",\"author\":\"asdsad\",\"isbn\":\"a123123\",\"publisher\":\"asdasd\",\"year_published\":\"1889\",\"price\":\"522\",\"category\":null,\"category_id\":\"6\",\"description\":\"asd\",\"reason\":\"asdasd\",\"copies\":\"5\"}', 0, '2026-02-15 01:23:49'),
(544, 1, NULL, 'book_request_submitted', 'Your book request has been submitted: asdasd', '{\"title\":\"asdasd\",\"author\":\"asdsad\",\"request_id\":\"543\"}', 0, '2026-02-15 01:23:49'),
(545, NULL, 'admin', 'book_request', 'System Admin (admin) requested a new book: asdasd by asdasd', '{\"url\":\"\",\"requester_id\":1,\"requester_name\":\"System Admin\",\"requester_role\":\"admin\",\"title\":\"asdasd\",\"author\":\"asdasd\",\"isbn\":\"1998989898\",\"publisher\":\"asdasd\",\"year_published\":\"1999\",\"price\":\"199\",\"category\":null,\"category_id\":\"5\",\"description\":\"asdasd\",\"reason\":\"asdasdasd\",\"copies\":\"5\"}', 0, '2026-02-15 01:24:26'),
(546, 1, NULL, 'book_request_submitted', 'Your book request has been submitted: asdasd', '{\"title\":\"asdasd\",\"author\":\"asdasd\",\"request_id\":\"545\"}', 0, '2026-02-15 01:24:26'),
(547, NULL, 'admin', 'book_request', 'System Admin (admin) requested a new book: deta bes by yukki', '{\"url\":\"\",\"requester_id\":1,\"requester_name\":\"System Admin\",\"requester_role\":\"admin\",\"title\":\"deta bes\",\"author\":\"yukki\",\"isbn\":\"1998989898\",\"publisher\":\"faye\",\"year_published\":\"1999\",\"price\":\"400\",\"category\":\"Business\",\"category_id\":\"5\",\"description\":\"asss\",\"reason\":\"asddd\",\"copies\":\"5\"}', 0, '2026-02-15 01:26:39'),
(548, 1, NULL, 'book_request_submitted', 'Your book request has been submitted: deta bes', '{\"title\":\"deta bes\",\"author\":\"yukki\",\"request_id\":\"547\"}', 0, '2026-02-15 01:26:39'),
(549, NULL, 'admin', 'book_request', 'System Admin (admin) requested a new book: Test Book by Test Author', '{\"url\":\"\",\"requester_id\":1,\"requester_name\":\"System Admin\",\"requester_role\":\"admin\",\"title\":\"Test Book\",\"author\":\"Test Author\",\"isbn\":null,\"publisher\":null,\"year_published\":null,\"price\":null,\"category\":null,\"category_id\":null,\"description\":null,\"reason\":\"Test reason fasdor requesting this book\",\"copies\":5}', 0, '2026-02-15 01:30:26'),
(550, 1, NULL, 'book_request_submitted', 'Your book request has been submitted: Test Book', '{\"title\":\"Test Book\",\"author\":\"Test Author\",\"request_id\":\"549\"}', 0, '2026-02-15 01:30:26'),
(551, NULL, 'admin', 'book_request', 'System Admin (admin) requested a new book: 111 by 111111', '{\"url\":\"\",\"requester_id\":1,\"requester_name\":\"System Admin\",\"requester_role\":\"admin\",\"title\":\"111\",\"author\":\"111111\",\"isbn\":\"1998989898\",\"publisher\":\"1111\",\"year_published\":\"1999\",\"price\":\"400\",\"category\":\"Engineering\",\"category_id\":\"6\",\"description\":\"asdasd\",\"reason\":\"asdasd\",\"copies\":\"5\"}', 0, '2026-02-15 01:30:48'),
(552, 1, NULL, 'book_request_submitted', 'Your book request has been submitted: 111', '{\"title\":\"111\",\"author\":\"111111\",\"request_id\":\"551\"}', 0, '2026-02-15 01:30:48'),
(553, NULL, 'admin', 'book_request', 'System Admin (admin) requested a new book: deta bes by yukki', '{\"url\":\"\",\"requester_id\":1,\"requester_name\":\"System Admin\",\"requester_role\":\"admin\",\"title\":\"deta bes\",\"author\":\"yukki\",\"isbn\":\"1998989898\",\"publisher\":\"faye\",\"year_published\":\"2004\",\"price\":\"800\",\"category\":\"Information Technology\",\"category_id\":\"1\",\"description\":\"sad\",\"reason\":\"asd\",\"copies\":\"5\"}', 0, '2026-02-15 01:32:00'),
(554, 1, NULL, 'book_request_submitted', 'Your book request has been submitted: deta bes', '{\"title\":\"deta bes\",\"author\":\"yukki\",\"request_id\":\"553\"}', 0, '2026-02-15 01:32:00'),
(555, NULL, 'admin', 'book_request', 'System Admin (admin) requested a new book: asd by asd', '{\"url\":\"\",\"requester_id\":1,\"requester_name\":\"System Admin\",\"requester_role\":\"admin\",\"title\":\"asd\",\"author\":\"asd\",\"isbn\":\"asd\",\"publisher\":\"faye\",\"year_published\":\"1999\",\"price\":\"400\",\"category\":\"Engineering\",\"category_id\":\"6\",\"description\":\"asd\",\"reason\":\"asd\",\"copies\":\"5\"}', 0, '2026-02-15 01:36:36'),
(556, NULL, 'admin', 'book_request', 'System Admin (admin) requested a new book: asd by asd', '{\"url\":\"\",\"requester_id\":1,\"requester_name\":\"System Admin\",\"requester_role\":\"admin\",\"requester_type\":\"staff\",\"title\":\"asd\",\"author\":\"asd\",\"isbn\":\"asd\",\"publisher\":\"faye\",\"year_published\":\"1999\",\"price\":\"400\",\"category\":\"Engineering\",\"category_id\":\"6\",\"description\":\"asd\",\"reason\":\"asd\",\"copies\":\"5\"}', 0, '2026-02-15 01:37:32'),
(557, 1, NULL, 'book_request_submitted', 'Your book request has been submitted: asd', '{\"title\":\"asd\",\"author\":\"asd\",\"request_id\":\"556\"}', 0, '2026-02-15 01:37:32'),
(558, NULL, 'admin', 'ebook_request', 'New ebook request submitted: introduction to modern world', '{\"request_id\": 5, \"title\": \"introduction to modern world\", \"author\": \"mari\", \"requester_name\": \"System Admin\", \"requester_type\": \"staff\"}', 0, '2026-02-15 04:25:24'),
(559, 1, NULL, 'ebook_request_submitted', 'Your ebook request has been submitted: introduction to modern world', '{\"request_id\": 5, \"title\": \"introduction to modern world\", \"author\": \"mari\"}', 0, '2026-02-15 04:25:24'),
(560, NULL, 'admin', 'book_request', 'System Admin (admin) requested a new book: introduction to modern world by math', '{\"url\":\"\",\"requester_id\":1,\"requester_name\":\"System Admin\",\"requester_role\":\"admin\",\"requester_type\":\"staff\",\"title\":\"introduction to modern world\",\"author\":\"math\",\"isbn\":null,\"publisher\":\"thejoe\",\"year_published\":\"1999\",\"price\":\"200\",\"category\":\"mathemathics\",\"category_id\":null,\"description\":\"introduction to math\",\"reason\":\"in demand , looking for some students\",\"copies\":\"5\"}', 0, '2026-02-15 04:38:01'),
(561, 1, NULL, 'book_request_submitted', 'Your book request has been submitted: introduction to modern world', '{\"title\":\"introduction to modern world\",\"author\":\"math\",\"request_id\":\"560\"}', 0, '2026-02-15 04:38:01');

-- --------------------------------------------------------

--
-- Table structure for table `pagination_settings`
--

CREATE TABLE `pagination_settings` (
  `id` int(11) NOT NULL,
  `page_name` varchar(64) NOT NULL,
  `items_per_page` int(11) NOT NULL DEFAULT 10,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `pagination_settings`
--

INSERT INTO `pagination_settings` (`id`, `page_name`, `items_per_page`, `is_active`, `created_at`) VALUES
(1, 'library_attendance', 10, 1, '2026-01-07 10:10:07'),
(2, 'current_library', 10, 1, '2026-01-07 10:10:07'),
(3, 'student_list', 15, 1, '2026-01-07 10:10:07');

-- --------------------------------------------------------

--
-- Table structure for table `patrons`
--

CREATE TABLE `patrons` (
  `id` int(11) NOT NULL,
  `name` varchar(128) NOT NULL,
  `library_id` varchar(32) NOT NULL,
  `email` varchar(128) DEFAULT NULL,
  `phone` varchar(32) DEFAULT NULL,
  `semester` varchar(64) DEFAULT NULL,
  `department` varchar(128) DEFAULT NULL,
  `address` varchar(255) DEFAULT NULL,
  `membership_date` date DEFAULT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `patrons`
--

INSERT INTO `patrons` (`id`, `name`, `library_id`, `email`, `phone`, `semester`, `department`, `address`, `membership_date`, `status`, `created_at`, `updated_at`) VALUES
(8, 'yukki', '22121773', 'stephenviray1112@gmail.com', '09984319585', '2nd Sem', '42004 - Year 4th Year', NULL, '2026-01-03', 'active', '2026-01-03 10:53:56', NULL),
(10, 'daniiiiiii', '22121775', 'stephenviasdasdray12@gmail.com', '09984319585', '2nd Sem', '4204 - Year 4th Year', NULL, '2026-01-05', 'active', '2026-01-05 15:25:07', NULL),
(11, 'stephen kylasdasdasde viray', '123123123', 'asdasdasdasd@gmail.com', '09984319585', '2nd Sem', '4204 - Year 4th Year', NULL, '2026-01-06', 'active', '2026-01-05 16:22:50', NULL),
(12, 'abasola', '22018244', 'asdasdsad@asdasd.com', '09984319585', '1st Sem', '54204 - Year 2nd Year', NULL, '2026-01-26', 'active', '2026-01-26 10:36:55', NULL),
(13, 'kael', '22016112', 'iskibidimichael29@gmail.com', '09916222798', '2nd Sem', '4201 - Year 4th Year', NULL, '2026-02-14', 'active', '2026-02-14 15:47:59', NULL),
(14, 'Aaron Paul Alog', '22016109', 'martinaaron000@gmail.com', '09186012484', '1st Sem', 'BSIT-42018 - Year 4th Year', NULL, '2026-02-15', 'active', '2026-02-14 16:23:23', NULL),
(15, 'John Mullen C. Ganitano', '22016133', 'ganitanojm@gmail.com', '0905474743', '2nd Sem', 'BSOA-22013 - Year 2nd Year', NULL, '2026-02-15', 'active', '2026-02-14 17:35:48', NULL),
(16, 'Darwin Lavares', '20059485', 'darwinlavares@gmail.com', '09229403554', '2nd Sem', 'TEACHER - Year 4th Year', NULL, '2026-02-15', 'active', '2026-02-14 19:26:14', NULL),
(17, 'Marifel Laynesa', '240172', 'johnjohncasiquin@gmail.com', '09213325769', '2nd Sem', 'TEACHER - Year 4th Year', NULL, '2026-02-15', 'active', '2026-02-14 19:44:25', NULL),
(18, 'Richelyn Villasor', '23000981', 'richelynvillaasor@gmail.com', '091827736471', '2nd Sem', 'TEACHER - Year 4th Year', NULL, '2026-02-15', 'active', '2026-02-14 19:46:13', NULL),
(19, 'Mark A. Mendoza', '22013120', 'markmendoza@gmail.com', '09875564321', '1st Sem', 'BSCRIM-11012 - Year 1st Year', NULL, '2026-02-15', 'active', '2026-02-14 19:46:38', NULL),
(20, 'John Michael C. Callo', '22016212', 'johnmichaelcallo@gmail.com', '09886754321', '2nd Sem', 'BSIT-42012 - Year 4th Year', NULL, '2026-02-15', 'active', '2026-02-14 19:53:48', NULL),
(21, 'Lance C. Castro', '22012128', 'lancecastro@gmail.com', '09906787661', '1st Sem', 'BEED-42011 - Year 4th Year', NULL, '2026-02-15', 'active', '2026-02-14 19:54:02', NULL),
(22, 'Adrianne D. Abejo', '22012101', 'adrianneabejo@gmail.com', '09775643219', '2nd Sem', 'BSIT-4202 - Year 4th Year', NULL, '2026-02-15', 'active', '2026-02-14 19:54:30', NULL),
(23, 'Pete Christian D. Plaza', '2121321', 'petechristian@gmail.com', '09214536473', '2nd Sem', 'BSAIS-32011 - Year 3rd Year', NULL, '2026-02-15', 'active', '2026-02-14 19:55:33', NULL),
(24, 'Aaron Paul Alog', '22012121', 'aaronpaul@gmail.com', '09234326578', '1st Sem', 'BSOA-12011 - Year 1st Year', NULL, '2026-02-15', 'active', '2026-02-14 19:55:42', NULL),
(25, 'Earl Lawrenze C. Quimson', '22014119', 'renzquimson@gmail.com', '09678745321', '1st Sem', 'BSIT-32018 - Year 3rd Year', NULL, '2026-02-15', 'active', '2026-02-14 19:56:50', NULL),
(26, 'Rieca Angela S. Aquino', '22017119', 'angelaaquino@gmail.com', '09874562145', '2nd Sem', 'BSBA-42012 - Year 4th Year', NULL, '2026-02-15', 'active', '2026-02-14 19:57:03', NULL),
(27, 'Jamuel V. Velasco', '22016101', 'jamuelvelasco@gmail.com', '0928918993', '2nd Sem', 'BSIT-42018 - Year 4th Year', NULL, '2026-02-15', 'active', '2026-02-14 19:57:18', NULL),
(28, '1111', '1111', '1asdassssdf2@asd.asd', '09984319585', '1st Sem', '111 - Year 1st Year', NULL, '2026-02-16', 'active', '2026-02-16 10:04:25', NULL);

--
-- Triggers `patrons`
--
DELIMITER $$
CREATE TRIGGER `after_patron_insert` AFTER INSERT ON `patrons` FOR EACH ROW BEGIN
    INSERT INTO student_tokens (patron_id, library_id, tokens, last_token_date)
    VALUES (NEW.id, NEW.library_id, 0, NULL);
END
$$
DELIMITER ;
DELIMITER $$
CREATE TRIGGER `after_patron_update` AFTER UPDATE ON `patrons` FOR EACH ROW BEGIN
    IF OLD.library_id != NEW.library_id THEN
        UPDATE student_tokens 
        SET library_id = NEW.library_id 
        WHERE patron_id = NEW.id;
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `receipts`
--

CREATE TABLE `receipts` (
  `id` int(11) NOT NULL,
  `receipt_number` varchar(32) NOT NULL,
  `borrow_log_id` int(11) NOT NULL,
  `extension_request_id` int(11) DEFAULT NULL,
  `consolidated_receipt_id` int(11) DEFAULT NULL,
  `patron_id` int(11) NOT NULL,
  `total_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `extension_fee` decimal(10,2) DEFAULT 0.00,
  `late_fee` decimal(10,2) DEFAULT 0.00,
  `damage_fee` decimal(10,2) DEFAULT 0.00,
  `other_fees` decimal(10,2) DEFAULT 0.00,
  `paid_amount` decimal(10,2) DEFAULT 0.00,
  `payment_method` varchar(32) DEFAULT NULL,
  `payment_date` datetime DEFAULT NULL,
  `status` enum('pending','paid','cancelled') DEFAULT 'pending',
  `notes` text DEFAULT NULL,
  `pdf_path` varchar(255) DEFAULT NULL,
  `clearance_certificate_path` varchar(255) DEFAULT NULL,
  `certificate_generated` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `receipts`
--

INSERT INTO `receipts` (`id`, `receipt_number`, `borrow_log_id`, `extension_request_id`, `consolidated_receipt_id`, `patron_id`, `total_amount`, `extension_fee`, `late_fee`, `damage_fee`, `other_fees`, `paid_amount`, `payment_method`, `payment_date`, `status`, `notes`, `pdf_path`, `clearance_certificate_path`, `certificate_generated`, `created_at`, `updated_at`) VALUES
(83, 'BCP202602011089', 111, 21, NULL, 11, 70.00, 70.00, 0.00, 0.00, 0.00, 0.00, NULL, '2026-02-01 21:20:05', 'paid', NULL, '../receipts/bcp_receipt_extension_BCP202602011089_20260201_142005.pdf', NULL, 0, '2026-02-01 13:20:05', NULL),
(84, 'LDR202602017146', 0, NULL, NULL, 11, 400.00, 0.00, 0.00, 400.00, 0.00, 0.00, NULL, '2026-02-01 21:20:15', 'paid', 'Processed lost/damaged report #18', '../receipts/lost_damage_receipt_LDR202602017146_20260201_142015.pdf', NULL, 0, '2026-02-01 13:20:15', '2026-02-01 13:20:15'),
(85, 'REC202602015365', 111, NULL, NULL, 11, 400.00, 0.00, 0.00, 400.00, 0.00, 0.00, NULL, '2026-02-01 21:21:07', 'paid', NULL, '../receipts/receipt_REC202602015365_20260201_142107.pdf', NULL, 0, '2026-02-01 13:21:07', '2026-02-01 13:21:07'),
(86, 'BCP202602133907', 112, 22, NULL, 11, 70.00, 70.00, 0.00, 0.00, 0.00, 0.00, NULL, '2026-02-14 04:11:06', 'paid', NULL, '../receipts/bcp_receipt_extension_BCP202602133907_20260213_211106.pdf', NULL, 0, '2026-02-13 20:11:06', NULL),
(87, 'BCP202602144693', 113, 23, NULL, 13, 40.00, 40.00, 0.00, 0.00, 0.00, 0.00, NULL, '2026-02-15 02:48:21', 'paid', NULL, '../receipts/bcp_receipt_extension_BCP202602144693_20260214_184821.pdf', NULL, 0, '2026-02-14 18:48:21', NULL),
(88, 'REC202602145399', 113, NULL, NULL, 13, 0.00, 0.00, 0.00, 0.00, 0.00, 0.00, NULL, '2026-02-15 02:51:10', 'paid', NULL, '../receipts/receipt_REC202602145399_20260214_185110.pdf', NULL, 0, '2026-02-14 18:51:10', '2026-02-14 18:51:10'),
(89, 'BCP202602149241', 116, 24, NULL, 13, 50.00, 50.00, 0.00, 0.00, 0.00, 0.00, NULL, '2026-02-15 07:08:05', 'paid', NULL, '../receipts/bcp_receipt_extension_BCP202602149241_20260214_230805.pdf', NULL, 0, '2026-02-14 23:08:05', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `reservations`
--

CREATE TABLE `reservations` (
  `id` int(11) NOT NULL,
  `book_id` int(11) DEFAULT NULL,
  `book_copy_id` int(11) DEFAULT NULL,
  `patron_id` int(11) NOT NULL,
  `reserved_at` datetime NOT NULL DEFAULT current_timestamp(),
  `status` enum('pending','approved','fulfilled','cancelled','expired','declined') NOT NULL DEFAULT 'pending',
  `expiration_date` date DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `reason` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `reservation_type` enum('any_copy','specific_copy') NOT NULL DEFAULT 'any_copy'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `reservations`
--

INSERT INTO `reservations` (`id`, `book_id`, `book_copy_id`, `patron_id`, `reserved_at`, `status`, `expiration_date`, `notes`, `reason`, `created_at`, `updated_at`, `reservation_type`) VALUES
(165, 77, 371, 13, '2026-02-15 00:00:00', 'approved', '2026-02-22', '', NULL, '2026-02-14 23:04:26', '2026-02-14 23:06:59', 'any_copy'),
(166, 74, 333, 13, '2026-02-15 00:00:00', 'pending', '2026-02-22', '', NULL, '2026-02-14 23:47:31', NULL, 'any_copy');

-- --------------------------------------------------------

--
-- Table structure for table `settings`
--

CREATE TABLE `settings` (
  `key` varchar(64) NOT NULL,
  `value` varchar(255) NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `settings`
--

INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES
('borrow_period_days', '14', '2025-12-30 16:32:10'),
('damage_fee_general', '300', '2026-01-03 15:37:32'),
('damage_fee_paper_torn', '200', '2026-01-26 18:58:49'),
('damage_fee_percentage_minor', '10', '2026-02-13 12:43:07'),
('damage_fee_percentage_moderate', '25', '2026-02-13 12:43:07'),
('damage_fee_percentage_severe', '50', '2026-02-13 12:43:07'),
('damage_fee_percentage_total_loss', '100', '2026-02-13 12:43:07'),
('extension_fee_per_day', '10', '2026-01-26 12:30:08'),
('extension_max_days', '14', '2026-01-26 12:30:08'),
('extension_notice_days', '3', '2026-01-26 12:30:08'),
('fee_minor', '50', '2025-12-30 16:32:10'),
('fee_moderate', '200', '2025-12-30 16:32:10'),
('fee_severe', '1000', '2025-12-30 16:32:10'),
('late_fee_per_day', '10', '2025-12-30 16:32:10'),
('lost_book_threshold_days', '60', '2026-01-26 19:33:15'),
('max_extensions_per_book', '2', '2026-01-26 12:30:08'),
('overdue_fee_per_day', '30', '2026-01-03 15:37:32'),
('property_custodian_api_url', 'https://api.example.com/maintenance/report', '2026-02-13 12:43:07');

-- --------------------------------------------------------

--
-- Table structure for table `storage_books`
--

CREATE TABLE `storage_books` (
  `id` int(11) NOT NULL,
  `remote_id` int(11) NOT NULL COMMENT 'ID from remote API',
  `title` varchar(255) NOT NULL,
  `author` varchar(255) NOT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `category` varchar(128) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `publisher` varchar(128) DEFAULT NULL,
  `year_published` int(11) DEFAULT NULL,
  `price` decimal(10,2) DEFAULT 0.00,
  `description` text DEFAULT NULL,
  `cover_image` varchar(255) DEFAULT NULL,
  `cover_image_cache` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `total_copies` int(11) DEFAULT 0,
  `available_copies` int(11) DEFAULT 0,
  `sync_date` datetime NOT NULL DEFAULT current_timestamp(),
  `sync_id` varchar(64) NOT NULL COMMENT 'Group ID for sync batch',
  `imported` tinyint(1) DEFAULT 0,
  `imported_at` datetime DEFAULT NULL,
  `import_notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `storage_books`
--

INSERT INTO `storage_books` (`id`, `remote_id`, `title`, `author`, `isbn`, `category`, `category_id`, `publisher`, `year_published`, `price`, `description`, `cover_image`, `cover_image_cache`, `is_active`, `total_copies`, `available_copies`, `sync_date`, `sync_id`, `imported`, `imported_at`, `import_notes`, `created_at`, `updated_at`) VALUES
(1, 15, 'The Elements of Typographic Style', 'Robert Bringhurst', '9780881792126', NULL, 4, 'Hartley & Marks', 2012, 39.95, 'Definitive guide to typography, covering everything from letterforms to page layout.', NULL, NULL, 1, 3, 1, '2026-02-14 14:05:44', 'sync_books_699010b6f05b03.53039005', 0, NULL, NULL, '2026-02-14 06:05:44', NULL),
(2, 14, 'Cosmos', 'Carl Sagan', '9780345539434', NULL, 3, 'Ballantine Books', 2013, 19.99, 'Classic exploration of the universe and humanity\'s place within it, accompanying the award-winning TV series.', NULL, NULL, 1, 4, 2, '2026-02-14 14:05:44', 'sync_books_699010b6f05b03.53039005', 0, NULL, NULL, '2026-02-14 06:05:44', NULL),
(3, 13, 'Man\'s Search for Meaning', 'Viktor E. Frankl', '9780807014295', NULL, 2, 'Beacon Press', 2006, 14.99, 'Psychiatrist Viktor Frankl\'s memoir of survival in Nazi concentration camps and his psychological insights.', NULL, NULL, 1, 6, 4, '2026-02-14 14:05:44', 'sync_books_699010b6f05b03.53039005', 0, NULL, NULL, '2026-02-14 06:05:44', NULL),
(4, 12, 'Code: The Hidden Language of Computer Hardware and Software', 'Charles Petzold', '9780735611313', NULL, 1, 'Microsoft Press', 2000, 29.99, 'Fascinating exploration of how computers work, from Morse code to modern processors.', NULL, NULL, 1, 5, 3, '2026-02-14 14:05:44', 'sync_books_699010b6f05b03.53039005', 0, NULL, NULL, '2026-02-14 06:05:44', NULL),
(5, 10, 'Influence: The Psychology of Persuasion', 'Robert B. Cialdini', '9780061241895', NULL, 2, 'Harper Business', 2006, 17.99, 'Explores the psychology behind why people say \"yes\" and how to apply these principles ethically.', NULL, NULL, 1, 6, 4, '2026-02-14 14:05:44', 'sync_books_699010b6f05b03.53039005', 0, NULL, NULL, '2026-02-14 06:05:44', NULL),
(6, 9, 'The Selfish Gene', 'Richard Dawkins', '9780199291151', NULL, 3, 'Oxford University Press', 2006, 16.95, 'Revolutionary work on evolutionary biology that introduced the gene-centered view of evolution.', NULL, NULL, 1, 5, 3, '2026-02-14 14:05:44', 'sync_books_699010b6f05b03.53039005', 1, '2026-02-14 23:39:21', 'Imported to main catalog with ID: 55', '2026-02-14 06:05:44', '2026-02-14 15:39:21'),
(7, 7, 'The Innovators: How a Group of Hackers, Geniuses, and Geeks Created the Digital Revolution', 'Walter Isaacson', '9781476708690', NULL, 1, 'Simon & Schuster', 2014, 24.99, 'A narrative history of the digital revolution from Ada Lovelace to the present day.', NULL, NULL, 1, 8, 6, '2026-02-14 14:05:44', 'sync_books_699010b6f05b03.53039005', 0, NULL, NULL, '2026-02-14 06:05:44', NULL),
(8, 6, 'The Art of Computer Programming, Volume 1', 'Donald E. Knuth', '9780201896831', NULL, 1, 'Addison-Wesley Professional', 1997, 79.99, 'The first volume of Knuth\'s comprehensive work on algorithms and programming techniques, covering fundamental algorithms.', NULL, NULL, 1, 3, 1, '2026-02-14 14:05:44', 'sync_books_699010b6f05b03.53039005', 0, NULL, NULL, '2026-02-14 06:05:44', NULL),
(9, 5, 'A Brief History of Time', 'Stephen Hawking', '9780553380163', NULL, 3, 'Bantam Books', 1998, 18.99, 'Groundbreaking exploration of cosmology, black holes, and the nature of the universe, written for non-scientists.', NULL, NULL, 1, 6, 4, '2026-02-14 14:05:44', 'sync_books_699010b6f05b03.53039005', 1, '2026-02-14 23:43:25', 'Imported to main catalog with ID: 56', '2026-02-14 06:05:44', '2026-02-14 15:43:25'),
(10, 2, 'The Pragmatic Programmer: From Journeyman to Master', 'Andrew Hunt & David Thomas', '9780201616224', NULL, 1, 'Addison-Wesley', 1999, 49.99, 'A classic book on software development that covers topics from career advice to technical practices, helping programmers become more effective and pragmatic in their work.', NULL, NULL, 1, 5, 3, '2026-02-14 14:05:44', 'sync_books_699010b6f05b03.53039005', 1, '2026-02-15 03:11:31', 'Imported to main catalog with ID: 54', '2026-02-14 06:05:44', '2026-02-14 19:11:31');

-- --------------------------------------------------------

--
-- Table structure for table `storage_ebooks`
--

CREATE TABLE `storage_ebooks` (
  `id` int(11) NOT NULL,
  `remote_id` int(11) NOT NULL COMMENT 'ID from remote API',
  `title` varchar(255) NOT NULL,
  `author` varchar(255) NOT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `category_name` varchar(128) DEFAULT NULL,
  `publisher` varchar(128) DEFAULT NULL,
  `year_published` int(11) DEFAULT NULL,
  `price` decimal(10,2) DEFAULT 0.00,
  `description` text DEFAULT NULL,
  `cover_image` varchar(255) DEFAULT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `file_format` varchar(32) DEFAULT 'pdf',
  `file_size` int(11) DEFAULT 0,
  `file_size_formatted` varchar(32) DEFAULT NULL,
  `file_url` varchar(255) DEFAULT NULL,
  `access_type` enum('free','restricted') DEFAULT 'restricted',
  `access_duration_days` int(11) DEFAULT 7,
  `view_only` tinyint(1) DEFAULT 0,
  `allow_download` tinyint(1) DEFAULT 1,
  `download_count` int(11) DEFAULT 0,
  `view_count` int(11) DEFAULT 0,
  `is_active` tinyint(1) DEFAULT 1,
  `sync_date` datetime NOT NULL DEFAULT current_timestamp(),
  `sync_id` varchar(64) NOT NULL COMMENT 'Group ID for sync batch',
  `imported` tinyint(1) DEFAULT 0,
  `imported_at` datetime DEFAULT NULL,
  `import_notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `storage_ebooks`
--

INSERT INTO `storage_ebooks` (`id`, `remote_id`, `title`, `author`, `isbn`, `category_id`, `category_name`, `publisher`, `year_published`, `price`, `description`, `cover_image`, `file_path`, `file_format`, `file_size`, `file_size_formatted`, `file_url`, `access_type`, `access_duration_days`, `view_only`, `allow_download`, `download_count`, `view_count`, `is_active`, `sync_date`, `sync_id`, `imported`, `imported_at`, `import_notes`, `created_at`, `updated_at`) VALUES
(1, 1, '111111', '111111', '111111', 1, 'Information Technology', '111111', 1999, 800.00, '111111', NULL, 'uploads/ebooks/1770833591_1770654787_698a0c43c2f5e_Pastil_Report.pdf', 'pdf', 135616, '132.44 KB', 'http://qcprotektado.com/uploads/ebooks/1770833591_1770654787_698a0c43c2f5e_Pastil_Report.pdf', 'restricted', 7, 0, 1, 0, 0, 1, '2026-02-14 14:15:54', 'sync_ebooks_6990131a797215.90538274', 0, NULL, NULL, '2026-02-14 06:15:54', NULL),
(2, 2, 'ksadia', 'kasdiajd', 'sdaijdijwdijwd', 5, 'Business & Economics', 'dawdadsada', 1991, 23122.00, 'dsadawdasdawd', NULL, 'uploads/ebooks/1771083978_tanginamojam.pdf', 'pdf', 197319, '192.69 KB', 'http://qcprotektado.com/uploads/ebooks/1771083978_tanginamojam.pdf', 'restricted', 7, 0, 1, 0, 0, 1, '2026-02-14 23:46:40', 'sync_ebooks_699098e0c5da97.27745984', 1, '2026-02-14 23:46:51', 'Imported to main catalog with ID: 32', '2026-02-14 15:46:40', '2026-02-14 15:46:51');

-- --------------------------------------------------------

--
-- Table structure for table `storage_requests`
--

CREATE TABLE `storage_requests` (
  `id` int(11) NOT NULL,
  `request_id` varchar(64) NOT NULL,
  `type` enum('book','ebook','item') NOT NULL,
  `remote_id` varchar(64) DEFAULT NULL,
  `title` varchar(255) NOT NULL,
  `author` varchar(255) NOT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `publisher` varchar(128) DEFAULT NULL,
  `year_published` int(11) DEFAULT NULL,
  `price` decimal(10,2) DEFAULT 0.00,
  `description` text DEFAULT NULL,
  `cover_image` varchar(255) DEFAULT NULL,
  `quantity` int(11) NOT NULL DEFAULT 1,
  `reason` text DEFAULT NULL,
  `requested_by` int(11) DEFAULT NULL,
  `requested_by_role` varchar(32) DEFAULT NULL,
  `status` enum('pending','approved','rejected','imported') NOT NULL DEFAULT 'pending',
  `custodian_status` enum('pending','received','processing','completed') DEFAULT 'pending',
  `custodian_notes` text DEFAULT NULL,
  `custodian_updated_at` datetime DEFAULT NULL,
  `approved_by` int(11) DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `rejection_reason` text DEFAULT NULL,
  `imported_at` datetime DEFAULT NULL,
  `imported_id` int(11) DEFAULT NULL COMMENT 'ID in main catalog',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `storage_requests`
--

INSERT INTO `storage_requests` (`id`, `request_id`, `type`, `remote_id`, `title`, `author`, `isbn`, `publisher`, `year_published`, `price`, `description`, `cover_image`, `quantity`, `reason`, `requested_by`, `requested_by_role`, `status`, `custodian_status`, `custodian_notes`, `custodian_updated_at`, `approved_by`, `approved_at`, `rejection_reason`, `imported_at`, `imported_id`, `created_at`, `updated_at`) VALUES
(14, 'REQ-6990E23343E59', 'book', '14', 'Cosmos', 'Carl Sagan', '9780345539434', 'Ballantine Books', 2013, 19.99, 'Classic exploration of the universe and humanity\'s place within it, accompanying the award-winning TV series.', NULL, 1, 'asdasd', NULL, NULL, 'imported', 'completed', '', '2026-02-15 05:13:01', NULL, NULL, NULL, '2026-02-15 05:13:07', 67, '2026-02-14 20:59:31', '2026-02-14 21:13:07'),
(15, 'REQ-6990E5F3DD6CC', 'book', '5', 'A Brief History of Time', 'Stephen Hawking', '9780553380163', 'Bantam Books', 1998, 18.99, 'Groundbreaking exploration of cosmology, black holes, and the nature of the universe, written for non-scientists.', NULL, 3, 'kl;mkolm', NULL, NULL, 'imported', 'completed', '', '2026-02-15 05:15:43', NULL, NULL, NULL, '2026-02-15 05:15:56', 64, '2026-02-14 21:15:31', '2026-02-14 21:15:56'),
(16, 'REQ-6990E66497FC5', 'book', '6', 'The Art of Computer Programming, Volume 1', 'Donald E. Knuth', '9780201896831', 'Addison-Wesley Professional', 1997, 79.99, 'The first volume of Knuth\'s comprehensive work on algorithms and programming techniques, covering fundamental algorithms.', NULL, 2, 'assadas', NULL, NULL, 'imported', 'completed', '', '2026-02-15 05:17:29', NULL, NULL, NULL, '2026-02-15 05:17:35', 68, '2026-02-14 21:17:24', '2026-02-14 21:17:35'),
(17, 'REQ-6990E6B73F41B', 'ebook', '6', 'Silent Light', 'Kate Genet', '9879786876', 'adam', 2002, 700.00, 'Desperately needing to lick her wounds, Michaela travels to the lake house. Being alone however does not seem to be what\'s happening.', NULL, 1, '321', NULL, NULL, 'imported', 'completed', '', '2026-02-15 05:18:54', NULL, NULL, NULL, '2026-02-15 05:36:28', 33, '2026-02-14 21:18:47', '2026-02-14 21:36:28'),
(18, 'REQ-6990EEE85F4F1', 'ebook', '5', 'Three Wishes', 'Bradley Pearce', '98769864434', 'adam the great', 1998, 600.00, 'A Jinn grants three wishes to The Ravens sound engineer and manager, Terry. But they that go awry, as all wishes do. A free download from Obooko.\r\n\r\nThe Ravens, a rock band on the verge of discovery, have a performance that ends in a complete train wreck. Crushing the hopes and dreams of their sound engineer and manager, Terry. A Jinn grants him three wishes that go awry, as all wishes do. And he finds himself stubbornly reliving the past four weeks over, and over, and over again. Julie busks in the Waterloo Underground with vague memories of a strange recurring dream. It’s a love story, but it’s complicated. Card players trapped in purgatory. One waiting for a way out. Terry appears at the door. You have to be in to win. So, are you in, or are you out?\r\n\r\nExcerpt:\r\n\r\nLarge rectangle glass eyes blinked music from inside the Clissold Arms. Spilling its colored tears over the sidewalk outside.\r\n\r\nBoom! Boom! Boom! Boom! Inadequate speakers pounded at glazed eyed ravens twitching to the rock anthem.\r\n\r\nTerry presses a hand against a headset, frantically trying to balance the sounds flooding his senses. Without warning a feedback shrieks from the speakers causing some ravens to shriek back in protest.\r\nGareth looks up from a guitar riff to the Terry behind the console.', NULL, 2, 'adam', NULL, NULL, 'imported', 'completed', '', '2026-02-15 05:53:54', NULL, NULL, NULL, '2026-02-15 05:55:09', 34, '2026-02-14 21:53:44', '2026-02-14 21:55:09'),
(19, 'REQ-6990F270393B9', 'book', '13', 'Man\'s Search for Meaning', 'Viktor E. Frankl', '9780807014295', 'Beacon Press', 2006, 14.99, 'Psychiatrist Viktor Frankl\'s memoir of survival in Nazi concentration camps and his psychological insights.', NULL, 1, 'hjg', NULL, NULL, 'imported', 'completed', '', '2026-02-15 06:08:53', NULL, NULL, NULL, '2026-02-15 06:55:11', 53, '2026-02-14 22:08:48', '2026-02-14 22:55:11'),
(20, 'REQ-6990FD3C7AECD', 'book', '15', 'The Elements of Typographic Style', 'Robert Bringhurst', '9780881792126', 'Hartley & Marks', 2012, 39.95, 'Definitive guide to typography, covering everything from letterforms to page layout.', NULL, 5, 'FOR STUDENTS RESEARCH\r\n', NULL, NULL, 'approved', 'processing', '', '2026-02-15 12:23:35', NULL, NULL, NULL, NULL, NULL, '2026-02-14 22:54:52', '2026-02-15 04:23:35'),
(21, 'REQ-6990FD7E36035', 'ebook', '9', 'Zero Revolution', 'Ryan Gerard', '8347929392423', 'mullenalog', 1789, 300.00, 'Imagine you are a racecar driver. You must tune your engine for the big race. Unfortunately, you only have a little air in your tires. You may be able to start the race, and even make a few laps. But ... eventually, time will take its toll and it will become impossible to win the race. Currently, math can describe many interesting characteristics of our world, but when it comes to certain operations it simply crashes and burns.', NULL, 7, 'FOR STUDENT REQUEST ', NULL, NULL, 'approved', 'processing', '', '2026-02-15 12:22:15', NULL, NULL, NULL, NULL, NULL, '2026-02-14 22:55:58', '2026-02-15 04:22:15'),
(22, 'REQ-69910AA12940F', 'item', '21', 'Wooden Bookshelf', 'N/A', NULL, NULL, NULL, 0.00, 'Double-sided wooden bookshelf, 6 shelves', NULL, 1, 'asdasd', NULL, NULL, 'imported', 'processing', '', '2026-02-15 08:03:50', NULL, NULL, NULL, '2026-02-15 08:20:45', 17, '2026-02-14 23:52:01', '2026-02-15 00:20:45'),
(23, 'REQ-6991127FE4A96', 'item', '21', 'Wooden Bookshelf', 'N/A', NULL, NULL, NULL, 0.00, 'Double-sided wooden bookshelf, 6 shelves', NULL, 1, '44', NULL, NULL, 'imported', 'processing', '', '2026-02-15 08:32:09', NULL, NULL, NULL, '2026-02-15 08:32:14', 18, '2026-02-15 00:25:35', '2026-02-15 00:32:14'),
(24, 'REQ-6991166E64EA5', 'book', '2', 'The Pragmatic Programmer: From Journeyman to Master', 'Andrew Hunt & David Thomas', '9780201616224', 'Addison-Wesley', 1999, 49.99, 'A classic book on software development that covers topics from career advice to technical practices, helping programmers become more effective and pragmatic in their work.', NULL, 1, '1231\r\n', NULL, NULL, 'imported', 'completed', '', '2026-02-15 08:42:40', NULL, NULL, NULL, '2026-02-15 12:45:40', 54, '2026-02-15 00:42:22', '2026-02-15 04:45:40'),
(25, 'REQ-69911712925AB', 'item', '21', 'Wooden Bookshelf', 'N/A', NULL, NULL, NULL, 0.00, 'Double-sided wooden bookshelf, 6 shelves', NULL, 1, '123', NULL, NULL, 'imported', 'processing', '', '2026-02-15 08:45:20', NULL, NULL, NULL, '2026-02-15 08:45:34', 19, '2026-02-15 00:45:06', '2026-02-15 00:45:34'),
(26, 'REQ-69914B2450123', 'book', '12', 'Code: The Hidden Language of Computer Hardware and Software', 'Charles Petzold', '9780735611313', 'Microsoft Press', 2000, 29.99, 'Fascinating exploration of how computers work, from Morse code to modern processors.', NULL, 2, 'some students are looking for this book', NULL, NULL, 'pending', 'pending', NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-02-15 04:27:16', NULL),
(27, 'REQ-69914B44B399E', 'ebook', '12', ' Off the carousel', 'Girish Menon', '83475737534', 'reyofcourse', 1789, 800.00, 'Girish Menon\'s narrative of the events and challenges behind the making of twenty-one of his most treasured travel photographs.', NULL, 1, 'in demand for students', NULL, NULL, 'pending', 'pending', NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-02-15 04:27:48', NULL),
(28, 'REQ-69914EA5214E9', 'item', '28', 'Projector', 'N/A', NULL, NULL, NULL, 0.00, 'HDMI/LCD projector for library sessions', NULL, 1, 'for presentations', NULL, NULL, 'pending', 'pending', NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-02-15 04:42:13', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `storage_sync_categories`
--

CREATE TABLE `storage_sync_categories` (
  `id` int(11) NOT NULL,
  `storage_category_name` varchar(128) NOT NULL,
  `local_category_id` int(11) NOT NULL,
  `auto_map` tinyint(1) DEFAULT 0 COMMENT 'Whether to auto-map this category during sync',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `storage_sync_categories`
--

INSERT INTO `storage_sync_categories` (`id`, `storage_category_name`, `local_category_id`, `auto_map`, `created_at`, `updated_at`) VALUES
(1, 'Information Technology', 1, 1, '2026-02-12 19:14:07', NULL),
(2, 'Computer Science', 1, 1, '2026-02-12 19:14:07', NULL),
(3, 'Programming', 1, 1, '2026-02-12 19:14:07', NULL),
(4, 'Psychology', 2, 1, '2026-02-12 19:14:07', NULL),
(5, 'Science', 3, 1, '2026-02-12 19:14:07', NULL),
(6, 'Arts', 4, 1, '2026-02-12 19:14:07', NULL),
(7, 'Literature', 4, 1, '2026-02-12 19:14:07', NULL),
(8, 'Business', 5, 1, '2026-02-12 19:14:07', NULL),
(9, 'Economics', 5, 1, '2026-02-12 19:14:07', NULL),
(10, 'Engineering', 6, 1, '2026-02-12 19:14:07', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `student_tokens`
--

CREATE TABLE `student_tokens` (
  `id` int(11) NOT NULL,
  `patron_id` int(11) NOT NULL,
  `library_id` varchar(32) NOT NULL,
  `tokens` int(11) NOT NULL DEFAULT 0,
  `last_token_date` date DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `student_tokens`
--

INSERT INTO `student_tokens` (`id`, `patron_id`, `library_id`, `tokens`, `last_token_date`, `created_at`, `updated_at`) VALUES
(1, 11, '123123123', 1, '2026-01-30', '2026-01-30 18:07:17', '2026-02-01 09:14:14'),
(2, 13, '22016112', 2, '2026-02-14', '2026-02-14 15:47:59', '2026-02-14 23:10:13'),
(3, 14, '22016109', 0, NULL, '2026-02-14 16:23:23', NULL),
(4, 15, '22016133', 1, '2026-02-15', '2026-02-14 17:35:48', '2026-02-15 06:24:02'),
(5, 16, '20059485', 0, NULL, '2026-02-14 19:26:14', NULL),
(6, 17, '240172', 0, NULL, '2026-02-14 19:44:25', NULL),
(7, 18, '23000981', 0, NULL, '2026-02-14 19:46:13', NULL),
(8, 19, '22013120', 0, NULL, '2026-02-14 19:46:38', NULL),
(9, 20, '22016212', 0, NULL, '2026-02-14 19:53:48', NULL),
(10, 21, '22012128', 0, NULL, '2026-02-14 19:54:02', NULL),
(11, 22, '22012101', 0, NULL, '2026-02-14 19:54:30', NULL),
(12, 23, '2121321', 0, NULL, '2026-02-14 19:55:33', NULL),
(13, 24, '22012121', 0, NULL, '2026-02-14 19:55:42', NULL),
(14, 25, '22014119', 0, NULL, '2026-02-14 19:56:50', NULL),
(15, 26, '22017119', 0, NULL, '2026-02-14 19:57:03', NULL),
(16, 27, '22016101', 0, NULL, '2026-02-14 19:57:18', NULL),
(17, 28, '1111', 0, NULL, '2026-02-16 10:04:25', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `synced_items`
--

CREATE TABLE `synced_items` (
  `id` int(11) NOT NULL,
  `remote_id` int(11) NOT NULL,
  `item_code` varchar(64) NOT NULL,
  `item_name` varchar(255) NOT NULL,
  `item_type` varchar(50) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `category_name` varchar(128) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `brand` varchar(128) DEFAULT NULL,
  `model` varchar(128) DEFAULT NULL,
  `serial_number` varchar(128) DEFAULT NULL,
  `purchase_date` date DEFAULT NULL,
  `purchase_price` decimal(10,2) DEFAULT 0.00,
  `current_value` decimal(10,2) DEFAULT 0.00,
  `condition` varchar(50) DEFAULT 'good',
  `location_section` varchar(50) DEFAULT NULL,
  `location_room` varchar(100) DEFAULT NULL,
  `location_details` text DEFAULT NULL,
  `status` varchar(50) DEFAULT 'available',
  `quantity` int(11) DEFAULT 1,
  `available_quantity` int(11) DEFAULT 1,
  `last_maintenance_date` date DEFAULT NULL,
  `next_maintenance_date` date DEFAULT NULL,
  `depreciation_rate` decimal(5,2) DEFAULT 0.00,
  `warranty_expiry` date DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `last_sync` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `synced_items`
--

INSERT INTO `synced_items` (`id`, `remote_id`, `item_code`, `item_name`, `item_type`, `category_id`, `category_name`, `description`, `brand`, `model`, `serial_number`, `purchase_date`, `purchase_price`, `current_value`, `condition`, `location_section`, `location_room`, `location_details`, `status`, `quantity`, `available_quantity`, `last_maintenance_date`, `next_maintenance_date`, `depreciation_rate`, `warranty_expiry`, `notes`, `last_sync`, `created_at`, `updated_at`) VALUES
(1, 40, 'LIB-ELEC-007', 'WiFi Extender', 'electronics', 3, 'Computer Equipment', 'Dual-band WiFi extender for library', 'TP-Link', 'RE650', 'WFEXT123', '2023-04-25', 2800.00, 2700.00, 'excellent', 'H', 'Room 120', 'Ceiling mounted', 'in_use', 1, 1, '2023-10-25', '2024-10-25', 2.00, '2024-04-25', 'Improves WiFi coverage', '2026-02-15 06:57:05', '2026-02-14 09:48:36', '2026-02-14 22:57:05'),
(2, 38, 'LIB-EQP-004', 'Paper Shredder', 'equipment', 2, 'Chairs', 'Cross-cut shredder for confidential documents', 'Fellowes', 'Powershred 99Ci', 'SHRD45678', '2023-01-05', 5500.00, 5300.00, 'good', 'F', 'Room 118', 'Staff office', 'in_use', 1, 1, '2023-07-05', '2024-07-05', 4.00, '2024-01-05', 'For shredding old records', '2026-02-15 06:57:05', '2026-02-14 09:48:36', '2026-02-15 04:42:47'),
(3, 37, 'LIB-FUR-005', 'Library Step Stool', 'furniture', 1, 'Study Tables', 'Rolling step stool with handle', 'Hertz', 'RollStool', '', '2023-03-10', 1500.00, 1450.00, 'good', 'E', 'Room 117', 'High shelf area', 'in_use', 2, 2, '2023-09-10', '2024-09-10', 2.00, NULL, 'For reaching high shelves', '2026-02-15 06:57:05', '2026-02-14 09:48:36', '2026-02-14 22:57:05'),
(4, 36, 'LIB-OTHER-004', 'Bookend Set', 'other', 4, 'Audio-Visual', 'Metal bookends, set of 10', 'OfficePro', 'BE10', NULL, '2023-07-15', 800.00, 800.00, 'new', 'D', 'Room 116', 'Shelf B2', 'in_use', 10, 10, NULL, NULL, 0.00, NULL, 'For organizing shelves', '2026-02-15 06:57:05', '2026-02-14 09:48:36', '2026-02-15 00:46:44'),
(5, 35, 'LIB-OTHER-003', 'Book Return Bin', 'other', 4, 'Audio-Visual', 'Stainless steel book return bin on wheels', 'Librarian\'s Choice', 'BRB-1', 'BRB901234', '2022-10-10', 4200.00, 3900.00, 'good', 'C', 'Room 115', 'Near entrance', 'in_use', 1, 1, '2023-10-10', '2024-10-10', 5.00, NULL, 'For after-hours returns', '2026-02-15 06:57:05', '2026-02-14 09:48:36', '2026-02-15 00:46:37'),
(6, 34, 'LIB-OTHER-002', 'Book Display Stand', 'other', 4, 'Audio-Visual', 'Rotating book display rack', 'DisplayPro', 'Rotate360', 'DS789123', '2023-05-30', 3800.00, 3700.00, 'excellent', 'B', 'Room 114', 'Children\'s section', 'in_use', 2, 2, '2023-11-30', '2024-11-30', 3.00, NULL, 'For featured books', '2026-02-15 06:57:05', '2026-02-14 09:48:36', '2026-02-15 00:46:32'),
(7, 33, 'LIB-OTHER-001', 'Whiteboard', 'other', 4, 'Audio-Visual', 'Magnetic whiteboard 4x6 ft', 'Quartet', 'Magnetic', 'WB456123', '2023-02-28', 2500.00, 2400.00, 'good', 'A', 'Room 113', 'Front wall', 'in_use', 1, 1, '2023-08-28', '2024-08-28', 2.00, NULL, 'For instruction and announcements', '2026-02-15 06:57:05', '2026-02-14 09:48:36', '2026-02-15 00:46:28'),
(8, 31, 'LIB-ELEC-004', 'Printer', 'electronics', 3, 'Computer Equipment', 'Multifunction laser printer', 'Brother', 'MFC-L8900', 'PRT678901', '2022-12-01', 15000.00, 13000.00, 'good', 'K', 'Room 111', 'Near staff area', 'in_use', 1, 1, '2023-12-01', '2024-12-01', 10.00, '2024-12-01', 'For printing and copying', '2026-02-15 06:57:05', '2026-02-14 09:48:36', '2026-02-15 00:46:24'),
(9, 29, 'LIB-ELEC-002', 'Desktop Computer', 'electronics', 3, 'Computer Equipment', 'All-in-one PC for library catalog search', 'Dell', 'OptiPlex 7480', 'DLPC78901', '2023-06-05', 32000.00, 30000.00, 'new', 'I', 'Room 109', 'Search area', 'in_use', 3, 3, NULL, '2024-06-05', 5.00, '2025-06-05', 'For student OPAC access', '2026-02-15 06:57:05', '2026-02-14 09:48:36', '2026-02-15 00:46:19'),
(10, 28, 'LIB-ELEC-001', 'Projector', 'electronics', 3, 'Computer Equipment', 'HDMI/LCD projector for library sessions', 'Epson', 'EB-X41', 'PRJ123456', '2022-09-12', 22000.00, 18000.00, 'good', 'H', 'Room 108', 'Ceiling mounted', 'in_use', 1, 1, '2023-09-12', '2024-09-12', 12.00, '2024-09-12', 'Used for presentations', '2026-02-15 06:57:05', '2026-02-14 09:48:36', '2026-02-14 23:43:30'),
(11, 27, 'LIB-EQP-003', 'Book Cart', 'equipment', 8, 'Study Carrels', 'Metal book cart with 3 shelves', 'Luxor', 'BC-3S', 'BC456789', '2023-03-15', 2800.00, 2700.00, 'excellent', 'G', 'Room 107', 'Aisle 1', 'in_use', 3, 3, '2024-01-05', '2025-01-05', 4.00, NULL, 'For transporting books', '2026-02-15 06:57:05', '2026-02-14 09:48:36', '2026-02-14 23:43:23'),
(12, 24, 'LIB-FUR-004', 'Magazine Rack', 'furniture', 1, 'Study Tables', 'Wall-mounted magazine display rack', 'Safco', 'MagRack', NULL, '2023-07-01', 1200.00, 1150.00, 'new', 'D', 'Room 104', 'Near entrance', 'in_use', 1, 1, NULL, NULL, 3.00, NULL, 'Displays latest magazines', '2026-02-15 06:57:05', '2026-02-14 09:48:36', '2026-02-14 23:43:14'),
(13, 23, 'LIB-FUR-003', 'Office Chair', 'furniture', 1, 'Study Tables', 'Ergonomic mesh chair with armrests', 'Sihoo', 'M18', NULL, '2023-02-14', 2200.00, 2100.00, 'excellent', 'C', 'Room 103', 'Staff section', 'in_use', 6, 6, '2024-02-10', '2025-02-10', 5.00, NULL, 'For library staff', '2026-02-15 06:57:05', '2026-02-14 09:48:36', '2026-02-14 23:43:03'),
(14, 22, 'LIB-FUR-002', 'Study Table', 'furniture', 1, 'Study Tables', 'Rectangular wooden study table, 6-seater', 'Herman Miller', 'StudyPro', NULL, '2022-08-20', 8500.00, 7200.00, 'good', 'B', 'Room 102', 'Center of room', 'in_use', 4, 4, '2023-12-10', '2024-12-10', 8.00, NULL, 'For student reading area', '2026-02-15 06:57:05', '2026-02-14 09:48:36', '2026-02-14 23:42:48'),
(19, 21, 'LIB-FUR-001', 'Wooden Bookshelf', 'furniture', 1, 'Study Tables', 'Double-sided wooden bookshelf, 6 shelves', 'IKEA', 'BILLY', NULL, '2023-05-10', 3500.00, 3200.00, 'good', 'A', 'Room 101', 'Left corner near window', 'in_use', 1, 1, '2024-01-15', '2025-01-15', 5.00, NULL, 'Used for general fiction collection', NULL, '2026-02-15 00:45:34', '2026-02-15 00:45:53');

-- --------------------------------------------------------

--
-- Table structure for table `sync_logs`
--

CREATE TABLE `sync_logs` (
  `id` int(11) NOT NULL,
  `sync_id` varchar(64) NOT NULL,
  `sync_type` enum('books','ebooks','items','all') NOT NULL,
  `source_url` varchar(255) NOT NULL,
  `status` enum('pending','in_progress','completed','failed','partial') NOT NULL DEFAULT 'pending',
  `records_fetched` int(11) DEFAULT 0,
  `books_fetched` int(11) DEFAULT 0,
  `ebooks_fetched` int(11) DEFAULT 0,
  `items_fetched` int(11) DEFAULT 0,
  `records_imported` int(11) DEFAULT 0,
  `books_imported` int(11) DEFAULT 0,
  `ebooks_imported` int(11) DEFAULT 0,
  `items_imported` int(11) DEFAULT 0,
  `error_message` text DEFAULT NULL,
  `response_time_ms` int(11) DEFAULT NULL,
  `started_at` datetime NOT NULL DEFAULT current_timestamp(),
  `completed_at` datetime DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `sync_logs`
--

INSERT INTO `sync_logs` (`id`, `sync_id`, `sync_type`, `source_url`, `status`, `records_fetched`, `books_fetched`, `ebooks_fetched`, `items_fetched`, `records_imported`, `books_imported`, `ebooks_imported`, `items_imported`, `error_message`, `response_time_ms`, `started_at`, `completed_at`, `created_by`, `created_at`) VALUES
(1, 'sync_books_699010b6f05b03.53039005', 'books', 'https://qcprotektado.com/api/books.php', 'completed', 10, 10, 0, 0, 10, 10, 0, 0, NULL, 1070, '2026-02-14 14:05:42', '2026-02-14 14:05:44', NULL, '2026-02-14 06:05:42'),
(2, 'sync_books_69901315759070.91645082', 'books', 'https://qcprotektado.com/api/books.php', 'completed', 10, 10, 0, 0, 0, 0, 0, 0, NULL, 1102, '2026-02-14 14:15:49', '2026-02-14 14:15:50', NULL, '2026-02-14 06:15:49'),
(3, 'sync_ebooks_6990131a797215.90538274', 'ebooks', 'https://qcprotektado.com/api/ebooks.php', 'completed', 1, 0, 1, 0, 1, 0, 1, 0, NULL, 367, '2026-02-14 14:15:54', '2026-02-14 14:15:54', NULL, '2026-02-14 06:15:54'),
(4, 'sync_books_69903090bc42f4.52492476', 'books', 'https://qcprotektado.com/api/books.php', 'completed', 10, 10, 0, 0, 0, 0, 0, 0, NULL, 580, '2026-02-14 16:21:36', '2026-02-14 16:21:37', NULL, '2026-02-14 08:21:36'),
(5, 'sync_ebooks_69903091568951.43998081', 'ebooks', 'https://qcprotektado.com/api/ebooks.php', 'completed', 1, 0, 1, 0, 0, 0, 0, 0, NULL, 367, '2026-02-14 16:21:37', '2026-02-14 16:21:37', NULL, '2026-02-14 08:21:37'),
(6, 'sync_books_699033d9bce0f4.11877037', 'books', 'https://qcprotektado.com/api/books.php', 'completed', 10, 10, 0, 0, 0, 0, 0, 0, NULL, 1158, '2026-02-14 16:35:37', '2026-02-14 16:35:38', NULL, '2026-02-14 08:35:37'),
(7, 'sync_ebooks_699033dae45487.68413719', 'ebooks', 'https://qcprotektado.com/api/ebooks.php', 'completed', 1, 0, 1, 0, 0, 0, 0, 0, NULL, 340, '2026-02-14 16:35:38', '2026-02-14 16:35:39', NULL, '2026-02-14 08:35:38'),
(8, 'sync_books_69903f5d6ac741.20396686', 'books', 'https://qcprotektado.com/api/books.php', 'completed', 10, 10, 0, 0, 0, 0, 0, 0, NULL, 1047, '2026-02-14 17:24:45', '2026-02-14 17:24:46', NULL, '2026-02-14 09:24:45'),
(9, 'sync_ebooks_69903f5e7783a3.19025269', 'ebooks', 'https://qcprotektado.com/api/ebooks.php', 'completed', 1, 0, 1, 0, 0, 0, 0, 0, NULL, 346, '2026-02-14 17:24:46', '2026-02-14 17:24:46', NULL, '2026-02-14 09:24:46'),
(10, 'sync_items_699044f3612703.55385740', 'items', 'https://qcprotektado.com/api/items.php', 'completed', 15, 0, 0, 15, 15, 0, 0, 15, NULL, 1133, '2026-02-14 17:48:35', '2026-02-14 17:48:36', NULL, '2026-02-14 09:48:35'),
(11, 'sync_items_69905836bef4c0.35525918', 'items', 'https://qcprotektado.com/api/items.php', 'completed', 15, 0, 0, 15, 15, 0, 0, 15, NULL, 1123, '2026-02-14 19:10:46', '2026-02-14 19:10:47', NULL, '2026-02-14 11:10:46'),
(12, 'sync_items_699058a9f288a2.73263653', 'items', 'https://qcprotektado.com/api/items.php', 'completed', 16, 0, 0, 16, 16, 0, 0, 16, NULL, 421, '2026-02-14 19:12:41', '2026-02-14 19:12:42', NULL, '2026-02-14 11:12:41'),
(13, 'sync_ebooks_699098e0c5da97.27745984', 'ebooks', 'https://qcprotektado.com/api/ebooks.php', 'completed', 2, 0, 2, 0, 1, 0, 1, 0, NULL, 38, '2026-02-14 23:46:40', '2026-02-14 23:46:40', NULL, '2026-02-14 15:46:40'),
(14, 'sync_items_69909a867a2572.68459045', 'items', 'https://qcprotektado.com/api/items.php', 'completed', 15, 0, 0, 15, 15, 0, 0, 15, NULL, 67, '2026-02-14 23:53:42', '2026-02-14 23:53:42', NULL, '2026-02-14 15:53:42'),
(15, 'sync_items_6990fdc0ed4087.75807560', 'items', 'https://qcprotektado.com/api/items.php', 'completed', 15, 0, 0, 15, 15, 0, 0, 15, NULL, 42, '2026-02-15 06:57:04', '2026-02-15 06:57:05', NULL, '2026-02-14 22:57:04');

-- --------------------------------------------------------

--
-- Table structure for table `token_extension_requests`
--

CREATE TABLE `token_extension_requests` (
  `id` int(11) NOT NULL,
  `borrow_log_id` int(11) NOT NULL,
  `patron_id` int(11) NOT NULL,
  `book_copy_id` int(11) NOT NULL,
  `tokens_spent` int(11) NOT NULL,
  `extension_days` int(11) NOT NULL DEFAULT 7,
  `old_due_date` date NOT NULL,
  `new_due_date` date NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Triggers `token_extension_requests`
--
DELIMITER $$
CREATE TRIGGER `after_token_extension_insert` AFTER INSERT ON `token_extension_requests` FOR EACH ROW BEGIN
    -- Update the borrow log's due date
    UPDATE borrow_logs 
    SET due_date = NEW.new_due_date,
        extension_attempts = extension_attempts + 1,
        last_extension_date = CURDATE(),
        updated_at = NOW()
    WHERE id = NEW.borrow_log_id;
    
    -- Log the transaction
    INSERT INTO copy_transactions (book_copy_id, transaction_type, from_status, to_status, notes)
    VALUES (NEW.book_copy_id, 'token_extension_approved', 
            CONCAT('Due: ', NEW.old_due_date), 
            CONCAT('Extended to: ', NEW.new_due_date),
            CONCAT('Extended using ', NEW.tokens_spent, ' tokens.'));
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `token_settings`
--

CREATE TABLE `token_settings` (
  `id` int(11) NOT NULL,
  `key` varchar(64) NOT NULL,
  `value` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `token_settings`
--

INSERT INTO `token_settings` (`id`, `key`, `value`, `description`, `updated_at`) VALUES
(1, 'tokens_per_day', '1', 'Number of tokens a student earns per day visiting the library', '2026-01-30 17:47:43'),
(2, 'tokens_for_extension', '15', 'Number of tokens required to extend a book for 7 days', '2026-01-30 17:47:43'),
(3, 'max_daily_tokens', '1', 'Maximum tokens a student can earn per day', '2026-01-30 17:47:43'),
(4, 'extension_days_per_token', '7', 'Number of days extended per token extension', '2026-01-30 17:47:43'),
(5, 'max_extensions_per_book', '2', 'Maximum number of token extensions allowed per book', '2026-01-30 17:47:43'),
(6, 'welcome_bonus_tokens', '10', 'Bonus tokens given when a student first uses the system', '2026-01-30 17:47:43');

-- --------------------------------------------------------

--
-- Table structure for table `token_transactions`
--

CREATE TABLE `token_transactions` (
  `id` int(11) NOT NULL,
  `patron_id` int(11) NOT NULL,
  `transaction_type` enum('earn','spend','bonus','penalty') NOT NULL,
  `amount` int(11) NOT NULL,
  `description` varchar(255) NOT NULL,
  `reference_id` int(11) DEFAULT NULL COMMENT 'For linking to borrow_logs, attendance, etc.',
  `reference_type` varchar(50) DEFAULT NULL COMMENT 'e.g., attendance, borrow_extension',
  `balance_after` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `token_transactions`
--

INSERT INTO `token_transactions` (`id`, `patron_id`, `transaction_type`, `amount`, `description`, `reference_id`, `reference_type`, `balance_after`, `created_at`) VALUES
(1, 11, 'earn', 1, 'Daily visit on 2026-01-30', NULL, NULL, 1, '2026-01-30 18:07:17'),
(2, 11, 'spend', 15, 'Book extension for borrow #106', 106, 'extension', 1, '2026-01-30 19:14:05'),
(3, 11, 'spend', 15, 'Book extension for borrow #107', 107, 'extension', 1, '2026-02-01 09:14:14'),
(4, 13, 'earn', 1, 'Library visit on 2026-02-15', 9, 'attendance', 1, '2026-02-14 23:10:13'),
(5, 13, 'earn', 1, 'Daily visit on 2026-02-14', NULL, NULL, 2, '2026-02-14 23:10:13'),
(6, 15, 'earn', 1, 'Library visit on 2026-02-15', 10, 'attendance', 1, '2026-02-15 06:24:02');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `username` varchar(64) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `email` varchar(128) NOT NULL,
  `name` varchar(128) DEFAULT NULL,
  `phone` varchar(32) DEFAULT NULL,
  `address` varchar(255) DEFAULT NULL,
  `profile_picture` varchar(255) DEFAULT NULL,
  `patron_id` int(11) DEFAULT NULL,
  `student_id` varchar(32) DEFAULT NULL,
  `role` enum('admin','librarian','assistant','teacher','student','non_staff') NOT NULL DEFAULT 'student',
  `twofa_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `twofa_code` varchar(16) DEFAULT NULL,
  `twofa_expires_at` datetime DEFAULT NULL,
  `status` enum('active','disabled') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `last_login` datetime DEFAULT NULL,
  `otp_code` varchar(10) DEFAULT NULL,
  `otp_expires_at` datetime DEFAULT NULL,
  `otp_attempts` int(11) DEFAULT 0,
  `email_verified` tinyint(1) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `username`, `password_hash`, `email`, `name`, `phone`, `address`, `profile_picture`, `patron_id`, `student_id`, `role`, `twofa_enabled`, `twofa_code`, `twofa_expires_at`, `status`, `created_at`, `updated_at`, `last_login`, `otp_code`, `otp_expires_at`, `otp_attempts`, `email_verified`) VALUES
(1, 'admin', '$2y$10$Q6r7Q7wQFQbQpGm1IhGZue.4JXGQk9M1WQ6L6fXg3eV4r2H3c1mFq', 'stephenviray12@gmail.com', 'System Admin', '09984319585', NULL, NULL, NULL, NULL, 'admin', 0, NULL, NULL, 'active', '2025-12-30 16:32:10', '2026-02-25 19:20:11', '2026-02-26 03:20:11', NULL, NULL, 0, 0),
(3, 'assistant', '$2y$10$yK3D6yO2D3J9M1o3G6K4ye7zPFe5x3nYIf7j8Qk2yLbG1V9dQ3y2W', 'assistant@library.edu', 'Assistant Librarian', NULL, NULL, NULL, NULL, NULL, 'assistant', 0, NULL, NULL, 'active', '2025-12-30 16:32:10', NULL, NULL, NULL, NULL, 0, 0),
(14, '22016112', '$2y$10$vSZ5t.gYJiFUk7BUY.7czeCDrgpmKzH7WXcR0m4uQPzaYzOC3jx6e', 'iskibidimichael29@gmail.com', 'Michael Angelo C. Vargas', '09916222798', NULL, NULL, 13, '22016112', 'student', 0, NULL, NULL, 'active', '2026-02-14 15:47:59', '2026-02-15 04:44:06', '2026-02-15 12:44:06', NULL, NULL, 0, 0),
(15, '22016109', '$2y$10$4enJ8tczvVvdwXe4uR3XEempDKqGMvZwcVfXNuqgE0Kr6bR1yh1oG', 'martinaaron000@gmail.com', 'Aaron Paul Alog', '09186012484', NULL, NULL, 14, '22016109', 'student', 0, NULL, NULL, 'active', '2026-02-14 16:23:23', NULL, NULL, NULL, NULL, 0, 0),
(16, '22016133', '$2y$10$y677qA.MZo9Npo4M6aBaiegQYdBFuts0DsaVexFc7N6Zejxd.B47W', 'ganitanojm@gmail.com', 'John Mullen C. Ganitano', '0905474743', NULL, NULL, 15, '22016133', 'student', 0, NULL, NULL, 'active', '2026-02-14 17:35:48', '2026-02-16 17:19:17', '2026-02-17 01:19:17', NULL, NULL, 0, 0),
(17, '20059485', '$2y$10$DARx3mNtCrJyhf7NgjRQbe5Sr3t2h6jJnyLLPf5iG/DNnGvvb1ZkO', 'darwinlavares@gmail.com', 'Darwin Lavares', '09229403554', NULL, NULL, 16, '20059485', 'student', 0, NULL, NULL, 'active', '2026-02-14 19:26:14', '2026-02-14 19:26:14', NULL, 'IWU363', '2026-02-14 19:36:14', 0, 0),
(18, '240172', '$2y$10$MDtOX9fOUmGbs5KuCXAZoO/lJCAhGdWJ3.cg.Eh6MXT0H0oH9Qkzm', 'johnjohncasiquin@gmail.com', 'Marifel Laynesa', '09213325769', NULL, NULL, 17, '240172', 'teacher', 0, NULL, NULL, 'active', '2026-02-14 19:44:25', '2026-02-14 19:48:44', '2026-02-15 03:48:44', NULL, NULL, 0, 0),
(19, '23000981', '$2y$10$sFgvWOu7TGsyJrs.o8ThO.FCMz8cm/BCE2Z5fOQhlMCgufVqg5Tc6', 'richelynvillaasor@gmail.com', 'Richelyn Villasor', '091827736471', NULL, NULL, 18, '23000981', 'teacher', 0, NULL, NULL, 'active', '2026-02-14 19:46:13', '2026-02-14 19:46:28', NULL, 'JLF316', '2026-02-14 19:56:14', 0, 0),
(20, '22013120', '$2y$10$ut0AHHceItHEnWvpMUO6ouepL1qcOEdOma0oGsGc2Q.Khe3F/kJP6', 'markmendoza@gmail.com', 'Mark A. Mendoza', '09875564321', NULL, NULL, 19, '22013120', 'student', 0, NULL, NULL, 'active', '2026-02-14 19:46:38', '2026-02-14 19:47:35', NULL, 'KMW491', '2026-02-14 19:56:38', 0, 0),
(21, '22016212', '$2y$10$HcMYTfAxD/t64LkBxQl6JOGCENKbidM9OXf0arNsUHi8cZAWjq7oy', 'johnmichaelcallo@gmail.com', 'John Michael C. Callo', '09886754321', NULL, NULL, 20, '22016212', 'student', 0, NULL, NULL, 'active', '2026-02-14 19:53:48', '2026-02-14 19:53:48', NULL, 'FSR388', '2026-02-14 20:03:48', 0, 0),
(22, '22012128', '$2y$10$4rcXxcVBCk/I/T7dGk4d1ufqQWgs0aItBnAEXEgrJ7ybRMT.4bRDW', 'lancecastro@gmail.com', 'Lance C. Castro', '09906787661', NULL, NULL, 21, '22012128', 'student', 0, NULL, NULL, 'active', '2026-02-14 19:54:02', '2026-02-14 19:54:03', NULL, 'BHO412', '2026-02-14 20:04:03', 0, 0),
(23, '22012101', '$2y$10$MD2tSDtZEA5UkXPH2ogR..HOpl9/pg0BnllnpWMJ5.qVZNCpUBSii', 'adrianneabejo@gmail.com', 'Adrianne D. Abejo', '09775643219', NULL, NULL, 22, '22012101', 'student', 0, NULL, NULL, 'active', '2026-02-14 19:54:30', '2026-02-14 19:54:31', NULL, 'IRO916', '2026-02-14 20:04:31', 0, 0),
(24, '2121321', '$2y$10$0RTezAR2hBsv6x.NXhiFWe./DR5f.HMdaDFTqk3TfS0Qn2ABH6zOC', 'petechristian@gmail.com', 'Pete Christian D. Plaza', '09214536473', NULL, NULL, 23, '2121321', 'student', 0, NULL, NULL, 'active', '2026-02-14 19:55:33', '2026-02-14 19:55:33', NULL, 'CPQ509', '2026-02-14 20:05:33', 0, 0),
(25, '22012121', '$2y$10$gw/9ULMbEVrwSic94GgY6eF72IefqBYbrlMJkMv3/nkkv6blqPHpq', 'aaronpaul@gmail.com', 'Aaron Paul Alog', '09234326578', NULL, NULL, 24, '22012121', 'student', 0, NULL, NULL, 'active', '2026-02-14 19:55:42', '2026-02-14 19:55:42', NULL, 'ODF478', '2026-02-14 20:05:42', 0, 0),
(26, '22014119', '$2y$10$8DDzjse6H2kbstmBgee.uOx9mS2r.HrkkMk5p3ZU6JZGzFYuGyxw.', 'renzquimson@gmail.com', 'Earl Lawrenze C. Quimson', '09678745321', NULL, NULL, 25, '22014119', 'student', 0, NULL, NULL, 'active', '2026-02-14 19:56:50', '2026-02-14 19:56:50', NULL, 'CIP931', '2026-02-14 20:06:50', 0, 0),
(27, '22017119', '$2y$10$C5t7lM75w3GDjql/S5hKDOKZ.0D99sNTnfa7VewWIiNIcOJzesh..', 'angelaaquino@gmail.com', 'Rieca Angela S. Aquino', '09874562145', NULL, NULL, 26, '22017119', 'student', 0, NULL, NULL, 'active', '2026-02-14 19:57:03', '2026-02-14 19:57:03', NULL, 'JNY707', '2026-02-14 20:07:03', 0, 0),
(28, '22016101', '$2y$10$iAvyWa8BY6DyHRIK8kMAM.hexR6ahaihNZ.2smgM.VjxS9md5.f0m', 'jamuelvelasco@gmail.com', 'Jamuel V. Velasco', '0928918993', NULL, NULL, 27, '22016101', 'student', 0, NULL, NULL, 'active', '2026-02-14 19:57:18', '2026-02-14 19:57:19', NULL, 'PLN101', '2026-02-14 20:07:19', 0, 0),
(29, '1111', '$2y$10$vfQsUKHLCf2fhVjzUeYwHe2.qn9AGLU.djj/LTuDjwJjLYSOyaErO', '1asdassssdf2@asd.asd', '1111', '09984319585', NULL, NULL, 28, '1111', 'student', 0, NULL, NULL, 'active', '2026-02-16 10:04:25', '2026-02-16 10:04:26', NULL, 'IGU200', '2026-02-16 10:14:26', 0, 0);

--
-- Triggers `users`
--
DELIMITER $$
CREATE TRIGGER `before_user_delete` BEFORE DELETE ON `users` FOR EACH ROW BEGIN
    -- Insert into archive before deletion
    INSERT INTO `users_archive` (
        `original_user_id`,
        `username`,
        `email`,
        `name`,
        `phone`,
        `address`,
        `profile_picture`,
        `patron_id`,
        `student_id`,
        `role`,
        `twofa_enabled`,
        `status`,
        `created_at`,
        `updated_at`,
        `last_login`,
        `email_verified`,
        `archived_by`,
        `archive_reason`,
        `archive_status`
    ) VALUES (
        OLD.id,
        OLD.username,
        OLD.email,
        OLD.name,
        OLD.phone,
        OLD.address,
        OLD.profile_picture,
        OLD.patron_id,
        OLD.student_id,
        OLD.role,
        OLD.twofa_enabled,
        OLD.status,
        OLD.created_at,
        OLD.updated_at,
        OLD.last_login,
        OLD.email_verified,
        @current_user_id,
        @archive_reason,
        'archived'
    );
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `users_archive`
--

CREATE TABLE `users_archive` (
  `id` int(11) NOT NULL,
  `original_user_id` int(11) NOT NULL COMMENT 'Original user ID from users table',
  `username` varchar(64) NOT NULL,
  `email` varchar(128) NOT NULL,
  `name` varchar(128) DEFAULT NULL,
  `phone` varchar(32) DEFAULT NULL,
  `address` varchar(255) DEFAULT NULL,
  `profile_picture` varchar(255) DEFAULT NULL,
  `patron_id` int(11) DEFAULT NULL,
  `student_id` varchar(32) DEFAULT NULL,
  `role` enum('admin','librarian','assistant','teacher','student','non_staff') NOT NULL,
  `twofa_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `status` enum('active','disabled') NOT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime DEFAULT NULL,
  `last_login` datetime DEFAULT NULL,
  `email_verified` tinyint(1) DEFAULT 0,
  `archived_at` datetime NOT NULL DEFAULT current_timestamp(),
  `archived_by` int(11) DEFAULT NULL COMMENT 'User ID who archived the user',
  `archive_reason` varchar(255) DEFAULT NULL,
  `archive_status` enum('archived','restored') NOT NULL DEFAULT 'archived',
  `restored_at` datetime DEFAULT NULL,
  `restored_by` int(11) DEFAULT NULL,
  `restoration_notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users_archive`
--

INSERT INTO `users_archive` (`id`, `original_user_id`, `username`, `email`, `name`, `phone`, `address`, `profile_picture`, `patron_id`, `student_id`, `role`, `twofa_enabled`, `status`, `created_at`, `updated_at`, `last_login`, `email_verified`, `archived_at`, `archived_by`, `archive_reason`, `archive_status`, `restored_at`, `restored_by`, `restoration_notes`) VALUES
(1, 13, '123123123', 'yenajigumina12@gmail.com', 'stephen kyle viray', '09984319585', NULL, NULL, 11, '123123123', 'student', 0, 'active', '2026-01-06 00:22:50', '2026-02-15 03:10:02', '2026-02-14 22:58:08', 0, '2026-02-15 05:59:44', NULL, NULL, 'archived', NULL, NULL, NULL),
(2, 2, 'librarian', 'librarian@library.edu', 'Head Librarian', NULL, NULL, NULL, NULL, NULL, 'librarian', 0, 'active', '2025-12-31 00:32:10', NULL, NULL, 0, '2026-02-15 14:26:28', NULL, NULL, 'archived', NULL, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `user_agreements`
--

CREATE TABLE `user_agreements` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `agreement_type` varchar(50) NOT NULL,
  `version` varchar(20) NOT NULL,
  `agreed_at` datetime NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vw_available_copies`
--

CREATE TABLE `vw_available_copies` (
  `copy_id` int(11) DEFAULT NULL,
  `copy_number` varchar(32) DEFAULT NULL,
  `barcode` varchar(64) DEFAULT NULL,
  `current_section` enum('A','B','C','D','E','F') DEFAULT NULL,
  `current_shelf` varchar(2) DEFAULT NULL,
  `current_row` varchar(2) DEFAULT NULL,
  `current_slot` varchar(2) DEFAULT NULL,
  `book_condition` enum('new','good','fair','poor','damaged','lost') DEFAULT NULL,
  `book_id` int(11) DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `author` varchar(255) DEFAULT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `category` varchar(128) DEFAULT NULL,
  `publisher` varchar(128) DEFAULT NULL,
  `year_published` int(11) DEFAULT NULL,
  `category_name` varchar(128) DEFAULT NULL,
  `default_section` varchar(16) DEFAULT NULL,
  `total_copies_cache` int(11) DEFAULT NULL,
  `available_copies_cache` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vw_available_copies_by_book`
--

CREATE TABLE `vw_available_copies_by_book` (
  `book_id` int(11) DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `author` varchar(255) DEFAULT NULL,
  `total_copies` bigint(21) DEFAULT NULL,
  `available_copies` decimal(22,0) DEFAULT NULL,
  `available_copy_ids` mediumtext DEFAULT NULL,
  `available_copy_numbers` mediumtext DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vw_books_available`
--

CREATE TABLE `vw_books_available` (
  `id` int(11) DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `author` varchar(255) DEFAULT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `category` varchar(128) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `publisher` varchar(128) DEFAULT NULL,
  `year_published` int(11) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `cover_image` varchar(255) DEFAULT NULL,
  `cover_image_cache` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `total_copies_cache` int(11) DEFAULT NULL,
  `available_copies_cache` int(11) DEFAULT NULL,
  `category_name` varchar(128) DEFAULT NULL,
  `section_code` varchar(16) DEFAULT NULL,
  `default_section` char(1) DEFAULT NULL,
  `total_copies` int(11) DEFAULT NULL,
  `available_copies` int(11) DEFAULT NULL,
  `location_sections` mediumtext DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vw_book_availability`
--

CREATE TABLE `vw_book_availability` (
  `book_id` int(11) DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `author` varchar(255) DEFAULT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `category` varchar(128) DEFAULT NULL,
  `copy_id` int(11) DEFAULT NULL,
  `copy_number` varchar(32) DEFAULT NULL,
  `barcode` varchar(64) DEFAULT NULL,
  `status` enum('available','borrowed','reserved','lost','damaged','maintenance') DEFAULT NULL,
  `current_section` enum('A','B','C','D','E','F') DEFAULT NULL,
  `current_shelf` varchar(2) DEFAULT NULL,
  `current_row` varchar(2) DEFAULT NULL,
  `current_slot` varchar(2) DEFAULT NULL,
  `book_condition` enum('new','good','fair','poor','damaged','lost') DEFAULT NULL,
  `availability_status` varchar(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vw_book_availability_details`
--

CREATE TABLE `vw_book_availability_details` (
  `book_id` int(11) DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `author` varchar(255) DEFAULT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `total_copies` bigint(21) DEFAULT NULL,
  `available_count` decimal(22,0) DEFAULT NULL,
  `available_copies` mediumtext DEFAULT NULL,
  `borrowed_copies` mediumtext DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vw_book_copies_locations`
--

CREATE TABLE `vw_book_copies_locations` (
  `id` int(11) DEFAULT NULL,
  `book_id` int(11) DEFAULT NULL,
  `copy_number` varchar(32) DEFAULT NULL,
  `barcode` varchar(64) DEFAULT NULL,
  `status` enum('available','borrowed','reserved','lost','damaged','maintenance') DEFAULT NULL,
  `current_section` enum('A','B','C','D','E','F') DEFAULT NULL,
  `current_shelf` varchar(2) DEFAULT NULL,
  `current_row` varchar(2) DEFAULT NULL,
  `current_slot` varchar(2) DEFAULT NULL,
  `book_condition` enum('new','good','fair','poor','damaged','lost') DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `author` varchar(255) DEFAULT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `category_name` varchar(128) DEFAULT NULL,
  `full_location` varchar(13) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vw_book_copy_availability`
--

CREATE TABLE `vw_book_copy_availability` (
  `book_id` int(11) DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `author` varchar(255) DEFAULT NULL,
  `copy_id` int(11) DEFAULT NULL,
  `copy_number` varchar(32) DEFAULT NULL,
  `barcode` varchar(64) DEFAULT NULL,
  `copy_status` enum('available','borrowed','reserved','lost','damaged','maintenance') DEFAULT NULL,
  `book_condition` enum('new','good','fair','poor','damaged','lost') DEFAULT NULL,
  `current_section` enum('A','B','C','D','E','F') DEFAULT NULL,
  `current_shelf` varchar(2) DEFAULT NULL,
  `current_row` varchar(2) DEFAULT NULL,
  `current_slot` varchar(2) DEFAULT NULL,
  `availability_status` varchar(31) DEFAULT NULL,
  `active_borrowers` mediumtext DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vw_book_copy_details`
--

CREATE TABLE `vw_book_copy_details` (
  `id` int(11) DEFAULT NULL,
  `copy_number` varchar(32) DEFAULT NULL,
  `barcode` varchar(64) DEFAULT NULL,
  `status` enum('available','borrowed','reserved','lost','damaged','maintenance') DEFAULT NULL,
  `current_section` enum('A','B','C','D','E','F') DEFAULT NULL,
  `current_shelf` varchar(2) DEFAULT NULL,
  `current_row` varchar(2) DEFAULT NULL,
  `current_slot` varchar(2) DEFAULT NULL,
  `book_condition` enum('new','good','fair','poor','damaged','lost') DEFAULT NULL,
  `acquisition_date` date DEFAULT NULL,
  `book_id` int(11) DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `author` varchar(255) DEFAULT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `category_name` varchar(128) DEFAULT NULL,
  `publisher` varchar(128) DEFAULT NULL,
  `year_published` int(11) DEFAULT NULL,
  `cover_image` varchar(255) DEFAULT NULL,
  `cover_image_cache` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `full_location` varchar(13) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vw_book_locations`
--

CREATE TABLE `vw_book_locations` (
  `book_id` int(11) DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `author` varchar(255) DEFAULT NULL,
  `category_name` varchar(128) DEFAULT NULL,
  `default_section` varchar(16) DEFAULT NULL,
  `copy_id` int(11) DEFAULT NULL,
  `copy_number` varchar(32) DEFAULT NULL,
  `current_section` enum('A','B','C','D','E','F') DEFAULT NULL,
  `current_shelf` varchar(2) DEFAULT NULL,
  `current_row` varchar(2) DEFAULT NULL,
  `current_slot` varchar(2) DEFAULT NULL,
  `full_location` varchar(13) DEFAULT NULL,
  `status` enum('available','borrowed','reserved','lost','damaged','maintenance') DEFAULT NULL,
  `book_condition` enum('new','good','fair','poor','damaged','lost') DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vw_book_locations_ai`
--

CREATE TABLE `vw_book_locations_ai` (
  `book_id` int(11) DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `author` varchar(255) DEFAULT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `category_name` varchar(128) DEFAULT NULL,
  `default_section` char(1) DEFAULT NULL,
  `copy_id` int(11) DEFAULT NULL,
  `copy_number` varchar(32) DEFAULT NULL,
  `current_section` enum('A','B','C','D','E','F') DEFAULT NULL,
  `current_shelf` varchar(2) DEFAULT NULL,
  `current_row` varchar(2) DEFAULT NULL,
  `current_slot` varchar(2) DEFAULT NULL,
  `status` enum('available','borrowed','reserved','lost','damaged','maintenance') DEFAULT NULL,
  `book_condition` enum('new','good','fair','poor','damaged','lost') DEFAULT NULL,
  `ai_recommended_section` varchar(1) DEFAULT NULL,
  `ai_recommended_shelf` varchar(4) DEFAULT NULL,
  `ai_recommended_row` varchar(4) DEFAULT NULL,
  `ai_recommended_slot` varchar(4) DEFAULT NULL,
  `full_location` varchar(13) DEFAULT NULL,
  `ai_default_location` varchar(13) DEFAULT NULL,
  `location_status` varchar(18) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vw_book_search`
--

CREATE TABLE `vw_book_search` (
  `id` int(11) DEFAULT NULL,
  `title` varchar(255) DEFAULT NULL,
  `author` varchar(255) DEFAULT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `category` varchar(128) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `publisher` varchar(128) DEFAULT NULL,
  `year_published` int(11) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `cover_image` varchar(255) DEFAULT NULL,
  `cover_image_cache` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `total_copies` int(11) DEFAULT NULL,
  `available_copies` int(11) DEFAULT NULL,
  `category_name` varchar(128) DEFAULT NULL,
  `section_code` varchar(16) DEFAULT NULL,
  `default_section` char(1) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vw_library_sections`
--

CREATE TABLE `vw_library_sections` (
  `section` char(1) DEFAULT NULL,
  `shelf_count` tinyint(4) DEFAULT NULL,
  `rows_per_shelf` tinyint(4) DEFAULT NULL,
  `slots_per_row` tinyint(4) DEFAULT NULL,
  `color` varchar(7) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vw_patron_extension_history`
--

CREATE TABLE `vw_patron_extension_history` (
  `id` int(11) DEFAULT NULL,
  `borrow_log_id` int(11) DEFAULT NULL,
  `patron_id` int(11) DEFAULT NULL,
  `book_copy_id` int(11) DEFAULT NULL,
  `current_due_date` date DEFAULT NULL,
  `requested_extension_date` date DEFAULT NULL,
  `extension_days` int(11) DEFAULT NULL,
  `status` enum('pending','approved','rejected') DEFAULT NULL,
  `extension_fee` decimal(10,2) DEFAULT NULL,
  `receipt_number` varchar(32) DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `patron_name` varchar(128) DEFAULT NULL,
  `library_id` varchar(32) DEFAULT NULL,
  `book_title` varchar(255) DEFAULT NULL,
  `author` varchar(255) DEFAULT NULL,
  `copy_number` varchar(32) DEFAULT NULL,
  `barcode` varchar(64) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `vw_pending_extensions`
--

CREATE TABLE `vw_pending_extensions` (
  `id` int(11) DEFAULT NULL,
  `borrow_log_id` int(11) DEFAULT NULL,
  `patron_id` int(11) DEFAULT NULL,
  `book_copy_id` int(11) DEFAULT NULL,
  `current_due_date` date DEFAULT NULL,
  `requested_extension_date` date DEFAULT NULL,
  `extension_days` int(11) DEFAULT NULL,
  `reason` text DEFAULT NULL,
  `extension_fee` decimal(10,2) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `patron_name` varchar(128) DEFAULT NULL,
  `library_id` varchar(32) DEFAULT NULL,
  `book_title` varchar(255) DEFAULT NULL,
  `author` varchar(255) DEFAULT NULL,
  `copy_number` varchar(32) DEFAULT NULL,
  `barcode` varchar(64) DEFAULT NULL,
  `borrow_status` enum('borrowed','returned','overdue') DEFAULT NULL,
  `extension_attempts` int(11) DEFAULT NULL,
  `last_extension_date` date DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `ai_placement_history`
--
ALTER TABLE `ai_placement_history`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `attendance_logs`
--
ALTER TABLE `attendance_logs`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `auth_tokens`
--
ALTER TABLE `auth_tokens`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `books`
--
ALTER TABLE `books`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `books_archive`
--
ALTER TABLE `books_archive`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `book_copies`
--
ALTER TABLE `book_copies`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `book_locations`
--
ALTER TABLE `book_locations`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `book_requests`
--
ALTER TABLE `book_requests`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `borrow_logs`
--
ALTER TABLE `borrow_logs`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `categories`
--
ALTER TABLE `categories`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `clearances`
--
ALTER TABLE `clearances`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `copy_transactions`
--
ALTER TABLE `copy_transactions`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `damage_types`
--
ALTER TABLE `damage_types`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `ebooks`
--
ALTER TABLE `ebooks`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `ebooks_archive`
--
ALTER TABLE `ebooks_archive`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `ebook_access_logs`
--
ALTER TABLE `ebook_access_logs`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `ebook_categories`
--
ALTER TABLE `ebook_categories`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `ebook_request`
--
ALTER TABLE `ebook_request`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `ebook_requests`
--
ALTER TABLE `ebook_requests`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `extension_requests`
--
ALTER TABLE `extension_requests`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `import_logs`
--
ALTER TABLE `import_logs`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `item_categories`
--
ALTER TABLE `item_categories`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `item_damage_reports`
--
ALTER TABLE `item_damage_reports`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `library_attendance`
--
ALTER TABLE `library_attendance`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `library_map_config`
--
ALTER TABLE `library_map_config`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `lost_damaged_reports`
--
ALTER TABLE `lost_damaged_reports`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `messages`
--
ALTER TABLE `messages`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `misplacement_logs`
--
ALTER TABLE `misplacement_logs`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `notifications`
--
ALTER TABLE `notifications`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `pagination_settings`
--
ALTER TABLE `pagination_settings`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `patrons`
--
ALTER TABLE `patrons`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `receipts`
--
ALTER TABLE `receipts`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `reservations`
--
ALTER TABLE `reservations`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `storage_books`
--
ALTER TABLE `storage_books`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `storage_ebooks`
--
ALTER TABLE `storage_ebooks`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `storage_requests`
--
ALTER TABLE `storage_requests`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `request_id` (`request_id`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_type` (`type`),
  ADD KEY `idx_requested_by` (`requested_by`);

--
-- Indexes for table `storage_sync_categories`
--
ALTER TABLE `storage_sync_categories`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `student_tokens`
--
ALTER TABLE `student_tokens`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `synced_items`
--
ALTER TABLE `synced_items`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `sync_logs`
--
ALTER TABLE `sync_logs`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `token_extension_requests`
--
ALTER TABLE `token_extension_requests`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `token_settings`
--
ALTER TABLE `token_settings`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `token_transactions`
--
ALTER TABLE `token_transactions`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `users_archive`
--
ALTER TABLE `users_archive`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_original_user_id` (`original_user_id`),
  ADD KEY `idx_archive_status` (`archive_status`);

--
-- Indexes for table `user_agreements`
--
ALTER TABLE `user_agreements`
  ADD PRIMARY KEY (`id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `ai_placement_history`
--
ALTER TABLE `ai_placement_history`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=128;

--
-- AUTO_INCREMENT for table `attendance_logs`
--
ALTER TABLE `attendance_logs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `audit_logs`
--
ALTER TABLE `audit_logs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1458;

--
-- AUTO_INCREMENT for table `auth_tokens`
--
ALTER TABLE `auth_tokens`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `books`
--
ALTER TABLE `books`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=86;

--
-- AUTO_INCREMENT for table `books_archive`
--
ALTER TABLE `books_archive`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=27;

--
-- AUTO_INCREMENT for table `book_copies`
--
ALTER TABLE `book_copies`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=466;

--
-- AUTO_INCREMENT for table `book_locations`
--
ALTER TABLE `book_locations`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `book_requests`
--
ALTER TABLE `book_requests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `borrow_logs`
--
ALTER TABLE `borrow_logs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=117;

--
-- AUTO_INCREMENT for table `categories`
--
ALTER TABLE `categories`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `clearances`
--
ALTER TABLE `clearances`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `copy_transactions`
--
ALTER TABLE `copy_transactions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=258;

--
-- AUTO_INCREMENT for table `damage_types`
--
ALTER TABLE `damage_types`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=15;

--
-- AUTO_INCREMENT for table `ebooks`
--
ALTER TABLE `ebooks`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=35;

--
-- AUTO_INCREMENT for table `ebooks_archive`
--
ALTER TABLE `ebooks_archive`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=35;

--
-- AUTO_INCREMENT for table `ebook_access_logs`
--
ALTER TABLE `ebook_access_logs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=131;

--
-- AUTO_INCREMENT for table `ebook_categories`
--
ALTER TABLE `ebook_categories`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `ebook_request`
--
ALTER TABLE `ebook_request`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `ebook_requests`
--
ALTER TABLE `ebook_requests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=14;

--
-- AUTO_INCREMENT for table `extension_requests`
--
ALTER TABLE `extension_requests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=25;

--
-- AUTO_INCREMENT for table `import_logs`
--
ALTER TABLE `import_logs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `item_categories`
--
ALTER TABLE `item_categories`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `item_damage_reports`
--
ALTER TABLE `item_damage_reports`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `library_attendance`
--
ALTER TABLE `library_attendance`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=11;

--
-- AUTO_INCREMENT for table `library_map_config`
--
ALTER TABLE `library_map_config`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `lost_damaged_reports`
--
ALTER TABLE `lost_damaged_reports`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=19;

--
-- AUTO_INCREMENT for table `messages`
--
ALTER TABLE `messages`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=16;

--
-- AUTO_INCREMENT for table `misplacement_logs`
--
ALTER TABLE `misplacement_logs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `notifications`
--
ALTER TABLE `notifications`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=562;

--
-- AUTO_INCREMENT for table `pagination_settings`
--
ALTER TABLE `pagination_settings`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `patrons`
--
ALTER TABLE `patrons`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=29;

--
-- AUTO_INCREMENT for table `receipts`
--
ALTER TABLE `receipts`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=90;

--
-- AUTO_INCREMENT for table `reservations`
--
ALTER TABLE `reservations`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=167;

--
-- AUTO_INCREMENT for table `storage_books`
--
ALTER TABLE `storage_books`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=11;

--
-- AUTO_INCREMENT for table `storage_ebooks`
--
ALTER TABLE `storage_ebooks`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `storage_requests`
--
ALTER TABLE `storage_requests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=29;

--
-- AUTO_INCREMENT for table `storage_sync_categories`
--
ALTER TABLE `storage_sync_categories`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=11;

--
-- AUTO_INCREMENT for table `student_tokens`
--
ALTER TABLE `student_tokens`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=18;

--
-- AUTO_INCREMENT for table `synced_items`
--
ALTER TABLE `synced_items`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=20;

--
-- AUTO_INCREMENT for table `sync_logs`
--
ALTER TABLE `sync_logs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=16;

--
-- AUTO_INCREMENT for table `token_extension_requests`
--
ALTER TABLE `token_extension_requests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `token_settings`
--
ALTER TABLE `token_settings`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `token_transactions`
--
ALTER TABLE `token_transactions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=30;

--
-- AUTO_INCREMENT for table `users_archive`
--
ALTER TABLE `users_archive`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `user_agreements`
--
ALTER TABLE `user_agreements`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
