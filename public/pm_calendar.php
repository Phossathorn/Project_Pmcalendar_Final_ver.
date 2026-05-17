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

$rows = [];
$error = null;
$totalMachines = 0;
$cancelRequestCount = 0;
$availableYears = [];
$allowedAreas = [];
$allowedPriorities = [];
$allowedCycles = ['1M', '2M', '3M', '6M', '1Y', '2Y'];

$monthNames = [
    1 => 'มกราคม', 2 => 'กุมภาพันธ์', 3 => 'มีนาคม', 4 => 'เมษายน',
    5 => 'พฤษภาคม', 6 => 'มิถุนายน', 7 => 'กรกฎาคม', 8 => 'สิงหาคม',
    9 => 'กันยายน', 10 => 'ตุลาคม', 11 => 'พฤศจิกายน', 12 => 'ธันวาคม',
];

$currentYear = (int) date('Y');
$filters = [
    'q' => trim((string) ($_GET['q'] ?? '')),
    'area' => (string) ($_GET['area'] ?? ''),
    'priority' => (string) ($_GET['priority'] ?? ''),
    'cycle' => (string) ($_GET['cycle'] ?? ''),
    'month' => (int) ($_GET['month'] ?? 0),
    'year' => (int) ($_GET['year'] ?? $currentYear),
];
$exportFormat = trim((string) ($_GET['export'] ?? ''));

