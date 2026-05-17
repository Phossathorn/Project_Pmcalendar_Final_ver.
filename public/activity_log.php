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

$error = null;
$rows = [];
$cancelRequestCount = 0;
$eventType = (string) ($_GET['event_type'] ?? '');
$q = trim((string) ($_GET['q'] ?? ''));
$fromDate = trim((string) ($_GET['from_date'] ?? ''));
$toDate = trim((string) ($_GET['to_date'] ?? ''));
$export = strtolower(trim((string) ($_GET['export'] ?? '')));

if (!in_array($eventType, ['', 'AUTH', 'PM_RECORD'], true)) {
    $eventType = '';
}
if (!in_array($export, ['', 'excel', 'pdf', 'print'], true)) {
    $export = '';
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function thaiDateTimeLabel(?string $value): string
{
    $raw = trim((string) $value);
    if ($raw === '') {
        return '-';
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw);
    if (!$dt instanceof DateTimeImmutable) {
        return $raw;
    }
    return $dt->format('d/m/Y H:i:s');
}

function buildActivityExportFilename(string $type): string
{
    return 'activity_log_' . date('Ymd_His') . ($type === 'pdf' ? '.pdf' : '.xls');
}

function buildExportRows(array $rows): array
{
    $result = [];
    foreach ($rows as $idx => $row) {
        $displayUser = trim((string) ($row['display_name'] ?? ''));
        if ($displayUser === '') {
            $displayUser = (string) ($row['username'] ?? '-');
        } else {
            $displayUser .= ' (' . (string) ($row['username'] ?? '-') . ')';
        }

        $machineLabel = trim((string) ($row['machine_code'] ?? ''));
        $machineName = trim((string) ($row['machine_name'] ?? ''));
        if ($machineLabel === '' && $machineName === '') {
            $machineLabel = '-';
        } elseif ($machineName !== '') {
            $machineLabel .= ' - ' . $machineName;
        }

        $result[] = [
            'index' => $idx + 1,
            'created_at' => thaiDateTimeLabel((string) ($row['created_at'] ?? '')),
            'user' => $displayUser,
            'status' => (string) ($row['status'] ?? '-'),
            'machine' => $machineLabel,
            'action_title' => (string) ($row['action_title'] ?? '-'),
            'detail_summary' => (string) ($row['detail_summary'] ?? '-'),
        ];
    }
    return $result;
}

function outputExcel(array $rows): void
{
    $exportRows = buildExportRows($rows);
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . buildActivityExportFilename('excel') . '"');

    echo "<html><head><meta charset=\"UTF-8\">";
    echo "<style>body{font-family:Tahoma,Arial,sans-serif;font-size:12px;color:#111;}h1{margin:0 0 6px 0;font-size:18px;}p{margin:2px 0 10px 0;}table{border-collapse:collapse;width:100%;}th,td{border:1px solid #444;padding:6px;vertical-align:top;}th{background:#e9edf2;text-align:left;}td.num{text-align:center;width:44px;}</style>";
    echo "</head><body>";
    echo "<h1>ACTIVITY LOG REPORT</h1>";
    echo "<p>Generated: " . h(date('Y-m-d H:i:s')) . "</p>";
    echo "<table>";
    echo "<tr><th style='width:44px;'>#</th><th style='width:140px;'>Date Time</th><th style='width:180px;'>User</th><th style='width:100px;'>Status</th><th style='width:180px;'>Machine</th><th style='width:170px;'>Action</th><th>Detail</th></tr>";
    foreach ($exportRows as $item) {
        echo '<tr>'
            . '<td class="num">' . (int) $item['index'] . '</td>'
            . '<td>' . h((string) $item['created_at']) . '</td>'
            . '<td>' . h((string) $item['user']) . '</td>'
            . '<td>' . h((string) $item['status']) . '</td>'
            . '<td>' . h((string) $item['machine']) . '</td>'
            . '<td>' . h((string) $item['action_title']) . '</td>'
            . '<td>' . h((string) $item['detail_summary']) . '</td>'
            . '</tr>';
    }
    echo '</table></body></html>';
}

function pdfText(string $value): string
{
    $ascii = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value);
    if ($ascii === false) {
        $ascii = preg_replace('/[^\x20-\x7E]/', '?', $value) ?? '';
    }
    return str_replace(['\\', '(', ')'], ['\\\\', '\(', '\)'], $ascii);
}

