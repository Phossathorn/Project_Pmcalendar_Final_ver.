<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from CLI.\n");
    exit(1);
}

$filePath = $argv[1] ?? '';
if ($filePath === '' || !is_file($filePath)) {
    fwrite(STDERR, "Usage: php src/import_book2.php <path-to-Book2.xlsx> [plan-year]\n");
    exit(1);
}

$planYear = isset($argv[2]) ? (int) $argv[2] : 2025;
if ($planYear < 2000 || $planYear > 2100) {
    fwrite(STDERR, "Invalid plan year.\n");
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

$cycleIntervals = [
    '1M' => 1,
    '3M' => 3,
    '6M' => 6,
    '1Y' => 12,
];

$monthColumnMap = [
    'I' => 1,
    'J' => 2,
    'K' => 3,
    'L' => 4,
    'M' => 5,
    'N' => 6,
    'O' => 7,
    'P' => 8,
    'Q' => 9,
    'R' => 10,
    'S' => 11,
    'T' => 12,
];

[$sharedStrings, $rows] = loadWorkbookRows($filePath);

$pdo->beginTransaction();
try {
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    $pdo->exec('TRUNCATE TABLE pm_records_v2');
    $pdo->exec('TRUNCATE TABLE pm_schedules');
    $pdo->exec('TRUNCATE TABLE pm_program_months');
    $pdo->exec('TRUNCATE TABLE pm_programs');
    $pdo->exec('TRUNCATE TABLE machines');
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

    $insertMachine = $pdo->prepare(
        'INSERT INTO machines
            (legacy_machine_order, source_row_no, machine_code, machine_name, area, rank_code, pm_team, work_instruction_code, is_active)
         VALUES
            (:legacy_machine_order, :source_row_no, :machine_code, :machine_name, :area, :rank_code, :pm_team, :work_instruction_code, 1)'
    );
    $insertProgram = $pdo->prepare(
        'INSERT INTO pm_programs (machine_id, cycle_code, interval_months, program_label, is_active)
         VALUES (:machine_id, :cycle_code, :interval_months, :program_label, 1)'
    );
    $insertProgramMonth = $pdo->prepare(
        'INSERT INTO pm_program_months (program_id, plan_month, due_day)
         VALUES (:program_id, :plan_month, 15)'
    );
    $insertSchedule = $pdo->prepare(
        'INSERT INTO pm_schedules (program_id, plan_year, plan_month, due_date, schedule_status, source_type)
         VALUES (:program_id, :plan_year, :plan_month, :due_date, \'PLANNED\', \'EXCEL_IMPORT\')'
    );

    $machineCount = 0;
    $programCount = 0;
    $programMonthCount = 0;
    $scheduleCount = 0;

    foreach ($rows as $rowIndex => $cells) {
        if ($rowIndex < 3) {
            continue;
        }

        $machineCode = trim((string) ($cells['B'] ?? ''));
        $machineName = trim((string) ($cells['C'] ?? ''));
        if ($machineCode === '' || $machineName === '') {
            continue;
        }

        $legacyOrder = toNullableInt($cells['A'] ?? null);
        $area = trim((string) ($cells['D'] ?? ''));
        $rankCode = trim((string) ($cells['E'] ?? ''));
        $pmTeam = trim((string) ($cells['F'] ?? ''));
        $workInstruction = trim((string) ($cells['G'] ?? ''));

        $insertMachine->execute([
            'legacy_machine_order' => $legacyOrder,
            'source_row_no' => $rowIndex,
            'machine_code' => $machineCode,
            'machine_name' => $machineName,
            'area' => $area,
            'rank_code' => $rankCode === '' ? null : $rankCode,
            'pm_team' => $pmTeam === '' ? null : $pmTeam,
            'work_instruction_code' => $workInstruction === '' ? null : $workInstruction,
        ]);
        $machineId = (int) $pdo->lastInsertId();
        $machineCount++;

        $cycles = normalizeCycleList((string) ($cells['H'] ?? ''));
        $monthsByCycle = [];
        foreach ($monthColumnMap as $column => $monthNumber) {
            $cellValue = normalizeCycleCell((string) ($cells[$column] ?? ''));
            if ($cellValue === null || !isset($cycleIntervals[$cellValue])) {
                continue;
            }
            $monthsByCycle[$cellValue] ??= [];
            $monthsByCycle[$cellValue][] = $monthNumber;
            if (!in_array($cellValue, $cycles, true)) {
                $cycles[] = $cellValue;
            }
        }

        foreach ($cycles as $cycleCode) {
            if (!isset($cycleIntervals[$cycleCode])) {
                continue;
            }

            $insertProgram->execute([
                'machine_id' => $machineId,
                'cycle_code' => $cycleCode,
                'interval_months' => $cycleIntervals[$cycleCode],
                'program_label' => $cycleCode,
            ]);
            $programId = (int) $pdo->lastInsertId();
            $programCount++;

            $programMonths = $monthsByCycle[$cycleCode] ?? [];
            sort($programMonths);

            foreach ($programMonths as $monthNumber) {
                $insertProgramMonth->execute([
                    'program_id' => $programId,
                    'plan_month' => $monthNumber,
                ]);
                $programMonthCount++;

                $insertSchedule->execute([
                    'program_id' => $programId,
                    'plan_year' => $planYear,
                    'plan_month' => $monthNumber,
                    'due_date' => sprintf('%04d-%02d-15', $planYear, $monthNumber),
                ]);
                $scheduleCount++;
            }
        }
    }

    $pdo->commit();

    echo "IMPORTED_FILE={$filePath}\n";
    echo "PLAN_YEAR={$planYear}\n";
    echo "MACHINES={$machineCount}\n";
    echo "PROGRAMS={$programCount}\n";
    echo "PROGRAM_MONTHS={$programMonthCount}\n";
    echo "SCHEDULES={$scheduleCount}\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'ERR: ' . $e->getMessage() . "\n");
    exit(1);
}

/**
 * @return array{0: array<int, string>, 1: array<int, array<string, string>>}
 */
function loadWorkbookRows(string $filePath): array
{
    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        throw new RuntimeException('Cannot open workbook');
    }

    $sharedStrings = [];
    $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
    if (is_string($sharedXml) && $sharedXml !== '') {
        $sharedDoc = new DOMDocument();
        $sharedDoc->loadXML($sharedXml);
        $xpath = new DOMXPath($sharedDoc);
        $xpath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        foreach ($xpath->query('//x:si') as $item) {
            $text = '';
            foreach ($xpath->query('.//x:t', $item) as $textNode) {
                $text .= $textNode->textContent;
            }
            $sharedStrings[] = $text;
        }
    }

    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    if (!is_string($sheetXml) || $sheetXml === '') {
        throw new RuntimeException('Cannot read sheet1.xml');
    }

    $sheetDoc = new DOMDocument();
    $sheetDoc->loadXML($sheetXml);
    $xpath = new DOMXPath($sheetDoc);
    $xpath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

    $rows = [];
    foreach ($xpath->query('//x:sheetData/x:row') as $rowNode) {
        $rowNumber = (int) $rowNode->attributes?->getNamedItem('r')?->nodeValue;
        $cells = [];
        foreach ($xpath->query('./x:c', $rowNode) as $cellNode) {
            $ref = (string) $cellNode->attributes?->getNamedItem('r')?->nodeValue;
            $column = preg_replace('/\d+/', '', $ref) ?: '';
            $type = (string) $cellNode->attributes?->getNamedItem('t')?->nodeValue;
            $valueNode = $xpath->query('./x:v', $cellNode)->item(0);
            $value = $valueNode?->textContent ?? '';
            if ($type === 's' && $value !== '') {
                $sharedIndex = (int) $value;
                $value = $sharedStrings[$sharedIndex] ?? '';
            }
            $cells[$column] = trim($value);
        }
        $rows[$rowNumber] = $cells;
    }

    return [$sharedStrings, $rows];
}

function normalizeCycleList(string $value): array
{
    $parts = preg_split('/\s*,\s*/', trim($value)) ?: [];
    $cycles = [];
    foreach ($parts as $part) {
        $cycle = normalizeCycleCell($part);
        if ($cycle === null) {
            continue;
        }
        if (!in_array($cycle, $cycles, true)) {
            $cycles[] = $cycle;
        }
    }
    return $cycles;
}

function normalizeCycleCell(string $value): ?string
{
    $value = strtoupper(trim($value));
    if ($value === '') {
        return null;
    }

    return match ($value) {
        '1M', '3M', '6M', '1Y' => $value,
        default => null,
    };
}

function toNullableInt(mixed $value): ?int
{
    if ($value === null) {
        return null;
    }
    $string = trim((string) $value);
    if ($string === '' || !preg_match('/^\d+$/', $string)) {
        return null;
    }
    return (int) $string;
}
