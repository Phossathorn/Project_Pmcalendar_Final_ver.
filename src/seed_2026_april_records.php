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
$targetMonth = 4;
$technicians = ['ช่างA', 'ช่างB', 'ช่างC'];
$preferredDates = [];

for ($date = new DateTimeImmutable(sprintf('%04d-%02d-01', $targetYear, $targetMonth)); $date->format('Y-m') === sprintf('%04d-%02d', $targetYear, $targetMonth); $date = $date->modify('+1 day')) {
    $weekday = (int) $date->format('N');
    if (in_array($weekday, [2, 3, 4], true)) {
        $preferredDates[] = $date->format('Y-m-d');
    }
}

if (count($preferredDates) === 0) {
    throw new RuntimeException('No preferred dates found for target month');
}

$pdo->beginTransaction();

try {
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

    $loadSchedules = $pdo->prepare(
        'SELECT
            s.schedule_id,
            s.due_date,
            m.machine_code
         FROM pm_schedules s
         JOIN pm_programs pg ON pg.program_id = s.program_id
         JOIN machines m ON m.machine_id = pg.machine_id
         WHERE s.plan_year = :year
           AND s.plan_month = :month
         ORDER BY m.machine_code ASC, s.schedule_id ASC'
    );
    $loadSchedules->execute([
        'year' => $targetYear,
        'month' => $targetMonth,
    ]);
    $schedules = $loadSchedules->fetchAll();

    if (count($schedules) === 0) {
        throw new RuntimeException('No schedules found for target month');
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
    foreach ($schedules as $index => $schedule) {
        $scheduleId = (int) $schedule['schedule_id'];

        $recordExistsStmt->execute(['schedule_id' => $scheduleId]);
        if ((int) $recordExistsStmt->fetchColumn() > 0) {
            continue;
        }

        $performedDate = $preferredDates[$index % count($preferredDates)];
        $technician = $technicians[$index % count($technicians)];

        $insertRecord->execute([
            'schedule_id' => $scheduleId,
            'performed_date' => $performedDate,
            'technician' => $technician,
            'action_status' => 'DONE',
            'work_state' => 'CLOSED',
            'checklist_json' => $checklistJson,
            'work_detail' => '-',
            'issue_detail' => '-',
            'created_by' => 'system_2026_april_seed',
        ]);

        $updateSchedule->execute([
            'schedule_status' => 'DONE',
            'schedule_id' => $scheduleId,
        ]);

        $insertedRecords++;
    }

    $pdo->commit();

    echo "YEAR={$targetYear}\n";
    echo "MONTH={$targetMonth}\n";
    echo "INSERTED={$insertedRecords}\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'ERR: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
