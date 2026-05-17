<?php

declare(strict_types=1);

session_start();
if (($_SESSION['authenticated'] ?? false) !== true) {
    header('Location: index.php');
    exit;
}
require_once __DIR__ . '/../src/UserStore.php';

$accountName = trim((string) ($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'));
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
$allowedAreas = [];
$allowedPriorities = [];
$allowedCycles = ['1M', '2M', '3M', '6M', '1Y', '2Y'];
$isAdmin = $accountRole === 'admin';
$adminActionError = null;
$adminActionSuccess = null;
$editMachineId = max(0, (int) ($_GET['edit_machine_id'] ?? 0));
$editMachine = null;
$openCreateModal = false;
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

$filters = [
    'q' => trim((string) ($_GET['q'] ?? '')),
    'area' => (string) ($_GET['area'] ?? ''),
    'priority' => (string) ($_GET['priority'] ?? ''),
    'cycle' => (string) ($_GET['cycle'] ?? ''),
];

if (!isset($_SESSION['calenda_csrf']) || !is_string($_SESSION['calenda_csrf']) || $_SESSION['calenda_csrf'] === '') {
    $_SESSION['calenda_csrf'] = bin2hex(random_bytes(16));
}
$csrfToken = (string) $_SESSION['calenda_csrf'];

if (isset($_SESSION['calenda_admin_success']) && is_string($_SESSION['calenda_admin_success'])) {
    $adminActionSuccess = $_SESSION['calenda_admin_success'];
}
if (isset($_SESSION['calenda_admin_error']) && is_string($_SESSION['calenda_admin_error'])) {
    $adminActionError = $_SESSION['calenda_admin_error'];
}
unset($_SESSION['calenda_admin_success'], $_SESSION['calenda_admin_error']);

if (!in_array($filters['cycle'], $allowedCycles, true)) {
    $filters['cycle'] = '';
}

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $tblStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t'
    );
    foreach (['machines', 'pm_programs', 'pm_program_months', 'pm_schedules', 'pm_records_v2'] as $tableName) {
        $tblStmt->execute(['t' => $tableName]);
        if ((int) $tblStmt->fetchColumn() === 0) {
            throw new RuntimeException('Normalized PM tables are missing');
        }
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        try {
            if (!$isAdmin) {
                throw new RuntimeException('เฉพาะผู้ดูแลระบบเท่านั้นที่จัดการเครื่องจักรได้');
            }

            $postedToken = (string) ($_POST['csrf_token'] ?? '');
            if (!hash_equals($csrfToken, $postedToken)) {
                throw new RuntimeException('คำขอไม่ถูกต้อง กรุณาลองใหม่อีกครั้ง');
            }

            $redirectFilters = [
                'q' => trim((string) ($_POST['q'] ?? '')),
                'area' => trim((string) ($_POST['area'] ?? '')),
                'priority' => trim((string) ($_POST['priority'] ?? '')),
                'cycle' => trim((string) ($_POST['cycle'] ?? '')),
            ];
            $redirectQuery = http_build_query($redirectFilters);
            $action = (string) ($_POST['machine_action'] ?? '');

            if ($action === 'create') {
                $machineCode = trim((string) ($_POST['machine_code'] ?? ''));
                $machineName = trim((string) ($_POST['machine_name'] ?? ''));
                $area = trim((string) ($_POST['area_name'] ?? ''));
                $priorityLevel = trim((string) ($_POST['priority_level'] ?? ''));
                $workInstructionCode = trim((string) ($_POST['work_instruction_code'] ?? ''));
                $monthCyclesInput = $_POST['month_cycles'] ?? [];
                $monthsByCycle = [];

                if ($machineCode === '' || $machineName === '' || $area === '') {
                    throw new RuntimeException('กรุณากรอกรหัสเครื่อง ชื่อเครื่องจักร และพื้นที่ให้ครบ');
                }

                if (!is_array($monthCyclesInput)) {
                    throw new RuntimeException('ข้อมูลรอบ PM ไม่ถูกต้อง');
                }
                foreach (array_keys($monthNames) as $monthNumber) {
                    $selectedCycle = trim((string) ($monthCyclesInput[(string) $monthNumber] ?? ''));
                    if ($selectedCycle === '') {
                        continue;
                    }
                    if (!in_array($selectedCycle, $allowedCycles, true)) {
                        throw new RuntimeException('พบรอบ PM ที่ไม่ถูกต้อง กรุณาเลือกใหม่');
                    }
                    $monthsByCycle[$selectedCycle] ??= [];
                    $monthsByCycle[$selectedCycle][] = (int) $monthNumber;
                }
                if (count($monthsByCycle) === 0) {
                    throw new RuntimeException('กรุณาเลือกรอบ PM อย่างน้อย 1 เดือน');
                }

                $intervalByCycle = ['1M' => 1, '2M' => 2, '3M' => 3, '6M' => 6, '1Y' => 12, '2Y' => 24];
                $currentYear = (int) (new DateTimeImmutable('today'))->format('Y');

                $pdo->beginTransaction();
                try {
                    $insertMachineStmt = $pdo->prepare(
                        'INSERT INTO machines
                            (machine_code, machine_name, area, rank_code, pm_team, work_instruction_code, is_active)
                         VALUES
                            (:machine_code, :machine_name, :area, :rank_code, NULL, :work_instruction_code, 1)'
                    );
                    $insertMachineStmt->execute([
                        'machine_code' => $machineCode,
                        'machine_name' => $machineName,
                        'area' => $area,
                        'rank_code' => $priorityLevel === '' ? null : $priorityLevel,
                        'work_instruction_code' => $workInstructionCode === '' ? null : $workInstructionCode,
                    ]);
                    $machineId = (int) $pdo->lastInsertId();

                    $insertProgramStmt = $pdo->prepare(
                        'INSERT INTO pm_programs (machine_id, cycle_code, interval_months, program_label, is_active)
                         VALUES (:machine_id, :cycle_code, :interval_months, :program_label, 1)'
                    );

                    $insertProgramMonthStmt = $pdo->prepare(
                        'INSERT INTO pm_program_months (program_id, plan_month, due_day)
                         VALUES (:program_id, :plan_month, 15)'
                    );
                    $insertScheduleStmt = $pdo->prepare(
                        "INSERT INTO pm_schedules
                            (program_id, plan_year, plan_month, due_date, schedule_status, source_type)
                         VALUES
                            (:program_id, :plan_year, :plan_month, :due_date, 'PLANNED', 'MANUAL')"
                    );

                    foreach ($monthsByCycle as $cycleCode => $planMonths) {
                        sort($planMonths);
                        $insertProgramStmt->execute([
                            'machine_id' => $machineId,
                            'cycle_code' => $cycleCode,
                            'interval_months' => (int) ($intervalByCycle[$cycleCode] ?? 1),
                            'program_label' => $cycleCode,
                        ]);
                        $programId = (int) $pdo->lastInsertId();

                        foreach ($planMonths as $planMonth) {
                            $insertProgramMonthStmt->execute([
                                'program_id' => $programId,
                                'plan_month' => $planMonth,
                            ]);
                            $insertScheduleStmt->execute([
                                'program_id' => $programId,
                                'plan_year' => $currentYear,
                                'plan_month' => $planMonth,
                                'due_date' => sprintf('%04d-%02d-15', $currentYear, $planMonth),
                            ]);
                        }
                    }

                    $pdo->commit();
                } catch (Throwable $dbError) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $dbError;
                }

                $_SESSION['calenda_admin_success'] = 'เพิ่มเครื่องจักรเรียบร้อยแล้ว';
                header('Location: calenda.php' . ($redirectQuery !== '' ? '?' . $redirectQuery : ''));
                exit;
            }

            if ($action === 'update') {
                $machineId = max(0, (int) ($_POST['machine_id'] ?? 0));
                $machineCode = trim((string) ($_POST['machine_code'] ?? ''));
                $machineName = trim((string) ($_POST['machine_name'] ?? ''));
                $area = trim((string) ($_POST['area_name'] ?? ''));
                $priorityLevel = trim((string) ($_POST['priority_level'] ?? ''));
                $pmTeam = trim((string) ($_POST['pm_team'] ?? ''));
                $workInstructionCode = trim((string) ($_POST['work_instruction_code'] ?? ''));

                if ($machineId <= 0 || $machineCode === '' || $machineName === '' || $area === '') {
                    throw new RuntimeException('ข้อมูลสำหรับแก้ไขไม่ถูกต้อง');
                }

                $updateMachineStmt = $pdo->prepare(
                    'UPDATE machines
                     SET machine_code = :machine_code,
                         machine_name = :machine_name,
                         area = :area,
                         rank_code = :rank_code,
                         pm_team = :pm_team,
                         work_instruction_code = :work_instruction_code
                     WHERE machine_id = :machine_id
                       AND is_active = 1'
                );
                $updateMachineStmt->execute([
                    'machine_code' => $machineCode,
                    'machine_name' => $machineName,
                    'area' => $area,
                    'rank_code' => $priorityLevel === '' ? null : $priorityLevel,
                    'pm_team' => $pmTeam === '' ? null : $pmTeam,
                    'work_instruction_code' => $workInstructionCode === '' ? null : $workInstructionCode,
                    'machine_id' => $machineId,
                ]);

                $_SESSION['calenda_admin_success'] = 'แก้ไขข้อมูลเครื่องจักรเรียบร้อยแล้ว';
                header('Location: calenda.php' . ($redirectQuery !== '' ? '?' . $redirectQuery : ''));
                exit;
            }

            if ($action === 'delete') {
                $machineId = max(0, (int) ($_POST['machine_id'] ?? 0));
                if ($machineId <= 0) {
                    throw new RuntimeException('ไม่พบเครื่องจักรที่ต้องการลบ');
                }

                $deleteMachineStmt = $pdo->prepare(
                    'UPDATE machines
                     SET is_active = 0
                     WHERE machine_id = :machine_id
                       AND is_active = 1'
                );
                $deleteMachineStmt->execute(['machine_id' => $machineId]);

                $_SESSION['calenda_admin_success'] = 'ลบเครื่องจักรเรียบร้อยแล้ว';
                header('Location: calenda.php' . ($redirectQuery !== '' ? '?' . $redirectQuery : ''));
                exit;
            }

            throw new RuntimeException('ไม่พบคำสั่งที่ต้องการทำงาน');
        } catch (Throwable $actionError) {
            if ($actionError instanceof PDOException && (string) $actionError->getCode() === '23000') {
                $adminActionError = 'บันทึกไม่สำเร็จ: รหัสเครื่องนี้มีอยู่แล้วในระบบ';
            } else {
                $adminActionError = $actionError->getMessage();
            }
            if (($action ?? '') === 'create') {
                $openCreateModal = true;
            }
        }
    }

    $totalMachines = (int) $pdo->query('SELECT COUNT(*) FROM machines WHERE is_active = 1')->fetchColumn();
    $allowedAreas = $pdo->query(
        "SELECT DISTINCT area FROM machines WHERE is_active = 1 AND area <> '' ORDER BY area ASC"
    )->fetchAll(PDO::FETCH_COLUMN);
    $allowedPriorities = $pdo->query(
        "SELECT DISTINCT rank_code FROM machines WHERE is_active = 1 AND rank_code IS NOT NULL AND rank_code <> '' ORDER BY rank_code ASC"
    )->fetchAll(PDO::FETCH_COLUMN);
    $cancelRequestCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM pm_records_v2 WHERE action_status = 'CANCEL_REQUESTED'"
    )->fetchColumn();

    if (!in_array($filters['area'], $allowedAreas, true)) {
        $filters['area'] = '';
    }
    if (!in_array($filters['priority'], $allowedPriorities, true)) {
        $filters['priority'] = '';
    }

    $where = ['m.is_active = 1'];
    $params = [];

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
        $where[] = 'EXISTS (
            SELECT 1
            FROM pm_programs pgf
            WHERE pgf.machine_id = m.machine_id
              AND pgf.is_active = 1
              AND pgf.cycle_code = :cycle
        )';
        $params['cycle'] = $filters['cycle'];
    }

    $sql = <<<SQL
        SELECT
            m.machine_id,
            m.machine_code,
            m.machine_name,
            m.area,
            m.rank_code AS priority_level,
            m.pm_team,
            m.work_instruction_code,
            (
                SELECT MAX(r.performed_date)
                FROM pm_records_v2 r
                JOIN pm_schedules ps ON ps.schedule_id = r.schedule_id
                JOIN pm_programs pg ON pg.program_id = ps.program_id
                WHERE pg.machine_id = m.machine_id
                  AND r.action_status = 'DONE'
            ) AS last_maintenance_date,
            (
                SELECT ps.plan_year
                FROM pm_schedules ps
                JOIN pm_programs pg ON pg.program_id = ps.program_id
                WHERE pg.machine_id = m.machine_id
                  AND ps.schedule_status NOT IN ('DONE', 'CANCEL')
                ORDER BY ps.plan_year ASC, ps.plan_month ASC, FIELD(pg.cycle_code, '1M', '2M', '3M', '6M', '1Y', '2Y') ASC
                LIMIT 1
            ) AS next_plan_year,
            (
                SELECT ps.plan_month
                FROM pm_schedules ps
                JOIN pm_programs pg ON pg.program_id = ps.program_id
                WHERE pg.machine_id = m.machine_id
                  AND ps.schedule_status NOT IN ('DONE', 'CANCEL')
                ORDER BY ps.plan_year ASC, ps.plan_month ASC, FIELD(pg.cycle_code, '1M', '2M', '3M', '6M', '1Y', '2Y') ASC
                LIMIT 1
            ) AS next_plan_month,
            (
                SELECT pg.cycle_code
                FROM pm_schedules ps
                JOIN pm_programs pg ON pg.program_id = ps.program_id
                WHERE pg.machine_id = m.machine_id
                  AND ps.schedule_status NOT IN ('DONE', 'CANCEL')
                ORDER BY ps.plan_year ASC, ps.plan_month ASC, FIELD(pg.cycle_code, '1M', '2M', '3M', '6M', '1Y', '2Y') ASC
                LIMIT 1
            ) AS next_plan_cycle
        FROM machines m
        WHERE
    SQL;

    $sql .= "\n  " . implode("\n  AND ", $where);
    $sql .= <<<'SQL'

        ORDER BY
            CASE m.rank_code
                WHEN 'AA' THEN 1
                WHEN 'A' THEN 2
                WHEN 'B' THEN 3
                ELSE 4
            END,
            m.machine_code ASC
    SQL;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    if ($isAdmin && $editMachineId > 0) {
        foreach ($rows as $row) {
            if ((int) ($row['machine_id'] ?? 0) === $editMachineId) {
                $editMachine = $row;
                break;
            }
        }
        if ($editMachine === null) {
            $editMachineStmt = $pdo->prepare(
                'SELECT machine_id, machine_code, machine_name, area, rank_code AS priority_level, pm_team, work_instruction_code
                 FROM machines
                 WHERE machine_id = :machine_id
                   AND is_active = 1'
            );
            $editMachineStmt->execute(['machine_id' => $editMachineId]);
            $editMachine = $editMachineStmt->fetch() ?: null;
        }
    }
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

