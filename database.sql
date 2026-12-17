-- ============================================================================
-- CampusPulse: Departmental Notice Board System
-- DBMS Mini Project - 3NF Normalized MySQL Schema, View, Procedure & Trigger
-- Database Engine: MySQL 8.0+ / MariaDB 10.4+ (InnoDB, utf8mb4)
-- ============================================================================

DROP DATABASE IF EXISTS campuspulse_db;
CREATE DATABASE campuspulse_db
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE campuspulse_db;

-- ----------------------------------------------------------------------------
-- 1. TABLE: Departments (3NF)
-- ----------------------------------------------------------------------------
CREATE TABLE Departments (
    dept_id   INT AUTO_INCREMENT,
    dept_name VARCHAR(100) NOT NULL,
    CONSTRAINT pk_departments PRIMARY KEY (dept_id),
    CONSTRAINT uq_departments_name UNIQUE (dept_name)
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 2. TABLE: Users (3NF)
-- ----------------------------------------------------------------------------
CREATE TABLE Users (
    user_id   INT AUTO_INCREMENT,
    enroll_no VARCHAR(30)  NOT NULL,
    name      VARCHAR(100) NOT NULL,
    email     VARCHAR(120) NOT NULL,
    password  VARCHAR(255) NOT NULL,
    role      ENUM('Admin', 'Faculty', 'Student') NOT NULL DEFAULT 'Student',
    dept_id   INT NOT NULL,
    CONSTRAINT pk_users PRIMARY KEY (user_id),
    CONSTRAINT uq_users_enroll UNIQUE (enroll_no),
    CONSTRAINT uq_users_email UNIQUE (email),
    CONSTRAINT chk_users_role CHECK (role IN ('Admin', 'Faculty', 'Student')),
    CONSTRAINT fk_users_dept FOREIGN KEY (dept_id)
        REFERENCES Departments(dept_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 3. TABLE: Categories (3NF)
-- ----------------------------------------------------------------------------
CREATE TABLE Categories (
    cat_id   INT AUTO_INCREMENT,
    cat_name VARCHAR(80) NOT NULL,
    CONSTRAINT pk_categories PRIMARY KEY (cat_id),
    CONSTRAINT uq_categories_name UNIQUE (cat_name)
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 4. TABLE: Notices (3NF)
-- ----------------------------------------------------------------------------
CREATE TABLE Notices (
    notice_id    INT AUTO_INCREMENT,
    ref_no       VARCHAR(50)  NOT NULL,
    title        VARCHAR(200) NOT NULL,
    description  TEXT         NOT NULL,
    posted_by    INT          NOT NULL,
    dept_id      INT          NOT NULL,
    cat_id       INT          NOT NULL,
    publish_date DATE         NOT NULL,
    expiry_date  DATE         NOT NULL,
    is_pinned    TINYINT(1)   NOT NULL DEFAULT 0,
    CONSTRAINT pk_notices PRIMARY KEY (notice_id),
    CONSTRAINT uq_notices_ref UNIQUE (ref_no),
    CONSTRAINT chk_notices_dates CHECK (expiry_date >= publish_date),
    CONSTRAINT chk_notices_pinned CHECK (is_pinned IN (0, 1)),
    CONSTRAINT fk_notices_user FOREIGN KEY (posted_by)
        REFERENCES Users(user_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_notices_dept FOREIGN KEY (dept_id)
        REFERENCES Departments(dept_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_notices_cat FOREIGN KEY (cat_id)
        REFERENCES Categories(cat_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE INDEX idx_notices_dates ON Notices (publish_date, expiry_date);
CREATE INDEX idx_notices_pinned ON Notices (is_pinned);

-- ----------------------------------------------------------------------------
-- 5. TABLE: Notice_Views (3NF - Junction / Readership Tracking)
-- ----------------------------------------------------------------------------
CREATE TABLE Notice_Views (
    view_id   INT AUTO_INCREMENT,
    notice_id INT      NOT NULL,
    user_id   INT      NOT NULL,
    viewed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_notice_views PRIMARY KEY (view_id),
    CONSTRAINT uq_notice_user_view UNIQUE (notice_id, user_id),
    CONSTRAINT fk_views_notice FOREIGN KEY (notice_id)
        REFERENCES Notices(notice_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_views_user FOREIGN KEY (user_id)
        REFERENCES Users(user_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 6. AUDIT TABLE: Notice_Audit (Populated automatically by trg_audit_notice)
-- ----------------------------------------------------------------------------
CREATE TABLE Notice_Audit (
    audit_id        INT AUTO_INCREMENT,
    notice_id       INT          NOT NULL,
    ref_no          VARCHAR(50)  NOT NULL,
    old_title       VARCHAR(200) NOT NULL,
    new_title       VARCHAR(200) NOT NULL,
    old_expiry_date DATE         NOT NULL,
    new_expiry_date DATE         NOT NULL,
    old_is_pinned   TINYINT(1)   NOT NULL,
    new_is_pinned   TINYINT(1)   NOT NULL,
    action_type     VARCHAR(20)  NOT NULL DEFAULT 'UPDATE',
    changed_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_notice_audit PRIMARY KEY (audit_id)
) ENGINE=InnoDB;

CREATE INDEX idx_audit_notice_id ON Notice_Audit (notice_id, changed_at);

-- ----------------------------------------------------------------------------
-- VIEW: v_active_notices
-- Shows active non-expired notices joined with department, category & author
-- ----------------------------------------------------------------------------
CREATE OR REPLACE VIEW v_active_notices AS
SELECT
    n.notice_id,
    n.ref_no,
    n.title,
    n.description,
    n.posted_by,
    u.name AS posted_by_name,
    u.role AS posted_by_role,
    n.dept_id,
    d.dept_name,
    n.cat_id,
    c.cat_name,
    n.publish_date,
    n.expiry_date,
    n.is_pinned,
    COUNT(v.view_id) AS view_count
FROM Notices n
INNER JOIN Departments d ON n.dept_id = d.dept_id
INNER JOIN Categories  c ON n.cat_id  = c.cat_id
INNER JOIN Users       u ON n.posted_by = u.user_id
LEFT JOIN  Notice_Views v ON n.notice_id = v.notice_id
WHERE n.expiry_date >= CURDATE()
GROUP BY
    n.notice_id,
    n.ref_no,
    n.title,
    n.description,
    n.posted_by,
    u.name,
    u.role,
    n.dept_id,
    d.dept_name,
    n.cat_id,
    c.cat_name,
    n.publish_date,
    n.expiry_date,
    n.is_pinned;

-- ----------------------------------------------------------------------------
-- STORED PROCEDURE: sp_add_notice
-- Validates inputs, author role, foreign keys, uniqueness & dates before insert
-- ----------------------------------------------------------------------------
DELIMITER $$

CREATE PROCEDURE sp_add_notice (
    IN p_ref_no       VARCHAR(50),
    IN p_title        VARCHAR(200),
    IN p_description  TEXT,
    IN p_posted_by    INT,
    IN p_dept_id      INT,
    IN p_cat_id       INT,
    IN p_publish_date DATE,
    IN p_expiry_date  DATE,
    IN p_is_pinned    TINYINT(1)
)
BEGIN
    DECLARE v_user_role   VARCHAR(20);
    DECLARE v_dept_exists INT DEFAULT 0;
    DECLARE v_cat_exists  INT DEFAULT 0;
    DECLARE v_ref_exists  INT DEFAULT 0;

    IF TRIM(IFNULL(p_ref_no, '')) = ''
       OR TRIM(IFNULL(p_title, '')) = ''
       OR TRIM(IFNULL(p_description, '')) = '' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Reference number, title, and description cannot be empty.';
    END IF;

    SELECT role INTO v_user_role
    FROM Users
    WHERE user_id = p_posted_by
    LIMIT 1;

    IF v_user_role IS NULL THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Invalid author account specified.';
    END IF;

    IF v_user_role NOT IN ('Admin', 'Faculty') THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Permission denied: Only Admin or Faculty can publish notices.';
    END IF;

    SELECT COUNT(*) INTO v_dept_exists FROM Departments WHERE dept_id = p_dept_id;
    IF v_dept_exists = 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Selected department does not exist.';
    END IF;

    SELECT COUNT(*) INTO v_cat_exists FROM Categories WHERE cat_id = p_cat_id;
    IF v_cat_exists = 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Selected category does not exist.';
    END IF;

    SELECT COUNT(*) INTO v_ref_exists FROM Notices WHERE ref_no = TRIM(p_ref_no);
    IF v_ref_exists > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Duplicate Reference Number: A notice with this Ref. No. already exists.';
    END IF;

    IF p_publish_date IS NULL OR p_expiry_date IS NULL THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Publish date and expiry date are required.';
    END IF;

    IF p_expiry_date < p_publish_date THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Invalid date range: Expiry date cannot precede publish date.';
    END IF;

    INSERT INTO Notices (
        ref_no, title, description, posted_by, dept_id, cat_id, publish_date, expiry_date, is_pinned
    ) VALUES (
        TRIM(p_ref_no),
        TRIM(p_title),
        TRIM(p_description),
        p_posted_by,
        p_dept_id,
        p_cat_id,
        p_publish_date,
        p_expiry_date,
        IF(p_is_pinned = 1, 1, 0)
    );

    SELECT LAST_INSERT_ID() AS new_notice_id;
END$$

-- ----------------------------------------------------------------------------
-- TRIGGER: trg_audit_notice
-- Logs every UPDATE on Notices into Notice_Audit
-- ----------------------------------------------------------------------------
CREATE TRIGGER trg_audit_notice
AFTER UPDATE ON Notices
FOR EACH ROW
BEGIN
    INSERT INTO Notice_Audit (
        notice_id,
        ref_no,
        old_title,
        new_title,
        old_expiry_date,
        new_expiry_date,
        old_is_pinned,
        new_is_pinned,
        action_type,
        changed_at
    ) VALUES (
        OLD.notice_id,
        NEW.ref_no,
        OLD.title,
        NEW.title,
        OLD.expiry_date,
        NEW.expiry_date,
        OLD.is_pinned,
        NEW.is_pinned,
        'UPDATE',
        CURRENT_TIMESTAMP
    );
END$$

DELIMITER ;

-- ============================================================================
-- SAMPLE DATA (Indian Engineering College - AITR / RGPV Ecosystem)
-- Password for all demo accounts: campus123
-- ============================================================================

INSERT INTO Departments (dept_id, dept_name) VALUES
(1, 'CSE Dept'),
(2, 'RGPV Exam Cell'),
(3, 'Placement Cell'),
(4, 'Cultural Committee'),
(5, 'Academic & Scholarship Cell');

INSERT INTO Categories (cat_id, cat_name) VALUES
(1, 'Academic Circular'),
(2, 'Examination & Results'),
(3, 'Training & Placement'),
(4, 'Events & Cultural'),
(5, 'Lab & Workshop'),
(6, 'Scholarship & Fees');

INSERT INTO Users (user_id, enroll_no, name, email, password, role, dept_id) VALUES
(1, 'EMP-ADM-001', 'Dr. Rajeshwari Kulkarni', 'admin@aitr.ac.in',         SHA2('campus123', 256), 'Admin',   2),
(2, 'EMP-CSE-014', 'Prof. Arvind Sharma',       'faculty@aitr.ac.in',       SHA2('campus123', 256), 'Faculty', 1),
(3, 'EMP-TPO-008', 'Prof. Meenakshi Verma',     'tpo@aitr.ac.in',           SHA2('campus123', 256), 'Faculty', 3),
(4, '0827CS231014', 'Aarav Deshmukh',           'student@aitr.ac.in',       SHA2('campus123', 256), 'Student', 1),
(5, '0827CS231089', 'Priya Patidar',            'priya.patidar@aitr.ac.in', SHA2('campus123', 256), 'Student', 1),
(6, '0827CS231102', 'Rohan Chouhan',            'rohan.chouhan@aitr.ac.in', SHA2('campus123', 256), 'Student', 1);

-- 12 Realistic Notices (9 Active including 2 Pinned + 3 Expired Archive)
-- Relative dates ensure active & expired views remain valid on any demo date.
INSERT INTO Notices (notice_id, ref_no, title, description, posted_by, dept_id, cat_id, publish_date, expiry_date, is_pinned) VALUES
(1, 'AITR/CSE/2026/104',
 'Submission Schedule for VI Semester Minor Project Synopsis & SRS Document',
 'All B.Tech CSE VI Semester student teams are hereby informed that the finalized Minor Project Synopsis and IEEE-format Software Requirement Specification (SRS) must be submitted to their respective project guides. Teams must include their ER Diagram (3NF normalized), Use-Case Diagram, and technology stack approval sheet. Late submissions will attract internal sessional mark deductions.',
 2, 1, 1, DATE_SUB(CURDATE(), INTERVAL 3 DAY), DATE_ADD(CURDATE(), INTERVAL 10 DAY), 1),

(2, 'AITR/RGPV/2026/218',
 'RGPV End-Semester Examination Form Filling & Late Fee Schedule (Dec 2026)',
 'Students of B.Tech IV, VI, and VIII Semesters are notified that the online examination form portal on rgpv.ac.in is now active. Students must verify their subject codes, clear all library and laboratory no-dues, and forward the printed examination form receipt to the RGPV Exam Cell counter (Block B, Ground Floor) before the deadline to avoid late fee charges of Rs. 500/-.',
 1, 2, 2, DATE_SUB(CURDATE(), INTERVAL 5 DAY), DATE_ADD(CURDATE(), INTERVAL 14 DAY), 1),

(3, 'AITR/TPO/2026/089',
 'TCS Ninja & Digital Campus Recruitment Drive: Pre-Placement Talk & Registration',
 'The Training & Placement Cell is pleased to announce the Tata Consultancy Services (TCS) Campus Hiring Drive for the graduating batch (CGPA >= 6.5, no active backlogs). Eligible students must register on the TCS NextStep portal and upload their updated institute-format resume on the TPO portal. Pre-Placement Talk will be held in the Main Auditorium at 10:30 AM.',
 3, 3, 3, DATE_SUB(CURDATE(), INTERVAL 2 DAY), DATE_ADD(CURDATE(), INTERVAL 9 DAY), 0),

(4, 'AITR/CSE/2026/107',
 'Two-Day Hands-On Workshop on MySQL Indexing, Views & Stored Procedures',
 'The Department of Computer Science & Engineering is organizing a practical DBMS workshop covering Query Execution Plans, B-Tree Indexing, Stored Procedures, and Audit Triggers for V Semester students. Attendance is mandatory for DBMS Lab batches A1, A2, and B1. Venue: DBMS & Cloud Computing Lab (Room 304).',
 2, 1, 5, DATE_SUB(CURDATE(), INTERVAL 1 DAY), DATE_ADD(CURDATE(), INTERVAL 7 DAY), 0),

(5, 'AITR/CULT/2026/041',
 'Call for Entries: Annual Technical & Cultural Fest Tarang 2026 Core Committee',
 'Applications are invited from B.Tech II and III Year students for the Student Organizing Committee of Tarang 2026 across Coding Club, Robotics Arena, Stage Management, and Literary Wing. Interested candidates should submit their portfolio to the Cultural Committee Coordinator in Student Activity Center.',
 1, 4, 4, DATE_SUB(CURDATE(), INTERVAL 4 DAY), DATE_ADD(CURDATE(), INTERVAL 15 DAY), 0),

(6, 'AITR/RGPV/2026/221',
 'Practical & Viva-Voce Timetable for V & VII Semester B.Tech (CSE)',
 'The external practical examination and project viva-voce schedule for CS-501 (DBMS), CS-502 (Operating Systems), and CS-701 (Cloud Computing) has been finalized. Students must report 30 minutes prior to the scheduled batch time in proper college uniform along with signed lab manuals and college ID cards.',
 1, 2, 2, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 11 DAY), 0),

(7, 'AITR/TPO/2026/092',
 'Infosys Springboard Certification Mandate & Mock Aptitude Assessment',
 'All pre-final year CSE students registered for campus placements are required to complete the Infosys Springboard Python & SQL foundation track before the upcoming mock aptitude test. Assessment links will be active from 02:00 PM to 04:00 PM in Computer Center Labs 1 & 2.',
 3, 3, 3, DATE_SUB(CURDATE(), INTERVAL 3 DAY), DATE_ADD(CURDATE(), INTERVAL 8 DAY), 0),

(8, 'AITR/ACAD/2026/055',
 'MP Post-Matric & Mukhyamantri Medhavi Vidyarthi Scholarship Renewal Notice',
 'Beneficiaries of MP Post-Matric Scholarship and MMVY Scheme for Academic Session 2026-27 must submit self-attested copies of their previous semester RGPV marksheet, Aadhaar-seeded bank passbook, and current fee receipt at the Scholarship Desk for institute-level portal verification.',
 1, 5, 6, DATE_SUB(CURDATE(), INTERVAL 6 DAY), DATE_ADD(CURDATE(), INTERVAL 16 DAY), 0),

(9, 'AITR/CSE/2026/112',
 'Mid-Semester II Attendance Review & Remedial Lab Classes Notice',
 'Students having less than 75% cumulative attendance as of Mid-Semester II are instructed to meet their respective Class Coordinators immediately and attend mandatory remedial tutorial sessions scheduled from 04:15 PM to 05:15 PM on weekdays.',
 2, 1, 1, DATE_SUB(CURDATE(), INTERVAL 1 DAY), DATE_ADD(CURDATE(), INTERVAL 6 DAY), 0),

(10, 'AITR/RGPV/2026/174',
 'Revaluation & Retotaling Portal Window for May-June 2026 Examinations',
 'Students desirous of applying for revaluation or retotaling of answer scripts for the May-June 2026 RGPV theory examinations may submit applications online through their student login before the closing date. No offline requests will be entertained.',
 1, 2, 2, DATE_SUB(CURDATE(), INTERVAL 40 DAY), DATE_SUB(CURDATE(), INTERVAL 18 DAY), 0),

(11, 'AITR/TPO/2026/063',
 'Capgemini Exceller Pool Campus Drive Shortlist & Document Verification',
 'The list of students shortlisted for Capgemini Technical Interview Round 1 has been published on the placement notice board. Shortlisted candidates must bring two passport-size photographs, original 10th/12th marksheets, and college ID card.',
 3, 3, 3, DATE_SUB(CURDATE(), INTERVAL 28 DAY), DATE_SUB(CURDATE(), INTERVAL 10 DAY), 0),

(12, 'AITR/CULT/2026/019',
 'Engineers Day Coding Hackathon & Poster Exhibition Registration',
 'To commemorate Engineers Day, the Cultural Committee in association with CSE Dept invites 2-member teams for the 6-hour Campus Problem Solving Hackathon and Technical Poster Exhibition. Certificates and cash prizes will be awarded to top three teams.',
 2, 4, 4, DATE_SUB(CURDATE(), INTERVAL 35 DAY), DATE_SUB(CURDATE(), INTERVAL 12 DAY), 0);

-- Sample Notice_Views records for realistic analytics
INSERT INTO Notice_Views (notice_id, user_id, viewed_at) VALUES
(1, 4, DATE_SUB(NOW(), INTERVAL 2 DAY)),
(1, 5, DATE_SUB(NOW(), INTERVAL 2 DAY)),
(1, 6, DATE_SUB(NOW(), INTERVAL 1 DAY)),
(1, 1, DATE_SUB(NOW(), INTERVAL 1 DAY)),
(2, 4, DATE_SUB(NOW(), INTERVAL 4 DAY)),
(2, 5, DATE_SUB(NOW(), INTERVAL 3 DAY)),
(2, 6, DATE_SUB(NOW(), INTERVAL 2 DAY)),
(3, 4, DATE_SUB(NOW(), INTERVAL 1 DAY)),
(3, 5, DATE_SUB(NOW(), INTERVAL 1 DAY)),
(4, 5, DATE_SUB(NOW(), INTERVAL 18 HOUR)),
(4, 6, DATE_SUB(NOW(), INTERVAL 12 HOUR)),
(6, 4, DATE_SUB(NOW(), INTERVAL 5 HOUR)),
(7, 5, DATE_SUB(NOW(), INTERVAL 2 DAY)),
(8, 6, DATE_SUB(NOW(), INTERVAL 3 DAY)),
(10, 4, DATE_SUB(NOW(), INTERVAL 25 DAY)),
(10, 5, DATE_SUB(NOW(), INTERVAL 24 DAY)),
(11, 4, DATE_SUB(NOW(), INTERVAL 15 DAY)),
(11, 6, DATE_SUB(NOW(), INTERVAL 14 DAY));

-- Demonstrate trg_audit_notice with an authentic deadline extension amendment
UPDATE Notices
SET expiry_date = DATE_ADD(CURDATE(), INTERVAL 12 DAY)
WHERE ref_no = 'AITR/CSE/2026/104';
