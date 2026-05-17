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

$teams = [
    1 => 'ช่างA',
    2 => 'ช่างB',
    0 => 'ช่างC',
];

$pdo->beginTransaction();
try {
    $machines = $pdo->query('SELECT machine_id FROM machines ORDER BY machine_id ASC')->fetchAll();

    $updateMachine = $pdo->prepare('UPDATE machines SET pm_team = :pm_team WHERE machine_id = :machine_id');
    foreach ($machines as $machine) {
        $machineId = (int) $machine['machine_id'];
        $team = $teams[$machineId % 3];
        $updateMachine->execute([
            'pm_team' => $team,
            'machine_id' => $machineId,
        ]);
    }

    $pdo->exec(
        'UPDATE pm_records_v2 r
         JOIN pm_schedules s ON s.schedule_id = r.schedule_id
         JOIN pm_programs pg ON pg.program_id = s.program_id
         JOIN machines m ON m.machine_id = pg.machine_id
         SET r.technician = m.pm_team'
    );

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'ERR: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

echo "Technicians updated successfully." . PHP_EOL;
