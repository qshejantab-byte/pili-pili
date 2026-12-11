<#
  Installs the PILI POS print agent as a background task that starts with Windows (before anyone logs in)
  and restarts itself if it stops. Run from an Administrator PowerShell, in the agent folder:

    powershell -ExecutionPolicy Bypass -File install\install-agent.ps1 [-Php C:\php\8.5\php.exe] [-Lan]

  Before running: put config.json (shown once in Printers > Print services) in the agent folder.
  It creates the task "PILI-PrintAgent" (printing + offline sync) and restricts access to config.json and data\.
  With -Lan it also creates "PILI-VenueService": the offline service devices use when the internet is down
  (config.json needs a "lan" section with listen, tls_cert and tls_key; see docs/OFFLINE_OPERATION.md), and allows
  its port through Windows Firewall on Private networks only.
#>
param(
    [string]$Php = 'C:\php\8.5\php.exe',
    [string]$TaskName = 'PILI-PrintAgent',
    [switch]$Lan,
    [string]$LanTaskName = 'PILI-VenueService'
)
$ErrorActionPreference = 'Stop'

$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Run this script from an Administrator PowerShell.'
}

$AgentDir = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$Config = Join-Path $AgentDir 'config.json'
$DataDir = Join-Path $AgentDir 'data'
$Runner = Join-Path $PSScriptRoot 'run-agent.cmd'

# 1. Checks
if (-not (Test-Path $Php)) { throw "PHP not found at $Php. Install PHP 8.5 or pass -Php." }
$version = & $Php -r 'echo PHP_VERSION;'
if ([version]($version -replace '[^0-9.].*$', '') -lt [version]'8.5.0') { throw "PHP 8.5 or newer is required (found $version)." }
foreach ($ext in 'curl', 'mbstring', 'iconv', 'pdo_sqlite') {
    $loaded = & $Php -r "echo extension_loaded('$ext') ? 'yes' : 'no';"
    if ($loaded -ne 'yes') { throw "PHP extension '$ext' is not enabled in php.ini." }
}
if (-not (Test-Path $Config)) { throw "Missing $Config. Pair this PC with the installer, or create a print station in Printers > Print stations and save its config there." }

# 2. Lock down the local database folder: only SYSTEM and Administrators. The folder gets the rule; everything in it
#    (logs, the SQLite files) is reset to inherit it. (icacls /T with (OI)(CI) on files leaves them with an EMPTY list,
#    which nobody can open: "unable to open database file".)
New-Item -ItemType Directory -Force $DataDir | Out-Null
& icacls $DataDir /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' /Q | Out-Null
Get-ChildItem $DataDir -Recurse -Force | ForEach-Object { & icacls $_.FullName /reset /Q | Out-Null }

# The config can be read (status opens the local database in data\, now with the right permissions).
& $Php (Join-Path $AgentDir 'bin\pili-agent') status --config="$Config" | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'config.json is not valid (run: php bin\pili-agent status).' }
& icacls $DataDir\* /reset /T /Q 2>$null | Out-Null # the files status just created inherit too

# The key: SYSTEM reads it, Administrators change it.
& icacls $Config /inheritance:r /grant:r '*S-1-5-18:R' '*S-1-5-32-544:F' /Q | Out-Null

# 3. Task: at start-up, as SYSTEM, no time limit, restart on failure. The runner restarts PHP if it exits.
$action = New-ScheduledTaskAction -Execute 'cmd.exe' -Argument "/c `"$Runner`" run" -WorkingDirectory $AgentDir
$trigger = New-ScheduledTaskTrigger -AtStartup
$settings = New-ScheduledTaskSettingsSet -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) `
    -MultipleInstances IgnoreNew -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable
$taskPrincipal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
[Environment]::SetEnvironmentVariable('PILI_PHP', $Php, 'Machine')

if (Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue) {
    Stop-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
    Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false
}
Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger $trigger -Settings $settings -Principal $taskPrincipal `
    -Description 'PILI POS print station: prints kitchen, bar and cashier tickets.' | Out-Null
Start-ScheduledTask -TaskName $TaskName

# 4. Optional: the venue network service for offline operation (same supervisor, command "lan").
if ($Lan) {
    $listen = (Get-Content $Config -Raw | ConvertFrom-Json).lan.listen
    if (-not $listen) { throw 'config.json has no lan.listen (for example "0.0.0.0:8443"). See docs/OFFLINE_OPERATION.md.' }
    $port = [int]($listen -replace '^.*:', '')
    $lanAction = New-ScheduledTaskAction -Execute 'cmd.exe' -Argument "/c `"$Runner`" lan" -WorkingDirectory $AgentDir
    if (Get-ScheduledTask -TaskName $LanTaskName -ErrorAction SilentlyContinue) {
        Stop-ScheduledTask -TaskName $LanTaskName -ErrorAction SilentlyContinue
        Unregister-ScheduledTask -TaskName $LanTaskName -Confirm:$false
    }
    Register-ScheduledTask -TaskName $LanTaskName -Action $lanAction -Trigger $trigger -Settings $settings -Principal $taskPrincipal `
        -Description 'PILI POS venue service: lets tablets keep serving when the internet is down.' | Out-Null
    # Venue devices only: the Private network profile, never Public or Domain.
    Get-NetFirewallRule -DisplayName 'PILI POS venue service' -ErrorAction SilentlyContinue | Remove-NetFirewallRule
    New-NetFirewallRule -DisplayName 'PILI POS venue service' -Direction Inbound -Protocol TCP -LocalPort $port -Profile Private -Action Allow | Out-Null
    Start-ScheduledTask -TaskName $LanTaskName
    Write-Host "Installed and started '$LanTaskName' on port $port (Private networks only)."
}

Start-Sleep -Seconds 5
Write-Host "Installed and started '$TaskName'."
Write-Host "Check: Printers > Print stations in PILI POS should show this print station Online within 15 seconds."
Write-Host "Logs: $DataDir\logs"
