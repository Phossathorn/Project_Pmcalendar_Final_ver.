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
if ($accountRole !== 'admin') {
    header('Location: dashboard.php');
    exit;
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
$q = trim((string) ($_GET['q'] ?? ''));
$area = (string) ($_GET['area'] ?? '');

if ($year < 2000 || $year > 2100) {
    $year = $currentYear;
}

$rows = [];
$years = [];
$allowedAreas = [];
$cancelRequestCount = 0;
$error = null;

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

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $years = $pdo->query(
        "SELECT DISTINCT YEAR(performed_date) AS y
         FROM pm_records_v2
         WHERE action_status = 'CANCEL_REQUESTED'
           AND performed_date IS NOT NULL
         ORDER BY y DESC"
    )->fetchAll(PDO::FETCH_COLUMN);
    $allowedAreas = $pdo->query(
        "SELECT DISTINCT m.area
         FROM pm_records_v2 r
         JOIN pm_schedules s ON s.schedule_id = r.schedule_id
         JOIN pm_programs pg ON pg.program_id = s.program_id
         JOIN machines m ON m.machine_id = pg.machine_id
         WHERE r.action_status = 'CANCEL_REQUESTED'
           AND m.area <> ''
         ORDER BY m.area ASC"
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

    $sql = <<<SQL
        SELECT
            r.record_id,
            r.schedule_id,
            r.performed_date,
            r.technician,
            r.issue_detail,
            r.created_by,
            pg.cycle_code AS pm_cycle,
            m.machine_code,
            m.machine_name,
            m.area,
            m.rank_code AS priority_level
        FROM pm_records_v2 r
        JOIN pm_schedules s ON s.schedule_id = r.schedule_id
        JOIN pm_programs pg ON pg.program_id = s.program_id
        JOIN machines m ON m.machine_id = pg.machine_id
        WHERE r.action_status = 'CANCEL_REQUESTED'
          AND YEAR(r.performed_date) = :year
    SQL;

    $params = ['year' => $year];
    if ($q !== '') {
        $sql .= "\n  AND (m.machine_code LIKE :q OR m.machine_name LIKE :q OR r.technician LIKE :q OR r.issue_detail LIKE :q)";
        $params['q'] = '%' . $q . '%';
    }
    if ($area !== '') {
        $sql .= "\n  AND m.area = :area";
        $params['area'] = $area;
    }

    $sql .= <<<'SQL'

        ORDER BY
            r.performed_date DESC,
            m.machine_code ASC,
            r.record_id DESC
    SQL;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
} catch (Throwable $e) {
    $error = $e->getMessage();
}

$sidebarCurrentNav = 'cancel_requests';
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
    <title>CANCEL WORK</title>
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
                        <p class="eyebrow">ADMIN REVIEW</p>
                        <h1>CANCEL WORK</h1>
                        <p class="sub">รวมรายการที่ช่างส่งคำขอยกเลิกไว้ให้ admin ตรวจสอบ ก่อนเข้าไปอนุมัติหรือลบต่อในหน้า PM Task</p>
                    </div>
                </header>

                <?php if ($error !== null): ?>
                    <section class="alert error">
                        <h2>ไม่สามารถอ่านข้อมูลได้</h2>
                        <p><?= h($error) ?></p>
                    </section>
                <?php else: ?>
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
                                    <span>ค้นหา</span>
                                    <input type="text" name="q" value="<?= h($q) ?>" placeholder="รหัสเครื่อง / ชื่อเครื่อง / ช่าง / เหตุผล">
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
                            </div>
                            <div class="filter-actions">
                                <button type="submit">แสดงผล</button>
                                <a href="cancel_requests.php">ล้างค่า</a>
                                <a href="pm_record.php">ไปหน้า PM RECORD</a>
                            </div>
                        </form>
                    </section>

                    <section class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>วันที่ทำ</th>
                                    <th>รหัสเครื่อง</th>
                                    <th>ชื่อเครื่องจักร</th>
                                    <th>พื้นที่</th>
                                    <th>รอบ PM</th>
                                    <th>ช่างผู้ทำ</th>
                                    <th>เหตุผลที่ขอยกเลิก</th>
                                    <th>บันทึกโดย</th>
                                    <th>ตรวจสอบ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($rows) === 0): ?>
                                    <tr><td colspan="10" class="empty">ยังไม่มีรายการขอยกเลิกในเงื่อนไขที่เลือก</td></tr>
                                <?php else: ?>
                                    <?php foreach ($rows as $idx => $row): ?>
                                        <tr>
                                            <td><?= $idx + 1 ?></td>
                                            <td><?= h(thaiDateLabel((string) $row['performed_date'])) ?></td>
                                            <td><strong><?= h((string) $row['machine_code']) ?></strong></td>
                                            <td><?= h((string) $row['machine_name']) ?></td>
                                            <td><?= h((string) ($row['area'] ?? '')) ?></td>
                                            <td><?= h((string) $row['pm_cycle']) ?></td>
                                            <td><?= h((string) ($row['technician'] ?? '')) ?></td>
                                            <td><?= h((string) ($row['issue_detail'] ?? '')) ?></td>
                                            <td><?= h((string) ($row['created_by'] ?? '')) ?></td>
                                            <td><a class="chip chip-area" href="pm_task.php?schedule_id=<?= (int) $row['schedule_id'] ?>&record_id=<?= (int) $row['record_id'] ?>">ตรวจสอบ</a></td>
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


