<?php
declare(strict_types=1);

mb_internal_encoding('UTF-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3306');
define('DB_NAME', 'club_attendance');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

/**
 * สร้างและคืนค่า PDO instance สำหรับเชื่อมต่อ MySQL (Singleton)
 */
function getPDO(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        DB_HOST,
        DB_PORT,
        DB_NAME,
        DB_CHARSET
    );

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
    ];

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    } catch (PDOException $e) {
        // กรณียังไม่ได้สร้างฐานข้อมูล club_attendance ให้สร้างให้อัตโนมัติ
        if (str_contains($e->getMessage(), '1049') || $e->getCode() === '1049') {
            $baseDsn = sprintf('mysql:host=%s;port=%s;charset=%s', DB_HOST, DB_PORT, DB_CHARSET);
            $tmp = new PDO($baseDsn, DB_USER, DB_PASS, $options);
            $tmp->exec(sprintf(
                'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                DB_NAME
            ));
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } else {
            throw $e;
        }
    }

    ensureDatabaseSchema($pdo);
    return $pdo;
}

/**
 * คืนค่ารายการ PDO ทั้งหมดที่ต้องซิงค์ข้อมูลแบบเรียลไทม์ (club_attendance และ database หากมีโครงสร้างตรงกัน)
 *
 * @return PDO[]
 */
function getSyncPDOs(): array
{
    static $pdos = null;
    if ($pdos !== null) {
        return $pdos;
    }

    $primary = getPDO();
    $pdos = [$primary];

    $mirrorNames = ['database'];
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
    ];

    foreach ($mirrorNames as $dbName) {
        if ($dbName === DB_NAME) {
            continue;
        }
        try {
            $chkDb = $primary->prepare('SELECT 1 FROM information_schema.schemata WHERE schema_name = ? LIMIT 1');
            $chkDb->execute([$dbName]);
            if (!$chkDb->fetch()) {
                continue;
            }
            $chkTbl = $primary->prepare(
                "SELECT 1 FROM information_schema.columns
                 WHERE table_schema = ? AND table_name = 'students' AND column_name = 'student_id' LIMIT 1"
            );
            $chkTbl->execute([$dbName]);
            if (!$chkTbl->fetch()) {
                continue;
            }
            $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', DB_HOST, DB_PORT, $dbName, DB_CHARSET);
            $pdos[] = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (Throwable $e) {
            error_log('Mirror DB connection skipped (' . $dbName . '): ' . $e->getMessage());
        }
    }

    return $pdos;
}

/**
 * สร้างตารางและข้อมูลเริ่มต้นอัตโนมัติ หากยังไม่ได้ Import ไฟล์ database.sql
 */
function ensureDatabaseSchema(PDO $pdo): void
{
    $chk = $pdo->prepare(
        'SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ? LIMIT 1'
    );
    $chk->execute([DB_NAME, 'admins']);
    if ($chk->fetch()) {
        return;
    }

    $sqlFile = __DIR__ . '/database.sql';
    if (is_file($sqlFile)) {
        $rawSql = file_get_contents($sqlFile);
        if ($rawSql !== false) {
            $lines = preg_split('/\r?\n/', $rawSql) ?: [];
            $cleanLines = array_filter($lines, static fn(string $l): bool => !str_starts_with(ltrim($l), '--'));
            $statements = explode(';', implode("\n", $cleanLines));
            foreach ($statements as $stmt) {
                $stmt = trim($stmt);
                if ($stmt === '' || preg_match('/^(CREATE DATABASE|USE)\b/i', $stmt)) {
                    continue;
                }
                $pdo->exec($stmt);
            }
        }
    }

    // ตรวจสอบให้แน่ใจว่ามีบัญชี admin เริ่มต้นที่ใช้งานได้กับ PHP เวอร์ชันปัจจุบัน
    $hash = password_hash('admin@2569', PASSWORD_BCRYPT);
    $clientHash = hash('sha256', 'att-web:admin@2569');
    $ins = $pdo->prepare(
        "INSERT IGNORE INTO `admins` (`username`, `display_name`, `password_hash`, `client_hash`)
         VALUES ('admin', 'คณะครู / อาจารย์ และกรรมการนักเรียน', ?, ?)"
    );
    $ins->execute([$hash, $clientHash]);
}

/**
 * ส่งข้อมูล JSON กลับไปยังฝั่งหน้าเว็บ
 */
function jsonResponse(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * ส่งข้อผิดพลาดในรูปแบบ JSON
 */
function jsonError(string $message, int $status = 400): never
{
    jsonResponse(['ok' => false, 'error' => $message], $status);
}

/**
 * อ่านข้อมูล JSON Body จาก Request
 */
function getJsonInput(): array
{
    $raw = file_get_contents('php://input');
    if ($raw !== false && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    return is_array($_POST) ? $_POST : [];
}
