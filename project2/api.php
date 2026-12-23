<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * แปลงค่าสตริงวันที่ว่างให้เป็น null เพื่อรองรับ MySQL Strict Mode
 */
function normalizeDate(?string $val): ?string
{
    $v = trim((string) $val);
    if ($v === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        return null;
    }
    return $v;
}

/**
 * แปลงรหัสห้อง (เช่น c1-1, s2-1) เป็นชื่อชั้นเรียนเต็ม (เช่น ปวช.1/1, ปวส.2/1)
 */
function decodeClassPart(string $part): string
{
    if (preg_match('/^c(\d+)-(\d+)$/', $part, $m)) {
        return 'ปวช.' . $m[1] . '/' . $m[2];
    }
    if (preg_match('/^s(\d+)-(\d+)$/', $part, $m)) {
        return 'ปวส.' . $m[1] . '/' . $m[2];
    }
    return $part;
}

/**
 * แปลงชื่อชั้นเรียนเต็มเป็นรหัสห้องสำหรับ doc_key
 */
function encodeClassPart(string $className): string
{
    if (preg_match('/^(ปวช|ปวส)\.(\d+)\/(\d+)$/u', $className, $m)) {
        $prefix = $m[1] === 'ปวช' ? 'c' : 's';
        return $prefix . $m[2] . '-' . $m[3];
    }
    return $className;
}

/**
 * ตรวจสอบและเพิ่มปีการศึกษาอัตโนมัติหากยังไม่มีในตาราง academic_years
 */
function ensureYearExists(PDO $pdo, string $yearCode): void
{
    $yearCode = trim($yearCode);
    if ($yearCode === '') {
        return;
    }
    $stmt = $pdo->prepare('INSERT IGNORE INTO academic_years (year_code, sort_order) VALUES (?, 99)');
    $stmt->execute([$yearCode]);
}

/**
 * อ่านเอกสารจากตาราง MySQL ที่เหมาะสมตาม path
 */
