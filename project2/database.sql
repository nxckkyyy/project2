-- =====================================================================
-- ฐานข้อมูลระบบเช็คชื่อกิจกรรมแผนกและหน้าเสาธง (MySQL / MariaDB)
-- รองรับภาษาไทยสมบูรณ์แบบด้วย utf8mb4_unicode_ci
-- =====================================================================

CREATE DATABASE IF NOT EXISTS `club_attendance`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `club_attendance`;

-- 1. ตารางผู้ดูแลระบบ (ครู / อาจารย์ และกรรมการนักเรียน)
CREATE TABLE IF NOT EXISTS `admins` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(50) NOT NULL,
  `display_name` VARCHAR(150) NOT NULL DEFAULT 'คณะครู / อาจารย์ และกรรมการนักเรียน',
  `password_hash` VARCHAR(255) NOT NULL,
  `client_hash` CHAR(64) NOT NULL DEFAULT '',
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_admins_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. ตารางระดับชั้นเรียน
CREATE TABLE IF NOT EXISTS `classes` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(50) NOT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_classes_name` (`name`),
  KEY `idx_classes_sort` (`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. ตารางนักศึกษา
CREATE TABLE IF NOT EXISTS `students` (
  `student_id` CHAR(11) NOT NULL,
  `full_name` VARCHAR(150) NOT NULL,
  `class_name` VARCHAR(50) NOT NULL DEFAULT '',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`student_id`),
  KEY `idx_students_class` (`class_name`),
  KEY `idx_students_name` (`full_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. ตารางปีการศึกษา
CREATE TABLE IF NOT EXISTS `academic_years` (
  `year_code` VARCHAR(10) NOT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`year_code`),
  KEY `idx_years_sort` (`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. ตารางชื่อกิจกรรมย่อยในแต่ละประเภท / ปีการศึกษา / เทอม
CREATE TABLE IF NOT EXISTS `activities` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `activity_type` ENUM('club', 'flag') NOT NULL,
  `year_code` VARCHAR(10) NOT NULL,
  `term` TINYINT UNSIGNED NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_act_term` (`activity_type`, `year_code`, `term`, `name`),
  KEY `idx_act_lookup` (`activity_type`, `year_code`, `term`, `sort_order`),
  CONSTRAINT `fk_activities_year` FOREIGN KEY (`year_code`)
    REFERENCES `academic_years` (`year_code`) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. ตารางสัปดาห์เช็คชื่อในแต่ละปีการศึกษา / เทอม
CREATE TABLE IF NOT EXISTS `weeks` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `year_code` VARCHAR(10) NOT NULL,
  `term` TINYINT UNSIGNED NOT NULL,
  `week_no` INT UNSIGNED NOT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_week_term` (`year_code`, `term`, `week_no`),
  KEY `idx_week_lookup` (`year_code`, `term`, `sort_order`),
  CONSTRAINT `fk_weeks_year` FOREIGN KEY (`year_code`)
    REFERENCES `academic_years` (`year_code`) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. ตารางประกาศกิจกรรมหน้าหลัก (กิจกรรมชมรม / กิจกรรมหลัก)
CREATE TABLE IF NOT EXISTS `activity_announcements` (
  `activity_type` VARCHAR(20) NOT NULL,
  `event_date` DATE NULL DEFAULT NULL,
  `title` VARCHAR(255) NOT NULL DEFAULT '',
  `what_text` TEXT NULL,
  `prep_text` TEXT NULL,
  `dress_text` VARCHAR(255) NOT NULL DEFAULT '',
  `note_text` TEXT NULL,
  `poster_img` MEDIUMTEXT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`activity_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. ตารางกระดาษเช็คชื่อแต่ละครั้ง
CREATE TABLE IF NOT EXISTS `attendance_sessions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `doc_key` VARCHAR(120) NOT NULL,
  `activity_type` ENUM('club', 'flag') NOT NULL,
  `class_name` VARCHAR(50) NOT NULL,
  `year_code` VARCHAR(10) NOT NULL,
  `term` TINYINT UNSIGNED NOT NULL,
  `activity_name` VARCHAR(150) NOT NULL DEFAULT '',
  `week_no` INT UNSIGNED NOT NULL,
  `session_date` DATE NULL DEFAULT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_att_doc_key` (`doc_key`, `sort_order`),
  KEY `idx_att_lookup` (`activity_type`, `class_name`, `year_code`, `term`),
  CONSTRAINT `fk_att_year` FOREIGN KEY (`year_code`)
    REFERENCES `academic_years` (`year_code`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. ตารางบันทึกการเช็คชื่อรายบุคคลในแต่ละครั้ง
CREATE TABLE IF NOT EXISTS `attendance_records` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `session_id` INT UNSIGNED NOT NULL,
  `student_id` CHAR(11) NOT NULL,
  `status` ENUM('m', 'l', 'k', 's', 'a') NOT NULL DEFAULT 'm',
  `note` VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_session_student` (`session_id`, `student_id`),
  KEY `idx_rec_student` (`student_id`),
  CONSTRAINT `fk_rec_session` FOREIGN KEY (`session_id`)
    REFERENCES `attendance_sessions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. ตารางรูปโปรไฟล์ (แอดมินและนักศึกษา)
CREATE TABLE IF NOT EXISTS `avatars` (
  `owner_key` VARCHAR(32) NOT NULL,
  `img_data` MEDIUMTEXT NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`owner_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. ตารางเอกสารทั่วไป (รองรับการอ่าน/เขียน path แบบยืดหยุ่น)
CREATE TABLE IF NOT EXISTS `documents` (
  `doc_path` VARCHAR(190) NOT NULL,
  `doc_json` LONGTEXT NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`doc_path`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- ข้อมูลเริ่มต้นที่จำเป็น
-- =====================================================================

-- รหัสผ่านครู/กรรมการเริ่มต้น: admin@2569 (แฮชด้วย bcrypt)
INSERT IGNORE INTO `admins` (`username`, `display_name`, `password_hash`, `client_hash`)
VALUES (
  'admin',
  'คณะครู / อาจารย์ และกรรมการนักเรียน',
  '$2y$12$UlQmcy5UIOeLnY4bs8gBLeeKcXTpezQihFU3kVOLTaD4huZQrtTbm',
  '0f4b7a4315cfad9fae1e99919cd4a02a4e8042a2a9b5e90d66f4fbbddc5601ea'
);

-- ระดับชั้นเรียนเริ่มต้น
INSERT IGNORE INTO `classes` (`name`, `sort_order`) VALUES
  ('ปวช.1/1', 1),
  ('ปวช.1/2', 2),
  ('ปวช.2/1', 3),
  ('ปวช.3/1', 4),
  ('ปวส.1/1', 5),
  ('ปวส.2/1', 6);

-- ปีการศึกษาเริ่มต้น
INSERT IGNORE INTO `academic_years` (`year_code`, `sort_order`) VALUES
  ('2569', 1),
  ('2568', 2);

-- ประกาศกิจกรรมเริ่มต้น (ชมรม / กิจกรรมหลัก)
INSERT IGNORE INTO `activity_announcements` (`activity_type`, `event_date`, `title`, `what_text`, `prep_text`, `dress_text`, `note_text`) VALUES
  (
    'club',
    DATE_ADD(CURDATE(), INTERVAL 3 DAY),
    'กิจกรรมอบรมคุณธรรม จริยธรรม และปฐมนิเทศชมรมวิชาชีพ',
    'เข้าร่วมพิธีเปิดกิจกรรมชมรมวิชาชีพ และรับฟังการบรรยายแนวทางการดำเนินกิจกรรมประจำภาคเรียน',
    'สมุดบันทึก ปากกา และบัตรประจำตัวนักศึกษา',
    'ชุดนักเรียน / ชุดนักศึกษา ถูกระเบียบวิทยาลัย',
    'เริ่มลงทะเบียนเวลา 08.00 น. ณ หอประชุมใหญ่'
  ),
  (
    'flag',
    CURDATE(),
    'กิจกรรมการเข้าแถวเคารพธงชาติและสวดมนต์',
    'เข้าแถวเคารพธงชาติ สวดมนต์ และรับฟังโอวาทจากคณะครูเวรประจำวัน',
    'พร้อมเพรียง ณ จุดเช็คชื่อประจำแผนกวิชา',
    'ชุดนักเรียน / ชุดฝึกงานตามตารางเรียนประจำวัน',
    'เข้าแถวพร้อมกันก่อนเวลา 07.45 น.'
  );

-- ข้อมูลจำลอง: รายชื่อนักศึกษาตัวอย่างทุกระดับชั้น
INSERT IGNORE INTO `students` (`student_id`, `full_name`, `class_name`) VALUES
  ('69209010001', 'นายกิตติศักดิ์ มณีรัตน์', 'ปวช.1/1'),
  ('69209010002', 'นางสาวจิดาภา สุขเจริญ', 'ปวช.1/1'),
  ('69209010003', 'นายชลวิทย์ วงศ์สว่าง', 'ปวช.1/1'),
  ('69209010004', 'นางสาวณัฐธิดา บุญส่ง', 'ปวช.1/1'),
  ('69209010005', 'นายธนากร สดใส', 'ปวช.1/1'),
  ('69209010021', 'นายก้องภพ อัมพร', 'ปวช.1/2'),
  ('69209010022', 'นางสาวขวัญชนก รักษ์ดี', 'ปวช.1/2'),
  ('69209010023', 'นายธีรภัทร ชาญชัย', 'ปวช.1/2'),
  ('69209010024', 'นางสาวปิยะนุช ศรีวิชัย', 'ปวช.1/2'),
  ('68209010001', 'นายพีรพล เจริญสุข', 'ปวช.2/1'),
  ('68209010002', 'นางสาววาริณี ศรีสุข', 'ปวช.2/1'),
  ('68209010003', 'นายศราวุธ พงษ์พานิช', 'ปวช.2/1'),
  ('68209010004', 'นางสาวอารยา ใจดี', 'ปวช.2/1'),
  ('67209010001', 'นายอัครเดช รุ่งเรือง', 'ปวช.3/1'),
  ('67209010002', 'นางสาวกมลวรรณ สายใจ', 'ปวช.3/1'),
  ('67209010003', 'นายณัฐพล ทองคำ', 'ปวช.3/1'),
  ('69309010001', 'นายสิทธิชัย มีโชค', 'ปวส.1/1'),
  ('69309010002', 'นางสาวชุติมา แก้วมณี', 'ปวส.1/1'),
  ('69309010003', 'นายธนวัฒน์ สุวรรณ', 'ปวส.1/1'),
  ('69309010004', 'นางสาวนภาวรรณ แสงจันทร์', 'ปวส.1/1'),
  ('68309010001', 'นายภาคิน อินทรสุข', 'ปวส.2/1'),
  ('68309010002', 'นางสาวรัตนาภรณ์ พลอยงาม', 'ปวส.2/1'),
  ('68309010003', 'นายวรากร วัฒนา', 'ปวส.2/1'),
  ('68309010004', 'นางสาวศิริลักษณ์ ดวงดี', 'ปวส.2/1');

-- ข้อมูลจำลอง: รายชื่อกิจกรรมย่อย
INSERT IGNORE INTO `activities` (`activity_type`, `year_code`, `term`, `name`, `sort_order`) VALUES
  ('club', '2569', 1, 'ปฐมนิเทศชมรมวิชาชีพ', 1),
  ('club', '2569', 1, 'กิจกรรมพัฒนาทักษะวิชาชีพ ครั้งที่ 1', 2),
  ('club', '2569', 1, 'กิจกรรมจิตอาสาพัฒนาแผนก', 3),
  ('club', '2569', 1, 'การแข่งขันทักษะวิชาชีพภายใน', 4),
  ('club', '2569', 2, 'กิจกรรมเตรียมความพร้อมโครงงานวิชาชีพ', 1),
  ('club', '2569', 2, 'กิจกรรมสัมมนาวิชาชีพ', 2),
  ('flag', '2569', 1, 'เข้าแถวหน้าเสาธงประจำสัปดาห์', 1),
  ('flag', '2569', 1, 'อบรมคุณธรรมจริยธรรมหน้าเสาธง', 2),
  ('flag', '2569', 2, 'เข้าแถวหน้าเสาธงประจำสัปดาห์', 1);

-- ข้อมูลจำลอง: สัปดาห์การเช็คชื่อ (สัปดาห์ที่ 1 - 18)
INSERT IGNORE INTO `weeks` (`year_code`, `term`, `week_no`, `sort_order`) VALUES
  ('2569', 1, 1, 1), ('2569', 1, 2, 2), ('2569', 1, 3, 3), ('2569', 1, 4, 4), ('2569', 1, 5, 5), ('2569', 1, 6, 6),
  ('2569', 1, 7, 7), ('2569', 1, 8, 8), ('2569', 1, 9, 9), ('2569', 1, 10, 10), ('2569', 1, 11, 11), ('2569', 1, 12, 12),
  ('2569', 1, 13, 13), ('2569', 1, 14, 14), ('2569', 1, 15, 15), ('2569', 1, 16, 16), ('2569', 1, 17, 17), ('2569', 1, 18, 18),
  ('2569', 2, 1, 1), ('2569', 2, 2, 2), ('2569', 2, 3, 3), ('2569', 2, 4, 4), ('2569', 2, 5, 5), ('2569', 2, 6, 6),
  ('2569', 2, 7, 7), ('2569', 2, 8, 8), ('2569', 2, 9, 9), ('2569', 2, 10, 10), ('2569', 2, 11, 11), ('2569', 2, 12, 12),
  ('2569', 2, 13, 13), ('2569', 2, 14, 14), ('2569', 2, 15, 15), ('2569', 2, 16, 16), ('2569', 2, 17, 17), ('2569', 2, 18, 18);

-- ข้อมูลจำลอง: ใบเช็คชื่อตัวอย่าง (สร้างเฉพาะเมื่อยังไม่มีข้อมูลใน attendance_sessions)
INSERT INTO `attendance_sessions` (`doc_key`, `activity_type`, `class_name`, `year_code`, `term`, `activity_name`, `week_no`, `session_date`, `sort_order`)
SELECT 'att/club_c1-1_2569-1', 'club', 'ปวช.1/1', '2569', 1, 'ปฐมนิเทศชมรมวิชาชีพ', 1, DATE_SUB(CURDATE(), INTERVAL 7 DAY), 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `attendance_sessions` WHERE `doc_key` = 'att/club_c1-1_2569-1' LIMIT 1);

INSERT INTO `attendance_sessions` (`doc_key`, `activity_type`, `class_name`, `year_code`, `term`, `activity_name`, `week_no`, `session_date`, `sort_order`)
SELECT 'att/club_c1-1_2569-1', 'club', 'ปวช.1/1', '2569', 1, 'กิจกรรมพัฒนาทักษะวิชาชีพ ครั้งที่ 1', 2, CURDATE(), 2
FROM DUAL WHERE (SELECT COUNT(*) FROM `attendance_sessions` WHERE `doc_key` = 'att/club_c1-1_2569-1') = 1;

INSERT INTO `attendance_sessions` (`doc_key`, `activity_type`, `class_name`, `year_code`, `term`, `activity_name`, `week_no`, `session_date`, `sort_order`)
SELECT 'att/flag_c1-1_2569-1', 'flag', 'ปวช.1/1', '2569', 1, 'กิจกรรมหลัก', 1, DATE_SUB(CURDATE(), INTERVAL 7 DAY), 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `attendance_sessions` WHERE `doc_key` = 'att/flag_c1-1_2569-1' LIMIT 1);

INSERT INTO `attendance_sessions` (`doc_key`, `activity_type`, `class_name`, `year_code`, `term`, `activity_name`, `week_no`, `session_date`, `sort_order`)
SELECT 'att/flag_c1-1_2569-1', 'flag', 'ปวช.1/1', '2569', 1, 'กิจกรรมหลัก', 2, CURDATE(), 2
FROM DUAL WHERE (SELECT COUNT(*) FROM `attendance_sessions` WHERE `doc_key` = 'att/flag_c1-1_2569-1') = 1;

INSERT IGNORE INTO `attendance_records` (`session_id`, `student_id`, `status`, `note`)
SELECT s.id, st.student_id,
  CASE
    WHEN s.week_no = 2 AND RIGHT(st.student_id, 2) = '03' THEN 'a'
    WHEN s.week_no = 1 AND s.activity_type = 'club' AND RIGHT(st.student_id, 2) = '05' THEN 's'
    WHEN s.week_no = 2 AND s.activity_type = 'club' AND RIGHT(st.student_id, 2) = '04' THEN 'k'
    ELSE 'm'
  END,
  CASE
    WHEN s.week_no = 2 AND RIGHT(st.student_id, 2) = '03' THEN 'ติดธุระทางบ้าน'
    WHEN s.week_no = 1 AND s.activity_type = 'club' AND RIGHT(st.student_id, 2) = '05' THEN 'มีใบรับรองแพทย์'
    WHEN s.week_no = 2 AND s.activity_type = 'club' AND RIGHT(st.student_id, 2) = '04' THEN 'ลากิจส่วนตัว'
    ELSE ''
  END
FROM `attendance_sessions` s
JOIN `students` st ON st.class_name = s.class_name
WHERE s.doc_key IN ('att/club_c1-1_2569-1', 'att/flag_c1-1_2569-1');
