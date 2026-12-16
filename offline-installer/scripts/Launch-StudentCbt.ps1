# GradeQuest Student CBT - Auto-Connect Launcher
# Automatically discovers and launches GradeQuest Student CBT on WiFi / Hotspot / LAN / Host PC

$ErrorActionPreference = "SilentlyContinue"

$port = 8088
$configDir = Join-Path $env:LOCALAPPDATA "GradeQuest"
$configFile = Join-Path $configDir "cbt_server.txt"

if (-not (Test-Path $configDir)) {
    New-Item -ItemType Directory -Path $configDir -Force | Out-Null
}

function Probe-Url($url) {
    if ([string]::IsNullOrWhiteSpace($url)) { return $false }
    try {
        $res = Invoke-RestMethod -Uri "$url/api/offline-cbt/ping" -Method Get -TimeoutSec 2 -ErrorAction Stop
        if ($res.status -eq "connected" -or $res.server) {
            return $true
        }
    } catch {}
    return $false
}

function Resolve-CbtServerBaseUrl($rawInput) {
    if ([string]::IsNullOrWhiteSpace($rawInput)) { return $null }
    $clean = $rawInput.Trim().TrimEnd('/')
    $clean = $clean -replace "/cbt/student.*$", "" -replace "/cbt/offline-runner.*$", "" -replace "/cbt.*$", ""

    $candidates = @()

    if ($clean -match "^https?://") {
        $candidates += $clean
    } else {
        if ($clean -match ":\d+$") {
            $candidates += "http://$clean"
            $candidates += "https://$clean"
        } else {
            # Try offline LAN port 8088 first
            $candidates += "http://${clean}:${port}"
            # Try secure cloud domain (HTTPS)
            $candidates += "https://${clean}"
            # Try HTTP
            $candidates += "http://${clean}"
        }
    }

    foreach ($base in $candidates) {
        if (Probe-Url $base) {
            return $base
        }
    }

    return $null
}

function Open-Browser($targetUrl) {
    Write-Host ""
    Write-Host "[OK] Connected to GradeQuest CBT Server!" -ForegroundColor Green
    Write-Host "Opening GradeQuest Student CBT ($targetUrl)..." -ForegroundColor Cyan
    Write-Host ""

    # Try Google Chrome in app mode first
    $chromePaths = @(
        "$env:ProgramFiles\Google\Chrome\Application\chrome.exe",
        "${env:ProgramFiles(x86)}\Google\Chrome\Application\chrome.exe",
        "$env:LOCALAPPDATA\Google\Chrome\Application\chrome.exe"
    )
    foreach ($cp in $chromePaths) {
        if (Test-Path $cp) {
            Start-Process $cp -ArgumentList "--app=$targetUrl"
            return
        }
    }

    # Try Microsoft Edge in app mode
    $edgePaths = @(
        "${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe",
        "$env:ProgramFiles\Microsoft\Edge\Application\msedge.exe"
    )
    foreach ($ep in $edgePaths) {
        if (Test-Path $ep) {
            Start-Process $ep -ArgumentList "--app=$targetUrl"
            return
        }
    }

    # Fallback to system default browser
    Start-Process $targetUrl
}

Write-Host "==========================================================" -ForegroundColor Cyan
Write-Host "                  GradeQuest Student CBT                  " -ForegroundColor Cyan
Write-Host "==========================================================" -ForegroundColor Cyan
Write-Host "Searching for CBT Server on local network (WiFi / Hotspot)..." -ForegroundColor Yellow

$resolvedBaseUrl = $null

# 1. Check if the local host has the Offline Server installed
$offlineStartScript = Join-Path $env:SystemDrive "GradeQuestOfflineCBT\scripts\Start-GradeQuestOffline.ps1"
if (-not (Probe-Url "http://127.0.0.1:${port}") -and (Test-Path $offlineStartScript)) {
    Write-Host "Host server detected on this PC. Starting offline server services..." -ForegroundColor Yellow
    & powershell.exe -ExecutionPolicy Bypass -File $offlineStartScript
    Start-Sleep -Seconds 3
}