function outputPdf(array $rows): void
{
    $exportRows = buildExportRows($rows);
    $lines = [
        'ACTIVITY LOG EXPORT',
        'Generated: ' . date('Y-m-d H:i:s'),
        'Columns: # | Date Time | User | Status | Machine | Action | Detail',
        str_repeat('-', 160),
    ];
    foreach ($exportRows as $item) {
        $lines[] = mb_substr(sprintf(
            '%d | %s | %s | %s | %s | %s | %s',
            (int) $item['index'],
            (string) $item['created_at'],
            (string) $item['user'],
            (string) $item['status'],
            (string) $item['machine'],
            (string) $item['action_title'],
            (string) $item['detail_summary']
        ), 0, 220);
    }

    $content = "BT\n/F1 9 Tf\n50 800 Td\n";
    foreach ($lines as $line) {
        $content .= '(' . pdfText($line) . ") Tj\n0 -12 Td\n";
    }
    $content .= "ET";

    $objects = [];
    $offsets = [0];
    $pdf = "%PDF-1.4\n";
    $objects[] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
    $objects[] = "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
    $objects[] = "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>\nendobj\n";
    $objects[] = "4 0 obj\n<< /Length " . strlen($content) . " >>\nstream\n" . $content . "\nendstream\nendobj\n";
    $objects[] = "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";

    foreach ($objects as $obj) {
        $offsets[] = strlen($pdf);
        $pdf .= $obj;
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= str_pad((string) $offsets[$i], 10, '0', STR_PAD_LEFT) . " 00000 n \n";
    }
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
    $pdf .= "startxref\n" . $xrefPos . "\n%%EOF";

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . buildActivityExportFilename('pdf') . '"');
    echo $pdf;
}

