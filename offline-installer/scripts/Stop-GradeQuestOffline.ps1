param(
    [string]$InstallDir = (Resolve-Path "$PSScriptRoot\..").Path
)

$RunDir = Join-Path $InstallDir "run"
$Nginx = Join-Path $InstallDir "runtime\nginx\nginx.exe"
$NginxDir = ($InstallDir -replace "\\", "/") + "/runtime/nginx"
$MysqlAdmin = Join-Path $InstallDir "runtime\mariadb\bin\mysqladmin.exe"
$PidFiles = @("nginx.pid", "php-cgi.pid", "mariadb.pid")

if ((Test-Path $Nginx) -and (Test-Path (Join-Path $RunDir "nginx.pid"))) {
    $prevPref = $ErrorActionPreference
    $ErrorActionPreference = "Continue"
    & $Nginx -p $NginxDir -c "conf\nginx.conf" -s stop 2>$null | Out-Null
    $ErrorActionPreference = $prevPref
    Start-Sleep -Milliseconds 500
}

if (Test-Path $MysqlAdmin) {
    & $MysqlAdmin -h 127.0.0.1 -P 3307 -u gradequest -pgradequest_offline shutdown 2>$null
    Start-Sleep -Seconds 2
}

foreach ($PidFile in $PidFiles) {
    $Path = Join-Path $RunDir $PidFile
    if (Test-Path $Path) {
        $PidLines = Get-Content $Path -ErrorAction SilentlyContinue
        foreach ($PidValue in $PidLines) {
            if ($PidValue -and ($PidValue.ToString().Trim() -match '^\d+$')) {
                Stop-Process -Id ([int]$PidValue.ToString().Trim()) -Force -ErrorAction SilentlyContinue
            }
        }
        Remove-Item $Path -Force -ErrorAction SilentlyContinue
    }
}

Get-CimInstance Win32_Process -ErrorAction SilentlyContinue |
    Where-Object {
        $_.ExecutablePath -and
        $_.ExecutablePath.StartsWith($InstallDir, [System.StringComparison]::OrdinalIgnoreCase) -and
        ($_.Name -in @("nginx.exe", "php-cgi.exe", "mysqld.exe"))
    } |
    ForEach-Object {
        Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue
    }

Write-Host "GradeQuest Offline CBT Server stopped."
