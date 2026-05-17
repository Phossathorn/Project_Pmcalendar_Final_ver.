<?php

declare(strict_types=1);

session_start();
if (($_SESSION['authenticated'] ?? false) !== true) {
    header('Location: index.php');
    exit;
}
require_once __DIR__ . '/../src/UserStore.php';
require_once __DIR__ . '/../src/AuditLogger.php';

$accountName = trim((string) ($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'ผู้ใช้'));
$accountPhoto = trim((string) ($_SESSION['avatar_url'] ?? ''));
$accountRole = trim((string) ($_SESSION['role'] ?? ''));
if ($accountRole === '') {
    $user = UserStore::findUser((string) ($_SESSION['username'] ?? ''));
    $accountRole = $user['role'] ?? 'Technician';
    $_SESSION['role'] = $accountRole;
}
$accountInitial = 'U';
if (preg_match('/[\p{L}\p{N}]/u', $accountName, $m) === 1) {
    $accountInitial = strtoupper((string) $m[0]);
}

header('Content-Type: text/html; charset=UTF-8');

$dsn = 'mysql:host=127.0.0.1;port=3306;dbname=db_pmmachine;charset=utf8mb4';
$dbUser = 'root';
$dbPass = '';

$scheduleId = (int) ($_GET['schedule_id'] ?? $_POST['schedule_id'] ?? 0);
if ($scheduleId <= 0) {
    header('Location: pm_calendar.php');
    exit;
}

$error = null;
$message = null;
$schedule = null;
$history = [];
$isAdmin = $accountRole === 'admin';
$isManager = $accountRole === 'Manager';
$isLeader = $accountRole === 'Leader';
$canManageChecklist = $isAdmin || $isLeader;
$editRecordId = (int) ($_GET['record_id'] ?? $_POST['record_id'] ?? 0);
$viewMode = (string) ($_GET['view'] ?? $_POST['view'] ?? '') === '1';
$isReadOnly = $isManager || $isLeader || $viewMode;
$editingRecord = null;
$checklistItems = [];
$allChecklistItems = [];
$cancelRequestCount = 0;
$allowedActionStatus = ['PENDING', 'DONE', 'DELAY', 'CANCEL'];
$allowedWorkState = ['OPEN', 'IN_PROGRESS', 'CLOSED'];

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function resolveUserDisplayName(?string $username): string
{
    $username = trim((string) $username);
    if ($username === '') {
        return '';
    }

    $user = UserStore::findUser($username);
    if (is_array($user)) {
        $displayName = trim((string) ($user['display_name'] ?? ''));
        if ($displayName !== '') {
            return $displayName;
        }
    }

    return $username;
}

/**
 * @param array<string,mixed>|null $before
 * @param array<string,mixed> $after
 */
function pmRecordChangeSummary(?array $before, array $after): string
{
    if ($before === null) {
        $checkCount = is_array($after['checklist'] ?? null) ? count((array) $after['checklist']) : 0;
        return 'เพิ่มบันทึกงานใหม่: วันที่ ' . (string) ($after['performed_date'] ?? '-')
            . ', ช่าง ' . (string) ($after['technician'] ?? '-')
            . ', สถานะ ' . actionStatusLabel((string) ($after['action_status'] ?? '-'))
            . ', เช็กลิสต์ ' . $checkCount . ' ข้อ';
    }

    $changes = [];
    $pairs = [
        'performed_date' => 'วันที่ทำ PM',
        'technician' => 'ช่างผู้ทำ',
        'action_status' => 'สถานะการซ่อมบำรุง',
        'work_state' => 'สถานะเครื่องจักร',
        'work_detail' => 'รายละเอียดที่ดำเนินการ',
        'issue_detail' => 'ปัญหาที่พบ',
    ];
    foreach ($pairs as $key => $label) {
        $old = trim((string) ($before[$key] ?? ''));
        $new = trim((string) ($after[$key] ?? ''));
        if ($key === 'action_status') {
            $old = actionStatusLabel($old);
            $new = actionStatusLabel($new);
        } elseif ($key === 'work_state') {
            $old = machineStateLabel($old);
            $new = machineStateLabel($new);
        }
        if ($old !== $new) {
            $changes[] = $label . ': "' . ($old !== '' ? $old : '-') . '" -> "' . ($new !== '' ? $new : '-') . '"';
        }
    }

    $oldChecklist = json_decode((string) ($before['checklist_json'] ?? '[]'), true);
    $newChecklist = (array) ($after['checklist'] ?? []);
    if (!is_array($oldChecklist)) {
        $oldChecklist = [];
    }
    $oldChecklist = array_values(array_map('strval', $oldChecklist));
    $newChecklist = array_values(array_map('strval', $newChecklist));
    sort($oldChecklist);
    sort($newChecklist);
    if ($oldChecklist !== $newChecklist) {
        $changes[] = 'เช็กลิสต์: ' . count($oldChecklist) . ' -> ' . count($newChecklist) . ' ข้อ';
    }

    if (count($changes) === 0) {
        return 'แก้ไขบันทึกงาน (ไม่มีข้อมูลเปลี่ยนแปลงเชิงเนื้อหา)';
    }

    return 'แก้ไขบันทึกงาน: ' . implode(' | ', $changes);
}

function thaiDateLabel(?string $dateValue): string
{
    $dateValue = trim((string) $dateValue);
    if ($dateValue === '' || $dateValue === '-') {
        return '-';
    }

    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $dateValue);
    if (!$dt instanceof DateTimeImmutable) {
        return $dateValue;
    }

    return $dt->format('d/m/Y');
}

function actionStatusLabel(string $status): string
{
    return match ($status) {
        'PENDING' => 'รอดำเนินการ',
        'DONE' => 'ซ่อมบำรุงเรียบร้อย',
        'DELAY' => 'รอชิ้นส่วน/เลื่อนงาน',
        'CANCEL_REQUESTED' => 'รออนุมัติยกเลิก',
        'CANCEL' => 'ยกเลิกงานซ่อมบำรุง',
        default => $status,
    };
}