if (!in_array($filters['cycle'], $allowedCycles, true)) {
    $filters['cycle'] = '';
}
if ($filters['month'] < 0 || $filters['month'] > 12) {
    $filters['month'] = 0;
}
if ($filters['year'] < 2000 || $filters['year'] > 2100) {
    $filters['year'] = $currentYear;
}

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $tblStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t'
    );
    foreach (['machines', 'pm_programs', 'pm_schedules'] as $tableName) {
        $tblStmt->execute(['t' => $tableName]);
        if ((int) $tblStmt->fetchColumn() === 0) {
            throw new RuntimeException('Normalized PM tables are missing');
        }
    }

    $totalMachines = (int) $pdo->query('SELECT COUNT(*) FROM machines WHERE is_active = 1')->fetchColumn();
    $availableYears = $pdo->query(
        'SELECT DISTINCT plan_year FROM pm_schedules ORDER BY plan_year DESC'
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

    if (count($availableYears) > 0 && !in_array($filters['year'], array_map('intval', $availableYears), true)) {
        $filters['year'] = (int) $availableYears[0];
    }
    if (!in_array($filters['area'], $allowedAreas, true)) {
        $filters['area'] = '';
    }
    if (!in_array($filters['priority'], $allowedPriorities, true)) {
        $filters['priority'] = '';
    }

    $where = ['s.plan_year = :year', 'm.is_active = 1', 'pg.is_active = 1'];
    $params = ['year' => $filters['year']];

    if ($filters['month'] > 0) {
        $where[] = 's.plan_month = :month';
        $params['month'] = $filters['month'];
    }
    if ($filters['q'] !== '') {
        $where[] = '(m.machine_code LIKE :q OR m.machine_name LIKE :q)';
        $params['q'] = '%' . $filters['q'] . '%';
    }
    if ($filters['area'] !== '') {
        $where[] = 'm.area = :area';
        $params['area'] = $filters['area'];
    }
    if ($filters['priority'] !== '') {
        $where[] = 'm.rank_code = :priority';
        $params['priority'] = $filters['priority'];
    }
    if ($filters['cycle'] !== '') {
        $where[] = 'pg.cycle_code = :cycle';
        $params['cycle'] = $filters['cycle'];
    }

    $sql = <<<SQL
        SELECT
            s.schedule_id,
            s.plan_year,
            s.plan_month,
            pg.cycle_code AS planned_cycle,
            s.schedule_status AS status,
            m.machine_code,
            m.machine_name,
            m.area,
            m.rank_code AS priority_level,
            (
                SELECT MAX(r.performed_date)
                FROM pm_records_v2 r
                JOIN pm_schedules rs ON rs.schedule_id = r.schedule_id
                JOIN pm_programs rpg ON rpg.program_id = rs.program_id
                WHERE rpg.machine_id = m.machine_id
                  AND r.action_status = 'DONE'
            ) AS last_maintenance_date,
            (
                SELECT ns.plan_year
                FROM pm_schedules ns
                JOIN pm_programs npg ON npg.program_id = ns.program_id
                WHERE npg.machine_id = m.machine_id
                  AND (
                        ns.plan_year > s.plan_year
                     OR (ns.plan_year = s.plan_year AND ns.plan_month > s.plan_month)
                     OR (
                            ns.plan_year = s.plan_year
                        AND ns.plan_month = s.plan_month
                        AND FIELD(npg.cycle_code, '1M', '2M', '3M', '6M', '1Y', '2Y') > FIELD(pg.cycle_code, '1M', '2M', '3M', '6M', '1Y', '2Y')
                     )
                  )
                ORDER BY ns.plan_year ASC, ns.plan_month ASC, FIELD(npg.cycle_code, '1M', '2M', '3M', '6M', '1Y', '2Y') ASC
                LIMIT 1
            ) AS next_plan_year,
            (
                SELECT ns.plan_month
                FROM pm_schedules ns
                JOIN pm_programs npg ON npg.program_id = ns.program_id
                WHERE npg.machine_id = m.machine_id
                  AND (
                        ns.plan_year > s.plan_year
                     OR (ns.plan_year = s.plan_year AND ns.plan_month > s.plan_month)
                     OR (
                            ns.plan_year = s.plan_year
                        AND ns.plan_month = s.plan_month
                        AND FIELD(npg.cycle_code, '1M', '2M', '3M', '6M', '1Y', '2Y') > FIELD(pg.cycle_code, '1M', '2M', '3M', '6M', '1Y', '2Y')
                     )
                  )
                ORDER BY ns.plan_year ASC, ns.plan_month ASC, FIELD(npg.cycle_code, '1M', '2M', '3M', '6M', '1Y', '2Y') ASC
                LIMIT 1
            ) AS next_plan_month,
            (
                SELECT npg.cycle_code
                FROM pm_schedules ns
                JOIN pm_programs npg ON npg.program_id = ns.program_id
                WHERE npg.machine_id = m.machine_id
                  AND (
                        ns.plan_year > s.plan_year
                     OR (ns.plan_year = s.plan_year AND ns.plan_month > s.plan_month)
                     OR (
                            ns.plan_year = s.plan_year
                        AND ns.plan_month = s.plan_month
                        AND FIELD(npg.cycle_code, '1M', '2M', '3M', '6M', '1Y', '2Y') > FIELD(pg.cycle_code, '1M', '2M', '3M', '6M', '1Y', '2Y')
                     )
                  )
                ORDER BY ns.plan_year ASC, ns.plan_month ASC, FIELD(npg.cycle_code, '1M', '2M', '3M', '6M', '1Y', '2Y') ASC
                LIMIT 1
            ) AS next_plan_cycle
        FROM pm_schedules s
        JOIN pm_programs pg ON pg.program_id = s.program_id
        JOIN machines m ON m.machine_id = pg.machine_id
        WHERE
    SQL;

    $sql .= "\n  " . implode("\n  AND ", $where);
    $sql .= <<<'SQL'

        ORDER BY
            s.plan_month ASC,
            CASE m.rank_code
                WHEN 'AA+' THEN 1
                WHEN 'AA' THEN 2
                WHEN 'A' THEN 3
                WHEN 'B' THEN 4
                WHEN 'C' THEN 5
                ELSE 6
            END,
            m.machine_code ASC,
            FIELD(pg.cycle_code, '1M', '2M', '3M', '6M', '1Y', '2Y')
    SQL;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
} catch (Throwable $e) {
    $error = $e->getMessage();
}

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function priorityClassName(?string $priority): string
{
    $priority = strtoupper(trim((string) $priority));

    return match ($priority) {
        'AA+' => 'priority-aa-plus',
        'AA' => 'priority-aa',
        'A' => 'priority-a',
        'B' => 'priority-b',
        'C' => 'priority-c',
        default => 'priority-default',
    };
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

function cycleLabel(string $cycle): string
{
    return match ($cycle) {
        '2Y' => 'ทุก 2 ปี',
        '1Y' => 'ทุก 1 ปี',
        '6M' => 'ทุก 6 เดือน',
        '3M' => 'ทุก 3 เดือน',
        '2M' => 'ทุก 2 เดือน',
        '1M' => 'ทุก 1 เดือน',
        default => $cycle,
    };
}

function scheduleStatusLabel(string $status): string
{
    $status = strtoupper(trim($status));

    return match ($status) {
        'PENDING' => 'รอดำเนินการ',
        'DONE' => 'ซ่อมบำรุงเรียบร้อย',
        'DELAY' => 'รอชิ้นส่วน/เลื่อนงาน',
        'CANCEL_REQUESTED' => 'รออนุมัติยกเลิก',
        'CANCEL' => 'ยกเลิกงานซ่อมบำรุง',
        'PLANNED' => 'วางแผนแล้ว',
        default => $status,
    };
}

function monthYearLabel(?string $dateValue, array $monthNames): string
{
    $dateValue = trim((string) $dateValue);
    if ($dateValue === '') {
        return '-';
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $dateValue);
    if (!$dt instanceof DateTimeImmutable) {
        return $dateValue;
    }
    $month = (int) $dt->format('n');
    return ($monthNames[$month] ?? (string) $month) . ' ' . $dt->format('Y');
}

function scheduleMonthLabel(int $year, int $month, array $monthNames): string
{
    return sprintf('%02d/%04d', $month, $year);
}

function nextPlanLabel(
    ?string $cycle,
    ?string $year,
    ?string $month,
    ?string $currentCycle = null,
    ?string $currentYear = null,
    ?string $currentMonth = null
): string
{
    $cycle = trim((string) $cycle);
    $year = (int) $year;
    $month = (int) $month;

    if ($cycle !== '' && $year > 0 && $month > 0) {
        return scheduleMonthLabel($year, $month, []) . ' (' . $cycle . ')';
    }

    $currentCycle = trim((string) $currentCycle);
    $currentYear = (int) $currentYear;
    $currentMonth = (int) $currentMonth;
    $stepByCycle = [
        '1M' => 1,
        '2M' => 2,
        '3M' => 3,
        '6M' => 6,
        '1Y' => 12,
        '2Y' => 24,
    ];
    $step = $stepByCycle[$currentCycle] ?? 0;

    if ($step <= 0 || $currentYear <= 0 || $currentMonth <= 0 || $currentMonth > 12) {
        return '-';
    }

    $currentMonthIndex = ($currentYear * 12) + ($currentMonth - 1);
    $nextMonthIndex = $currentMonthIndex + $step;
    $fallbackYear = intdiv($nextMonthIndex, 12);
    $fallbackMonth = ($nextMonthIndex % 12) + 1;

    return scheduleMonthLabel($fallbackYear, $fallbackMonth, []) . ' (' . $currentCycle . ')';
}

function exportUrl(array $filters, string $format): string
{
    $query = [
        'q' => $filters['q'],
        'area' => $filters['area'],
        'priority' => $filters['priority'],
        'cycle' => $filters['cycle'],
        'month' => $filters['month'],
        'year' => $filters['year'],
        'export' => $format,
    ];

    return 'pm_calendar.php?' . http_build_query($query);
}

function xlsxEscape(string $value): string
{
    return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function buildXlsxSheetXml(array $rows): string
{
    $xml = [];
    $xml[] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $xml[] = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
    $xml[] = '<sheetData>';

    foreach ($rows as $rowIndex => $row) {
        $xml[] = '<row r="' . ($rowIndex + 1) . '">';
        foreach (array_values($row) as $colIndex => $cellValue) {
            $columnName = '';
            $index = $colIndex + 1;
            while ($index > 0) {
                $remainder = ($index - 1) % 26;
                $columnName = chr(65 + $remainder) . $columnName;
                $index = intdiv($index - 1, 26);
            }

            $cellRef = $columnName . ($rowIndex + 1);
            $xml[] = '<c r="' . $cellRef . '" t="inlineStr"><is><t>' . xlsxEscape((string) $cellValue) . '</t></is></c>';
        }
        $xml[] = '</row>';
    }

    $xml[] = '</sheetData>';
    $xml[] = '</worksheet>';

    return implode('', $xml);
}

if ($exportFormat !== '' && $error === null) {
    $baseFileName = 'pm_calendar_' . $filters['year'];
    if ($filters['month'] > 0) {
        $baseFileName .= '_' . sprintf('%02d', $filters['month']);
    }

    $headerRow = ['ลำดับ', 'เดือน', 'รหัสเครื่อง', 'ชื่อเครื่องจักร', 'พื้นที่', 'ความสำคัญ', 'รอบ PM เดือนนี้', 'สถานะ'];
    $exportRows = [];
    foreach ($rows as $idx => $row) {
        $exportRows[] = [
            (string) ($idx + 1),
            (string) ($monthNames[(int) $row['plan_month']] ?? $row['plan_month']),
            (string) $row['machine_code'],
            (string) $row['machine_name'],
            (string) $row['area'],
            (string) ($row['priority_level'] ?? '-'),
            (string) $row['planned_cycle'],
            scheduleStatusLabel((string) ($row['status'] ?? '')),
        ];
    }

    if ($exportFormat === 'csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $baseFileName . '.csv"');
        header('Cache-Control: max-age=0');

        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'wb');
        if ($out !== false) {
            fputcsv($out, $headerRow);
            foreach ($exportRows as $exportRow) {
                fputcsv($out, $exportRow);
            }
            fclose($out);
        }
        exit;
    }

    if ($exportFormat === 'excel') {
        $xlsxRows = array_merge([$headerRow], $exportRows);
        $tempFile = tempnam(sys_get_temp_dir(), 'pm_calendar_xlsx_');
        if ($tempFile === false) {
            throw new RuntimeException('Unable to create temporary XLSX file');
        }

        $zip = new ZipArchive();
        if ($zip->open($tempFile, ZipArchive::OVERWRITE) !== true) {
            @unlink($tempFile);
            throw new RuntimeException('Unable to open XLSX archive for writing');
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="PM Calendar" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');

        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>');

        $zip->addFromString('xl/worksheets/sheet1.xml', buildXlsxSheetXml($xlsxRows));
        $zip->close();

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $baseFileName . '.xlsx"');
        header('Cache-Control: max-age=0');
        header('Content-Length: ' . (string) filesize($tempFile));
        readfile($tempFile);
        @unlink($tempFile);
        exit;
    }

    if ($exportFormat === 'pdf') {
        ?>
<!doctype html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <title>PM CALENDAR PDF</title>
    <style>
        @page {
            size: A4 landscape;
            margin: 8mm;
        }
        * { box-sizing: border-box; }
        body {
            font-family: Tahoma, sans-serif;
            margin: 0;
            padding: 4px;
            color: #111827;
            background: #ffffff;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            font-size: 9px;
        }
        th, td {
            border: 1px solid #cbd5e1;
            padding: 3px 4px;
            text-align: left;
            vertical-align: middle;
            line-height: 1.2;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        th {
            background: #e5e7eb;
            color: #111827;
            font-size: 8px;
            font-weight: 700;
        }
        tbody tr:nth-child(even) {
            background: #f8fafc;
        }
        .status-pill {
            display: inline-block;
            padding: 1px 6px;
            border-radius: 999px;
            font-size: 8px;
            font-weight: 700;
            border: 1px solid transparent;
            white-space: nowrap;
        }
        .status-pill.done { background: #dcfce7; color: #166534; border-color: #bbf7d0; }
        .status-pill.pending { background: #dbeafe; color: #1d4ed8; border-color: #bfdbfe; }
        .status-pill.delay { background: #fef3c7; color: #92400e; border-color: #fde68a; }
        .status-pill.default { background: #e5e7eb; color: #374151; border-color: #d1d5db; }
        @media print {
            body { padding: 0; }
        }
    </style>
</head>
<body>
    <table>
        <thead>
            <tr>
                <?php foreach ($headerRow as $cell): ?>
                    <th><?= h($cell) ?></th>
                <?php endforeach; ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($exportRows as $exportRow): ?>
                <tr>
                    <?php foreach ($exportRow as $cellIndex => $cell): ?>
                        <td>
                            <?php if ($cellIndex === 7): ?>
                                <?php
                                $statusClass = match ((string) $cell) {
                                    'DONE', 'ซ่อมบำรุงเรียบร้อย' => 'done',
                                    'PENDING', 'รอดำเนินการ' => 'pending',
                                    'DELAY', 'รอชิ้นส่วน/เลื่อนงาน' => 'delay',
                                    default => 'default',
                                };
                                ?>
                                <span class="status-pill <?= h($statusClass) ?>"><?= h((string) $cell) ?></span>
                            <?php else: ?>
                                <?= h((string) $cell) ?>
                            <?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <script>
        window.print();
    </script>
</body>
</html>
        <?php
        exit;
    }
}

$sidebarCurrentNav = 'pm_calendar';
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
    <title>PM CALENDAR</title>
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
                        <h1>PM CALENDAR</h1>
                        <p class="sub">ปฏิทินแผน PM รายเดือนตามรอบการซ่อมบำรุง</p>
                    </div>
                </header>

                <?php if ($error !== null): ?>
                    <section class="alert error">
                        <h2>ไม่สามารถเชื่อมต่อข้อมูล PM Calendar ได้</h2>
                        <p>ตรวจสอบ schema ใหม่และข้อมูลนำเข้าในฐาน <code>db_pmmachine</code></p>
                        <p>System error details are hidden on this page.</p>
                    </section>
                <?php else: ?>
                    <section class="summary" id="calendar-updates">
                        <div class="metric">
                            <span>จำนวนเครื่องจักรทั้งหมด</span>
                            <strong><?= $totalMachines ?></strong>
                        </div>
                        <div class="metric">
                            <span>รายการใน Calendar ตามเงื่อนไข</span>
                            <strong><?= count($rows) ?></strong>
                        </div>
                        <div class="metric">
                            <span>ปีที่เลือก</span>
                            <strong><?= $filters['year'] ?><?= $filters['month'] > 0 ? ' / ' . h($monthNames[$filters['month']] ?? (string) $filters['month']) : ' / ทุกเดือน' ?></strong>
                        </div>
                    </section>

                    <section class="filters">
                        <form method="get" class="filter-form">
                            <div class="filter-grid">
                                <label>
                                    <span>ค้นหา</span>
                                    <input type="text" name="q" value="<?= h($filters['q']) ?>" placeholder="รหัส / ชื่อเครื่อง">
                                </label>

                                <label>
                                    <span>พื้นที่</span>
                                    <select name="area">
                                        <option value="">ทั้งหมด</option>
                                        <?php foreach ($allowedAreas as $area): ?>
                                            <option value="<?= h((string) $area) ?>" <?= $filters['area'] === $area ? 'selected' : '' ?>><?= h((string) $area) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>

                                <label>
                                    <span>ความสำคัญ</span>
                                    <select name="priority">
                                        <option value="">ทั้งหมด</option>
                                        <?php foreach ($allowedPriorities as $priority): ?>
                                            <option value="<?= h((string) $priority) ?>" <?= $filters['priority'] === $priority ? 'selected' : '' ?>><?= h((string) $priority) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>

                                <label>
                                    <span>รอบ PM</span>
                                    <select name="cycle">
                                        <option value="">ทั้งหมด</option>
                                        <?php foreach ($allowedCycles as $cycle): ?>
                                            <option value="<?= h($cycle) ?>" <?= $filters['cycle'] === $cycle ? 'selected' : '' ?>><?= h(cycleLabel($cycle)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>

                                <label>
                                    <span>เดือน</span>
                                    <select name="month">
                                        <option value="0"<?= $filters['month'] === 0 ? ' selected' : '' ?>>ทุกเดือน</option>
                                        <?php foreach ($monthNames as $m => $name): ?>
                                            <option value="<?= $m ?>"<?= $filters['month'] === $m ? ' selected' : '' ?>><?= h($name) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>

                                <label>
                                    <span>ปี (ค.ศ.)</span>
                                    <select name="year">
                                        <?php if (count($availableYears) === 0): ?>
                                            <option value="<?= $filters['year'] ?>"><?= $filters['year'] ?></option>
                                        <?php else: ?>
                                            <?php foreach ($availableYears as $year): ?>
                                                <?php $year = (int) $year; ?>
                                                <option value="<?= $year ?>"<?= $filters['year'] === $year ? ' selected' : '' ?>><?= $year ?></option>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </select>
                                </label>
                            </div>

                            <div class="filter-actions">
                                <button type="submit">ค้นหา/กรอง</button>
                                <details class="download-dropdown">
                                    <summary aria-label="เลือกรูปแบบดาวน์โหลด">
                                        <span>ดาวน์โหลด</span>
                                        <span class="download-caret">▾</span>
                                    </summary>
                                    <div class="download-menu-list">
                                        <a href="<?= h(exportUrl($filters, 'excel')) ?>">Excel (.xlsx)</a>
                                        <a href="<?= h(exportUrl($filters, 'csv')) ?>">CSV (.csv)</a>
                                        <a href="<?= h(exportUrl($filters, 'pdf')) ?>" target="_blank" rel="noopener noreferrer">PDF</a>
                                    </div>
                                </details>
                                <a href="pm_calendar.php">ล้างค่า</a>
                            </div>
                        </form>
                    </section>

                    <section class="table-wrap" id="calendar-report">
                        <table>
                            <thead>
                                <tr>
                                    <th>ลำดับ</th>
                                    <th>เดือน</th>
                                    <th>รหัสเครื่อง</th>
                                    <th>ชื่อเครื่องจักร</th>
                                    <th>พื้นที่</th>
                                    <th>ความสำคัญ</th>
                                    <th>รอบ PM เดือนนี้</th>
                                    <th>สถานะ</th>
                                    <th>จัดการ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($rows) === 0): ?>
                                    <tr>
                                        <td colspan="9" class="empty">ยังไม่พบข้อมูล PM Calendar ที่ตรงเงื่อนไข</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($rows as $idx => $row): ?>
                                        <?php $priorityClass = priorityClassName((string) ($row['priority_level'] ?? '')); ?>
                                        <tr>
                                            <td><?= $idx + 1 ?></td>
                                            <td><?= h($monthNames[(int) $row['plan_month']] ?? (string) $row['plan_month']) ?></td>
                                            <td><strong><?= h((string) $row['machine_code']) ?></strong></td>
                                            <td><?= h((string) $row['machine_name']) ?></td>
                                            <td><span class="chip chip-area"><?= h((string) $row['area']) ?></span></td>
                                            <td><span class="chip <?= h($priorityClass) ?>"><?= h((string) ($row['priority_level'] ?? '-')) ?></span></td>
                                            <td><?= h((string) $row['planned_cycle']) ?></td>
                                            <td><?= h(scheduleStatusLabel((string) ($row['status'] ?? ''))) ?></td>
                                            <td>
                                                <a class="chip chip-area" href="pm_task.php?schedule_id=<?= (int) $row['schedule_id'] ?><?= $accountRole === 'Manager' ? '&view=1' : '' ?>">
                                                    <?= $accountRole === 'Manager' ? 'ดูงาน' : 'บันทึกงาน' ?>
                                                </a>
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

