<?php

declare(strict_types=1);

// Usage:
//   C:\xampp\php\php.exe src/seed_pm_calendar.php 2025

$targetYear = isset($argv[1]) ? (int) $argv[1] : (int) date('Y');
if ($targetYear < 2000 || $targetYear > 2100) {
    fwrite(STDERR, "Invalid year. Use 2000-2100.\n");
    exit(1);
}

$pdo = new PDO(
    'mysql:host=127.0.0.1;port=3306;dbname=db_pmmachine;charset=utf8mb4',
    'root',
    '',
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]
);

$createSql = <<<'SQL'
CREATE TABLE IF NOT EXISTS pm_calendar_schedule (
    schedule_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    machine_order INT(10) UNSIGNED NOT NULL,
    plan_year SMALLINT NOT NULL,
    plan_month TINYINT NOT NULL,
    planned_cycle ENUM('1M','3M','6M','1Y') NOT NULL,
    due_date DATE NOT NULL,
    status ENUM('PLANNED','DONE','DELAY','CANCEL') NOT NULL DEFAULT 'PLANNED',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_machine_month (machine_order, plan_year, plan_month),
    KEY idx_year_month (plan_year, plan_month),
    CONSTRAINT fk_calendar_machine FOREIGN KEY (machine_order)
        REFERENCES pmcalenda(machine_order)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL;

$intervalMap = [
    '1M' => 1,
    '3M' => 3,
    '6M' => 6,
    '1Y' => 12,
];

$machines = $pdo->query('SELECT machine_order, maintenance_cycle FROM pmcalenda ORDER BY machine_order ASC')->fetchAll();
if (count($machines) === 0) {
    fwrite(STDERR, "No machines found in pmcalenda.\n");
    exit(1);
}

$pdo->exec($createSql);

$pdo->beginTransaction();
try {
    $del = $pdo->prepare('DELETE FROM pm_calendar_schedule WHERE plan_year = :y');
    $del->execute(['y' => $targetYear]);

    $ins = $pdo->prepare(
        'INSERT INTO pm_calendar_schedule (machine_order, plan_year, plan_month, planned_cycle, due_date, status)
         VALUES (:machine_order, :plan_year, :plan_month, :planned_cycle, :due_date, :status)'
    );

    $inserted = 0;
    foreach ($machines as $machine) {
        $machineOrder = (int) $machine['machine_order'];
        $cycle = (string) $machine['maintenance_cycle'];
        $step = $intervalMap[$cycle] ?? 12;
        $startMonth = (($machineOrder - 1) % 12) + 1;

        for ($month = $startMonth; $month <= 12; $month += $step) {
            $dueDate = sprintf('%04d-%02d-15', $targetYear, $month);
            $ins->execute([
                'machine_order' => $machineOrder,
                'plan_year' => $targetYear,
                'plan_month' => $month,
                'planned_cycle' => $cycle,
                'due_date' => $dueDate,
                'status' => 'PLANNED',
            ]);
            $inserted++;
        }
    }

    $pdo->commit();

    echo "YEAR={$targetYear}\n";
    echo "MACHINES=" . count($machines) . "\n";
    echo "INSERTED={$inserted}\n";

    $monthRows = $pdo->prepare(
        'SELECT plan_month, COUNT(*) AS c
         FROM pm_calendar_schedule
         WHERE plan_year = :y
         GROUP BY plan_month
         ORDER BY plan_month ASC'
    );
    $monthRows->execute(['y' => $targetYear]);
    foreach ($monthRows->fetchAll() as $row) {
        echo sprintf("MONTH_%02d=%d\n", (int) $row['plan_month'], (int) $row['c']);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'ERR: ' . $e->getMessage() . "\n");
    exit(1);
}