function machineStateLabel(string $state): string
{
    return match ($state) {
        'OPEN' => 'เครื่องจักรทำงาน',
        'IN_PROGRESS' => 'มีการปิดเครื่องเพื่อซ่อมบำรุง',
        'CLOSED' => 'เครื่องจักรไม่ทำงาน',
        default => $state,
    };
}

function cycleLabel(string $cycle): string
{
    return match ($cycle) {
        '1M' => 'ทุก 1 เดือน',
        '2M' => 'ทุก 2 เดือน',
        '3M' => 'ทุก 3 เดือน',
        '6M' => 'ทุก 6 เดือน',
        '1Y' => 'ทุก 1 ปี',
        '2Y' => 'ทุก 2 ปี',
        default => $cycle,
    };
}

function monthYearLabel(?string $dateValue): string
{
    $dateValue = trim((string) $dateValue);
    if ($dateValue === '') {
        return '-';
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $dateValue);
    if (!$dt instanceof DateTimeImmutable) {
        return $dateValue;
    }
    $monthNames = [
        1 => 'มกราคม', 2 => 'กุมภาพันธ์', 3 => 'มีนาคม', 4 => 'เมษายน',
        5 => 'พฤษภาคม', 6 => 'มิถุนายน', 7 => 'กรกฎาคม', 8 => 'สิงหาคม',
        9 => 'กันยายน', 10 => 'ตุลาคม', 11 => 'พฤศจิกายน', 12 => 'ธันวาคม',
    ];
    $month = (int) $dt->format('n');
    return ($monthNames[$month] ?? (string) $month) . ' ' . $dt->format('Y');
}

function thaiDateTimeLabel(?string $dateTimeValue): string
{
    $dateTimeValue = trim((string) $dateTimeValue);
    if ($dateTimeValue === '') {
        return '-';
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateTimeValue);
    if (!$dt instanceof DateTimeImmutable) {
        return $dateTimeValue;
    }
    return $dt->format('d/m/Y H:i');
}

function resolveScheduleStatus(PDO $pdo, int $scheduleId): string
{
    $stmt = $pdo->prepare(
        'SELECT action_status, COUNT(*) AS total
         FROM pm_records_v2
         WHERE schedule_id = :schedule_id
         GROUP BY action_status'
    );
    $stmt->execute(['schedule_id' => $scheduleId]);
    $counts = [];
    foreach ($stmt->fetchAll() as $row) {
        $counts[(string) $row['action_status']] = (int) $row['total'];
    }

    if (($counts['DONE'] ?? 0) > 0) {
        return 'DONE';
    }
    if (($counts['PENDING'] ?? 0) > 0) {
        return 'PENDING';
    }
    if (($counts['DELAY'] ?? 0) > 0) {
        return 'DELAY';
    }
    if (($counts['CANCEL_REQUESTED'] ?? 0) > 0) {
        return 'CANCEL_REQUESTED';
    }
    if (($counts['CANCEL'] ?? 0) > 0) {
        return 'CANCEL';
    }

    return 'PLANNED';
}

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $tblStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t'
    );
    foreach (['pm_schedules', 'pm_programs', 'machines', 'pm_records_v2'] as $tableName) {
        $tblStmt->execute(['t' => $tableName]);
        if ((int) $tblStmt->fetchColumn() === 0) {
            throw new RuntimeException('Normalized PM tables are missing');
        }
    }

    $createChecklistTable = <<<'SQL'
