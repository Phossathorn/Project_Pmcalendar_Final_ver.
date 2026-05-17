<?php

declare(strict_types=1);

session_start();
if (($_SESSION['authenticated'] ?? false) !== true) {
    header('Location: index.php');
    exit;
}
require_once __DIR__ . '/../src/UserStore.php';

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

$machineId = (int) ($_GET['machine_id'] ?? 0);
$currentYear = (int) date('Y');
$year = (int) ($_GET['year'] ?? $currentYear);
if ($year < 2000 || $year > 2100) {
    $year = $currentYear;
}

$machine = null;
$rows = [];
$years = [];
$cancelRequestCount = 0;
$error = null;
$summary = [
    'record_count' => 0,
    'done_count' => 0,
    'delay_count' => 0,
    'pending_count' => 0,
    'requested_count' => 0,
];

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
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

function statusBadgeClass(string $status): string
{
    return match ($status) {
        'DONE' => 'status-badge is-done',
        'DELAY' => 'status-badge is-delay',
        'CANCEL_REQUESTED' => 'status-badge is-requested',
        'CANCEL' => 'status-badge is-cancel',
        'PENDING' => 'status-badge is-pending',
        default => 'status-badge',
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

try {
    if ($machineId <= 0) {
        throw new RuntimeException('ไม่พบเครื่องจักรที่ต้องการดูประวัติ');
    }

    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $machineStmt = $pdo->prepare(
        'SELECT machine_id, machine_code, machine_name, area, rank_code AS priority_level
         FROM machines
         WHERE machine_id = :id'
    );
    $machineStmt->execute(['id' => $machineId]);
    $machine = $machineStmt->fetch();
    if (!$machine) {
        throw new RuntimeException('ไม่พบข้อมูลเครื่องจักร');
    }

    $yearsStmt = $pdo->prepare(
        'SELECT DISTINCT YEAR(r.performed_date) AS y
         FROM pm_records_v2 r
         JOIN pm_schedules s ON s.schedule_id = r.schedule_id
         JOIN pm_programs pg ON pg.program_id = s.program_id
         WHERE pg.machine_id = :machine_id
         ORDER BY y DESC'
    );
    $yearsStmt->execute(['machine_id' => $machineId]);
    $years = $yearsStmt->fetchAll(PDO::FETCH_COLUMN);
    if (count($years) > 0 && !in_array($year, array_map('intval', $years), true)) {
        $year = (int) $years[0];
    }

    $cancelRequestCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM pm_records_v2 WHERE action_status = 'CANCEL_REQUESTED'"
    )->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT
            r.record_id,
            r.schedule_id,
            r.performed_date,
            pg.cycle_code AS pm_cycle,
            r.technician,
            r.action_status,
            r.work_state,
            r.checklist_json,
            r.work_detail,
            r.issue_detail
         FROM pm_records_v2 r
         JOIN pm_schedules s ON s.schedule_id = r.schedule_id
         JOIN pm_programs pg ON pg.program_id = s.program_id
         WHERE pg.machine_id = :machine_id
           AND YEAR(r.performed_date) = :year
         ORDER BY r.performed_date DESC, r.record_id DESC'
    );
    $stmt->execute([
        'machine_id' => $machineId,
        'year' => $year,
    ]);
    $rows = $stmt->fetchAll();
    foreach ($rows as $row) {
        $summary['record_count']++;
        $status = (string) ($row['action_status'] ?? '');
        if ($status === 'DONE') {
            $summary['done_count']++;
        } elseif ($status === 'DELAY') {
            $summary['delay_count']++;
        } elseif ($status === 'PENDING') {
            $summary['pending_count']++;
        } elseif ($status === 'CANCEL_REQUESTED') {
            $summary['requested_count']++;
        }
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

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
    <title>ประวัติ PM รายเครื่อง</title>
    <link rel="stylesheet" href="assets/css/calenda.css?v=<?= (int) filemtime(__DIR__ . '/assets/css/calenda.css') ?>">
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
                        <p class="eyebrow">PM RECORD</p>
                        <h1>ประวัติรายเครื่องจักร</h1>
                        <?php if (is_array($machine)): ?>
                            <p class="sub"><?= h((string) $machine['machine_code']) ?> - <?= h((string) $machine['machine_name']) ?> | พื้นที่ <?= h((string) ($machine['area'] ?? '-')) ?> | ความสำคัญ <?= h((string) ($machine['priority_level'] ?? '-')) ?></p>
                        <?php else: ?>
                            <p class="sub">เปิดดูประวัติ PM ตามเครื่องจักรที่เลือก</p>
                        <?php endif; ?>
                    </div>
                </header>

                <?php if ($error !== null): ?>
                    <section class="alert error">
                        <h2>ไม่สามารถอ่านข้อมูลได้</h2>
                        <p><?= h($error) ?></p>
                    </section>
                <?php else: ?>
                    <section class="filters" style="margin-bottom:16px;">
                        <div class="filter-grid">
                            <div><span class="mini-stat done"><?= h(actionStatusLabel('DONE')) ?> <?= $summary['done_count'] ?></span></div>
                            <div><span class="mini-stat delay"><?= h(actionStatusLabel('DELAY')) ?> <?= $summary['delay_count'] ?></span></div>
                            <div><span class="mini-stat pending"><?= h(actionStatusLabel('PENDING')) ?> <?= $summary['pending_count'] ?></span></div>
                            <div><span class="mini-stat requested"><?= h(actionStatusLabel('CANCEL_REQUESTED')) ?> <?= $summary['requested_count'] ?></span></div>
                        </div>
                    </section>
                    <section class="filters">
                        <form method="get" class="filter-form">
                            <input type="hidden" name="machine_id" value="<?= $machineId ?>">
                            <div class="filter-grid">
                                <label>
                                    <span>ปี (ค.ศ.)</span>
                                    <select name="year">
                                        <?php if (count($years) === 0): ?>
                                            <option value="<?= $year ?>"><?= $year ?></option>
                                        <?php else: ?>
                                            <?php foreach ($years as $y): ?>
                                                <?php $y = (int) $y; ?>
                                                <option value="<?= $y ?>"<?= $y === $year ? ' selected' : '' ?>><?= $y ?></option>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </select>
                                </label>
                            </div>
                            <div class="filter-actions">
                                <button type="submit">แสดงผล</button>
                                <a href="pm_record.php?year=<?= $year ?>">กลับหน้ารายการเครื่อง</a>
                            </div>
                        </form>
                    </section>

                    <section class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>วันที่ทำ</th>
                                    <th>รอบ PM</th>
                                    <th>ช่างผู้ทำ</th>
                                    <th>สถานะ</th>
                                    <th>สถานะเครื่อง</th>
                                    <th>รายการที่มีการตรวจสอบ</th>
                                    <th>ปัญหาที่พบ</th>
                                    <th>เปิดรายการ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($rows) === 0): ?>
                                    <tr><td colspan="9" class="empty">ยังไม่พบประวัติ PM ของเครื่องจักรนี้ในปีที่เลือก</td></tr>
                                <?php else: ?>
                                    <?php foreach ($rows as $idx => $row): ?>
                                        <?php
                                        $checks = json_decode((string) ($row['checklist_json'] ?? '[]'), true);
                                        if (!is_array($checks)) {
                                            $checks = [];
                                        }
                                        $checkText = count($checks) > 0
                                            ? implode(', ', array_map('strval', $checks))
                                            : '-';
                                        ?>
                                        <tr>
                                            <td><?= $idx + 1 ?></td>
                                            <td><?= h(thaiDateLabel((string) $row['performed_date'])) ?></td>
                                            <td><?= h((string) $row['pm_cycle']) ?></td>
                                            <td><?= h((string) ($row['technician'] ?? '')) ?></td>
                                            <td><span class="<?= h(statusBadgeClass((string) $row['action_status'])) ?>"><?= h(actionStatusLabel((string) $row['action_status'])) ?></span></td>
                                            <td><?= h(machineStateLabel((string) $row['work_state'])) ?></td>
                                            <td><?= h($checkText) ?></td>
                                            <td><?= h((string) ($row['issue_detail'] ?? '')) ?></td>
                                            <td>
                                                <?php if ($accountRole === 'Manager'): ?>
                                                    <a class="chip chip-area" href="pm_task.php?schedule_id=<?= (int) $row['schedule_id'] ?>&record_id=<?= (int) $row['record_id'] ?>&view=1">ดู</a>
                                                <?php else: ?>
                                                    <a class="chip chip-area" href="pm_task.php?schedule_id=<?= (int) $row['schedule_id'] ?>&record_id=<?= (int) $row['record_id'] ?>">เปิด</a>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </section>
                <?php endif; ?>
            </section>
        </div>
    </main>
</body>
</html>