function handleGetDoc(PDO $pdo, string $path): array
{
    $path = trim($path);

    // 1. การตั้งค่า auth (ไม่เปิดเผยแฮชรหัสผ่าน)
    if ($path === 'config/auth') {
        $stmt = $pdo->query("SELECT id FROM admins WHERE username = 'admin' LIMIT 1");
        return ['configured' => (bool) $stmt->fetch()];
    }

    // 2. รายการระดับชั้นเรียน
    if ($path === 'home/classes') {
        $stmt = $pdo->query('SELECT name FROM classes ORDER BY sort_order ASC, id ASC');
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return ['list' => $rows];
    }

    // 3. รายการปีการศึกษา
    if ($path === 'home/years') {
        $stmt = $pdo->query('SELECT year_code FROM academic_years ORDER BY sort_order ASC, year_code DESC');
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return ['list' => $rows];
    }

    // 4. ประกาศกิจกรรมหน้าหลัก
    if ($path === 'home/activity' || $path === 'home/activity-club' || $path === 'home/activity-flag') {
        $type = $path === 'home/activity-flag' ? 'flag' : 'club';
        $stmt = $pdo->prepare(
            'SELECT event_date AS `date`, title, what_text AS `what`, prep_text AS prep,
                    dress_text AS dress, note_text AS note, poster_img AS img
             FROM activity_announcements WHERE activity_type = ? LIMIT 1'
        );
        $stmt->execute([$type]);
        $row = $stmt->fetch();
        if (!$row) {
            return [];
        }
        $hasContent = false;
        foreach ($row as $v) {
            if ($v !== null && $v !== '') {
                $hasContent = true;
                break;
            }
        }
        if (!$hasContent) {
            return [];
        }
        return [
            'date'  => $row['date'] ?? '',
            'title' => $row['title'] ?? '',
            'what'  => $row['what'] ?? '',
            'prep'  => $row['prep'] ?? '',
            'dress' => $row['dress'] ?? '',
            'note'  => $row['note'] ?? '',
            'img'   => $row['img'] ?? '',
        ];
    }

    // 5. รายชื่อกิจกรรมย่อยตามประเภท/ปี/เทอม
    if (preg_match('/^home\/acts-(club|flag)-(\d{4})-(\d+)$/', $path, $m)) {
        $stmt = $pdo->prepare(
            'SELECT name FROM activities
             WHERE activity_type = ? AND year_code = ? AND term = ?
             ORDER BY sort_order ASC, id ASC'
        );
        $stmt->execute([$m[1], $m[2], (int) $m[3]]);
        return ['list' => $stmt->fetchAll(PDO::FETCH_COLUMN)];
    }

    // 6. รายการสัปดาห์ตามปี/เทอม
    if (preg_match('/^home\/weeks-(\d{4})-(\d+)$/', $path, $m)) {
        $stmt = $pdo->prepare(
            'SELECT CAST(week_no AS CHAR) FROM weeks
             WHERE year_code = ? AND term = ?
             ORDER BY sort_order ASC, id ASC'
        );
        $stmt->execute([$m[1], (int) $m[2]]);
        return ['list' => $stmt->fetchAll(PDO::FETCH_COLUMN)];
    }

    // 7. ใบเช็คชื่อรายห้อง (att/{type}_{cls}_{year}-{term})
    if (preg_match('/^att\/(club|flag)_(.+)_(\d{4})-(\d+)$/', $path, $m)) {
        $stmt = $pdo->prepare(
            'SELECT id, activity_name, week_no, session_date
             FROM attendance_sessions
             WHERE doc_key = ?
             ORDER BY sort_order ASC, id ASC'
        );
        $stmt->execute([$path]);
        $sessions = $stmt->fetchAll();

        if (!$sessions) {
            return ['papers' => []];
        }

        $sessionIds = array_map(static fn(array $s): int => (int) $s['id'], $sessions);
        $placeholders = implode(',', array_fill(0, count($sessionIds), '?'));
        $recStmt = $pdo->prepare(
            "SELECT session_id, student_id, status, note
             FROM attendance_records
             WHERE session_id IN ($placeholders)"
        );
        $recStmt->execute($sessionIds);

        $bySession = [];
        while ($rec = $recStmt->fetch()) {
            $sid = (int) $rec['session_id'];
            if (!isset($bySession[$sid])) {
                $bySession[$sid] = ['m' => [], 'n' => []];
            }
            $bySession[$sid]['m'][$rec['student_id']] = $rec['status'];
            if ($rec['note'] !== '') {
                $bySession[$sid]['n'][$rec['student_id']] = $rec['note'];
            }
        }

        $papers = [];
        foreach ($sessions as $s) {
            $sid = (int) $s['id'];
            $recData = $bySession[$sid] ?? ['m' => new stdClass(), 'n' => new stdClass()];
            $papers[] = [
                'a' => $s['activity_name'],
                'w' => (int) $s['week_no'],
                'd' => $s['session_date'] ?? '',
                'm' => empty($recData['m']) ? new stdClass() : $recData['m'],
                'n' => empty($recData['n']) ? new stdClass() : $recData['n'],
            ];
        }

        return ['papers' => $papers];
    }

    // 8. รูปโปรไฟล์
    if (preg_match('/^avatar\/(.+)$/', $path, $m)) {
        $stmt = $pdo->prepare('SELECT img_data FROM avatars WHERE owner_key = ? LIMIT 1');
        $stmt->execute([$m[1]]);
        $img = $stmt->fetchColumn();
        return $img ? ['img' => $img] : [];
    }

    // 9. เอกสารทั่วไป (fallback)
    $stmt = $pdo->prepare('SELECT doc_json FROM documents WHERE doc_path = ? LIMIT 1');
    $stmt->execute([$path]);
    $raw = $stmt->fetchColumn();
    if ($raw === false) {
        return [];
    }
    $decoded = json_decode((string) $raw, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * บันทึกเอกสารลงตาราง MySQL ที่เหมาะสมตาม path
 */
function handleSetDoc(PDO $pdo, string $path, array $data): void
{
    $path = trim($path);
    if ($path === '') {
        jsonError('ไม่พบ path ของเอกสาร', 400);
    }

    // 1. การตั้งค่ารหัสผ่านผู้ดูแลระบบ
    if ($path === 'config/auth') {
        $pdo->beginTransaction();
        try {
            if (!empty($data['password']) && is_string($data['password'])) {
                $pw = $data['password'];
                $hash = password_hash($pw, PASSWORD_BCRYPT);
                $clientHash = hash('sha256', 'att-web:' . $pw);
                $stmt = $pdo->prepare(
                    "INSERT INTO admins (username, password_hash, client_hash)
                     VALUES ('admin', ?, ?)
                     ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), client_hash = VALUES(client_hash)"
                );
                $stmt->execute([$hash, $clientHash]);
            } elseif (!empty($data['adminHash']) && is_string($data['adminHash'])) {
                $stmt = $pdo->prepare("UPDATE admins SET client_hash = ? WHERE username = 'admin'");
                $stmt->execute([$data['adminHash']]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return;
    }

    // 2. รายการระดับชั้นเรียน
    if ($path === 'home/classes') {
        $list = isset($data['list']) && is_array($data['list']) ? $data['list'] : [];
        $pdo->beginTransaction();
        try {
            $pdo->exec('DELETE FROM classes');
            $stmt = $pdo->prepare('INSERT IGNORE INTO classes (name, sort_order) VALUES (?, ?)');
            $i = 1;
            foreach ($list as $clsName) {
                $clsName = trim((string) $clsName);
                if ($clsName !== '') {
                    $stmt->execute([$clsName, $i++]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return;
    }

    // 3. รายการปีการศึกษา
    if ($path === 'home/years') {
        $list = isset($data['list']) && is_array($data['list']) ? $data['list'] : [];
        $pdo->beginTransaction();
        try {
            $clean = [];
            foreach ($list as $yr) {
                $yr = trim((string) $yr);
                if ($yr !== '' && !in_array($yr, $clean, true)) {
                    $clean[] = $yr;
                }
            }
            $ins = $pdo->prepare(
                'INSERT INTO academic_years (year_code, sort_order) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE sort_order = VALUES(sort_order)'
            );
            foreach ($clean as $idx => $yr) {
                $ins->execute([$yr, $idx + 1]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return;
    }

    // 4. ประกาศกิจกรรมหน้าหลัก
    if ($path === 'home/activity' || $path === 'home/activity-club' || $path === 'home/activity-flag') {
        $type = $path === 'home/activity-flag' ? 'flag' : 'club';
        $stmt = $pdo->prepare(
            'INSERT INTO activity_announcements
                (activity_type, event_date, title, what_text, prep_text, dress_text, note_text, poster_img)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                event_date = VALUES(event_date),
                title      = VALUES(title),
                what_text  = VALUES(what_text),
                prep_text  = VALUES(prep_text),
                dress_text = VALUES(dress_text),
                note_text  = VALUES(note_text),
                poster_img = VALUES(poster_img)'
        );
        $stmt->execute([
            $type,
            normalizeDate($data['date'] ?? null),
            trim((string) ($data['title'] ?? '')),
            trim((string) ($data['what'] ?? '')),
            trim((string) ($data['prep'] ?? '')),
            trim((string) ($data['dress'] ?? '')),
            trim((string) ($data['note'] ?? '')),
            (string) ($data['img'] ?? ''),
        ]);
        return;
    }

    // 5. รายชื่อกิจกรรมย่อยตามประเภท/ปี/เทอม
    if (preg_match('/^home\/acts-(club|flag)-(\d{4})-(\d+)$/', $path, $m)) {
        $type = $m[1];
        $year = $m[2];
        $term = (int) $m[3];
        $list = isset($data['list']) && is_array($data['list']) ? $data['list'] : [];

        $pdo->beginTransaction();
        try {
            ensureYearExists($pdo, $year);
            $del = $pdo->prepare('DELETE FROM activities WHERE activity_type = ? AND year_code = ? AND term = ?');
            $del->execute([$type, $year, $term]);

            $ins = $pdo->prepare(
                'INSERT IGNORE INTO activities (activity_type, year_code, term, name, sort_order)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $i = 1;
            foreach ($list as $actName) {
                $actName = trim((string) $actName);
                if ($actName !== '') {
                    $ins->execute([$type, $year, $term, $actName, $i++]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return;
    }

    // 6. รายการสัปดาห์ตามปี/เทอม
    if (preg_match('/^home\/weeks-(\d{4})-(\d+)$/', $path, $m)) {
        $year = $m[1];
        $term = (int) $m[2];
        $list = isset($data['list']) && is_array($data['list']) ? $data['list'] : [];

        $pdo->beginTransaction();
        try {
            ensureYearExists($pdo, $year);
            $del = $pdo->prepare('DELETE FROM weeks WHERE year_code = ? AND term = ?');
            $del->execute([$year, $term]);

            $ins = $pdo->prepare(
                'INSERT IGNORE INTO weeks (year_code, term, week_no, sort_order) VALUES (?, ?, ?, ?)'
            );
            $i = 1;
            foreach ($list as $wk) {
                $wkNo = (int) $wk;
                if ($wkNo > 0) {
                    $ins->execute([$year, $term, $wkNo, $i++]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return;
    }

    // 7. ใบเช็คชื่อรายห้อง (att/{type}_{cls}_{year}-{term})
    if (preg_match('/^att\/(club|flag)_(.+)_(\d{4})-(\d+)$/', $path, $m)) {
        $type = $m[1];
        $className = decodeClassPart($m[2]);
        $year = $m[3];
        $term = (int) $m[4];
        $papers = isset($data['papers']) && is_array($data['papers']) ? $data['papers'] : [];

        $pdo->beginTransaction();
        try {
            ensureYearExists($pdo, $year);

            // ลบกระดาษชุดเดิมของห้อง/เทอมนี้ (records จะถูกลบตามด้วย ON DELETE CASCADE)
            $del = $pdo->prepare('DELETE FROM attendance_sessions WHERE doc_key = ?');
            $del->execute([$path]);

            $insSession = $pdo->prepare(
                'INSERT INTO attendance_sessions
                    (doc_key, activity_type, class_name, year_code, term, activity_name, week_no, session_date, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insRec = $pdo->prepare(
                'INSERT INTO attendance_records (session_id, student_id, status, note)
                 VALUES (?, ?, ?, ?)'
            );

            $validStatuses = ['m', 'l', 'k', 's', 'a'];
            foreach ($papers as $idx => $paper) {
                if (!is_array($paper)) {
                    continue;
                }
                $actName = trim((string) ($paper['a'] ?? ''));
                $weekNo = max(1, (int) ($paper['w'] ?? 1));
                $sessDate = normalizeDate($paper['d'] ?? null);

                $insSession->execute([
                    $path,
                    $type,
                    $className,
                    $year,
                    $term,
                    $actName,
                    $weekNo,
                    $sessDate,
                    $idx + 1,
                ]);
                $sessionId = (int) $pdo->lastInsertId();

                $marks = isset($paper['m']) && is_array($paper['m']) ? $paper['m'] : [];
                $notes = isset($paper['n']) && is_array($paper['n']) ? $paper['n'] : [];

                $studentIds = array_unique(array_merge(array_keys($marks), array_keys($notes)));
                foreach ($studentIds as $stuId) {
                    $stuIdStr = trim((string) $stuId);
                    if ($stuIdStr === '') {
                        continue;
                    }
                    $status = (string) ($marks[$stuId] ?? 'm');
                    if (!in_array($status, $validStatuses, true)) {
                        $status = 'm';
                    }
                    $note = trim((string) ($notes[$stuId] ?? ''));
                    if (mb_strlen($note) > 255) {
                        $note = mb_substr($note, 0, 255);
                    }
                    $insRec->execute([$sessionId, $stuIdStr, $status, $note]);
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return;
    }

    // 8. รูปโปรไฟล์
    if (preg_match('/^avatar\/(.+)$/', $path, $m)) {
        $ownerKey = trim($m[1]);
        $img = trim((string) ($data['img'] ?? ''));
        if ($img === '') {
            $del = $pdo->prepare('DELETE FROM avatars WHERE owner_key = ?');
            $del->execute([$ownerKey]);
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO avatars (owner_key, img_data) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE img_data = VALUES(img_data)'
            );
            $ins->execute([$ownerKey, $img]);
        }
        return;
    }

    // 9. เอกสารทั่วไป (fallback)
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $stmt = $pdo->prepare(
        'INSERT INTO documents (doc_path, doc_json) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE doc_json = VALUES(doc_json)'
    );
    $stmt->execute([$path, $json !== false ? $json : '{}']);
}

try {
    $pdo = getPDO();
    $syncPdos = getSyncPDOs();
    $action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? ''));
    $input = getJsonInput();
    if ($action === '' && isset($input['action'])) {
        $action = trim((string) $input['action']);
    }

    switch ($action) {
        // =============================================================
        // 1. ระบบเข้าสู่ระบบ / ออกจากระบบ / เปลี่ยนรหัสผ่าน
        // =============================================================
        case 'login':
            $loginRole = trim((string) ($input['role'] ?? 'user'));
            if ($loginRole === 'admin') {
                $pw = (string) ($input['password'] ?? '');
                $stmt = $pdo->query("SELECT id, username, display_name, password_hash, client_hash FROM admins WHERE username = 'admin' LIMIT 1");
                $admin = $stmt->fetch();
                $valid = false;
                if ($admin && $pw !== '') {
                    if ($admin['password_hash'] !== '' && password_verify($pw, $admin['password_hash'])) {
                        $valid = true;
                    } elseif ($admin['client_hash'] !== '' && hash_equals($admin['client_hash'], hash('sha256', 'att-web:' . $pw))) {
                        $valid = true;
                    }
                }
                if (!$valid) {
                    jsonResponse(['ok' => false, 'error' => 'รหัสผ่านไม่ถูกต้อง']);
                }
                $_SESSION['role'] = 'admin';
                $_SESSION['sid'] = '';
                $_SESSION['sname'] = $admin['display_name'];
                jsonResponse([
                    'ok'   => true,
                    'role' => 'admin',
                    'name' => $admin['display_name'],
                ]);
            }

            $sid = trim((string) ($input['student_id'] ?? $input['id'] ?? ''));
            if (!preg_match('/^\d{11}$/', $sid)) {
                jsonResponse(['ok' => false, 'error' => 'รหัสนักศึกษาต้องเป็นตัวเลข 11 หลักเท่านั้น']);
            }
            $stmt = $pdo->prepare(
                'SELECT student_id AS id, full_name AS name, class_name AS cls
                 FROM students WHERE student_id = ? LIMIT 1'
            );
            $stmt->execute([$sid]);
            $student = $stmt->fetch();
            if (!$student) {
                jsonResponse(['ok' => false, 'error' => 'ไม่พบรหัสนักศึกษานี้ในระบบ']);
            }
            $_SESSION['role'] = 'user';
            $_SESSION['sid'] = $student['id'];
            $_SESSION['sname'] = $student['name'];
            $_SESSION['scls'] = $student['cls'];
            jsonResponse([
                'ok'      => true,
                'role'    => 'user',
                'student' => $student,
            ]);

        case 'logout':
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
            }
            session_destroy();
            jsonResponse(['ok' => true]);

        case 'change_password':
            $newPw = (string) ($input['password'] ?? $input['np'] ?? '');
            if (mb_strlen($newPw) < 6) {
                jsonError('รหัสผ่านต้องยาวอย่างน้อย 6 ตัวอักษร', 400);
            }
            $hash = password_hash($newPw, PASSWORD_BCRYPT);
            $clientHash = hash('sha256', 'att-web:' . $newPw);
            foreach ($syncPdos as $dbPdo) {
                $stmt = $dbPdo->prepare(
                    "INSERT INTO admins (username, display_name, password_hash, client_hash)
                     VALUES ('admin', 'คณะครู / อาจารย์ และกรรมการนักเรียน', ?, ?)
                     ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), client_hash = VALUES(client_hash)"
                );
                $stmt->execute([$hash, $clientHash]);
            }
            jsonResponse(['ok' => true]);

        case 'check_student':
            $sid = trim((string) ($_GET['id'] ?? $input['id'] ?? ''));
            if (!preg_match('/^\d{11}$/', $sid)) {
                jsonResponse(['ok' => false]);
            }
            $stmt = $pdo->prepare(
                'SELECT student_id AS id, full_name AS name, class_name AS cls
                 FROM students WHERE student_id = ? LIMIT 1'
            );
            $stmt->execute([$sid]);
            $row = $stmt->fetch();
            if (!$row) {
                jsonResponse(['ok' => false]);
            }
            jsonResponse(['ok' => true, 'id' => $row['id'], 'name' => $row['name'], 'cls' => $row['cls']]);

        // =============================================================
        // 2. การจัดการรายชื่อนักศึกษา
        // =============================================================
        case 'get_students':
            $clsFilter = trim((string) ($_GET['cls'] ?? ''));
            if ($clsFilter !== '') {
                $stmt = $pdo->prepare(
                    'SELECT student_id AS id, full_name AS name, class_name AS cls
                     FROM students WHERE class_name = ? ORDER BY student_id ASC'
                );
                $stmt->execute([$clsFilter]);
            } else {
                $stmt = $pdo->query(
                    'SELECT student_id AS id, full_name AS name, class_name AS cls
                     FROM students ORDER BY student_id ASC'
                );
            }
            jsonResponse($stmt->fetchAll());

        case 'save_student':
            $id = trim((string) ($input['id'] ?? ''));
            $name = trim((string) ($input['name'] ?? ''));
            $cls = trim((string) ($input['cls'] ?? ''));

            if (!preg_match('/^\d{11}$/', $id)) {
                jsonError('รหัสนักศึกษาต้องเป็นตัวเลข 11 หลักเท่านั้น');
            }
            if ($name === '') {
                jsonError('กรุณากรอกชื่อ - นามสกุล');
            }

            foreach ($syncPdos as $dbPdo) {
                $stmt = $dbPdo->prepare(
                    'INSERT INTO students (student_id, full_name, class_name)
                     VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                        full_name = VALUES(full_name),
                        class_name = VALUES(class_name)'
                );
                $stmt->execute([$id, $name, $cls]);
            }
            jsonResponse(['ok' => true]);

        case 'delete_student':
            $id = trim((string) ($input['id'] ?? ''));
            if (!preg_match('/^\d{11}$/', $id)) {
                jsonError('รหัสนักศึกษาไม่ถูกต้อง');
            }
            foreach ($syncPdos as $dbPdo) {
                $dbPdo->beginTransaction();
                try {
                    $stmt = $dbPdo->prepare('DELETE FROM students WHERE student_id = ?');
                    $stmt->execute([$id]);
                    $avStmt = $dbPdo->prepare('DELETE FROM avatars WHERE owner_key = ?');
                    $avStmt->execute([$id]);
                    $recStmt = $dbPdo->prepare('DELETE FROM attendance_records WHERE student_id = ?');
                    $recStmt->execute([$id]);
                    $dbPdo->commit();
                } catch (Throwable $e) {
                    $dbPdo->rollBack();
                    throw $e;
                }
            }
            jsonResponse(['ok' => true]);

        case 'batch_students':
            $list = isset($input['list']) && is_array($input['list']) ? $input['list'] : [];
            $count = 0;
            foreach ($syncPdos as $idx => $dbPdo) {
                $dbCount = 0;
                $dbPdo->beginTransaction();
                try {
                    $stmt = $dbPdo->prepare(
                        'INSERT INTO students (student_id, full_name, class_name)
                         VALUES (?, ?, ?)
                         ON DUPLICATE KEY UPDATE
                            full_name = VALUES(full_name),
                            class_name = VALUES(class_name)'
                    );
                    foreach ($list as $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        $id = trim((string) ($item['id'] ?? ''));
                        $name = trim((string) ($item['name'] ?? ''));
                        $cls = trim((string) ($item['cls'] ?? ''));
                        if (!preg_match('/^\d{11}$/', $id) || $name === '') {
                            continue;
                        }
                        $stmt->execute([$id, $name, $cls]);
                        $dbCount++;
                    }
                    $dbPdo->commit();
                    if ($idx === 0) {
                        $count = $dbCount;
                    }
                } catch (Throwable $e) {
                    $dbPdo->rollBack();
                    throw $e;
                }
            }
            jsonResponse(['ok' => true, 'count' => $count]);

        // =============================================================
        // 3. เปลี่ยนชื่อชั้นเรียน & เลื่อนระดับชั้นประจำปี
        // =============================================================
        case 'rename_class':
            $oldCls = trim((string) ($input['old_cls'] ?? ''));
            $newCls = trim((string) ($input['new_cls'] ?? ''));
            if ($oldCls === '' || $newCls === '') {
                jsonError('ข้อมูลชั้นเรียนไม่ครบถ้วน');
            }

            $moved = 0;
            $oldPart = encodeClassPart($oldCls);
            $newPart = encodeClassPart($newCls);
            foreach ($syncPdos as $idx => $dbPdo) {
                $dbPdo->beginTransaction();
                try {
                    $stmt = $dbPdo->prepare('UPDATE students SET class_name = ? WHERE class_name = ?');
                    $stmt->execute([$newCls, $oldCls]);
                    if ($idx === 0) {
                        $moved = $stmt->rowCount();
                    }

                    // ย้ายประวัติการเช็คชื่อของห้องเดิมไปยังชื่อห้องใหม่ด้วย (ถ้ายังไม่มีประวัติของห้องใหม่)
                    $sessStmt = $dbPdo->prepare('SELECT DISTINCT doc_key, activity_type, year_code, term FROM attendance_sessions WHERE class_name = ?');
                    $sessStmt->execute([$oldCls]);
                    $sessions = $sessStmt->fetchAll();

                    $chkNew = $dbPdo->prepare('SELECT 1 FROM attendance_sessions WHERE doc_key = ? LIMIT 1');
                    $updSess = $dbPdo->prepare('UPDATE attendance_sessions SET class_name = ?, doc_key = ? WHERE doc_key = ?');
                    foreach ($sessions as $s) {
                        $newKey = 'att/' . $s['activity_type'] . '_' . $newPart . '_' . $s['year_code'] . '-' . $s['term'];
                        $chkNew->execute([$newKey]);
                        if (!$chkNew->fetch()) {
                            $updSess->execute([$newCls, $newKey, $s['doc_key']]);
                        }
                    }

                    $dbPdo->commit();
                } catch (Throwable $e) {
                    $dbPdo->rollBack();
                    throw $e;
                }
            }
            jsonResponse(['ok' => true, 'moved' => $moved]);

        case 'promote_students':
            $mappings = isset($input['mappings']) && is_array($input['mappings']) ? $input['mappings'] : [];
            $map = [];
            foreach ($mappings as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $from = trim((string) ($m['from'] ?? ''));
                $to = trim((string) ($m['to'] ?? ''));
                if ($from !== '' && $to !== '' && $from !== $to) {
                    $map[$from] = $to;
                }
            }

            if (!$map) {
                jsonResponse(['ok' => true, 'promoted' => 0]);
            }

            $whenParts = [];
            $params = [];
            foreach ($map as $from => $to) {
                $whenParts[] = 'WHEN ? THEN ?';
                $params[] = $from;
                $params[] = $to;
            }
            $inPlaceholders = implode(',', array_fill(0, count($map), '?'));
            foreach (array_keys($map) as $from) {
                $params[] = $from;
            }
            $sql = 'UPDATE students SET class_name = CASE class_name ' . implode(' ', $whenParts) . ' END WHERE class_name IN (' . $inPlaceholders . ')';

            $promoted = 0;
            foreach ($syncPdos as $idx => $dbPdo) {
                $dbPdo->beginTransaction();
                try {
                    $stmt = $dbPdo->prepare($sql);
                    $stmt->execute($params);
                    if ($idx === 0) {
                        $promoted = $stmt->rowCount();
                    }
                    $dbPdo->commit();
                } catch (Throwable $e) {
                    $dbPdo->rollBack();
                    throw $e;
                }
            }
            jsonResponse(['ok' => true, 'promoted' => $promoted]);

        // =============================================================
        // 4. อ่าน/เขียนเอกสารข้อมูลแบบยืดหยุ่น (getDoc / setDoc)
        // =============================================================
        case 'get_doc':
            $path = trim((string) ($_GET['path'] ?? $input['path'] ?? ''));
            if ($path === '') {
                jsonResponse(new stdClass());
            }
            $result = handleGetDoc($pdo, $path);
            jsonResponse(empty($result) ? new stdClass() : $result);

        case 'set_doc':
            $path = trim((string) ($_GET['path'] ?? $input['path'] ?? ''));
            $data = $input['data'] ?? $input;
            if (!is_array($data)) {
                $data = [];
            }
            foreach ($syncPdos as $dbPdo) {
                handleSetDoc($dbPdo, $path, $data);
            }
            jsonResponse(['ok' => true]);

        default:
            jsonError('ไม่พบ action ที่ร้องขอ', 404);
    }
} catch (Throwable $e) {
    jsonError('ข้อผิดพลาดของเซิร์ฟเวอร์: ' . $e->getMessage(), 500);
}