function nextPlanLabel(?string $cycle, ?string $year, ?string $month): string
{
    $cycle = trim((string) $cycle);
    $year = (int) $year;
    $month = (int) $month;

    if ($cycle === '' || $year <= 0 || $month <= 0) {
        return '-';
    }

    return sprintf('%02d/%04d', $month, $year) . ' (' . $cycle . ')';
}

function calendaUrl(array $filters, array $extra = []): string
{
    $query = [
        'q' => (string) ($filters['q'] ?? ''),
        'area' => (string) ($filters['area'] ?? ''),
        'priority' => (string) ($filters['priority'] ?? ''),
        'cycle' => (string) ($filters['cycle'] ?? ''),
    ];

    foreach ($extra as $key => $value) {
        if ($value === null || $value === '') {
            unset($query[$key]);
            continue;
        }
        $query[$key] = $value;
    }

    return 'calenda.php?' . http_build_query($query);
}

$sidebarCurrentNav = 'calenda';
$sidebarAccountName = $accountName;
$sidebarAccountPhoto = $accountPhoto;
$sidebarAccountRole = $accountRole;
$sidebarAccountInitial = $accountInitial;
$sidebarCancelRequestCount = $cancelRequestCount;
$areaCount = count($allowedAreas);
$areaSummary = $areaCount > 0 ? implode(' / ', array_map('strval', $allowedAreas)) : '-';
$priorityOptions = array_values(array_unique(array_filter(array_merge(['AA+', 'AA', 'A', 'B', 'C'], $allowedPriorities))));
$priorityCount = count($priorityOptions);
$prioritySummary = $priorityCount > 0 ? implode(' / ', array_map('strval', $priorityOptions)) : '-';
?>
<!doctype html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PM TEAM MACHINE</title>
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
                        <h1>PM TEAM MACHINE</h1>
                        <p class="sub">แสดงรายชื่อเครื่องจักรที่ทีม PM ดูแลและวันซ่อมล่าสุดและรอบซ่อมบำรุงครั้งถัดไป</p>
                    </div>
                </header>

                <?php if ($error !== null): ?>
                    <section class="alert error">
                        <h2>เชื่อมต่อข้อมูลรายการเครื่องจักรไม่สำเร็จ</h2>
                        <p>ตรวจสอบตาราง schema ใหม่และข้อมูลนำเข้าในฐาน <code>db_pmmachine</code></p>
                        <p>System error details are hidden on this page.</p>
                    </section>
                <?php else: ?>
                    <?php if ($adminActionSuccess !== null): ?>
                        <section class="alert success">
                            <p><?= h($adminActionSuccess) ?></p>
                        </section>
                    <?php endif; ?>
                    <?php if ($adminActionError !== null): ?>
                        <section class="alert error">
                            <p><?= h($adminActionError) ?></p>
                        </section>
                    <?php endif; ?>

                    <section class="summary" id="calendar-updates">
                        <div class="metric">
                            <span>จำนวนเครื่องจักรทั้งหมด</span>
                            <strong><?= $totalMachines ?></strong>
                            <small>เครื่องที่เปิดใช้งานในระบบ</small>
                        </div>
                        <div class="metric">
                            <span>พื้นที่ทั้งหมด</span>
                            <strong><?= $areaCount ?> พื้นที่</strong>
                            <small><?= h($areaSummary) ?></small>
                        </div>
                        <div class="metric">
                            <span>ระดับความสำคัญ</span>
                            <strong><?= $priorityCount ?> ระดับ</strong>
                            <small><?= h($prioritySummary) ?></small>
                        </div>
                    </section>

                    <?php if ($isAdmin && $editMachine !== null): ?>
                        <section class="filters admin-tools">
                            <h2 class="admin-title">จัดการรายการเครื่องจักร (Admin)</h2>
                            <form method="post" class="admin-form">
                                <input type="hidden" name="machine_action" value="update">
                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                <input type="hidden" name="machine_id" value="<?= (int) $editMachine['machine_id'] ?>">
                                <input type="hidden" name="q" value="<?= h($filters['q']) ?>">
                                <input type="hidden" name="area" value="<?= h($filters['area']) ?>">
                                <input type="hidden" name="priority" value="<?= h($filters['priority']) ?>">
                                <input type="hidden" name="cycle" value="<?= h($filters['cycle']) ?>">
                                <h3>แก้ไขเครื่องจักร #<?= (int) $editMachine['machine_id'] ?></h3>
                                <label>
                                    <span>รหัสเครื่อง</span>
                                    <input type="text" name="machine_code" maxlength="50" required value="<?= h((string) ($editMachine['machine_code'] ?? '')) ?>">
                                </label>
                                <label>
                                    <span>ชื่อเครื่องจักร</span>
                                    <input type="text" name="machine_name" maxlength="255" required value="<?= h((string) ($editMachine['machine_name'] ?? '')) ?>">
                                </label>
                                <label>
                                    <span>พื้นที่</span>
                                    <input type="text" name="area_name" maxlength="100" required value="<?= h((string) ($editMachine['area'] ?? '')) ?>">
                                </label>
                                <label>
                                    <span>ความสำคัญ</span>
                                    <select name="priority_level">
                                        <option value="">-</option>
                                        <?php foreach ($priorityOptions as $priorityOption): ?>
                                            <option value="<?= h((string) $priorityOption) ?>"<?= (string) ($editMachine['priority_level'] ?? '') === (string) $priorityOption ? ' selected' : '' ?>><?= h((string) $priorityOption) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label>
                                    <span>ทีม PM</span>
                                    <input type="text" name="pm_team" maxlength="150" value="<?= h((string) ($editMachine['pm_team'] ?? '')) ?>">
                                </label>
                                <label>
                                    <span>WI Code</span>
                                    <input type="text" name="work_instruction_code" maxlength="100" value="<?= h((string) ($editMachine['work_instruction_code'] ?? '')) ?>">
                                </label>
                                <div class="filter-actions">
                                    <button type="submit">บันทึกการแก้ไข</button>
                                    <a href="<?= h(calendaUrl($filters)) ?>">ยกเลิก</a>
                                </div>
                            </form>
                        </section>
                    <?php endif; ?>

                    <?php if ($isAdmin): ?>
                        <div class="admin-modal" id="machine-create-modal" hidden>
                            <div class="admin-modal-backdrop" data-modal-close></div>
                            <div class="admin-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="machine-create-title">
                                <div class="admin-modal-head">
                                    <h3 id="machine-create-title">เพิ่มเครื่องจักร</h3>
                                    <button type="button" class="admin-modal-close" data-modal-close aria-label="ปิด">&times;</button>
                                </div>
                                <form method="post" class="admin-form">
                                    <input type="hidden" name="machine_action" value="create">
                                    <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                    <input type="hidden" name="q" value="<?= h($filters['q']) ?>">
                                    <input type="hidden" name="area" value="<?= h($filters['area']) ?>">
                                    <input type="hidden" name="priority" value="<?= h($filters['priority']) ?>">
                                    <input type="hidden" name="cycle" value="<?= h($filters['cycle']) ?>">
                                    <label>
                                        <span>รหัสเครื่อง</span>
                                        <input type="text" name="machine_code" maxlength="50" required>
                                    </label>
                                    <label>
                                        <span>ชื่อเครื่องจักร</span>
                                        <input type="text" name="machine_name" maxlength="255" required>
                                    </label>
                                    <label>
                                        <span>พื้นที่</span>
                                        <input type="text" name="area_name" maxlength="100" required>
                                    </label>
                                    <label>
                                        <span>ความสำคัญ</span>
                                        <select name="priority_level">
                                            <option value="">-</option>
                                            <?php foreach ($priorityOptions as $priorityOption): ?>
                                                <option value="<?= h((string) $priorityOption) ?>"><?= h((string) $priorityOption) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <label>
                                        <span>WI Code</span>
                                        <input type="text" name="work_instruction_code" maxlength="100">
                                    </label>
                                    <fieldset class="month-picker">
                                        <legend>เดือนที่จะมีการทำ PM</legend>
                                        <p class="month-picker-help">กำหนดรอบ PM แยกแต่ละเดือน เช่น มกราคม = 3M, มิถุนายน = 6M</p>
                                        <div class="month-cycle-grid">
                                            <?php foreach ($monthNames as $monthNumber => $monthName): ?>
                                                <label>
                                                    <span><?= h($monthName) ?></span>
                                                    <select name="month_cycles[<?= $monthNumber ?>]">
                                                        <option value="">-</option>
                                                        <?php foreach ($allowedCycles as $cycle): ?>
                                                            <option value="<?= h($cycle) ?>"><?= h($cycle) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    </fieldset>
                                    <div class="filter-actions">
                                        <button type="submit">บันทึกการเพิ่ม</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    <?php endif; ?>

                    <section class="filters">
                        <form method="get" class="filter-form">
                            <div class="filter-grid">
                                <label>
                                    <span>คำค้นหา</span>
                                    <input type="text" name="q" value="<?= h($filters['q']) ?>" placeholder="รหัส / ชื่อเครื่อง">
                                </label>

                                <label>
                                    <span>พื้นที่</span>
                                    <select name="area">
                                        <option value="">ทั้งหมด</option>
                                        <?php foreach ($allowedAreas as $area): ?>
                                            <option value="<?= h($area) ?>" <?= $filters['area'] === $area ? 'selected' : '' ?>><?= h($area) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>

                                <label>
                                    <span>ความสำคัญ</span>
                                    <select name="priority">
                                        <option value="">ทั้งหมด</option>
                                        <?php foreach ($allowedPriorities as $priority): ?>
                                            <option value="<?= h($priority) ?>" <?= $filters['priority'] === $priority ? 'selected' : '' ?>><?= h($priority) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>

                                <label>
                                    <span>รอบ PM</span>
                                    <select name="cycle">
                                        <option value="">ทั้งหมด</option>
                                        <?php foreach ($allowedCycles as $cycle): ?>
                                            <option value="<?= h($cycle) ?>" <?= $filters['cycle'] === $cycle ? 'selected' : '' ?>><?= h($cycle) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            </div>

                            <div class="filter-actions">
                                <button type="submit">ค้นหา/กรอง</button>
                                <a href="calenda.php">ล้างค่า</a>
                                <?php if ($isAdmin): ?>
                                    <button type="button" class="admin-open-modal align-right" data-modal-target="machine-create-modal">เพิ่มเครื่องจักร</button>
                                <?php endif; ?>
                            </div>
                        </form>
                    </section>

                    <section class="table-wrap" id="calendar-report">
                        <table>
                            <thead>
                                <tr>
                                    <th>ลำดับ</th>
                                    <th>รหัสเครื่อง</th>
                                    <th>ชื่อเครื่องจักร</th>
                                    <th>พื้นที่</th>
                                    <th>ความสำคัญ</th>
                                    <th>ซ่อมล่าสุด</th>
                                    <th>กำหนดถัดไป</th>
                                    <?php if ($isAdmin): ?>
                                        <th>จัดการ</th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($rows) === 0): ?>
                                    <tr>
                                        <td colspan="<?= $isAdmin ? 8 : 7 ?>" class="empty">ยังไม่พบข้อมูลในตาราง machines กรุณานำเข้าข้อมูลจาก Excel ก่อน</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($rows as $idx => $row): ?>
                                        <?php $priorityClass = priorityClassName((string) ($row['priority_level'] ?? '')); ?>
                                        <tr>
                                            <td><?= $idx + 1 ?></td>
                                            <td><strong><?= h((string) $row['machine_code']) ?></strong></td>
                                            <td><?= h((string) $row['machine_name']) ?></td>
                                            <td><span class="chip chip-area"><?= h((string) $row['area']) ?></span></td>
                                            <td><span class="chip <?= h($priorityClass) ?>"><?= h((string) ($row['priority_level'] ?? '-')) ?></span></td>
                                            <td><?= h(thaiDateLabel((string) ($row['last_maintenance_date'] ?? '-'))) ?></td>
                                            <td><?= h(nextPlanLabel((string) ($row['next_plan_cycle'] ?? ''), (string) ($row['next_plan_year'] ?? ''), (string) ($row['next_plan_month'] ?? ''))) ?></td>
                                            <?php if ($isAdmin): ?>
                                                <td class="row-actions">
                                                    <a class="chip chip-area" href="<?= h(calendaUrl($filters, ['edit_machine_id' => (int) $row['machine_id']])) ?>">แก้ไข</a>
                                                    <form method="post" class="inline-form" onsubmit="return confirm('ยืนยันการลบเครื่องจักรนี้?');">
                                                        <input type="hidden" name="machine_action" value="delete">
                                                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                                        <input type="hidden" name="machine_id" value="<?= (int) $row['machine_id'] ?>">
                                                        <input type="hidden" name="q" value="<?= h($filters['q']) ?>">
                                                        <input type="hidden" name="area" value="<?= h($filters['area']) ?>">
                                                        <input type="hidden" name="priority" value="<?= h($filters['priority']) ?>">
                                                        <input type="hidden" name="cycle" value="<?= h($filters['cycle']) ?>">
                                                        <button type="submit" class="chip chip-danger">ลบ</button>
                                                    </form>
                                                </td>
                                            <?php endif; ?>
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
    <?php if ($isAdmin): ?>
        <script>
            const adminModals = Array.from(document.querySelectorAll('.admin-modal'));
            const openAdminModal = (modal) => {
                if (!modal) {
                    return;
                }
                modal.hidden = false;
                document.body.classList.add('modal-open');
            };
            const closeAdminModal = (modal) => {
                if (!modal) {
                    return;
                }
                modal.hidden = true;
                if (adminModals.every((item) => item.hidden)) {
                    document.body.classList.remove('modal-open');
                }
            };

            document.querySelectorAll('[data-modal-target]').forEach((button) => {
                button.addEventListener('click', () => {
                    const modalId = button.getAttribute('data-modal-target');
                    openAdminModal(document.getElementById(modalId));
                });
            });

            adminModals.forEach((modal) => {
                modal.querySelectorAll('[data-modal-close]').forEach((element) => {
                    element.addEventListener('click', () => closeAdminModal(modal));
                });
            });

            document.addEventListener('keydown', (event) => {
                if (event.key !== 'Escape') {
                    return;
                }
                adminModals.forEach((modal) => {
                    if (!modal.hidden) {
                        closeAdminModal(modal);
                    }
                });
            });

            const shouldOpenCreateModal = <?= $openCreateModal ? 'true' : 'false' ?>;
            if (shouldOpenCreateModal) {
                openAdminModal(document.getElementById('machine-create-modal'));
            }
        </script>
    <?php endif; ?>
</body>
</html>
