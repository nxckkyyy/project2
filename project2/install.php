<?php
/**
 * install.php - หน้าตรวจสอบสถานะและติดตั้งฐานข้อมูล
 * ออกแบบด้วยธีมเขียวพิตาสิโอ (Pistachio Green) สะอาดตา รองรับ Mobile
 */
require_once __DIR__ . '/config.php';

$statusMsg = '';
$statusType = 'info';

// ตรวจสอบการกดปุ่มติดตั้งหรือรีเซ็ตข้อมูล
if (isset($_POST['action']) && $_POST['action'] === 'reset') {
    try {
        foreach (getSyncPDOs() as $dbPdo) {
            $dbPdo->exec("SET FOREIGN_KEY_CHECKS = 0");
            $dbPdo->exec("DROP TABLE IF EXISTS `attendance_records`, `attendance_sessions`, `activities`, `weeks`, `activity_announcements`, `avatars`, `documents`, `students`, `classes`, `academic_years`, `admins`");
            $dbPdo->exec("SET FOREIGN_KEY_CHECKS = 1");
            ensureDatabaseSchema($dbPdo);
        }
        $statusMsg = "ติดตั้งและรีเซ็ตฐานข้อมูลเรียบร้อยแล้ว พร้อมข้อมูลจำลองเริ่มต้นครบถ้วน!";
        $statusType = "success";
    } catch (Throwable $e) {
        $statusMsg = "เกิดข้อผิดพลาดในการติดตั้ง: " . $e->getMessage();
        $statusType = "danger";
    }
}

// ตรวจสอบสถานะระบบ
$phpOk = version_compare(PHP_VERSION, '7.4.0', '>=');
$pdoOk = extension_loaded('pdo_mysql');
$dbConnected = false;
$tablesCount = 0;
$stuCount = 0;
$sessionsCount = 0;
$syncedDbs = [];
$dbError = '';

