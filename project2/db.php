<?php
/**
 * db.php - การเชื่อมต่อฐานข้อมูล MySQL ด้วย PDO สำหรับระบบเช็คชื่อกิจกรรม
 * รองรับ XAMPP พร้อมระบบ Auto-Create Database และ Auto-Migration
 */

// กำหนดค่าการเชื่อมต่อฐานข้อมูล (XAMPP Default)
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_USER', 'root');
define('DB_PASS', '');

// ตรวจสอบชื่อฐานข้อมูล: หากมี 'database' (ตามที่ผู้ใช้เปิดใน phpMyAdmin) ให้ใช้ 'database' มิฉะนั้นใช้ 'attendance_db'
function resolveDbName() {
    static $resolved = null;
    if ($resolved !== null) return $resolved;

    $dsnWithoutDb = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";charset=utf8mb4";
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT];
    try {
        $p = new PDO($dsnWithoutDb, DB_USER, DB_PASS, $options);
        $dbs = $p->query("SHOW DATABASES")->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('database', $dbs)) {
            $resolved = 'database';
            return $resolved;
        }
        if (in_array('attendance_db', $dbs)) {
            $resolved = 'attendance_db';
            return $resolved;
        }
    } catch (Exception $e) {}

    $resolved = 'database';
    return $resolved;
}

if (!defined('DB_NAME')) {
    define('DB_NAME', resolveDbName());
}

function getDB() {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $dsnWithoutDb = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";charset=utf8mb4";
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"
    ];

    try {
        // ลองเชื่อมต่อฐานข้อมูลโดยตรง
        $dsnWithDb = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4";
        $pdo = new PDO($dsnWithDb, DB_USER, DB_PASS, $options);
    } catch (PDOException $e) {
        // หากยังไม่มีฐานข้อมูล (Error 1049) ให้สร้างฐานข้อมูลใหม่อัตโนมัติ
        if ($e->getCode() == 1049 || strpos($e->getMessage(), 'Unknown database') !== false) {
            try {
                $tempPdo = new PDO($dsnWithoutDb, DB_USER, DB_PASS, $options);
                $tempPdo->exec("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
                $pdo = new PDO($dsnWithDb, DB_USER, DB_PASS, $options);
            } catch (PDOException $ex) {
                error_log("Database creation failed: " . $ex->getMessage());
                throw $ex;
            }
        } else {
            throw $e;
        }
    }

    // ตรวจสอบและสร้างตารางรวมถึงข้อมูลเริ่มต้นอัตโนมัติ
    initDatabase($pdo);
    return $pdo;
}

/**
 * ดึงรายการการเชื่อมต่อไปยังทุกฐานข้อมูลที่เกี่ยวข้อง (database และ attendance_db)
 * เพื่อรองรับการซิงค์ข้อมูลพร้อมกันแบบ Dual-Database
 */
function getAllDBs() {
    static $list = null;
    if ($list !== null) return $list;

    $list = [];
    $primary = getDB();
    $list[] = $primary;

    $targetDbs = ['database', 'attendance_db'];
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"
    ];

    foreach ($targetDbs as $db) {
        if ($db === DB_NAME) continue;
        try {
            $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . $db . ";charset=utf8mb4";
            $sec = new PDO($dsn, DB_USER, DB_PASS, $options);
            initDatabase($sec);
            $list[] = $sec;
        } catch (Exception $e) {}
    }
    return $list;
}

/**
 * รันคำสั่งเขียน SQL (INSERT/UPDATE/DELETE) ไปยังทุกฐานข้อมูลที่พบ
 */
function executeMultiDB($query, $params = []) {
    $pdos = getAllDBs();
    $lastStmt = null;
    foreach ($pdos as $p) {
        try {
            $stmt = $p->prepare($query);
            $stmt->execute($params);
            $lastStmt = $stmt;
        } catch (Exception $e) {
            error_log("MultiDB write error: " . $e->getMessage());
        }
    }
    return $lastStmt;
}

/**
 * ดึงชื่อคอลัมน์ของตาราง system_docs ให้ยืดหยุ่น รองรับทั้ง path/data_json และ doc_path/doc_data
 */