if (Probe-Url "http://127.0.0.1:${port}") {
    $resolvedBaseUrl = "http://localhost:${port}"
}

# 2. Check previously saved / cached server address
if (-not $resolvedBaseUrl -and (Test-Path $configFile)) {
    $cached = (Get-Content $configFile -ErrorAction SilentlyContinue | Select-Object -First 1)
    if ($cached) {
        $candidate = Resolve-CbtServerBaseUrl $cached
        if ($candidate) {
            Write-Host "Connected to previous CBT Server: $candidate" -ForegroundColor Green
            $resolvedBaseUrl = $candidate
        }
    }
}

# 3. Check Default Gateway (TP-Link Router / Hotspot Host IP)
if (-not $resolvedBaseUrl) {
    try {
        $gateways = Get-NetRoute -DestinationPrefix '0.0.0.0/0' | Select-Object -ExpandProperty NextHop -Unique
        foreach ($gw in $gateways) {
            if ($gw) {
                $candidate = Resolve-CbtServerBaseUrl $gw
                if ($candidate) {
                    $resolvedBaseUrl = $candidate
                    break
                }
            }
        }
    } catch {}
}

# 4. Probe local subnet (common router and hotspot IP pools)
if (-not $resolvedBaseUrl) {
    try {
        $myIps = Get-NetIPAddress -AddressFamily IPv4 | Where-Object { $_.IPAddress -notlike "127.*" -and $_.IPAddress -notlike "169.254.*" }
        foreach ($myIpObj in $myIps) {
            $myIp = $myIpObj.IPAddress
            $parts = $myIp.Split('.')
            if ($parts.Length -eq 4) {
                $subnet = "$($parts[0]).$($parts[1]).$($parts[2])"
                $commonHosts = @(1, 2, 100, 10, 15, 20, 50, 101, 102, 105)
                foreach ($h in $commonHosts) {
                    $probeIp = "$subnet.$h"
                    if ($probeIp -ne $myIp) {
                        $candidate = Resolve-CbtServerBaseUrl $probeIp
                        if ($candidate) {
                            $resolvedBaseUrl = $candidate
                            break
                        }
                    }
                }
                if ($resolvedBaseUrl) { break }
            }
        }
    } catch {}
}

# 5. If server was found, save and launch
if ($resolvedBaseUrl) {
    Set-Content -Path $configFile -Value $resolvedBaseUrl -Force
    $fullUrl = "$resolvedBaseUrl/cbt/student"
    Open-Browser $fullUrl
    Start-Sleep -Seconds 3
    exit 0
}

# 6. Server not auto-detected: Ask student or teacher to enter IP or cloud address
Write-Host ""
Write-Host "[!] Could not automatically detect CBT Server on this WiFi." -ForegroundColor Yellow
Write-Host "Please look at the Teacher's screen for the CBT Server address." -ForegroundColor Cyan
Write-Host "Examples:" -ForegroundColor Gray
Write-Host "  - Local Hotspot: 192.168.43.15 or 192.168.1.100" -ForegroundColor Gray
Write-Host "  - Online Server: https://gradequestschool.com.ng" -ForegroundColor Gray
Write-Host ""

$entered = Read-Host "Enter CBT Server address"

if ($entered) {
    $candidate = Resolve-CbtServerBaseUrl $entered
    if ($candidate) {
        Set-Content -Path $configFile -Value $candidate -Force
        $fullUrl = "$candidate/cbt/student"
        Open-Browser $fullUrl
        Start-Sleep -Seconds 3
        exit 0
    } else {
        Write-Host ""
        Write-Host "[ERROR] Could not connect to $entered." -ForegroundColor Red
        Write-Host "Please ensure this computer is connected to the exact same WiFi / Hotspot as the teacher's server." -ForegroundColor Yellow
        Write-Host ""
        Read-Host "Press Enter to exit..."
        exit 1
    }
}
