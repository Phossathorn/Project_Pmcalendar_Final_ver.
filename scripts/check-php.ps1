param(
    [string]$PhpPath = "C:\xampp\php\php.exe",
    [string[]]$Targets = @("public", "src")
)

if (-not (Test-Path $PhpPath)) {
    Write-Host "PHP not found at: $PhpPath" -ForegroundColor Red
    exit 2
}

$files = @()
foreach ($target in $Targets) {
    if (Test-Path $target) {
        $files += Get-ChildItem -Path $target -Recurse -Filter *.php -File
    }
}

if ($files.Count -eq 0) {
    Write-Host "No PHP files found." -ForegroundColor Yellow
    exit 0
}

$bomFixed = 0
foreach ($file in $files) {
    $bytes = [System.IO.File]::ReadAllBytes($file.FullName)
    if ($bytes.Length -ge 3 -and $bytes[0] -eq 0xEF -and $bytes[1] -eq 0xBB -and $bytes[2] -eq 0xBF) {
        [System.IO.File]::WriteAllBytes($file.FullName, $bytes[3..($bytes.Length - 1)])
        $bomFixed++
        Write-Host "Removed BOM: $($file.FullName)" -ForegroundColor Yellow
    }
}

$line = "-" * 60
Write-Host $line
Write-Host "Running PHP syntax check..."
Write-Host $line

$hasError = $false
foreach ($file in $files) {
    & $PhpPath -l $file.FullName | Out-Host
    if ($LASTEXITCODE -ne 0) {
        $hasError = $true
    }
}

if ($hasError) {
    Write-Host "`nPHP syntax check failed." -ForegroundColor Red
    exit 1
}

if ($bomFixed -gt 0) {
    Write-Host "`nAuto-fixed UTF-8 BOM in $bomFixed file(s)." -ForegroundColor Yellow
}

Write-Host "`nAll PHP files passed syntax check." -ForegroundColor Green
exit 0
