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

$currentYear = (int) date('Y');
$year = (int) ($_GET['year'] ?? $currentYear);
$month = (int) ($_GET['month'] ?? 0);
$q = trim((string) ($_GET['q'] ?? ''));
$area = (string) ($_GET['area'] ?? '');
$priority = (string) ($_GET['priority'] ?? '');
$statusFilter = (string) ($_GET['status'] ?? '');

if ($year < 2000 || $year > 2100) {
    $year = $currentYear;
}
if ($month < 0 || $month > 12) {
    $month = 0;
}

$rows = [];
$years = [];
$allowedAreas = [];
$allowedPriorities = [];
$cancelRequestCount = 0;
$error = null;
$allowedStatuses = ['DONE', 'DELAY', 'PENDING', 'CANCEL_REQUESTED', 'CANCEL'];
$statusSummary = [
    'ALL' => 0,
    'DONE' => 0,
    'DELAY' => 0,
    'PENDING' => 0,
    'CANCEL_REQUESTED' => 0,
    'CANCEL' => 0,
];
$monthNames = [
    1 => 'มกราคม',
    2 => 'กุมภาพันธ์',
    3 => 'มีนาคม',
    4 => 'เมษายน',
    5 => 'พฤษภาคม',
    6 => 'มิถุนายน',
    7 => 'กรกฎาคม',
    8 => 'สิงหาคม',
    9 => 'กันยายน',
    10 => 'ตุลาคม',
    11 => 'พฤศจิกายน',
    12 => 'ธันวาคม',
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

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $tblStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t'
    );
    foreach (['pm_records_v2', 'pm_schedules', 'pm_programs', 'machines'] as $tableName) {
        $tblStmt->execute(['t' => $tableName]);
        if ((int) $tblStmt->fetchColumn() === 0) {
            throw new RuntimeException('Normalized PM tables are missing');
        }
    }

    $years = $pdo->query(
        'SELECT DISTINCT YEAR(performed_date) AS y
         FROM pm_records_v2
         WHERE performed_date IS NOT NULL
         ORDER BY y DESC'
    )->fetchAll(PDO::FETCH_COLUMN);
    $allowedAreas = $pdo->query(
        "SELECT DISTINCT area FROM machines WHERE is_active = 1 AND area <> '' ORDER BY area ASC"
    )->fetchAll(PDO::FETCH_COLUMN);
    $allowedPriorities = $pdo->query(
        "SELECT DISTINCT rank_code FROM machines WHERE is_active = 1 AND rank_code IS NOT NULL AND rank_code <> '' ORDER BY rank_code ASC"
    )->fetchAll(PDO::FETCH_COLUMN);
    $cancelRequestCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM pm_records_v2 WHERE action_status = 'CANCEL_REQUESTED'"
    )->fetchColumn();

    if (count($years) > 0 && !in_array($year, array_map('intval', $years), true)) {
        $year = (int) $years[0];
    }
    if (!in_array($area, $allowedAreas, true)) {
        $area = '';
    }
    if (!in_array($priority, $allowedPriorities, true)) {
        $priority = '';
    }
    if (!in_array($statusFilter, $allowedStatuses, true)) {
        $statusFilter = '';
    }

    $sql = <<<SQL
        SELECT
            m.machine_id,
            m.machine_code,
            m.machine_name,
            m.area,
            m.rank_code AS priority_level,
            COUNT(r.record_id) AS record_count,
            MAX(r.performed_date) AS last_maintenance_date,
            (
                SELECT pg2.cycle_code
                FROM pm_records_v2 r2
                JOIN pm_schedules s2 ON s2.schedule_id = r2.schedule_id
                JOIN pm_programs pg2 ON pg2.program_id = s2.program_id
                WHERE pg2.machine_id = m.machine_id
                  AND YEAR(r2.performed_date) = :year_cycle
                  AND (:month_cycle = 0 OR MONTH(r2.performed_date) = :month_cycle)
                ORDER BY r2.performed_date DESC, r2.record_id DESC
                LIMIT 1
            ) AS latest_cycle,
            (
                SELECT r2.action_status
                FROM pm_records_v2 r2
                JOIN pm_schedules s2 ON s2.schedule_id = r2.schedule_id
                JOIN pm_programs pg2 ON pg2.program_id = s2.program_id
                WHERE pg2.machine_id = m.machine_id
                  AND YEAR(r2.performed_date) = :year_latest
                  AND (:month_latest = 0 OR MONTH(r2.performed_date) = :month_latest)
                ORDER BY r2.performed_date DESC, r2.record_id DESC
                LIMIT 1
            ) AS latest_status,
            (
                SELECT COUNT(*)
                FROM pm_records_v2 rr
                JOIN pm_schedules ss ON ss.schedule_id = rr.schedule_id
                JOIN pm_programs pp ON pp.program_id = ss.program_id
                WHERE pp.machine_id = m.machine_id
                  AND YEAR(rr.performed_date) = :year_cancel
                  AND (:month_cancel = 0 OR MONTH(rr.performed_date) = :month_cancel)
                  AND rr.action_status = 'CANCEL_REQUESTED'
            ) AS pending_cancel_count,
            SUM(CASE WHEN r.action_status = 'DONE' THEN 1 ELSE 0 END) AS done_count,
            SUM(CASE WHEN r.action_status = 'DELAY' THEN 1 ELSE 0 END) AS delay_count,
            SUM(CASE WHEN r.action_status = 'PENDING' THEN 1 ELSE 0 END) AS pending_count
        FROM machines m
        JOIN pm_programs pg ON pg.machine_id = m.machine_id
        JOIN pm_schedules s ON s.program_id = pg.program_id
        JOIN pm_records_v2 r ON r.schedule_id = s.schedule_id
        WHERE YEAR(r.performed_date) = :year
          AND (:month = 0 OR MONTH(r.performed_date) = :month)
    SQL;

    $params = [
        'year' => $year,
        'year_latest' => $year,
        'year_cancel' => $year,
        'year_cycle' => $year,
        'month' => $month,
        'month_latest' => $month,
        'month_cancel' => $month,
        'month_cycle' => $month,
    ];
    if ($q !== '') {
        $sql .= "\n  AND (m.machine_code LIKE :q OR m.machine_name LIKE :q)";
        $params['q'] = '%' . $q . '%';
    }
    if ($area !== '') {
        $sql .= "\n  AND m.area = :area";
        $params['area'] = $area;
    }
    if ($priority !== '') {
        $sql .= "\n  AND m.rank_code = :priority";
        $params['priority'] = $priority;
    }
    $sql .= <<<'SQL'

        GROUP BY
            m.machine_id,
            m.machine_code,
            m.machine_name,
            m.area,
            m.rank_code
        ORDER BY
            CASE m.rank_code
                WHEN 'AA+' THEN 1
                WHEN 'AA' THEN 2
                WHEN 'A' THEN 3
                WHEN 'B' THEN 4
                WHEN 'C' THEN 5
                ELSE 6
            END,
            m.machine_code ASC
    SQL;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $statusSummary['ALL'] = count($rows);
    foreach ($rows as $row) {
        $latestStatus = (string) ($row['latest_status'] ?? '');
        if (isset($statusSummary[$latestStatus])) {
            $statusSummary[$latestStatus]++;
        }
    }
    if ($statusFilter !== '') {
        $rows = array_values(array_filter(
            $rows,
            static fn(array $row): bool => (string) ($row['latest_status'] ?? '') === $statusFilter
        ));
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

$sidebarCurrentNav = $statusFilter === 'CANCEL_REQUESTED' ? 'cancel_requests' : 'pm_record';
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
    <title>PM RECORD</title>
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
                        <p class="eyebrow">ระบบงาน PM TEAM</p>
                        <h1>PM RECORD</h1>
                        <p class="sub">แสดงรายการเครื่องจักรสำหรับดูประวัติ PM แบบอ่านง่าย แล้วค่อยเปิดดูประวัติรายเครื่องตามต้องการ</p>
                    </div>
                </header>

                <?php if ($error !== null): ?>
                    <section class="alert error">
                        <h2>ไม่สามารถอ่านข้อมูลได้</h2>
                        <p><?= h($error) ?></p>
                    </section>
                <?php else: ?>
                    <?php if (isset($_GET['deleted'])): ?>
                        <section class="alert error">
                            <h2>ลบรายการ PM เรียบร้อยแล้ว</h2>
                            <p>ระบบอัปเดตสถานะแผน PM ให้ตามข้อมูลล่าสุดแล้ว</p>
                        </section>
                    <?php endif; ?>
                    <section class="filters" style="margin-bottom:16px;">
                        <div class="filter-actions record-status-links">
                            <a class="<?= $statusFilter === '' ? 'is-active' : '' ?>" href="pm_record.php?year=<?= $year ?>&month=<?= $month ?>&q=<?= urlencode($q) ?>&area=<?= urlencode($area) ?>&priority=<?= urlencode($priority) ?>">ทั้งหมด <?= $statusSummary['ALL'] ?></a>
                            <a class="<?= $statusFilter === 'DONE' ? 'is-active status-link-done' : 'status-link-done' ?>" href="pm_record.php?year=<?= $year ?>&month=<?= $month ?>&q=<?= urlencode($q) ?>&area=<?= urlencode($area) ?>&priority=<?= urlencode($priority) ?>&status=DONE"><?= h(actionStatusLabel('DONE')) ?> <?= $statusSummary['DONE'] ?></a>
                            <a class="<?= $statusFilter === 'DELAY' ? 'is-active status-link-delay' : 'status-link-delay' ?>" href="pm_record.php?year=<?= $year ?>&month=<?= $month ?>&q=<?= urlencode($q) ?>&area=<?= urlencode($area) ?>&priority=<?= urlencode($priority) ?>&status=DELAY"><?= h(actionStatusLabel('DELAY')) ?> <?= $statusSummary['DELAY'] ?></a>
                            <a class="<?= $statusFilter === 'PENDING' ? 'is-active status-link-pending' : 'status-link-pending' ?>" href="pm_record.php?year=<?= $year ?>&month=<?= $month ?>&q=<?= urlencode($q) ?>&area=<?= urlencode($area) ?>&priority=<?= urlencode($priority) ?>&status=PENDING"><?= h(actionStatusLabel('PENDING')) ?> <?= $statusSummary['PENDING'] ?></a>
                            <a class="<?= $statusFilter === 'CANCEL_REQUESTED' ? 'is-active status-link-requested' : 'status-link-requested' ?>" href="pm_record.php?year=<?= $year ?>&month=<?= $month ?>&q=<?= urlencode($q) ?>&area=<?= urlencode($area) ?>&priority=<?= urlencode($priority) ?>&status=CANCEL_REQUESTED"><?= h(actionStatusLabel('CANCEL_REQUESTED')) ?> <?= $statusSummary['CANCEL_REQUESTED'] ?></a>
                            <a class="<?= $statusFilter === 'CANCEL' ? 'is-active status-link-cancel' : 'status-link-cancel' ?>" href="pm_record.php?year=<?= $year ?>&month=<?= $month ?>&q=<?= urlencode($q) ?>&area=<?= urlencode($area) ?>&priority=<?= urlencode($priority) ?>&status=CANCEL"><?= h(actionStatusLabel('CANCEL')) ?> <?= $statusSummary['CANCEL'] ?></a>
                        </div>
                    </section>
                    <section class="filters">
                        <form method="get" class="filter-form">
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
                                <label>
                                    <span>เดือน</span>
                                    <select name="month">
                                        <option value="0"<?= $month === 0 ? ' selected' : '' ?>>ทั้งหมด</option>
                                        <?php for ($m = 1; $m <= 12; $m++): ?>
                                            <option value="<?= $m ?>"<?= $month === $m ? ' selected' : '' ?>><?= h((string) ($monthNames[$m] ?? $m)) ?></option>
                                        <?php endfor; ?>
                                    </select>
                                </label>
                                <label>
                                    <span>ค้นหา</span>
                                    <input type="text" name="q" value="<?= h($q) ?>" placeholder="รหัสเครื่อง / ชื่อเครื่องจักร">
                                </label>
                                <label>
                                    <span>พื้นที่</span>
                                    <select name="area">
                                        <option value="">ทั้งหมด</option>
                                        <?php foreach ($allowedAreas as $v): ?>
                                            <option value="<?= h((string) $v) ?>"<?= $area === $v ? ' selected' : '' ?>><?= h((string) $v) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label>
                                    <span>ความสำคัญ</span>
                                    <select name="priority">
                                        <option value="">ทั้งหมด</option>
                                        <?php foreach ($allowedPriorities as $v): ?>
                                            <option value="<?= h((string) $v) ?>"<?= $priority === $v ? ' selected' : '' ?>><?= h((string) $v) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            </div>
                            <?php if ($statusFilter !== ''): ?>
                                <input type="hidden" name="status" value="<?= h($statusFilter) ?>">
                            <?php endif; ?>
                            <div class="filter-actions">
                                <button type="submit">แสดงผล</button>
                                <a href="pm_record.php">ล้างค่า</a>
                            </div>
                        </form>
                    </section>

                    <section class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>รหัสเครื่อง</th>
                                    <th>ชื่อเครื่องจักร</th>
                                    <th>พื้นที่</th>
                                    <th>ความสำคัญ</th>
                                    <th>ซ่อมล่าสุด</th>
                                    <th>รอบล่าสุด</th>
                                    <th>สถานะล่าสุด</th>
                                    <th>จำนวนประวัติ</th>
                                    <th>สรุปสถานะ</th>
                                    <th>ดูประวัติ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($rows) === 0): ?>
                                    <tr><td colspan="11" class="empty">ยังไม่พบข้อมูลประวัติ PM ตามเงื่อนไขที่เลือก</td></tr>
                                <?php else: ?>
                                    <?php foreach ($rows as $idx => $row): ?>
                                        <tr>
                                            <td><?= $idx + 1 ?></td>
                                            <td><strong><?= h((string) $row['machine_code']) ?></strong></td>
                                            <td><?= h((string) $row['machine_name']) ?></td>
                                            <td><?= h((string) ($row['area'] ?? '')) ?></td>
                                            <td><?= h((string) ($row['priority_level'] ?? '')) ?></td>
                                            <td><?= h(thaiDateLabel((string) ($row['last_maintenance_date'] ?? '-'))) ?></td>
                                            <td><?= h((string) ($row['latest_cycle'] ?? '-')) ?></td>
                                            <td><span class="<?= h(statusBadgeClass((string) ($row['latest_status'] ?? ''))) ?>"><?= h(actionStatusLabel((string) ($row['latest_status'] ?? '-'))) ?></span></td>
                                            <td><?= (int) $row['record_count'] ?></td>
                                            <td>
                                                <div class="stat-stack">
                                                    <span class="mini-stat done"><?= h(actionStatusLabel('DONE')) ?> <?= (int) $row['done_count'] ?></span>
                                                    <span class="mini-stat delay"><?= h(actionStatusLabel('DELAY')) ?> <?= (int) $row['delay_count'] ?></span>
                                                    <span class="mini-stat pending"><?= h(actionStatusLabel('PENDING')) ?> <?= (int) $row['pending_count'] ?></span>
                                                    <span class="mini-stat requested"><?= h(actionStatusLabel('CANCEL_REQUESTED')) ?> <?= (int) $row['pending_cancel_count'] ?></span>
                                                </div>
                                            </td>
                                            <td><a class="chip chip-area" href="pm_record_machine_detail.php?machine_id=<?= (int) $row['machine_id'] ?>&year=<?= $year ?>">ดูประวัติ</a></td>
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