CREATE TABLE IF NOT EXISTS pm_checklist_items (
    checklist_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL;
    $pdo->exec($createChecklistTable);

    $createChatTable = <<<'SQL'
CREATE TABLE IF NOT EXISTS pm_task_messages (
    message_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    schedule_id BIGINT UNSIGNED NOT NULL,
    sender_username VARCHAR(120) NOT NULL,
    sender_display_name VARCHAR(180) NOT NULL DEFAULT '',
    sender_role VARCHAR(60) NOT NULL DEFAULT '',
    message_text TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_task_messages_schedule (schedule_id),
    KEY idx_task_messages_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL;
    $pdo->exec($createChatTable);

    $checkCount = (int) $pdo->query('SELECT COUNT(*) FROM pm_checklist_items')->fetchColumn();
    if ($checkCount === 0) {
        $seedTitles = [
            'ตรวจเช็กความสะอาด',
            'ตรวจเช็กระบบไฟฟ้า',
            'ตรวจเช็กระบบกลไก',
            'หล่อลื่นจุดสำคัญ',
            'ทดสอบการทำงานหลังซ่อม',
        ];
        $insChecklist = $pdo->prepare(
            'INSERT INTO pm_checklist_items (title, sort_order, is_active) VALUES (:title, :sort_order, 1)'
        );
        foreach ($seedTitles as $idx => $title) {
            $insChecklist->execute([
                'title' => $title,
                'sort_order' => $idx + 1,
            ]);
        }
    }

    if ($canManageChecklist && ($_POST['form_action'] ?? '') === 'save_checklist') {
        $titles = $_POST['checklist_title'] ?? [];
        $activeFlags = $_POST['checklist_active'] ?? [];
        $deleteChecklistId = (int) ($_POST['delete_checklist_id'] ?? 0);
        if (!is_array($titles)) {
            $titles = [];
        }
        if (!is_array($activeFlags)) {
            $activeFlags = [];
        }

        $newTitle = trim((string) ($_POST['new_checklist_title'] ?? ''));

        $pdo->beginTransaction();
        try {
            if ($deleteChecklistId > 0) {
                $deleteChecklist = $pdo->prepare(
                    'DELETE FROM pm_checklist_items WHERE checklist_id = :id'
                );
                $deleteChecklist->execute(['id' => $deleteChecklistId]);
                $pdo->commit();
                header('Location: pm_task.php?schedule_id=' . $scheduleId . '&checklist_deleted=1');
                exit;
            }

            $updateChecklist = $pdo->prepare(
                'UPDATE pm_checklist_items
                 SET title = :title, is_active = :is_active
                 WHERE checklist_id = :id'
            );
            foreach ($titles as $idRaw => $titleRaw) {
                $id = (int) $idRaw;
                $title = trim((string) $titleRaw);
                if ($id <= 0 || $title === '') {
                    continue;
                }
                $isActive = array_key_exists((string) $id, $activeFlags) ? 1 : 0;
                $updateChecklist->execute([
                    'title' => $title,
                    'is_active' => $isActive,
                    'id' => $id,
                ]);
            }

            if ($newTitle !== '') {
                $maxSort = (int) $pdo->query('SELECT COALESCE(MAX(sort_order),0) FROM pm_checklist_items')->fetchColumn();
                $addChecklist = $pdo->prepare(
                    'INSERT INTO pm_checklist_items (title, sort_order, is_active) VALUES (:title, :sort_order, 1)'
                );
                $addChecklist->execute([
                    'title' => $newTitle,
                    'sort_order' => $maxSort + 1,
                ]);
            }

            $pdo->commit();
            header('Location: pm_task.php?schedule_id=' . $scheduleId . '&checklist_saved=1');
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    $loadChecklistItems = $pdo->query(
        'SELECT checklist_id, title, is_active
         FROM pm_checklist_items
         ORDER BY sort_order ASC, checklist_id ASC'
    );
    $allChecklistItems = $loadChecklistItems->fetchAll();
    $checklistItems = array_values(array_filter(
        $allChecklistItems,
        static fn(array $item): bool => (int) ($item['is_active'] ?? 0) === 1
    ));
    $cancelRequestCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM pm_records_v2 WHERE action_status = 'CANCEL_REQUESTED'"
    )->fetchColumn();

    $loadSchedule = $pdo->prepare(
        'SELECT
            s.schedule_id,
            s.program_id,
            s.plan_year,
            s.plan_month,
            s.due_date,
            s.schedule_status,
            pg.cycle_code AS planned_cycle,
            m.machine_id,
            m.machine_code,
            m.machine_name,
            m.area,
            m.rank_code AS priority_level,
            m.pm_team,
            (
                SELECT MAX(r.performed_date)
                FROM pm_records_v2 r
                JOIN pm_schedules rs ON rs.schedule_id = r.schedule_id
                JOIN pm_programs rpg ON rpg.program_id = rs.program_id
                WHERE rpg.machine_id = m.machine_id
                  AND r.action_status = \'DONE\'
            ) AS last_maintenance_date,
            (
                SELECT MIN(ns.due_date)
                FROM pm_schedules ns
                JOIN pm_programs npg ON npg.program_id = ns.program_id
                WHERE npg.machine_id = m.machine_id
                  AND ns.schedule_status NOT IN (\'DONE\', \'CANCEL\')
                  AND ns.due_date > s.due_date
            ) AS next_due_date
         FROM pm_schedules s
         JOIN pm_programs pg ON pg.program_id = s.program_id
         JOIN machines m ON m.machine_id = pg.machine_id
         WHERE s.schedule_id = :id'
    );
    $loadSchedule->execute(['id' => $scheduleId]);
    $schedule = $loadSchedule->fetch();

    if (!$schedule) {
        throw new RuntimeException('ไม่พบรายการแผน PM ที่ต้องการ');
    }

    if ($editRecordId > 0) {
        $loadEdit = $pdo->prepare(
            'SELECT
                record_id,
                performed_date,
                technician,
                action_status,
                work_state,
                checklist_json,
                work_detail,
                issue_detail
             FROM pm_records_v2
             WHERE record_id = :rid AND schedule_id = :sid'
        );
        $loadEdit->execute(['rid' => $editRecordId, 'sid' => $scheduleId]);
        $editingRecord = $loadEdit->fetch();
        if (!$editingRecord) {
            $editRecordId = 0;
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? 'save_record') !== 'save_checklist') {
        $formAction = (string) ($_POST['form_action'] ?? 'save_record');
        if ($isReadOnly) {
            throw new RuntimeException('บัญชีนี้อยู่ในโหมดดูอย่างเดียวสำหรับหน้านี้');
        }
        if ($formAction === 'request_cancel') {
            if ($editRecordId <= 0) {
                throw new RuntimeException('ไม่สามารถส่งคำขอยกเลิกได้');
            }

            $cancelReason = trim((string) ($_POST['cancel_reason'] ?? ''));
            if ($cancelReason === '') {
                throw new RuntimeException('กรุณากรอกเหตุผลในการขอยกเลิกรายการ');
            }

            $pdo->beginTransaction();
            try {
                $cancelNote = '[ขอยกเลิกโดย ' . ((string) ($_SESSION['username'] ?? 'system')) . '] ' . $cancelReason;
                $cancelRecord = $pdo->prepare(
                    'UPDATE pm_records_v2
                     SET action_status = \'CANCEL_REQUESTED\',
                         issue_detail = :issue_detail
                      WHERE record_id = :record_id
                        AND schedule_id = :schedule_id'
                );
                $cancelRecord->execute([
                    'issue_detail' => $cancelNote,
                    'record_id' => $editRecordId,
                    'schedule_id' => $scheduleId,
                ]);

                $scheduleStatus = resolveScheduleStatus($pdo, $scheduleId);
                $updateSchedule = $pdo->prepare(
                    'UPDATE pm_schedules
                     SET schedule_status = :status
                     WHERE schedule_id = :id'
                );
                $updateSchedule->execute([
                    'status' => $scheduleStatus,
                    'id' => $scheduleId,
                ]);

                $pdo->commit();
                header('Location: pm_task.php?schedule_id=' . $scheduleId . '&record_id=' . $editRecordId . '&cancel_requested=1');
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }
        if ($formAction === 'approve_cancel_request') {
            if (!$isAdmin || $editRecordId <= 0) {
                throw new RuntimeException('ไม่มีสิทธิ์อนุมัติคำขอยกเลิก');
            }

            $adminNote = trim((string) ($_POST['admin_note'] ?? ''));
            $pdo->beginTransaction();
            try {
                $approvedNote = $adminNote !== ''
                    ? '[อนุมัติยกเลิกโดย admin] ' . $adminNote
                    : '[อนุมัติยกเลิกโดย admin]';
                $approveRecord = $pdo->prepare(
                    'UPDATE pm_records_v2
                     SET action_status = \'CANCEL\',
                         issue_detail = CONCAT(COALESCE(issue_detail, \'\'), CASE WHEN issue_detail IS NULL OR issue_detail = \'\' THEN \'\' ELSE CHAR(10) END, :issue_detail)
                     WHERE record_id = :record_id
                       AND schedule_id = :schedule_id'
                );
                $approveRecord->execute([
                    'issue_detail' => $approvedNote,
                    'record_id' => $editRecordId,
                    'schedule_id' => $scheduleId,
                ]);

                $scheduleStatus = resolveScheduleStatus($pdo, $scheduleId);
                $updateSchedule = $pdo->prepare(
                    'UPDATE pm_schedules
                     SET schedule_status = :status
                     WHERE schedule_id = :id'
                );
                $updateSchedule->execute([
                    'status' => $scheduleStatus,
                    'id' => $scheduleId,
                ]);

                $pdo->commit();
                header('Location: pm_task.php?schedule_id=' . $scheduleId . '&record_id=' . $editRecordId . '&cancel_approved=1');
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }
        if ($formAction === 'reject_cancel_request') {
            if (!$isAdmin || $editRecordId <= 0) {
                throw new RuntimeException('ไม่มีสิทธิ์ไม่อนุมัติคำขอยกเลิก');
            }

            $restoreStatus = 'DONE';
            $rejectNote = trim((string) ($_POST['reject_note'] ?? ''));

            $pdo->beginTransaction();
            try {
                $rejectedMessage = $rejectNote !== ''
                    ? '[admin ไม่อนุมัติคำขอยกเลิก] ' . $rejectNote
                    : '[admin ไม่อนุมัติคำขอยกเลิก]';
                $rejectRecord = $pdo->prepare(
                    'UPDATE pm_records_v2
                     SET action_status = :action_status,
                         issue_detail = CONCAT(COALESCE(issue_detail, \'\'), CASE WHEN issue_detail IS NULL OR issue_detail = \'\' THEN \'\' ELSE CHAR(10) END, :issue_detail)
                     WHERE record_id = :record_id
                       AND schedule_id = :schedule_id'
                );
                $rejectRecord->execute([
                    'action_status' => $restoreStatus,
                    'issue_detail' => $rejectedMessage,
                    'record_id' => $editRecordId,
                    'schedule_id' => $scheduleId,
                ]);

                $scheduleStatus = resolveScheduleStatus($pdo, $scheduleId);
                $updateSchedule = $pdo->prepare(
                    'UPDATE pm_schedules
                     SET schedule_status = :status
                     WHERE schedule_id = :id'
                );
                $updateSchedule->execute([
                    'status' => $scheduleStatus,
                    'id' => $scheduleId,
                ]);

                $pdo->commit();
                header('Location: pm_task.php?schedule_id=' . $scheduleId . '&record_id=' . $editRecordId . '&cancel_rejected=1');
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }
        if ($formAction === 'delete_record') {
            if (!$isAdmin || $editRecordId <= 0) {
                throw new RuntimeException('ไม่มีสิทธิ์ลบรายการนี้');
            }

            $pdo->beginTransaction();
            try {
                $deleteRecord = $pdo->prepare(
                    'DELETE FROM pm_records_v2
                     WHERE record_id = :record_id
                       AND schedule_id = :schedule_id'
                );
                $deleteRecord->execute([
                    'record_id' => $editRecordId,
                    'schedule_id' => $scheduleId,
                ]);

                $scheduleStatus = resolveScheduleStatus($pdo, $scheduleId);
                $updateSchedule = $pdo->prepare(
                    'UPDATE pm_schedules
                     SET schedule_status = :status
                     WHERE schedule_id = :id'
                );
                $updateSchedule->execute([
                    'status' => $scheduleStatus,
                    'id' => $scheduleId,
                ]);

                $pdo->commit();
                header('Location: pm_record.php?deleted=1');
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }

        $performedDate = trim((string) ($_POST['performed_date'] ?? ''));
        $technician = trim((string) ($_POST['technician'] ?? ''));
        $actionStatus = (string) ($_POST['action_status'] ?? '');
        $workState = (string) ($_POST['work_state'] ?? '');
        $workDetail = trim((string) ($_POST['work_detail'] ?? ''));
        $issueDetail = trim((string) ($_POST['issue_detail'] ?? ''));
        $checklist = $_POST['checklist'] ?? [];
        if (!is_array($checklist)) {
            $checklist = [];
        }

        $checklistIds = array_map('intval', $checklist);
        $activeMap = [];
        foreach ($checklistItems as $ci) {
            $activeMap[(int) $ci['checklist_id']] = (string) $ci['title'];
        }
        $selectedTitles = [];
        foreach ($checklistIds as $cid) {
            if (isset($activeMap[$cid])) {
                $selectedTitles[] = $activeMap[$cid];
            }
        }
        $selectedTitles = array_values(array_unique($selectedTitles));

        if ($performedDate === '') {
            throw new RuntimeException('กรุณาเลือกวันที่ทำ PM');
        }
        if (!DateTimeImmutable::createFromFormat('Y-m-d', $performedDate)) {
            throw new RuntimeException('รูปแบบวันที่ไม่ถูกต้อง');
        }
        if ($technician === '') {
            throw new RuntimeException('กรุณากรอกชื่อช่างผู้ทำ');
        }
        if (!in_array($actionStatus, $allowedActionStatus, true)) {
            throw new RuntimeException('สถานะผลการดำเนินการไม่ถูกต้อง');
        }
        if (!in_array($workState, $allowedWorkState, true)) {
            throw new RuntimeException('สถานะการทำงานไม่ถูกต้อง');
        }

        $checklistJson = json_encode($selectedTitles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($checklistJson === false) {
            $checklistJson = '[]';
        }

        $auditBefore = $editRecordId > 0 && is_array($editingRecord) ? $editingRecord : null;
        $auditAfter = [
            'performed_date' => $performedDate,
            'technician' => $technician,
            'action_status' => $actionStatus,
            'work_state' => $workState,
            'work_detail' => $workDetail,
            'issue_detail' => $issueDetail,
            'checklist' => $selectedTitles,
        ];
        $auditRecordId = $editRecordId;

        $pdo->beginTransaction();
        try {
            if ($editRecordId > 0) {
                $updateRecord = $pdo->prepare(
                    'UPDATE pm_records_v2
                     SET performed_date = :performed_date,
                         technician = :technician,
                         action_status = :action_status,
                         work_state = :work_state,
                         checklist_json = :checklist_json,
                         work_detail = :work_detail,
                         issue_detail = :issue_detail,
                         created_by = :created_by
                     WHERE record_id = :record_id
                       AND schedule_id = :schedule_id'
                );
                $updateRecord->execute([
                    'performed_date' => $performedDate,
                    'technician' => $technician,
                    'action_status' => $actionStatus,
                    'work_state' => $workState,
                    'checklist_json' => $checklistJson,
                    'work_detail' => $workDetail === '' ? null : $workDetail,
                    'issue_detail' => $issueDetail === '' ? null : $issueDetail,
                    'created_by' => (string) ($_SESSION['username'] ?? 'system'),
                    'record_id' => $editRecordId,
                    'schedule_id' => $scheduleId,
                ]);
            } else {
                $insertRecord = $pdo->prepare(
                    'INSERT INTO pm_records_v2
                        (schedule_id, performed_date, technician, action_status, work_state, checklist_json, work_detail, issue_detail, created_by)
                     VALUES
                        (:schedule_id, :performed_date, :technician, :action_status, :work_state, :checklist_json, :work_detail, :issue_detail, :created_by)'
                );
                $insertRecord->execute([
                    'schedule_id' => $scheduleId,
                    'performed_date' => $performedDate,
                    'technician' => $technician,
                    'action_status' => $actionStatus,
                    'work_state' => $workState,
                    'checklist_json' => $checklistJson,
                    'work_detail' => $workDetail === '' ? null : $workDetail,
                    'issue_detail' => $issueDetail === '' ? null : $issueDetail,
                    'created_by' => (string) ($_SESSION['username'] ?? 'system'),
                ]);
                $auditRecordId = (int) $pdo->lastInsertId();
            }

            $scheduleStatus = resolveScheduleStatus($pdo, $scheduleId);
            if ($actionStatus === 'DONE') {
                $scheduleStatus = 'DONE';
            } elseif ($actionStatus === 'PENDING' && $scheduleStatus === 'PLANNED') {
                $scheduleStatus = 'PENDING';
            } elseif ($actionStatus === 'DELAY' && $scheduleStatus === 'PLANNED') {
                $scheduleStatus = 'DELAY';
            } elseif ($actionStatus === 'CANCEL_REQUESTED' && $scheduleStatus === 'PLANNED') {
                $scheduleStatus = 'CANCEL_REQUESTED';
            } elseif ($actionStatus === 'CANCEL' && $scheduleStatus === 'PLANNED') {
                $scheduleStatus = 'CANCEL';
            }

            $updateSchedule = $pdo->prepare(
                'UPDATE pm_schedules
                 SET schedule_status = :status
                 WHERE schedule_id = :id'
            );
                $updateSchedule->execute([
                'status' => $scheduleStatus,
                'id' => $scheduleId,
            ]);

            $pdo->commit();
            AuditLogger::logPmRecord(
                $editRecordId > 0 ? 'UPDATE' : 'CREATE',
                (string) ($_SESSION['username'] ?? 'system'),
                (string) ($_SESSION['full_name'] ?? ''),
                (string) ($schedule['machine_code'] ?? ''),
                (string) ($schedule['machine_name'] ?? ''),
                $scheduleId,
                (int) $auditRecordId,
                pmRecordChangeSummary($auditBefore, $auditAfter)
            );
            $flash = ($isAdmin && $editRecordId > 0) ? 'updated=1' : 'saved=1';
            header('Location: pm_task.php?schedule_id=' . $scheduleId . '&' . $flash);
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    if (isset($_GET['saved'])) {
        $message = 'บันทึกงาน PM เรียบร้อยแล้ว';
    }
    if (isset($_GET['updated'])) {
        $message = 'อัปเดตรายการ PM เรียบร้อยแล้ว';
    }
    if (isset($_GET['cancel_requested'])) {
        $message = 'ส่งคำขอยกเลิกให้ admin ตรวจสอบแล้ว';
    }
    if (isset($_GET['cancel_approved'])) {
        $message = 'อนุมัติยกเลิกรายการเรียบร้อยแล้ว';
    }
    if (isset($_GET['cancel_rejected'])) {
        $message = 'ไม่อนุมัติคำขอยกเลิกและคืนสถานะรายการแล้ว';
    }
    if (isset($_GET['checklist_saved'])) {
        $message = 'บันทึกรายการหัวข้อเช็กลิสต์เรียบร้อยแล้ว';
    }
    if (isset($_GET['checklist_deleted'])) {
        $message = 'ลบหัวข้อเช็กลิสต์เรียบร้อยแล้ว';
    }
    $loadSchedule->execute(['id' => $scheduleId]);
    $schedule = $loadSchedule->fetch();

    $loadHistory = $pdo->prepare(
        'SELECT
            record_id,
            performed_date,
            technician,
            action_status,
            work_state,
            checklist_json,
            work_detail,
            issue_detail,
            created_by,
            created_at
         FROM pm_records_v2
         WHERE schedule_id = :id
         ORDER BY record_id DESC
         LIMIT 20'
    );
    $loadHistory->execute(['id' => $scheduleId]);
    $history = $loadHistory->fetchAll();
    foreach ($history as &$historyItem) {
        $historyItem['created_by_name'] = resolveUserDisplayName((string) ($historyItem['created_by'] ?? ''));
    }
    unset($historyItem);

    if ($isReadOnly && $editingRecord === null && count($history) > 0) {
        $editingRecord = $history[0];
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}
$fieldDisabled = $isReadOnly ? ' disabled' : '';

$sidebarCurrentNav = 'pm_record';
$sidebarAccountName = $accountName;
$sidebarAccountPhoto = $accountPhoto;
$sidebarAccountRole = $accountRole;
$sidebarAccountInitial = $accountInitial;
$sidebarCancelRequestCount = $cancelRequestCount;
?>
<!doctype html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PM Task</title>
    <link rel="stylesheet" href="assets/css/pm_task.css?v=<?= (int) filemtime(__DIR__ . '/assets/css/pm_task.css') ?>">
</head>
<body>
    <div class="bg-orb orb-a"></div>
    <div class="bg-orb orb-b"></div>

    <main class="page">
        <div class="page-shell">
            <?php require __DIR__ . '/includes/sidebar.php'; ?>

            <section class="content-area">
                <header class="hero">
                    <div class="hero-main">
                        <p class="eyebrow">PM TEAM</p>
                        <h1>PM Task</h1>
                        <p class="sub">บันทึกผลการซ่อมบำรุงจากแผน PM ในโครงสร้างข้อมูลใหม่ พร้อมประวัติรายการในหน้าเดียว</p>
                    </div>
                </header>

                <div class="wrap">
                    <div class="top">
                        <h1>PM Task / บันทึกงาน PM</h1>
                        <div>
                            <a href="pm_calendar.php">กลับ PM Calendar</a>
                            <a href="pm_record.php">ไปหน้า PM RECORD</a>
                        </div>
                    </div>

                    <?php if ($error !== null): ?>
                        <div class="err"><?= h($error) ?></div>
                    <?php endif; ?>
                    <?php if ($message !== null): ?>
                        <div class="msg"><?= h($message) ?></div>
                    <?php endif; ?>

                    <?php if (is_array($schedule)): ?>
                        <section class="card">
                            <h2><?= h((string) $schedule['machine_code']) ?> - <?= h((string) $schedule['machine_name']) ?></h2>
                            <p class="meta">ผู้ใช้งาน: <?= h($accountName) ?> (<?= h($accountRole) ?>)</p>
                            <p class="meta">แผนปี <?= (int) $schedule['plan_year'] ?> เดือน <?= (int) $schedule['plan_month'] ?> | รอบแผน: <?= h(cycleLabel((string) $schedule['planned_cycle'])) ?> | สถานะปัจจุบัน: <?= h((string) $schedule['schedule_status']) ?></p>
                            <p class="meta">พื้นที่: <?= h((string) ($schedule['area'] ?? '-')) ?> | ความสำคัญ: <?= h((string) ($schedule['priority_level'] ?? '-')) ?></p>
                            <p class="meta">ซ่อมล่าสุด: <?= h(thaiDateLabel((string) ($schedule['last_maintenance_date'] ?? '-'))) ?> | กำหนดถัดไป: <?= h(monthYearLabel((string) ($schedule['next_due_date'] ?? ''))) ?></p>
                        </section>

                        <section class="card">
                            <h3>บันทึกผลการทำ PM</h3>
                            <form method="post">
                                <input type="hidden" name="schedule_id" value="<?= (int) $schedule['schedule_id'] ?>">
                                <input type="hidden" name="form_action" value="save_record">
                                <?php if ($viewMode): ?>
                                    <input type="hidden" name="view" value="1">
                                <?php endif; ?>
                                <?php if ($isReadOnly): ?>
                                    <div class="msg">โหมดดูอย่างเดียว</div>
                                <?php endif; ?>
                                <?php if ($editRecordId > 0): ?>
                                    <input type="hidden" name="record_id" value="<?= $editRecordId ?>">
                                    <div class="msg">
                                        โหมดแก้ไขรายการ #<?= $editRecordId ?>
                                        <a href="pm_task.php?schedule_id=<?= (int) $schedule['schedule_id'] ?>" style="margin-left:8px;">ยกเลิกการแก้ไข</a>
                                    </div>
                                <?php endif; ?>
                                <div class="task-form">
                                    <div class="form-grid form-grid-main">
                                        <label class="field">วันที่ทำ PM
                                            <input type="date" name="performed_date"<?= $fieldDisabled ?> <?= $isReadOnly ? '' : 'required' ?> value="<?= h((string) ($_POST['performed_date'] ?? ($editingRecord['performed_date'] ?? date('Y-m-d')))) ?>">
                                        </label>
                                        <label class="field">รอบการ PM
                                            <input type="text" value="<?= h(cycleLabel((string) $schedule['planned_cycle'])) ?>" readonly>
                                        </label>
                                        <label class="field">ช่างผู้ทำ
                                            <input type="text" name="technician"<?= $fieldDisabled ?> <?= $isReadOnly ? '' : 'required' ?> value="<?= h((string) ($_POST['technician'] ?? ($editingRecord['technician'] ?? ($schedule['pm_team'] ?? '')))) ?>" placeholder="ชื่อช่างผู้ดำเนินการ">
                                        </label>
                                        <label class="field">สถานะการซ่อมบำรุง
                                            <select name="action_status"<?= $fieldDisabled ?> <?= $isReadOnly ? '' : 'required' ?>>
                                                <?php foreach ($allowedActionStatus as $st): ?>
                                                    <option value="<?= h($st) ?>"<?= ((string) ($_POST['action_status'] ?? ($editingRecord['action_status'] ?? 'DONE'))) === $st ? ' selected' : '' ?>><?= h(actionStatusLabel($st)) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>
                                        <label class="field">สถานะเครื่องจักรระหว่าง PM
                                            <select name="work_state"<?= $fieldDisabled ?> <?= $isReadOnly ? '' : 'required' ?>>
                                                <?php foreach ($allowedWorkState as $st): ?>
                                                    <option value="<?= h($st) ?>"<?= ((string) ($_POST['work_state'] ?? ($editingRecord['work_state'] ?? 'CLOSED'))) === $st ? ' selected' : '' ?>><?= h(machineStateLabel($st)) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>
                                    </div>

                                    <label style="display:block;margin-top:8px;">เช็กลิสต์งานที่ทำแล้ว</label>
                                    <div class="checklist">
                                        <?php
                                        $postedChecklist = $_POST['checklist'] ?? null;
                                        if ($postedChecklist === null && $editingRecord !== null) {
                                            $tmp = json_decode((string) ($editingRecord['checklist_json'] ?? '[]'), true);
                                            $postedChecklist = is_array($tmp) ? $tmp : [];
                                        }
                                        if (!is_array($postedChecklist)) {
                                            $postedChecklist = [];
                                        }
                                        $postedAsIdMap = [];
                                        foreach ($postedChecklist as $pc) {
                                            $postedAsIdMap[(int) $pc] = true;
                                        }
                                        ?>
                                        <?php foreach ($checklistItems as $item): ?>
                                            <label>
                                                <?php
                                                $isCheckedById = isset($postedAsIdMap[(int) $item['checklist_id']]);
                                                $isCheckedByTitle = in_array((string) $item['title'], $postedChecklist, true);
                                                ?>
                                                <input type="checkbox" name="checklist[]" value="<?= (int) $item['checklist_id'] ?>"<?= ($isCheckedById || $isCheckedByTitle) ? ' checked' : '' ?><?= $fieldDisabled ?>>
                                                <?= h((string) $item['title']) ?>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>

                                    <div class="form-grid form-grid-text">
                                        <label class="field">รายละเอียดที่ดำเนินการ
                                            <textarea name="work_detail"<?= $fieldDisabled ?> placeholder="กรอกรายละเอียดที่ทำ PM"><?= h((string) ($_POST['work_detail'] ?? ($editingRecord['work_detail'] ?? ''))) ?></textarea>
                                        </label>
                                        <label class="field">ปัญหาที่พบ
                                            <textarea name="issue_detail"<?= $fieldDisabled ?> placeholder="กรอกปัญหา/อาการที่พบ"><?= h((string) ($_POST['issue_detail'] ?? ($editingRecord['issue_detail'] ?? ''))) ?></textarea>
                                        </label>
                                    </div>
                                    <?php if (!$isReadOnly): ?>
                                        <div class="actions">
                                            <button type="submit">บันทึกงาน PM</button>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </form>
                            <?php if (!$isReadOnly && !$isAdmin && $editRecordId > 0 && ((string) ($editingRecord['action_status'] ?? '')) !== 'CANCEL'): ?>
                                <form method="post" style="margin-top:12px;">
                                    <input type="hidden" name="schedule_id" value="<?= (int) $schedule['schedule_id'] ?>">
                                    <input type="hidden" name="record_id" value="<?= $editRecordId ?>">
                                    <input type="hidden" name="form_action" value="request_cancel">
                                    <div class="form-grid">
                                        <label>
                                            <span>เหตุผลในการขอยกเลิกรายการ</span>
                                            <input type="text" name="cancel_reason" required placeholder="เช่น กรอกข้อมูลผิด / ลงซ้ำ">
                                        </label>
                                    </div>
                                    <div class="actions">
                                        <button type="submit">ส่งคำขอยกเลิก</button>
                                    </div>
                                </form>
                            <?php endif; ?>
                            <?php if ($isAdmin && $editRecordId > 0 && ((string) ($editingRecord['action_status'] ?? '')) === 'CANCEL_REQUESTED'): ?>
                                <form method="post" style="margin-top:12px;">
                                    <input type="hidden" name="schedule_id" value="<?= (int) $schedule['schedule_id'] ?>">
                                    <input type="hidden" name="record_id" value="<?= $editRecordId ?>">
                                    <input type="hidden" name="form_action" value="approve_cancel_request">
                                    <div class="form-grid">
                                        <label>
                                            <span>หมายเหตุ admin (ถ้ามี)</span>
                                            <input type="text" name="admin_note" placeholder="ตัวอย่าง อนุมัติตามคำขอ">
                                        </label>
                                    </div>
                                    <div class="actions">
                                        <button type="submit">อนุมัติยกเลิก</button>
                                    </div>
                                </form>
                                <form method="post" style="margin-top:12px;">
                                    <input type="hidden" name="schedule_id" value="<?= (int) $schedule['schedule_id'] ?>">
                                    <input type="hidden" name="record_id" value="<?= $editRecordId ?>">
                                    <input type="hidden" name="form_action" value="reject_cancel_request">
                                    <div class="form-grid">
                                        <label>
                                            <span>หมายเหตุการไม่อนุมัติ</span>
                                            <input type="text" name="reject_note" placeholder="ตัวอย่าง ตรวจสอบแล้วงานนี้ไม่ควรยกเลิก">
                                        </label>
                                    </div>
                                    <div class="actions">
                                        <button type="submit">ไม่อนุมัติคำขอยกเลิก</button>
                                    </div>
                                </form>
                            <?php endif; ?>
                            <?php if ($isAdmin && $editRecordId > 0): ?>
                                <form method="post" style="margin-top:12px;" onsubmit="return confirm('ยืนยันลบรายการนี้ออกจาก PM RECORD?');">
                                    <input type="hidden" name="schedule_id" value="<?= (int) $schedule['schedule_id'] ?>">
                                    <input type="hidden" name="record_id" value="<?= $editRecordId ?>">
                                    <input type="hidden" name="form_action" value="delete_record">
                                    <div class="actions">
                                        <button type="submit">ลบรายการนี้</button>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </section>

                        <?php if ($canManageChecklist): ?>
                        <section class="card">
                            <h3>จัดการหัวข้อเช็กลิสต์ (Admin)</h3>
                            <form method="post">
                                <input type="hidden" name="schedule_id" value="<?= (int) $schedule['schedule_id'] ?>">
                                <input type="hidden" name="form_action" value="save_checklist">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>#</th>
                                            <th>หัวข้อ</th>
                                            <th>ใช้งาน</th>
                                            <th>ลบ</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php $n = 0; foreach ($allChecklistItems as $item): $n++; ?>
                                            <tr>
                                                <td><?= $n ?></td>
                                                <td>
                                                    <input type="text" name="checklist_title[<?= (int) $item['checklist_id'] ?>]" value="<?= h((string) $item['title']) ?>" style="width:100%;">
                                                </td>
                                                <td>
                                                    <input type="checkbox" name="checklist_active[<?= (int) $item['checklist_id'] ?>]" value="1"<?= ((int) $item['is_active']) === 1 ? ' checked' : '' ?>>
                                                </td>
                                                <td>
                                                    <button type="submit" name="delete_checklist_id" value="<?= (int) $item['checklist_id'] ?>" onclick="return confirm('ยืนยันลบหัวข้อเช็กลิสต์นี้?');" title="ลบหัวข้อ" style="padding:4px 8px;line-height:1;">&#128465;</button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <tr>
                                            <td>+</td>
                                            <td><input type="text" name="new_checklist_title" placeholder="เพิ่มหัวข้อใหม่..." style="width:100%;"></td>
                                            <td><input type="text" name="new_checklist_title" placeholder="เพิ่มหัวข้อใหม่..." style="width:100%;"></td>
                                            <td>ใหม่</td>
                                        </tr>
                                    </tbody>
                                </table>
                                <div class="actions">
                                    <button type="submit">บันทึกหัวข้อเช็กลิสต์</button>
                                </div>
                            </form>
                        </section>
                        <?php endif; ?>

                        <section class="card">
                            <h3>ประวัติการบันทึกของรายการนี้</h3>
                            <table>
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>วันที่ทำ PM</th>
                                        <th>รอบ</th>
                                        <th>ช่างผู้ทำ</th>
                                        <th>สถานะการซ่อมบำรุง</th>
                                        <th>สถานะเครื่องจักรระหว่าง PM</th>
                                        <th>เช็กลิสต์</th>
                                        <th>ปัญหา</th>
                                        <th>บันทึกโดย</th>
                                        <?php if ($isAdmin): ?><th>แก้ไข</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (count($history) === 0): ?>
                                        <tr><td colspan="<?= $isAdmin ? '10' : '9' ?>">ยังไม่มีประวัติ</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($history as $idx => $item): ?>
                                            <?php
                                            $checks = json_decode((string) ($item['checklist_json'] ?? '[]'), true);
                                            if (!is_array($checks)) {
                                                $checks = [];
                                            }
                                            ?>
                                            <tr>
                                                <td><?= $idx + 1 ?></td>
                                                <td><?= h(thaiDateLabel((string) $item['performed_date'])) ?></td>
                                                <td><?= h((string) $schedule['planned_cycle']) ?></td>
                                                <td><?= h((string) ($item['technician'] ?? '')) ?></td>
                                                <td><?= h(actionStatusLabel((string) $item['action_status'])) ?></td>
                                                <td><?= h(machineStateLabel((string) $item['work_state'])) ?></td>
                                                <td><?= h(implode(', ', array_map('strval', $checks))) ?></td>
                                                <td><?= h((string) ($item['issue_detail'] ?? '')) ?></td>
                                                <td><?= h((string) ($item['created_by_name'] ?? $item['created_by'] ?? '')) ?></td>
                                                <?php if ($isAdmin): ?>
                                                    <td><a href="pm_task.php?schedule_id=<?= (int) $schedule['schedule_id'] ?>&record_id=<?= (int) $item['record_id'] ?>">แก้ไข</a></td>
                                                <?php endif; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </section>
                    <?php endif; ?>
                </div>
            </section>
        </div>
    </main>
    <script>
        (function () {
            var addInput = document.querySelector('input[name="new_checklist_title"]');
            if (!addInput) {
                return;
            }

            var addRow = addInput.closest('tr');
            if (!addRow || addRow.children.length < 4) {
                return;
            }

            var cells = addRow.children;
            var titleCell = cells[1];
            var statusCell = cells[2];
            var deleteCell = cells[3];

            // Keep add input in "หัวข้อ" column and normalize the trailing columns.
            if (!titleCell.querySelector('input[name="new_checklist_title"]')) {
                titleCell.innerHTML = '';
                titleCell.appendChild(addInput);
            }
            statusCell.textContent = 'ใหม่';
            deleteCell.textContent = '-';
        })();

    </script>
</body>
</html>
