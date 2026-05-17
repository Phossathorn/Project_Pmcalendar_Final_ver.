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
$targetMonth = 5;
$performedDate = '2026-05-15';
$maxRecords = 12;
$fallbackTechnicians = ['ช่างA', 'ช่างB', 'ช่างC'];
$workDetails = [
    'ดำเนินการ PM ตามแผน ตรวจสอบความสะอาด จุดยึด และการทำงานโดยรวมเรียบร้อย',
    'ตรวจเช็กชุดขับเคลื่อน การหล่อลื่น และการตอบสนองของอุปกรณ์แล้ว ใช้งานได้ปกติ',
    'ทำความสะอาด ตรวจเช็กสภาพสายไฟและจุดต่อ พร้อมทดสอบการทำงานหลัง PM เรียบร้อย',
];
$issueDetails = [
    '-',
    'ไม่พบความผิดปกติ',
    'สภาพเครื่องพร้อมใช้งานหลังตรวจเช็ก',
];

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

    $checklistJson = json_encode(
        array_values(array_map('strval', $checklistTitles)),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    if ($checklistJson === false) {
        throw new RuntimeException('Unable to encode checklist JSON');
    }

    $loadSchedules = $pdo->prepare(
        'SELECT
            s.schedule_id,
            s.due_date,
            COALESCE(NULLIF(TRIM(m.pm_team), \'\'), \'\') AS pm_team,
            m.machine_code
         FROM pm_schedules s
         JOIN pm_programs pg ON pg.program_id = s.program_id
         JOIN machines m ON m.machine_id = pg.machine_id
         LEFT JOIN pm_records_v2 r ON r.schedule_id = s.schedule_id
         WHERE s.plan_year = :year
           AND s.plan_month = :month
           AND r.record_id IS NULL
         ORDER BY s.due_date ASC, m.machine_code ASC, s.schedule_id ASC
         LIMIT ' . (int) $maxRecords
    );
    $loadSchedules->execute([
        'year' => $targetYear,
        'month' => $targetMonth,
    ]);
    $schedules = $loadSchedules->fetchAll();

    if (count($schedules) === 0) {
        throw new RuntimeException('No pending schedules found for target month');
    }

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
        $technician = trim((string) $schedule['pm_team']);
        if ($technician === '') {
            $technician = $fallbackTechnicians[$index % count($fallbackTechnicians)];
        }

        $insertRecord->execute([
            'schedule_id' => (int) $schedule['schedule_id'],
            'performed_date' => $performedDate,
            'technician' => $technician,
            'action_status' => 'DONE',
            'work_state' => 'CLOSED',
            'checklist_json' => $checklistJson,
            'work_detail' => $workDetails[$index % count($workDetails)],
            'issue_detail' => $issueDetails[$index % count($issueDetails)],
            'created_by' => 'system_2026_may_partial_seed',
        ]);

        $updateSchedule->execute([
            'schedule_status' => 'DONE',
            'schedule_id' => (int) $schedule['schedule_id'],
        ]);

        $insertedRecords++;
    }

    $pdo->commit();

    echo "YEAR={$targetYear}\n";
    echo "MONTH={$targetMonth}\n";
    echo "PERFORMED_DATE={$performedDate}\n";
    echo "INSERTED={$insertedRecords}\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    fwrite(STDERR, 'ERR: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