function getSystemDocsCols($pdo) {
    static $cols = null;
    if ($cols !== null) {
        return $cols;
    }

    $p = 'path';
    $d = 'data_json';

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `system_docs`");
        $all = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (in_array('doc_path', $all)) {
            $p = 'doc_path';
        } elseif (in_array('path', $all)) {
            $p = 'path';
        }

        if (in_array('doc_data', $all)) {
            $d = 'doc_data';
        } elseif (in_array('data_json', $all)) {
            $d = 'data_json';
        } elseif (in_array('data', $all)) {
            $d = 'data';
        }
    } catch (Exception $e) {}

    $cols = ['path' => $p, 'data' => $d];
    return $cols;
}

/**
 * สร้างตารางในระบบหากยังไม่มี
 */
function initDatabase($pdo) {
    // 1. ตาราง system_docs เก็บข้อมูล Key-Value (JSON) สำหรับระบบ Hybrid Storage
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `system_docs` (
            `path` VARCHAR(255) NOT NULL,
            `data_json` LONGTEXT NOT NULL,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`path`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 2. ตาราง students เก็บข้อมูลนักเรียน/นักศึกษา
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `students` (
            `id` VARCHAR(20) NOT NULL,
            `name` VARCHAR(255) NOT NULL,
            `cls` VARCHAR(50) NOT NULL,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            INDEX `idx_cls` (`cls`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 3. ตาราง classes เก็บรายชื่อชั้นเรียน
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `classes` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(50) NOT NULL UNIQUE,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 4. ตาราง attendance_records สำหรับการสืบค้นประวัติการเช็คชื่อเชิงสัมพันธ์ (Relational)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `attendance_records` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `act_type` VARCHAR(20) NOT NULL DEFAULT 'flag',
            `class_name` VARCHAR(50) NOT NULL,
            `academic_year` VARCHAR(10) NOT NULL,
            `term` VARCHAR(5) NOT NULL,
            `week_num` INT NOT NULL,
            `activity_name` VARCHAR(255) NOT NULL,
            `activity_date` DATE NOT NULL,
            `student_id` VARCHAR(20) NOT NULL,
            `status` VARCHAR(5) NOT NULL DEFAULT 'm',
            `note` VARCHAR(255) DEFAULT '',
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `unique_student_att` (`act_type`, `class_name`, `academic_year`, `term`, `week_num`, `student_id`),
            INDEX `idx_search` (`student_id`, `academic_year`, `term`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5. ตรวจสอบว่ามีข้อมูลเริ่มต้นหรือยัง ถ้ายังไม่มีให้ใส่ Seed Data
    seedDefaultData($pdo);
}

/**
 * เติมข้อมูลตั้งต้นสำหรับเปิดใช้งานครั้งแรก
 */
function seedDefaultData($pdo) {
    // 1. ตรวจสอบและ Seed ตาราง system_docs
    $stmtDocs = $pdo->query("SELECT COUNT(*) FROM `system_docs`");
    $hasDocs = ($stmtDocs->fetchColumn() > 0);

    // 2. ตรวจสอบตาราง classes
    $stmtCls = $pdo->query("SELECT COUNT(*) FROM `classes`");
    $hasClasses = ($stmtCls->fetchColumn() > 0);

    // 3. ตรวจสอบตาราง students
    $stmtStu = $pdo->query("SELECT COUNT(*) FROM `students`");
    $hasStudents = ($stmtStu->fetchColumn() > 0);

    $defaultClasses = ["ปวช.1/1", "ปวช.1/2", "ปวช.2/1", "ปวช.3/1", "ปวส.1/1", "ปวส.2/1"];
    if (!$hasClasses) {
        $insertClass = $pdo->prepare("INSERT IGNORE INTO `classes` (`name`) VALUES (?)");
        foreach ($defaultClasses as $c) {
            $insertClass->execute([$c]);
        }
    }

    if (!$hasStudents) {
        $sampleStudents = [
            ['id' => '66209010001', 'name' => 'นายกิตติศักดิ์ มณีรัตน์', 'cls' => 'ปวช.1/1'],
            ['id' => '66209010002', 'name' => 'นางสาวจิดาภา สุขเจริญ', 'cls' => 'ปวช.1/1'],
            ['id' => '66209010003', 'name' => 'นายชลวิทย์ วงศ์สว่าง', 'cls' => 'ปวช.1/1'],
            ['id' => '66209010004', 'name' => 'นางสาวณัฐธิดา บุญส่ง', 'cls' => 'ปวช.1/1'],
            ['id' => '66209010005', 'name' => 'นายธนากร สดใส', 'cls' => 'ปวช.1/1'],
            ['id' => '66209010006', 'name' => 'นายปิยะพงษ์ ยอดเยี่ยม', 'cls' => 'ปวช.1/1'],
            ['id' => '66209010007', 'name' => 'นางสาวพิมพา พรประเสริฐ', 'cls' => 'ปวช.1/1'],
            ['id' => '66209010008', 'name' => 'นายวรเมธ เกียรติคุณ', 'cls' => 'ปวช.1/1'],
            ['id' => '66209010021', 'name' => 'นายก้องภพ อัมพร', 'cls' => 'ปวช.1/2'],
            ['id' => '66209010022', 'name' => 'นางสาวขวัญชนก รักษ์ดี', 'cls' => 'ปวช.1/2'],
            ['id' => '66209010023', 'name' => 'นายธีรภัทร ชาญชัย', 'cls' => 'ปวช.1/2'],
            ['id' => '65209010001', 'name' => 'นายพีรพล เจริญสุข', 'cls' => 'ปวช.2/1'],
            ['id' => '65209010002', 'name' => 'นางสาววาริณี ศรีสุข', 'cls' => 'ปวช.2/1'],
            ['id' => '64209010001', 'name' => 'นายอัครเดช รุ่งเรือง', 'cls' => 'ปวช.3/1'],
            ['id' => '66309010001', 'name' => 'นายสิทธิชัย มีโชค', 'cls' => 'ปวส.1/1'],
        ];
        $insertStudent = $pdo->prepare("INSERT INTO `students` (`id`, `name`, `cls`, `updated_at`) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE `name`=VALUES(`name`), `cls`=VALUES(`cls`), `updated_at`=NOW()");
        foreach ($sampleStudents as $s) {
            $insertStudent->execute([$s['id'], $s['name'], $s['cls']]);
        }
    }

    if ($hasDocs) {
        return; // system_docs มีแล้วไม่ต้องทำซ้ำ
    }

    // 1. ค่าเริ่มต้นรหัสผ่าน Admin (admin@2569) ผ่าน hash 'att-web:admin@2569'
    $adminHash = '0f4b7a4315cfad9fae1e99919cd4a02a4e8042a2a9b5e90d66f4fbbddc5601ea';
    $authDoc = json_encode(['adminHash' => $adminHash], JSON_UNESCAPED_UNICODE);

    // 2. ระดับชั้นเริ่มต้น
    $defaultClasses = ["ปวช.1/1", "ปวช.1/2", "ปวช.2/1", "ปวช.3/1", "ปวส.1/1", "ปวส.2/1"];
    $classesDoc = json_encode(['list' => $defaultClasses], JSON_UNESCAPED_UNICODE);

    // 3. ปีการศึกษาเริ่มต้น
    $yearsDoc = json_encode(['list' => ["2569", "2568"]], JSON_UNESCAPED_UNICODE);

    // 4. กิจกรรมชมรม/แผนก
    $activityClub = json_encode([
        'title' => 'กิจกรรมอบรมคุณธรรม จริยธรรม และปฐมนิเทศชมรมวิชาชีพ',
        'date'  => date('Y-m-d', strtotime('+3 days')),
        'what'  => 'เข้าร่วมพิธีเปิดกิจกรรมชมรมวิชาชีพ และรับฟังการบรรยายพิเศษจากวิทยากรผู้ทรงคุณวุฒิ',
        'prep'  => 'สมุดบันทึก ปากกา และบัตรประจำตัวนักเรียน/นักศึกษา',
        'dress' => 'ชุดนักเรียน/นักศึกษา ถูกระเบียบวิทยาลัย',
        'note'  => 'เริ่มลงทะเบียนเวลา 08.00 น. ณ หอประชุมใหญ่'
    ], JSON_UNESCAPED_UNICODE);

    // 5. กิจกรรมหน้าเสาธง
    $activityFlag = json_encode([
        'title' => 'กิจกรรมการเข้าแถวเคารพธงชาติและสวดมนต์',
        'date'  => date('Y-m-d'),
        'what'  => 'เข้าแถวเคารพธงชาติ สวดมนต์ ร้องเพลงสรรเสริญพระบารมี และรับฟังโอวาทจากครูเวรประจำวัน',
        'prep'  => 'พร้อมเพรียง ณ จุดเช็คชื่อประจำแผนกวิชา',
        'dress' => 'ชุดนักเรียน/ชุดฝึกงานตามตารางเรียนประจำวัน',
        'note'  => 'เข้าแถวพร้อมกันก่อนเวลา 07.45 น.'
    ], JSON_UNESCAPED_UNICODE);

    // 6. กิจกรรมย่อยและสัปดาห์
    $actsClub = json_encode(['list' => ['ปฐมนิเทศชมรม', 'กิจกรรมพัฒนาทักษะวิชาชีพ ครั้งที่ 1', 'กิจกรรมจิตอาสาพัฒนาแผนก', 'การแข่งขันวิชาชีพภายใน']], JSON_UNESCAPED_UNICODE);
    $actsFlag = json_encode(['list' => ['กิจกรรมการเข้าแถวหน้าเสาธง']], JSON_UNESCAPED_UNICODE);
    $weeks = json_encode(['list' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18]], JSON_UNESCAPED_UNICODE);

    // บันทึกลงตาราง system_docs
    $c = getSystemDocsCols($pdo);
    $insertDoc = $pdo->prepare("INSERT INTO `system_docs` (`{$c['path']}`, `{$c['data']}`, `updated_at`) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE `{$c['data']}` = VALUES(`{$c['data']}`), `updated_at` = NOW()");
    $insertDoc->execute(['config/auth', $authDoc]);
    $insertDoc->execute(['home/classes', $classesDoc]);
    $insertDoc->execute(['home/years', $yearsDoc]);
    $insertDoc->execute(['home/activity-club', $activityClub]);
    $insertDoc->execute(['home/activity-flag', $activityFlag]);
    $insertDoc->execute(['home/acts-club-2569-1', $actsClub]);
    $insertDoc->execute(['home/acts-flag-2569-1', $actsFlag]);
    $insertDoc->execute(['home/weeks-2569-1', $weeks]);

    // บันทึกลงตาราง classes
    $insertClass = $pdo->prepare("INSERT IGNORE INTO `classes` (`name`) VALUES (?)");
    foreach ($defaultClasses as $c) {
        $insertClass->execute([$c]);
    }

    // 7. Seed รายชื่อนักศึกษาตัวอย่างระดับ ปวช. และ ปวส.
    $sampleStudents = [
        ['id' => '66209010001', 'name' => 'นายกิตติศักดิ์ มณีรัตน์', 'cls' => 'ปวช.1/1'],
        ['id' => '66209010002', 'name' => 'นางสาวจิดาภา สุขเจริญ', 'cls' => 'ปวช.1/1'],
        ['id' => '66209010003', 'name' => 'นายชลวิทย์ วงศ์สว่าง', 'cls' => 'ปวช.1/1'],
        ['id' => '66209010004', 'name' => 'นางสาวณัฐธิดา บุญส่ง', 'cls' => 'ปวช.1/1'],
        ['id' => '66209010005', 'name' => 'นายธนากร สดใส', 'cls' => 'ปวช.1/1'],
        ['id' => '66209010006', 'name' => 'นายปิยะพงษ์ ยอดเยี่ยม', 'cls' => 'ปวช.1/1'],
        ['id' => '66209010007', 'name' => 'นางสาวพิมพา พรประเสริฐ', 'cls' => 'ปวช.1/1'],
        ['id' => '66209010008', 'name' => 'นายวรเมธ เกียรติคุณ', 'cls' => 'ปวช.1/1'],
        ['id' => '66209010021', 'name' => 'นายก้องภพ อัมพร', 'cls' => 'ปวช.1/2'],
        ['id' => '66209010022', 'name' => 'นางสาวขวัญชนก รักษ์ดี', 'cls' => 'ปวช.1/2'],
        ['id' => '66209010023', 'name' => 'นายธีรภัทร ชาญชัย', 'cls' => 'ปวช.1/2'],
        ['id' => '65209010001', 'name' => 'นายพีรพล เจริญสุข', 'cls' => 'ปวช.2/1'],
        ['id' => '65209010002', 'name' => 'นางสาววาริณี ศรีสุข', 'cls' => 'ปวช.2/1'],
        ['id' => '64209010001', 'name' => 'นายอัครเดช รุ่งเรือง', 'cls' => 'ปวช.3/1'],
        ['id' => '66309010001', 'name' => 'นายสิทธิชัย มีโชค', 'cls' => 'ปวส.1/1'],
    ];

    $insertStudent = $pdo->prepare("INSERT INTO `students` (`id`, `name`, `cls`, `updated_at`) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE `name`=VALUES(`name`), `cls`=VALUES(`cls`), `updated_at`=NOW()");
    foreach ($sampleStudents as $s) {
        $insertStudent->execute([$s['id'], $s['name'], $s['cls']]);
    }

    // 8. สร้างใบเช็คชื่อตัวอย่างสำหรับ ปวช.1/1 (สัปดาห์ที่ 1 และ 2)
    $today = date('Y-m-d');
    $lastWeek = date('Y-m-d', strtotime('-7 days'));
    
    // หน้าเสาธง ปวช.1/1
    $flagPapers = [
        'papers' => [
            [
                'a' => 'กิจกรรมการเข้าแถวหน้าเสาธง',
                'w' => 1,
                'd' => $lastWeek,
                'm' => [
                    '66209010001' => 'm',
                    '66209010002' => 'm',
                    '66209010003' => 'm',
                    '66209010004' => 'm',
                    '66209010005' => 'm',
                    '66209010006' => 'm',
                    '66209010007' => 'm',
                    '66209010008' => 'm'
                ],
                'n' => []
            ],
            [
                'a' => 'กิจกรรมการเข้าแถวหน้าเสาธง',
                'w' => 2,
                'd' => $today,
                'm' => [
                    '66209010001' => 'm',
                    '66209010002' => 'm',
                    '66209010003' => 'a', // ขาด
                    '66209010004' => 'm',
                    '66209010005' => 'm',
                    '66209010006' => 'm',
                    '66209010007' => 'm',
                    '66209010008' => 'a'  // ขาด
                ],
                'n' => [
                    '66209010003' => 'ไม่แจ้งสาเหตุ',
                    '66209010008' => 'ติดธุระทางบ้าน'
                ]
            ]
        ]
    ];
    $insertDoc->execute(['att/flag_c1-1_2569-1', json_encode($flagPapers, JSON_UNESCAPED_UNICODE)]);

    // กิจกรรมชมรม ปวช.1/1
    $clubPapers = [
        'papers' => [
            [
                'a' => 'ปฐมนิเทศชมรม',
                'w' => 1,
                'd' => $lastWeek,
                'm' => [
                    '66209010001' => 'm',
                    '66209010002' => 'm',
                    '66209010003' => 'l', // สาย
                    '66209010004' => 'm',
                    '66209010005' => 'm',
                    '66209010006' => 's', // ลาป่วย
                    '66209010007' => 'm',
                    '66209010008' => 'm'
                ],
                'n' => [
                    '66209010003' => 'มาสาย 10 นาที',
                    '66209010006' => 'มีใบรับรองแพทย์'
                ]
            ]
        ]
    ];
    $insertDoc->execute(['att/club_c1-1_2569-1', json_encode($clubPapers, JSON_UNESCAPED_UNICODE)]);
}
