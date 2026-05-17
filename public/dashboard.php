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

$error = null;
$monthlyRate = array_fill(1, 12, null);
$monthlyMachineCount = array_fill(1, 12, null);
$monthlyDoneCount = array_fill(1, 12, null);
$annualCompleteRate = [];
$availableYears = [];
$cancelRequestCount = 0;
$totalMachines = 0;
$completedMachines = 0;
$totalTasks = 0;
$completedTasks = 0;
$statusInsights = [
    'PENDING' => [
        'label' => 'รอดำเนินการ',
        'count' => 0,
        'items' => [],
        'machines' => [],
        'description' => 'จำนวนครั้งที่มีการเลือกสถานะรอดำเนินการตอนบันทึกงาน',
    ],
    'DELAY' => [
        'label' => 'รอพาร์ท',
        'count' => 0,
        'items' => [],
        'machines' => [],
        'description' => 'จำนวนครั้งที่มีการเลือกสถานะรอชิ้นส่วน/เลื่อนงานตอนบันทึกงาน',
    ],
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

$today = new DateTimeImmutable('today');
$currentYear = (int) $today->format('Y');

$filterYear = (int) ($_GET['year'] ?? $currentYear);
$filterMonth = (int) ($_GET['month'] ?? 0);
$fromDateInput = (string) ($_GET['from_date'] ?? '');
$toDateInput = (string) ($_GET['to_date'] ?? '');

$fromDate = null;
$toDate = null;
if ($fromDateInput !== '') {
    $tmp = DateTimeImmutable::createFromFormat('Y-m-d', $fromDateInput);
    if ($tmp instanceof DateTimeImmutable) {
        $fromDate = $tmp;
    }
}
if ($toDateInput !== '') {
    $tmp = DateTimeImmutable::createFromFormat('Y-m-d', $toDateInput);
    if ($tmp instanceof DateTimeImmutable) {
        $toDate = $tmp;
    }
}
if ($fromDate !== null && $toDate !== null && $fromDate > $toDate) {
    [$fromDate, $toDate] = [$toDate, $fromDate];
    [$fromDateInput, $toDateInput] = [$toDateInput, $fromDateInput];
}

function monthLabel(int $month, array $monthNames): string
{
    return $monthNames[$month] ?? (string) $month;
}

function monthInDateRange(int $year, int $month, ?DateTimeImmutable $fromDate, ?DateTimeImmutable $toDate): bool
{
    $monthStart = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
    $monthEnd = $monthStart->modify('last day of this month');

    if ($fromDate !== null && $monthEnd < $fromDate) {
        return false;
    }
    if ($toDate !== null && $monthStart > $toDate) {
        return false;
    }
    return true;
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function dashboardUrl(array $state, array $extra = []): string
{
    $query = [
        'year' => $state['year'],
        'month' => $state['month'],
        'from_date' => $state['from_date'],
        'to_date' => $state['to_date'],
    ];

    foreach ($extra as $key => $value) {
        if ($value === null || $value === '') {
            unset($query[$key]);
            continue;
        }
        $query[$key] = $value;
    }

    return 'dashboard.php?' . http_build_query($query);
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
    $cancelRequestCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM pm_records_v2 WHERE action_status = 'CANCEL_REQUESTED'"
    )->fetchColumn();

    $availableYears = $pdo->query(
        'SELECT DISTINCT plan_year FROM pm_schedules ORDER BY plan_year DESC'
    )->fetchAll(PDO::FETCH_COLUMN);

    if (count($availableYears) > 0 && !in_array($filterYear, array_map('intval', $availableYears), true)) {
        $filterYear = (int) $availableYears[0];
    }
    if ($filterMonth < 0 || $filterMonth > 12) {
        $filterMonth = 0;
    }

    $dateSql = '';
    $dateParams = [];
    if ($fromDate !== null) {
        $dateSql .= ' AND s.due_date >= :from_date';
        $dateParams['from_date'] = $fromDate->format('Y-m-d');
    }
    if ($toDate !== null) {
        $dateSql .= ' AND s.due_date <= :to_date';
        $dateParams['to_date'] = $toDate->format('Y-m-d');
    }

    $totalMachinesSql = "SELECT COUNT(DISTINCT pg.machine_id)
        FROM pm_schedules s
        JOIN pm_programs pg ON pg.program_id = s.program_id
        WHERE s.plan_year = :year{$dateSql}";
    $totalMachinesParams = array_merge(['year' => $filterYear], $dateParams);
    if ($filterMonth > 0) {
        $totalMachinesSql .= ' AND s.plan_month = :month';
        $totalMachinesParams['month'] = $filterMonth;
    }
    $totalMachinesStmt = $pdo->prepare($totalMachinesSql);
    $totalMachinesStmt->execute($totalMachinesParams);
    $totalMachines = (int) $totalMachinesStmt->fetchColumn();

    $totalTasksSql = "SELECT
            COUNT(*) AS total_tasks,
            SUM(CASE WHEN s.schedule_status = 'DONE' THEN 1 ELSE 0 END) AS done_tasks
        FROM pm_schedules s
        WHERE s.plan_year = :year{$dateSql}";
    $totalTasksParams = array_merge(['year' => $filterYear], $dateParams);
    if ($filterMonth > 0) {
        $totalTasksSql .= ' AND s.plan_month = :month';
        $totalTasksParams['month'] = $filterMonth;
    }
    $totalTasksStmt = $pdo->prepare($totalTasksSql);
    $totalTasksStmt->execute($totalTasksParams);
    $tasksRow = $totalTasksStmt->fetch() ?: [];
    $totalTasks = (int) ($tasksRow['total_tasks'] ?? 0);
    $completedTasks = (int) ($tasksRow['done_tasks'] ?? 0);

    $completedMachinesSql = "SELECT COUNT(DISTINCT pg.machine_id)
        FROM pm_schedules s
        JOIN pm_programs pg ON pg.program_id = s.program_id
        WHERE s.plan_year = :year
          AND s.schedule_status = 'DONE'{$dateSql}";
    $completedMachinesParams = array_merge(['year' => $filterYear], $dateParams);
    if ($filterMonth > 0) {
        $completedMachinesSql .= ' AND s.plan_month = :month';
        $completedMachinesParams['month'] = $filterMonth;
    }
    $completedMachinesStmt = $pdo->prepare($completedMachinesSql);
    $completedMachinesStmt->execute($completedMachinesParams);
    $completedMachines = (int) $completedMachinesStmt->fetchColumn();

    $monthlyStmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS total_tasks,
            SUM(CASE WHEN s.schedule_status = 'DONE' THEN 1 ELSE 0 END) AS done_tasks,
            COUNT(DISTINCT pg.machine_id) AS total_machines
         FROM pm_schedules s
         JOIN pm_programs pg ON pg.program_id = s.program_id
         WHERE s.plan_year = :y
           AND s.plan_month = :m{$dateSql}"
    );

    $annualYearsSql = 'SELECT DISTINCT s.plan_year AS y
        FROM pm_schedules s
        WHERE 1=1';
    if ($fromDate !== null) {
        $annualYearsSql .= ' AND s.due_date >= :from_date';
    }
    if ($toDate !== null) {
        $annualYearsSql .= ' AND s.due_date <= :to_date';
    }
    $annualYearsSql .= ' ORDER BY y ASC';
    $annualYearsStmt = $pdo->prepare($annualYearsSql);
    $annualYearsStmt->execute($dateParams);
    $annualRows = $annualYearsStmt->fetchAll();

    for ($m = 1; $m <= 12; $m++) {
        if ($filterMonth !== 0 && $filterMonth !== $m) {
            continue;
        }
        if (!monthInDateRange($filterYear, $m, $fromDate, $toDate)) {
            continue;
        }

        $monthlyStmt->execute(array_merge(['y' => $filterYear, 'm' => $m], $dateParams));
        $monthlyRow = $monthlyStmt->fetch() ?: [];
        $planned = (int) ($monthlyRow['total_tasks'] ?? 0);
        $done = (int) ($monthlyRow['done_tasks'] ?? 0);
        $monthlyMachineCount[$m] = (int) ($monthlyRow['total_machines'] ?? 0);
        $monthlyDoneCount[$m] = $done;
        $monthlyRate[$m] = $planned > 0 ? round(($done / $planned) * 100, 1) : 0.0;
    }

    foreach ($annualRows as $row) {
        $year = (int) $row['y'];
        if ($year <= 0) {
            continue;
        }

        $doneSum = 0;
        $taskSum = 0;
        for ($m = 1; $m <= 12; $m++) {
            if ($filterMonth !== 0 && $filterMonth !== $m) {
                continue;
            }
            if (!monthInDateRange($year, $m, $fromDate, $toDate)) {
                continue;
            }

            $monthlyStmt->execute(array_merge(['y' => $year, 'm' => $m], $dateParams));
            $monthlyRow = $monthlyStmt->fetch() ?: [];
            $taskSum += (int) ($monthlyRow['total_tasks'] ?? 0);
            $doneSum += (int) ($monthlyRow['done_tasks'] ?? 0);
        }

        $annualCompleteRate[$year] = $taskSum > 0
            ? round(($doneSum / $taskSum) * 100, 1)
            : 0.0;
    }

    $statusSql = "SELECT
            r.action_status,
            r.performed_date,
            r.technician,
            s.plan_month,
            m.machine_code,
            m.machine_name,
            m.area
        FROM pm_records_v2 r
        JOIN pm_schedules s ON s.schedule_id = r.schedule_id
        JOIN pm_programs pg ON pg.program_id = s.program_id
        JOIN machines m ON m.machine_id = pg.machine_id
        WHERE s.plan_year = :year
          AND r.action_status IN ('PENDING', 'DELAY'){$dateSql}";
    $statusParams = array_merge(['year' => $filterYear], $dateParams);
    if ($filterMonth > 0) {
        $statusSql .= ' AND s.plan_month = :month';
        $statusParams['month'] = $filterMonth;
    }
    $statusSql .= ' ORDER BY FIELD(r.action_status, \'PENDING\', \'DELAY\'), s.plan_month ASC, m.machine_code ASC, r.record_id DESC';
    $statusStmt = $pdo->prepare($statusSql);
    $statusStmt->execute($statusParams);
    foreach ($statusStmt->fetchAll() as $statusRow) {
        $statusCode = (string) ($statusRow['action_status'] ?? '');
        if (!isset($statusInsights[$statusCode])) {
            continue;
        }

        $statusInsights[$statusCode]['count']++;
        $machineCode = (string) ($statusRow['machine_code'] ?? '');
        if ($machineCode !== '') {
            $statusInsights[$statusCode]['machines'][$machineCode] = true;
        }
        $statusInsights[$statusCode]['items'][] = $statusRow;
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

$visibleRates = array_values(array_filter($monthlyRate, static fn($v): bool => $v !== null));
$totalPlanned = $totalMachines;
$avgRate = $totalTasks > 0 ? round(($completedTasks / $totalTasks) * 100, 1) : 0.0;
$activePmMonthNumber = $filterMonth > 0 ? $filterMonth : (int) $today->format('n');
$activePmMonth = monthLabel($activePmMonthNumber, $monthNames);
$activePmMonthNote = $filterMonth > 0 ? 'จากตัวกรองเดือนแผนที่เลือก' : 'อ้างอิงจากเดือนปัจจุบัน';
$completedMachinesNote = $filterMonth > 0
    ? 'นับเครื่องไม่ซ้ำที่ปิดงานแล้วในเดือนที่เลือก'
    : 'นับเครื่องไม่ซ้ำที่ปิดงานแล้วทั้งหมดของปีที่เลือก';

$avgRateNote = $filterMonth > 0
    ? 'คำนวณจากจำนวนเครื่องที่ปิดงานแล้วเทียบกับเครื่องทั้งหมดในเดือนที่เลือก'
    : 'คำนวณจากจำนวนเครื่องที่ปิดงานแล้วเทียบกับเครื่องทั้งหมดของปีที่เลือก';

$avgRateNote = $filterMonth > 0
    ? 'คำนวณจากจำนวนงานที่ปิดแล้วเทียบกับจำนวนงานทั้งหมดในเดือนที่เลือก'
    : 'คำนวณจากจำนวนงานที่ปิดแล้วเทียบกับจำนวนงานทั้งหมดของปีที่เลือก';

$avgRateNote = $filterMonth > 0
    ? 'เปอร์เซ็นการปิดงาน เดือน ' . monthLabel($filterMonth, $monthNames) . ' ปี ' . $filterYear
    : 'เปอร์เซ็นการปิดงาน ปี ' . $filterYear;

$chartData = [
    'monthly' => [
        'labels' => array_map(static fn(int $m): string => monthLabel($m, $monthNames), range(1, 12)),
        'values' => array_values($monthlyRate),
    ],
    'machines' => [
        'labels' => array_map(static fn(int $m): string => monthLabel($m, $monthNames), range(1, 12)),
        'values' => array_values($monthlyMachineCount),
    ],
    'annual' => [
        'labels' => array_map(static fn($y): string => (string) $y, array_keys($annualCompleteRate)),
        'values' => array_values($annualCompleteRate),
    ],
];

$sidebarCurrentNav = 'dashboard';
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
    <title>DASHBOARD</title>
    <link rel="stylesheet" href="assets/css/dashboard.css?v=<?= (int) filemtime(__DIR__ . '/assets/css/dashboard.css') ?>">
</head>
<body>
<div class="bg-shape shape-a"></div>
<div class="bg-shape shape-b"></div>
<main class="page">
    <div class="page-shell">
        <?php require __DIR__ . '/includes/sidebar.php'; ?>

        <section class="content-area">
            <header class="hero">
                <p class="eyebrow">PM TEAM</p>
                <h1>DASHBOARD</h1>
                <p class="sub">สรุปข้อมูลแผนการ PM ประจำเดือน/ปี ของเครื่องจักรที่ทีม PM ดูแล</p>
            </header>

            <?php if ($error !== null): ?>
                <section class="panel error">
                    <h2>ไม่สามารถเชื่อมต่อฐานข้อมูลได้</h2>
                    <p>กรุณาตรวจสอบ MySQL/XAMPP และข้อมูลในฐาน <code>db_pmmachine</code></p>
                    <pre><?= h($error) ?></pre>
                </section>
            <?php else: ?>
                <section class="panel filter-panel" id="overview">
                    <form method="get" class="filter-grid">
                        <label>
                            <span>ปีแผน</span>
                            <select name="year">
                                <?php if (count($availableYears) === 0): ?>
                                    <option value="<?= $filterYear ?>"><?= $filterYear ?></option>
                                <?php else: ?>
                                    <?php foreach ($availableYears as $year): ?>
                                        <?php $year = (int) $year; ?>
                                        <option value="<?= $year ?>"<?= $filterYear === $year ? ' selected' : '' ?>><?= $year ?></option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                        </label>
                        <label>
                            <span>เดือนแผน</span>
                            <select name="month">
                                <option value="0"<?= $filterMonth === 0 ? ' selected' : '' ?>>ทุกเดือน</option>
                                <?php for ($m = 1; $m <= 12; $m++): ?>
                                    <option value="<?= $m ?>"<?= $filterMonth === $m ? ' selected' : '' ?>><?= h(monthLabel($m, $monthNames)) ?></option>
                                <?php endfor; ?>
                            </select>
                        </label>
                        <label>
                            <span>จากวันที่</span>
                            <input type="date" name="from_date" value="<?= h($fromDateInput) ?>">
                        </label>
                        <label>
                            <span>ถึงวันที่</span>
                            <input type="date" name="to_date" value="<?= h($toDateInput) ?>">
                        </label>
                        <div class="filter-actions">
                            <button type="submit">แสดงผล</button>
                            <a href="dashboard.php">รีเซ็ต</a>
                        </div>
                    </form>
                </section>

                <section class="kpi-grid">
                    <article class="kpi-card kpi-card-primary">
                        <span>จำนวนเครื่องจักร (ปี <?= $filterYear ?>)</span>
                        <strong><?= $totalPlanned ?></strong>
                        <small>นับเครื่องไม่ซ้ำตามตัวกรองที่เลือก</small>
                    </article>
                    <article class="kpi-card">
                        <span><?= h($filterMonth > 0 ? 'อัตราปิดงาน' : 'อัตราปิดงานของปี') ?></span>
                        <strong><?= $avgRate ?>%</strong>
                        <small><?= h($avgRateNote) ?></small>
                    </article>
                    <article class="kpi-card">
                        <span>เดือนที่กำลัง PM</span>
                        <strong><?= h($activePmMonth) ?></strong>
                        <small><?= h($activePmMonthNote) ?></small>
                    </article>
                    <article class="kpi-card">
                        <span>จำนวนที่ทำไปแล้ว</span>
                        <strong><?= $completedMachines ?></strong>
                        <small>งานที่ปิดแล้วในเดือนที่กำลัง PM</small>
                    </article>
                    <?php foreach ($statusInsights as $statusCode => $statusMeta): ?>
                        <?php
                        $machineTotal = count($statusMeta['machines']);
                        ?>
                        <article class="status-card status-card-<?= strtolower($statusCode) ?>">
                            <div class="status-card-head">
                                <div>
                                    <span class="status-card-label"><?= h($statusMeta['label']) ?></span>
                                </div>
                                <button type="button" class="status-card-link" data-modal-target="status-modal-<?= h($statusCode) ?>">ดูรายการ</button>
                            </div>
                            <strong><?= (int) $statusMeta['count'] ?></strong>
                            <small>พบ <?= $machineTotal ?> เครื่องที่มีการเลือกสถานะนี้</small>
                        </article>
                    <?php endforeach; ?>
                </section>

                <section class="charts-grid">
                    <article class="panel chart wide" id="monthly-report">
                        <h3>อัตราการปิดงานรายเดือน (ปี <?= $filterYear ?>)</h3>
                        <canvas id="monthlyPercentChart"></canvas>
                    </article>
                    <article class="panel chart wide" id="machine-count-report">
                        <h3>จำนวนเครื่องจักรตามแผนรายเดือน (ปี <?= $filterYear ?>)</h3>
                        <canvas id="monthlyMachineCountChart"></canvas>
                    </article>
                </section>
            <?php endif; ?>
        </section>
    </div>
</main>

<?php if ($error === null): ?>
    <?php foreach ($statusInsights as $statusCode => $statusMeta): ?>
        <div class="status-modal" id="status-modal-<?= h($statusCode) ?>" hidden>
            <div class="status-modal-backdrop" data-modal-close></div>
            <div class="status-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="status-modal-title-<?= h($statusCode) ?>">
                <div class="status-modal-head">
                    <div>
                        <h3 id="status-modal-title-<?= h($statusCode) ?>">รายการเครื่องสถานะ <?= h($statusMeta['label']) ?></h3>
                        <p>พบการเลือกสถานะนี้ <?= (int) $statusMeta['count'] ?> ครั้ง จาก <?= count($statusMeta['machines']) ?> เครื่อง</p>
                    </div>
                    <button type="button" class="status-modal-close" aria-label="ปิดหน้าต่าง" data-modal-close>&times;</button>
                </div>

                <div class="status-detail-table-wrap">
                    <table class="status-detail-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>เดือนแผน</th>
                                <th>รหัสเครื่อง</th>
                                <th>ชื่อเครื่อง</th>
                                <th>พื้นที่</th>
                                <th>วันที่บันทึก</th>
                                <th>ช่างผู้ทำ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($statusMeta['items']) === 0): ?>
                                <tr>
                                    <td colspan="7">ไม่พบรายการสำหรับสถานะนี้</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($statusMeta['items'] as $index => $item): ?>
                                    <tr>
                                        <td><?= $index + 1 ?></td>
                                        <td><?= h(monthLabel((int) ($item['plan_month'] ?? 0), $monthNames)) ?></td>
                                        <td><strong><?= h((string) ($item['machine_code'] ?? '')) ?></strong></td>
                                        <td><?= h((string) ($item['machine_name'] ?? '')) ?></td>
                                        <td><?= h((string) ($item['area'] ?? '-')) ?></td>
                                        <td><?= h((string) ($item['performed_date'] ?? '-')) ?></td>
                                        <td><?= h((string) ($item['technician'] ?? '-')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.2/dist/chart.umd.min.js"></script>
<script>
    const chartData = <?= json_encode($chartData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const axisColor = '#334155';
    const gridColor = 'rgba(148, 163, 184, 0.25)';

    const commonOptions = {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            legend: { labels: { color: axisColor } }
        }
    };

    const percentScale = {
        beginAtZero: true,
        max: 100,
        ticks: {
            color: axisColor,
            callback: (value) => `${value}%`
        },
        grid: { color: gridColor }
    };

    const countScale = {
        beginAtZero: true,
        max: 70,
        ticks: {
            color: axisColor,
            precision: 0
        },
        grid: { color: gridColor }
    };

    const horizontalBarValueLabels = {
        id: 'horizontalBarValueLabels',
        afterDatasetsDraw(chart) {
            const { ctx } = chart;
            ctx.save();
            ctx.fillStyle = axisColor;
            ctx.font = '600 12px Tahoma, sans-serif';
            ctx.textAlign = 'left';
            ctx.textBaseline = 'middle';

            chart.data.datasets.forEach((dataset, datasetIndex) => {
                const meta = chart.getDatasetMeta(datasetIndex);
                meta.data.forEach((bar, index) => {
                    const rawValue = dataset.data[index];
                    if (rawValue === null || rawValue === undefined || rawValue === '') {
                        return;
                    }

                    const value = Number(rawValue);
                    if (!Number.isFinite(value)) {
                        return;
                    }

                    ctx.fillText(String(value), bar.x + 8, bar.y);
                });
            });

            ctx.restore();
        }
    };

    new Chart(document.getElementById('monthlyPercentChart'), {
        type: 'line',
        data: {
            labels: chartData.monthly.labels,
            datasets: [{
                label: 'อัตราปิดงาน',
                data: chartData.monthly.values,
                borderColor: '#b91c1c',
                backgroundColor: 'rgba(185, 28, 28, 0.15)',
                pointBackgroundColor: '#7f1d1d',
                pointRadius: 4,
                tension: 0.35,
                fill: true
            }]
        },
        options: {
            ...commonOptions,
            plugins: {
                ...commonOptions.plugins,
                tooltip: {
                    callbacks: {
                        label: (ctx) => `${ctx.dataset.label}: ${ctx.parsed.y ?? ctx.parsed}%`
                    }
                }
            },
            scales: {
                x: { ticks: { color: axisColor }, grid: { display: false } },
                y: percentScale
            }
        }
    });

    new Chart(document.getElementById('monthlyMachineCountChart'), {
        type: 'bar',
        data: {
            labels: chartData.machines.labels,
            datasets: [{
                label: 'จำนวนเครื่องจักร',
                data: chartData.machines.values,
                borderColor: chartData.machines.labels.map((_, index) => index % 2 === 0 ? '#b91c1c' : '#9ca3af'),
                backgroundColor: chartData.machines.labels.map((_, index) => index % 2 === 0 ? 'rgba(185, 28, 28, 0.78)' : 'rgba(156, 163, 175, 0.78)'),
                borderWidth: 1,
                borderRadius: 8,
                barThickness: 18
            }]
        },
        options: {
            ...commonOptions,
            indexAxis: 'y',
            plugins: {
                ...commonOptions.plugins,
                tooltip: {
                    callbacks: {
                        label: (ctx) => `${ctx.dataset.label}: ${ctx.parsed.x ?? ctx.parsed} เครื่อง`
                    }
                }
            },
            scales: {
                x: countScale,
                y: { ticks: { color: axisColor }, grid: { display: false } }
            }
        },
        plugins: [horizontalBarValueLabels]
    });

    const statusModals = Array.from(document.querySelectorAll('.status-modal'));
    const openStatusModal = (modal) => {
        if (!modal) {
            return;
        }
        modal.hidden = false;
        document.body.classList.add('modal-open');
    };
    const closeStatusModal = (modal) => {
        if (!modal) {
            return;
        }
        modal.hidden = true;
        if (statusModals.every((item) => item.hidden)) {
            document.body.classList.remove('modal-open');
        }
    };

    document.querySelectorAll('[data-modal-target]').forEach((button) => {
        button.addEventListener('click', () => {
            const modalId = button.getAttribute('data-modal-target');
            openStatusModal(document.getElementById(modalId));
        });
    });

    statusModals.forEach((modal) => {
        modal.querySelectorAll('[data-modal-close]').forEach((element) => {
            element.addEventListener('click', () => closeStatusModal(modal));
        });
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }
        statusModals.forEach((modal) => {
            if (!modal.hidden) {
                closeStatusModal(modal);
            }
        });
    });
</script>
</body>
</html>