try {
    $pdo = getPDO();
    $syncPdos = getSyncPDOs();
    $dbConnected = true;
    $tablesCount = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '" . DB_NAME . "'")->fetchColumn();
    $stuCount = (int) $pdo->query("SELECT COUNT(*) FROM `students`")->fetchColumn();
    $sessionsCount = (int) $pdo->query("SELECT COUNT(*) FROM `attendance_sessions`")->fetchColumn();
    foreach ($syncPdos as $p) {
        $syncedDbs[] = (string) $p->query("SELECT DATABASE()")->fetchColumn();
    }
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ติดตั้งและตรวจสอบระบบเช็คชื่อกิจกรรม</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Thai:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
:root {
  --bg: #F4F6F6;
  --card: #ffffff;
  --text: #26331f;
  --muted: #607d3b;
  --accent: #b2d3c2;
  --accent-d: #98bf64;
  --strong: #607d3b;
  --btn-green: #27AE60;
  --line: #c9dfd1;
  --err: #c0392b;
  --ok: #27AE60;
}
body {
  margin: 0;
  padding: 24px 16px;
  background: var(--bg);
  color: var(--text);
  font-family: 'IBM Plex Sans Thai', system-ui, sans-serif;
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 100vh;
  box-sizing: border-box;
}
.box {
  background: var(--card);
  border: 1px solid var(--line);
  border-radius: 18px;
  padding: 32px 28px;
  width: 100%;
  max-width: 520px;
  box-shadow: 0 4px 20px rgba(96,125,59,0.08);
}
h1 {
  font-size: 1.35rem;
  margin: 0 0 6px;
  text-align: center;
  color: var(--strong);
}
p.sub {
  margin: 0 0 24px;
  text-align: center;
  color: var(--muted);
  font-size: 0.9rem;
}
.item {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 12px 14px;
  border-radius: 10px;
  background: #f8faf8;
  border: 1px solid var(--line);
  margin-bottom: 10px;
  font-size: 0.92rem;
}
.badge {
  font-weight: 600;
  padding: 4px 12px;
  border-radius: 99px;
  font-size: 0.82rem;
}
.badge.ok { background: #e8f5e9; color: var(--ok); }
.badge.err { background: #ffebee; color: var(--err); }
.alert {
  padding: 12px 16px;
  border-radius: 10px;
  margin-bottom: 18px;
  font-size: 0.88rem;
  font-weight: 500;
}
.alert.success { background: #e8f5e9; color: var(--ok); border: 1px solid #c8e6c9; }
.alert.danger { background: #ffebee; color: var(--err); border: 1px solid #ffcdd2; }
.actions {
  display: flex;
  flex-direction: column;
  gap: 10px;
  margin-top: 22px;
}
.btn {
  display: block;
  width: 100%;
  padding: 12px;
  border: 0;
  border-radius: 10px;
  font: inherit;
  font-weight: 600;
  cursor: pointer;
  text-align: center;
  text-decoration: none;
  box-sizing: border-box;
  transition: all 0.2s ease;
}
.btn-primary { background: var(--btn-green); color: #fff; }
.btn-primary:hover { background: #219150; }
.btn-secondary { background: var(--accent); color: var(--text); }
.btn-secondary:hover { background: var(--accent-d); }
.note {
  margin-top: 18px;
  font-size: 0.82rem;
  color: var(--muted);
  line-height: 1.5;
  text-align: center;
}
</style>
</head>
<body>
<div class="box">
  <h1>ระบบเช็คชื่อกิจกรรมหน้าเสาธงและในแผนก</h1>
  <p class="sub">การเชื่อมต่อฐานข้อมูล MySQL (XAMPP)</p>

  <?php if (!empty($statusMsg)): ?>
    <div class="alert <?= htmlspecialchars($statusType) ?>">
      <?= htmlspecialchars($statusMsg) ?>
    </div>
  <?php endif; ?>

  <div class="item">
    <span>PHP Version (>= 7.4)</span>
    <span class="badge <?= $phpOk ? 'ok' : 'err' ?>"><?= PHP_VERSION ?> <?= $phpOk ? '✓ ผ่าน' : '✗ ไม่ผ่าน' ?></span>
  </div>

  <div class="item">
    <span>PHP PDO MySQL Driver</span>
    <span class="badge <?= $pdoOk ? 'ok' : 'err' ?>"><?= $pdoOk ? '✓ เปิดใช้งานแล้ว' : '✗ ไม่พบไดรเวอร์' ?></span>
  </div>

  <div class="item">
    <span>สถานะ MySQL Database (<?= DB_NAME ?>)</span>
    <span class="badge <?= $dbConnected ? 'ok' : 'err' ?>"><?= $dbConnected ? '✓ เชื่อมต่อสำเร็จ' : '✗ เชื่อมต่อไม่ได้' ?></span>
  </div>

  <?php if ($dbConnected): ?>
    <div class="item">
      <span>ฐานข้อมูลที่ซิงค์แบบเรียลไทม์</span>
      <span class="badge ok"><?= htmlspecialchars(implode(', ', $syncedDbs)) ?></span>
    </div>

    <div class="item">
      <span>จำนวนตารางในฐานข้อมูล</span>
      <span class="badge ok"><?= $tablesCount ?> ตาราง</span>
    </div>

    <div class="item">
      <span>รายชื่อนักศึกษาในระบบ</span>
      <span class="badge ok"><?= $stuCount ?> คน</span>
    </div>

    <div class="item">
      <span>ใบเช็คชื่อในระบบ</span>
      <span class="badge ok"><?= $sessionsCount ?> ครั้ง</span>
    </div>
  <?php else: ?>
    <div class="alert danger">
      <strong>ข้อผิดพลาด:</strong> <?= htmlspecialchars($dbError) ?><br>
      <small>* กรุณาตรวจสอบว่าเปิด MySQL ใน XAMPP Control Panel เรียบร้อยแล้ว</small>
    </div>
  <?php endif; ?>

  <div class="actions">
    <a href="index.php" class="btn btn-primary">เข้าสู่ระบบเช็คชื่อ (Open System)</a>
    
    <form method="POST" onsubmit="return confirm('⚠️ ต้องการรีเซ็ตฐานข้อมูลและสร้างข้อมูลตัวอย่างใหม่หรือไม่?');">
      <input type="hidden" name="action" value="reset">
      <button type="submit" class="btn btn-secondary">รีเซ็ต / สร้างตารางและข้อมูลตัวอย่างใหม่</button>
    </form>
  </div>

  <div class="note">
    <strong>บัญชีผู้ใช้เริ่มต้น:</strong><br>
    • ครู/อาจารย์: รหัสผ่าน <code>admin@2569</code><br>
    • นักเรียน: รหัส 11 หลัก เช่น <code>66209010001</code> (ปวช.1/1)
  </div>
</div>
</body>
</html>
