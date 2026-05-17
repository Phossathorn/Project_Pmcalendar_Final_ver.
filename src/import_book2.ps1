param(
    [Parameter(Mandatory = $true)]
    [string]$WorkbookPath,
    [int]$PlanYear = 2025
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

if (!(Test-Path -LiteralPath $WorkbookPath)) {
    throw "Workbook not found: $WorkbookPath"
}

Add-Type -AssemblyName System.IO.Compression.FileSystem

function Get-SharedStrings {
    param($Zip)

    $entry = $Zip.GetEntry('xl/sharedStrings.xml')
    if ($null -eq $entry) {
        return @()
    }

    $reader = [System.IO.StreamReader]::new($entry.Open())
    try {
        [xml]$xml = $reader.ReadToEnd()
    } finally {
        $reader.Close()
    }

    $ns = New-Object System.Xml.XmlNamespaceManager($xml.NameTable)
    $ns.AddNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main')

    $values = @()
    foreach ($si in $xml.SelectNodes('//x:si', $ns)) {
        $parts = @()
        foreach ($textNode in $si.SelectNodes('.//x:t', $ns)) {
            $parts += [string]$textNode.InnerText
        }
        $values += ($parts -join '')
    }

    return $values
}

function Get-CellValue {
    param($Cell, [string[]]$SharedStrings, $Ns)

    $valueNode = $Cell.SelectSingleNode('x:v', $Ns)
    if ($null -eq $valueNode) {
        return ''
    }

    $value = [string]$valueNode.InnerText
    $cellType = ''
    if ($null -ne $Cell.Attributes -and $null -ne $Cell.Attributes['t']) {
        $cellType = [string]$Cell.Attributes['t'].Value
    }
    if ($cellType -eq 's') {
        $idx = [int]$value
        if ($idx -ge 0 -and $idx -lt $SharedStrings.Count) {
            return [string]$SharedStrings[$idx]
        }
    }

    return $value.Trim()
}

function Normalize-CycleCell {
    param([string]$Value)

    $Value = $Value.Trim().ToUpperInvariant()
    switch ($Value) {
        '1M' { return '1M' }
        '3M' { return '3M' }
        '6M' { return '6M' }
        '1Y' { return '1Y' }
        default { return $null }
    }
}

function Normalize-CycleList {
    param([string]$Value)

    $cycles = @()
    foreach ($part in ($Value -split ',')) {
        $cycle = Normalize-CycleCell $part
        if ($null -ne $cycle -and $cycle -notin $cycles) {
            $cycles += $cycle
        }
    }
    return $cycles
}

function Escape-Sql {
    param([AllowNull()][string]$Value)
    if ($null -eq $Value -or $Value -eq '') {
        return 'NULL'
    }
    return "'" + ($Value -replace "'", "''") + "'"
}

function Escape-IntOrNull {
    param($Value)
    $text = [string]$Value
    if ($text -match '^\d+$') {
        return $text
    }
    return 'NULL'
}

$cycleIntervals = @{
    '1M' = 1
    '3M' = 3
    '6M' = 6
    '1Y' = 12
}

$monthMap = @{
    'I' = 1; 'J' = 2; 'K' = 3; 'L' = 4; 'M' = 5; 'N' = 6;
    'O' = 7; 'P' = 8; 'Q' = 9; 'R' = 10; 'S' = 11; 'T' = 12
}

$zip = [System.IO.Compression.ZipFile]::OpenRead($WorkbookPath)
try {
    $sharedStrings = Get-SharedStrings $zip

    $sheetEntry = $zip.GetEntry('xl/worksheets/sheet1.xml')
    if ($null -eq $sheetEntry) {
        throw 'Cannot find xl/worksheets/sheet1.xml'
    }

    $reader = [System.IO.StreamReader]::new($sheetEntry.Open())
    try {
        [xml]$sheet = $reader.ReadToEnd()
    } finally {
        $reader.Close()
    }
} finally {
    $zip.Dispose()
}

$ns = New-Object System.Xml.XmlNamespaceManager($sheet.NameTable)
$ns.AddNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main')

$sqlLines = New-Object System.Collections.Generic.List[string]
$sqlLines.Add('USE db_pmmachine;')
$sqlLines.Add('START TRANSACTION;')
$sqlLines.Add('SET FOREIGN_KEY_CHECKS=0;')
$sqlLines.Add('TRUNCATE TABLE pm_records_v2;')
$sqlLines.Add('TRUNCATE TABLE pm_schedules;')
$sqlLines.Add('TRUNCATE TABLE pm_program_months;')
$sqlLines.Add('TRUNCATE TABLE pm_programs;')
$sqlLines.Add('TRUNCATE TABLE machines;')
$sqlLines.Add('SET FOREIGN_KEY_CHECKS=1;')

$machineCount = 0
$programCount = 0
$programMonthCount = 0
$scheduleCount = 0

$rowNodes = $sheet.SelectNodes('//x:sheetData/x:row', $ns)
foreach ($row in $rowNodes) {
    $rowNumber = [int]$row.r
    if ($rowNumber -lt 3) {
        continue
    }

    $cells = @{}
    foreach ($cell in $row.SelectNodes('x:c', $ns)) {
        $ref = [string]$cell.r
        $column = ($ref -replace '\d', '')
        $cells[$column] = Get-CellValue $cell $sharedStrings $ns
    }

    $machineCode = ''
    if ($cells.ContainsKey('B')) { $machineCode = [string]$cells['B'] }
    $machineName = ''
    if ($cells.ContainsKey('C')) { $machineName = [string]$cells['C'] }
    if ($machineCode.Trim() -eq '' -or $machineName.Trim() -eq '') {
        continue
    }

    $legacySource = $null
    if ($cells.ContainsKey('A')) { $legacySource = $cells['A'] }
    $legacyOrder = Escape-IntOrNull $legacySource
    $sourceRowNo = $rowNumber
    $areaValue = ''
    if ($cells.ContainsKey('D')) { $areaValue = [string]$cells['D'] }
    $rankValue = ''
    if ($cells.ContainsKey('E')) { $rankValue = [string]$cells['E'] }
    $teamValue = ''
    if ($cells.ContainsKey('F')) { $teamValue = [string]$cells['F'] }
    $wiValue = ''
    if ($cells.ContainsKey('G')) { $wiValue = [string]$cells['G'] }
    $area = Escape-Sql $areaValue
    $rankCode = Escape-Sql $rankValue
    $pmTeam = Escape-Sql $teamValue
    $workInstruction = Escape-Sql $wiValue
    $machineCodeSql = Escape-Sql $machineCode
    $machineNameSql = Escape-Sql $machineName

    $sqlLines.Add("INSERT INTO machines (legacy_machine_order, source_row_no, machine_code, machine_name, area, rank_code, pm_team, work_instruction_code, is_active) VALUES ($legacyOrder, $sourceRowNo, $machineCodeSql, $machineNameSql, $area, $rankCode, $pmTeam, $workInstruction, 1);")
    $sqlLines.Add('SET @machine_id = LAST_INSERT_ID();')
    $machineCount++

    $frequencyValue = ''
    if ($cells.ContainsKey('H')) { $frequencyValue = [string]$cells['H'] }
    $cycles = Normalize-CycleList $frequencyValue
    $monthsByCycle = @{}

    foreach ($column in $monthMap.Keys) {
        $rawMonthValue = ''
        if ($cells.ContainsKey($column)) { $rawMonthValue = [string]$cells[$column] }
        $cycleValue = Normalize-CycleCell $rawMonthValue
        if ($null -eq $cycleValue) {
            continue
        }

        if (-not $monthsByCycle.ContainsKey($cycleValue)) {
            $monthsByCycle[$cycleValue] = New-Object System.Collections.Generic.List[int]
        }
        $monthsByCycle[$cycleValue].Add([int]$monthMap[$column])

        if ($cycleValue -notin $cycles) {
            $cycles += $cycleValue
        }
    }

    foreach ($cycle in $cycles) {
        $interval = $cycleIntervals[$cycle]
        $cycleSql = Escape-Sql $cycle
        $sqlLines.Add("INSERT INTO pm_programs (machine_id, cycle_code, interval_months, program_label, is_active) VALUES (@machine_id, $cycleSql, $interval, $cycleSql, 1);")
        $sqlLines.Add('SET @program_id = LAST_INSERT_ID();')
        $programCount++

        if ($monthsByCycle.ContainsKey($cycle)) {
            foreach ($month in $monthsByCycle[$cycle]) {
                $dueDate = '{0:D4}-{1:D2}-15' -f $PlanYear, $month
                $sqlLines.Add("INSERT INTO pm_program_months (program_id, plan_month, due_day) VALUES (@program_id, $month, 15);")
                $sqlLines.Add("INSERT INTO pm_schedules (program_id, plan_year, plan_month, due_date, schedule_status, source_type) VALUES (@program_id, $PlanYear, $month, '$dueDate', 'PLANNED', 'EXCEL_IMPORT');")
                $programMonthCount++
                $scheduleCount++
            }
        }
    }
}

$sqlLines.Add('COMMIT;')

$tempSql = [System.IO.Path]::GetTempFileName() + '.sql'
[System.IO.File]::WriteAllLines($tempSql, $sqlLines)

try {
    Get-Content $tempSql | & 'C:\xampp\mysql\bin\mysql.exe' -h 127.0.0.1 -u root db_pmmachine
} finally {
    Remove-Item -LiteralPath $tempSql -Force -ErrorAction SilentlyContinue
}

Write-Output "IMPORTED_FILE=$WorkbookPath"
Write-Output "PLAN_YEAR=$PlanYear"
Write-Output "MACHINES=$machineCount"
Write-Output "PROGRAMS=$programCount"
Write-Output "PROGRAM_MONTHS=$programMonthCount"
Write-Output "SCHEDULES=$scheduleCount"