function outputPrintView(array $rows, string $eventType, string $fromDate, string $toDate, string $q): void
{
    $exportRows = buildExportRows($rows);
    header('Content-Type: text/html; charset=UTF-8');
    ?>
<!doctype html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ACTIVITY LOG REPORT</title>
    <style>
        :root { color-scheme: light; }
        body { font-family: "TH Sarabun New", Tahoma, Arial, sans-serif; color:#111; margin:24px; }
        .report-head { border-bottom:2px solid #111; padding-bottom:10px; margin-bottom:14px; }
        .report-head h1 { margin:0; font-size:28px; letter-spacing:.5px; }
        .meta { margin-top:8px; font-size:15px; }
        .meta-row { margin:2px 0; }
        table { width:100%; border-collapse:collapse; font-size:13px; table-layout:fixed; }
        th, td { border:1px solid #333; padding:6px 8px; vertical-align:top; }
        th { background:#f0f2f5; text-align:left; }
        td.num { text-align:center; width:42px; }
        td.detail { font-size:12px; line-height:1.35; word-break:break-word; overflow-wrap:anywhere; }
        .toolbar { margin:0 0 12px 0; }
        .toolbar button { padding:8px 12px; border:1px solid #444; background:#fff; cursor:pointer; }
        @media print {
            .toolbar { display:none; }
            body { margin:10mm; }
            @page { size:A4 landscape; margin:10mm; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <button type="button" onclick="window.print()">Print / Save as PDF</button>
    </div>
    <header class="report-head">
        <h1>ACTIVITY LOG REPORT</h1>
        <div class="meta">
            <div class="meta-row">Generated: <?= h(date('Y-m-d H:i:s')) ?></div>
            <div class="meta-row">Event Type: <?= h($eventType !== '' ? $eventType : 'ALL') ?></div>
            <div class="meta-row">Date Range: <?= h($fromDate !== '' ? $fromDate : '-') ?> to <?= h($toDate !== '' ? $toDate : '-') ?></div>
            <div class="meta-row">Keyword: <?= h($q !== '' ? $q : '-') ?></div>
            <div class="meta-row">Total Rows: <?= count($exportRows) ?></div>
        </div>
    </header>
    <table>
        <thead>
            <tr>
                <th style="width:42px;">#</th>
                <th style="width:140px;">Date Time</th>
                <th style="width:180px;">User</th>
                <th style="width:90px;">Status</th>
                <th style="width:170px;">Machine</th>
                <th style="width:150px;">Action</th>
                <th style="width:260px;">Detail</th>
            </tr>
        </thead>
        <tbody>
        <?php if (count($exportRows) === 0): ?>
            <tr><td colspan="7">No data found.</td></tr>
        <?php else: ?>
            <?php foreach ($exportRows as $item): ?>
            <tr>
                <td class="num"><?= (int) $item['index'] ?></td>
                <td><?= h((string) $item['created_at']) ?></td>
                <td><?= h((string) $item['user']) ?></td>
                <td><?= h((string) $item['status']) ?></td>
                <td><?= h((string) $item['machine']) ?></td>
                <td><?= h((string) $item['action_title']) ?></td>
                <td class="detail"><?= h(mb_strimwidth((string) $item['detail_summary'], 0, 220, '...')) ?></td>
            </tr>
            <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>
</body>
</html>
<?php
}

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    AuditLogger::ensureTable($pdo);

    $cancelRequestCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM pm_records_v2 WHERE action_status = 'CANCEL_REQUESTED'"
    )->fetchColumn();

    $sql = 'SELECT
                log_id,
                event_type,
                status,
                action_title,
                username,
                display_name,
                machine_code,
                machine_name,
                detail_summary,
                created_at
            FROM activity_logs
            WHERE 1=1';
    $params = [];

    if ($eventType !== '') {
        $sql .= ' AND event_type = :event_type';
        $params['event_type'] = $eventType;
    }
    if ($q !== '') {
        $sql .= ' AND (
            username LIKE :q
            OR display_name LIKE :q
            OR machine_code LIKE :q
            OR machine_name LIKE :q
            OR action_title LIKE :q
            OR detail_summary LIKE :q
        )';
        $params['q'] = '%' . $q . '%';
    }
    if ($fromDate !== '' && DateTimeImmutable::createFromFormat('Y-m-d', $fromDate)) {
        $sql .= ' AND DATE(created_at) >= :from_date';
        $params['from_date'] = $fromDate;
    }
    if ($toDate !== '' && DateTimeImmutable::createFromFormat('Y-m-d', $toDate)) {
        $sql .= ' AND DATE(created_at) <= :to_date';
        $params['to_date'] = $toDate;
    }

    $sql .= ' ORDER BY log_id DESC LIMIT 500';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    if ($export === 'excel') {
        outputExcel($rows);
        exit;
    }
    if ($export === 'pdf') {
        outputPdf($rows);
        exit;
    }
    if ($export === 'print') {
        outputPrintView($rows, $eventType, $fromDate, $toDate, $q);
        exit;
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

$sidebarCurrentNav = 'activity_log';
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
    <title>ACTIVITY LOG</title>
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
                        <p class="eyebrow">PM TEAM</p>
                        <h1>ACTIVITY LOG</h1>
                        <p class="sub">ติดตามการเข้า/ออกระบบ และรายการบันทึกหรือแก้ไขงานเครื่องจักร</p>
                    </div>
                </header>

                <?php if ($error !== null): ?>
                    <section class="alert error">
                        <h2>ไม่สามารถโหลดข้อมูลได้</h2>
                        <p><?= h($error) ?></p>
                    </section>
                <?php else: ?>
                    <section class="filters">
                        <form method="get" class="filter-form">
                            <div class="filter-grid">
                                <label>
                                    <span>ประเภท</span>
                                    <select name="event_type">
                                        <option value=""<?= $eventType === '' ? ' selected' : '' ?>>ทั้งหมด</option>
                                        <option value="AUTH"<?= $eventType === 'AUTH' ? ' selected' : '' ?>>เข้า/ออกระบบ</option>
                                        <option value="PM_RECORD"<?= $eventType === 'PM_RECORD' ? ' selected' : '' ?>>บันทึก/แก้ไขงาน</option>
                                    </select>
                                </label>
                                <label>
                                    <span>วันที่เริ่ม</span>
                                    <input type="date" name="from_date" value="<?= h($fromDate) ?>">
                                </label>
                                <label>
                                    <span>วันที่สิ้นสุด</span>
                                    <input type="date" name="to_date" value="<?= h($toDate) ?>">
                                </label>
                                <label>
                                    <span>ค้นหา</span>
                                    <input type="text" name="q" value="<?= h($q) ?>" placeholder="ชื่อผู้ใช้ / เครื่องจักร / หัวข้อกิจกรรม">
                                </label>
                            </div>
                            <div class="filter-actions">
                                <button type="submit">Show</button>
                                <a href="activity_log.php">Reset</a>
                                <button type="submit" name="export" value="print" formtarget="_blank">Print View</button>
                                <button type="submit" name="export" value="excel">Export Excel</button>
                            </div>
                        </form>
                    </section>

                    <section class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>วันเวลา</th>
                                    <th>ผู้ใช้</th>
                                    <th>สถานะ</th>
                                    <th>เครื่องจักร</th>
                                    <th>หัวข้อกิจกรรม</th>
                                    <th>รายละเอียด</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($rows) === 0): ?>
                                    <tr><td colspan="7" class="empty">ยังไม่พบข้อมูลกิจกรรม</td></tr>
                                <?php else: ?>
                                    <?php foreach ($rows as $idx => $row): ?>
                                        <?php
                                        $displayUser = trim((string) ($row['display_name'] ?? ''));
                                        if ($displayUser === '') {
                                            $displayUser = (string) ($row['username'] ?? '-');
                                        } else {
                                            $displayUser .= ' (' . (string) ($row['username'] ?? '-') . ')';
                                        }
                                        $machineLabel = trim((string) ($row['machine_code'] ?? ''));
                                        $machineName = trim((string) ($row['machine_name'] ?? ''));
                                        if ($machineLabel === '' && $machineName === '') {
                                            $machineLabel = '-';
                                        } elseif ($machineName !== '') {
                                            $machineLabel .= ' - ' . $machineName;
                                        }
                                        ?>
                                        <tr>
                                            <td><?= $idx + 1 ?></td>
                                            <td><?= h(thaiDateTimeLabel((string) ($row['created_at'] ?? ''))) ?></td>
                                            <td><?= h($displayUser) ?></td>
                                            <td><?= h((string) ($row['status'] ?? '-')) ?></td>
                                            <td><?= h($machineLabel) ?></td>
                                            <td><?= h((string) ($row['action_title'] ?? '-')) ?></td>
                                            <td><?= h((string) ($row['detail_summary'] ?? '-')) ?></td>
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




