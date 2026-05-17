<?php

declare(strict_types=1);

$pdo = new PDO(
    'mysql:host=127.0.0.1;port=3306;dbname=db_pmmachine;charset=utf8mb4',
    'root',
    '',
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]
);

$targetYear = 2026;
$targetMonthMax = 3;
$pendingMarchCount = 3;
$technicians = ['ช่างA', 'ช่างB', 'ช่างC'];

function buildDueDate(int $year, int $month, int $day): string
{
    $maxDay = cal_days_in_month(CAL_GREGORIAN, $month, $year);
    $safeDay = max(1, min($day, $maxDay));
    return sprintf('%04d-%02d-%02d', $year, $month, $safeDay);
}

$pdo->beginTransaction();

try {
    $checkTables = ['pm_programs', 'pm_program_months', 'pm_schedules', 'pm_records_v2', 'pm_checklist_items', 'machines'];
    $checkStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table_name'
    );
    foreach ($checkTables as $tableName) {
        $checkStmt->execute(['table_name' => $tableName]);
        if ((int) $checkStmt->fetchColumn() === 0) {
            throw new RuntimeException('Required table missing: ' . $tableName);
        }
    }

    $checklistTitles = $pdo->query(
        'SELECT title
         FROM pm_checklist_items
         WHERE is_active = 1
         ORDER BY sort_order ASC, checklist_id ASC'
    )->fetchAll(PDO::FETCH_COLUMN);
    if (count($checklistTitles) === 0) {
        throw new RuntimeException('No active checklist items found');
    }
    $checklistJson = json_encode(array_values(array_map('strval', $checklistTitles)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($checklistJson === false) {
        throw new RuntimeException('Unable to encode checklist JSON');
    }

    $existing2026 = (int) $pdo->prepare('SELECT COUNT(*) FROM pm_schedules WHERE plan_year = :year')
        ->execute(['year' => $targetYear]);

    $scheduleCountStmt = $pdo->prepare('SELECT COUNT(*) FROM pm_schedules WHERE plan_year = :year');
    $scheduleCountStmt->execute(['year' => $targetYear]);
    $existingScheduleCount = (int) $scheduleCountStmt->fetchColumn();

    if ($existingScheduleCount === 0) {
        $programMonths = $pdo->query(
            'SELECT pm.program_id, pm.plan_month, pm.due_day
             FROM pm_program_months pm
             JOIN pm_programs p ON p.program_id = pm.program_id
             WHERE p.is_active = 1
             ORDER BY pm.program_id ASC, pm.plan_month ASC'
        )->fetchAll();

        $insertSchedule = $pdo->prepare(
            'INSERT INTO pm_schedules
                (program_id, plan_year, plan_month, due_date, schedule_status, source_type)
             VALUES
                (:program_id, :plan_year, :plan_month, :due_date, :schedule_status, :source_type)'
        );

        foreach ($programMonths as $row) {
            $insertSchedule->execute([
                'program_id' => (int) $row['program_id'],
                'plan_year' => $targetYear,
                'plan_month' => (int) $row['plan_month'],
                'due_date' => buildDueDate($targetYear, (int) $row['plan_month'], (int) $row['due_day']),
                'schedule_status' => 'PLANNED',
                'source_type' => 'SYSTEM_GENERATED',
            ]);
        }
    }

    $loadSchedules = $pdo->prepare(
        'SELECT
            s.schedule_id,
            s.plan_month,
            m.machine_code
         FROM pm_schedules s
         JOIN pm_programs pg ON pg.program_id = s.program_id
         JOIN machines m ON m.machine_id = pg.machine_id
         WHERE s.plan_year = :year
           AND s.plan_month <= :max_month
         ORDER BY s.plan_month ASC, m.machine_code ASC, s.schedule_id ASC'
    );
    $loadSchedules->execute([
        'year' => $targetYear,
        'max_month' => $targetMonthMax,
    ]);
    $q1Schedules = $loadSchedules->fetchAll();

    if (count($q1Schedules) === 0) {
        throw new RuntimeException('No schedules found for Q1 2026');
    }

    $marchPendingIds = [];
    foreach ($q1Schedules as $row) {
        if ((int) $row['plan_month'] === 3) {
            $marchPendingIds[] = (int) $row['schedule_id'];
            if (count($marchPendingIds) >= $pendingMarchCount) {
                break;
            }
        }
    }

    $recordExistsStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM pm_records_v2 WHERE schedule_id = :schedule_id'
    );
    $insertRecord = $pdo->prepare(
        'INSERT INTO pm_records_v2
            (schedule_id, performed_date, technician, action_status, work_state, checklist_json, work_detail, issue_detail, created_by)
         VALUES
            (:schedule_id, :performed_date, :technician, :action_status, :work_state, :checklist_json, :work_detail, :issue_detail, :created_by)'
    );
    $updateSchedule = $pdo->prepare(
        'UPDATE pm_schedules
         SET schedule_status = :schedule_status
         WHERE schedule_id = :schedule_id'
    );

    $insertedRecords = 0;
    foreach ($q1Schedules as $index => $row) {
        $scheduleId = (int) $row['schedule_id'];
        $planMonth = (int) $row['plan_month'];

        $recordExistsStmt->execute(['schedule_id' => $scheduleId]);
        if ((int) $recordExistsStmt->fetchColumn() > 0) {
            continue;
        }

        $isPending = in_array($scheduleId, $marchPendingIds, true);
        $actionStatus = $isPending ? 'PENDING' : 'DONE';
        $workState = $isPending ? 'OPEN' : 'CLOSED';
        $performedDate = buildDueDate($targetYear, $planMonth, 15);
        $technician = $technicians[$index % count($technicians)];

        $insertRecord->execute([
            'schedule_id' => $scheduleId,
            'performed_date' => $performedDate,
            'technician' => $technician,
            'action_status' => $actionStatus,
            'work_state' => $workState,
            'checklist_json' => $checklistJson,
            'work_detail' => '-',
            'issue_detail' => '-',
            'created_by' => 'system_2026_seed',
        ]);

        $updateSchedule->execute([
            'schedule_status' => $actionStatus,
            'schedule_id' => $scheduleId,
        ]);
        $insertedRecords++;
    }

    $pdo->commit();

    $summaryStmt = $pdo->prepare(
        'SELECT plan_month, schedule_status, COUNT(*) AS total
         FROM pm_schedules
         WHERE plan_year = :year
           AND plan_month <= :max_month
         GROUP BY plan_month, schedule_status
         ORDER BY plan_month ASC, schedule_status ASC'
    );
    $summaryStmt->execute([
        'year' => $targetYear,
        'max_month' => $targetMonthMax,
    ]);

    echo "YEAR={$targetYear}\n";
    echo "SCHEDULES_CREATED=" . ($existingScheduleCount === 0 ? 'yes' : 'no') . "\n";
    echo "Q1_RECORDS_INSERTED={$insertedRecords}\n";
    foreach ($summaryStmt->fetchAll() as $row) {
        echo sprintf(
            "MONTH_%02d_%s=%d\n",
            (int) $row['plan_month'],
            (string) $row['schedule_status'],
            (int) $row['total']
        );
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'ERR: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
