param(
    [string]$InstallDir = (Resolve-Path "$PSScriptRoot\..").Path
)

$ErrorActionPreference = "Stop"

$BackendDir = Join-Path $InstallDir "app\backend"
$PhpCgi = Join-Path $InstallDir "runtime\php\php-cgi.exe"
$Mysqld = Join-Path $InstallDir "runtime\mariadb\bin\mysqld.exe"
$AriaChk = Join-Path $InstallDir "runtime\mariadb\bin\aria_chk.exe"
$Nginx = Join-Path $InstallDir "runtime\nginx\nginx.exe"
$DataDir = Join-Path $InstallDir "data\mariadb"
$RunDir = Join-Path $InstallDir "run"
$LogDir = Join-Path $InstallDir "logs"
$NginxConfTemplate = Join-Path $InstallDir "config\nginx.conf.template"
$NginxDir = Join-Path $InstallDir "runtime\nginx"
$NginxConf = Join-Path $NginxDir "conf\nginx.conf"

New-Item -ItemType Directory -Force -Path $RunDir | Out-Null
New-Item -ItemType Directory -Force -Path $LogDir | Out-Null
Get-ChildItem $RunDir -Filter "*.pid" -ErrorAction SilentlyContinue | Remove-Item -Force -ErrorAction SilentlyContinue

function Stop-ListenerOnPort($Port) {
    $lines = netstat -ano | Select-String ":$Port\s+.*LISTENING"
    foreach ($line in $lines) {
        $parts = ($line.ToString() -split "\s+") | Where-Object { $_ }
        $processId = [int]$parts[-1]
        Stop-Process -Id $processId -Force -ErrorAction SilentlyContinue
    }
}

$NormalizedInstallDir = ($InstallDir -replace "\\", "/")
$NormalizedNginxDir = ($NginxDir -replace "\\", "/")

if ((Test-Path $Nginx) -and (Test-Path (Join-Path $RunDir "nginx.pid"))) {
    $prevPref = $ErrorActionPreference
    $ErrorActionPreference = "Continue"
    & $Nginx -p $NormalizedNginxDir -c "conf\nginx.conf" -s stop 2>$null | Out-Null
    $ErrorActionPreference = $prevPref
    Start-Sleep -Milliseconds 300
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

$PhpPorts = 9123..9130
Stop-ListenerOnPort 8088
foreach ($PhpPort in $PhpPorts) {
    Stop-ListenerOnPort $PhpPort
}
Stop-ListenerOnPort 3307

try {
    $fwExists = netsh advfirewall firewall show rule name="GradeQuest Offline CBT 8088" 2>$null
    if ($LASTEXITCODE -ne 0 -or -not ($fwExists -match "GradeQuest Offline CBT 8088")) {
        netsh advfirewall firewall add rule name="GradeQuest Offline CBT 8088" dir=in action=allow protocol=TCP localport=8088 profile=any 2>$null | Out-Null
    }
} catch {}

(Get-Content $NginxConfTemplate) `
    -replace "__INSTALL_DIR__", $NormalizedInstallDir `
    -replace "__NGINX_DIR__", $NormalizedNginxDir |
    Set-Content $NginxConf -Encoding ASCII

Write-Host "Starting MariaDB database service..."
if (Test-Path $AriaChk) {
    Push-Location $DataDir
    Get-ChildItem $DataDir -Recurse -Filter "*.MAI" -ErrorAction SilentlyContinue |
        ForEach-Object { & $AriaChk -r $_.FullName | Out-Null }
    Pop-Location
}
Get-ChildItem $DataDir -Filter "aria_log.*" -ErrorAction SilentlyContinue |
    Remove-Item -Force -ErrorAction SilentlyContinue

$DbProcess = Start-Process -FilePath $Mysqld -ArgumentList @(
    "--datadir=$DataDir",
    "--port=3307",
    "--bind-address=127.0.0.1",
    "--console"
) -WorkingDirectory (Join-Path $InstallDir "runtime\mariadb") -PassThru -WindowStyle Hidden
$DbProcess.Id | Set-Content (Join-Path $RunDir "mariadb.pid")

for ($d = 0; $d -lt 15; $d++) {
    Start-Sleep -Seconds 1
    $listening = netstat -ano | Select-String ":3307\s+.*LISTENING"
    if ($listening) {
        break
    }
}

Write-Host "Starting PHP FastCGI worker pool ($($PhpPorts.Count) workers)..."
$env:PHP_FCGI_MAX_REQUESTS = "0"
$PhpPids = @()
foreach ($PhpPort in $PhpPorts) {
    $PhpProcess = Start-Process -FilePath $PhpCgi -ArgumentList @(
        "-b",
        "127.0.0.1:$PhpPort",
        "-c",
        (Join-Path $InstallDir "runtime\php\php.ini")
    ) -WorkingDirectory $BackendDir -PassThru -WindowStyle Hidden
    $PhpPids += $PhpProcess.Id
}
$PhpPids | Set-Content (Join-Path $RunDir "php-cgi.pid")

for ($p = 0; $p -lt 15; $p++) {
    Start-Sleep -Milliseconds 300
    $listening = netstat -ano | Select-String ":9123\s+.*LISTENING"
    if ($listening) {
        break
    }
}

Write-Host "Starting Nginx web server..."
$NginxProcess = Start-Process -FilePath $Nginx -ArgumentList @(
    "-p",
    $NormalizedNginxDir,
    "-c",
    "conf\nginx.conf"
) -WorkingDirectory $NginxDir -PassThru -WindowStyle Hidden
$NginxProcess.Id | Set-Content (Join-Path $RunDir "nginx.pid")

Write-Host "GradeQuest Offline CBT Server is running."
Write-Host "Open http://localhost:8088/cbt/offline-runner on this computer."
