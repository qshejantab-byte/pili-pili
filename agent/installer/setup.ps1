<#
  PILI Print Station setup. Run by PILI-Print-Station-Setup.exe (built by build-installer.ps1); not meant to be run by hand.

  What it does, on the venue PC:
    1. asks for the server address and the pairing code (Printers → Print stations → Install on a PC);
    2. copies PHP and the print station program to C:\Program Files\PILI Print Station (keeps config.json and data\ on an update);
    3. trades the pairing code for the station's key (pili-agent pair) and writes config.json;
    4. installs the Windows task PILI-PrintAgent (starts with Windows, restarts itself) and starts it;
    5. adds "PILI Print Station" to Settings → Apps (to uninstall) and a "Print station status" shortcut to the Start menu.

  Update: run the new setup and leave the code empty; the PC stays paired with its station.
  Technicians, silent install:  PILI-Print-Station-Setup.exe /C:"cmd /c .\setup.cmd -Server https://pos.example.com -Code ABCD-EFGH -Quiet"
#>
param(
    [string]$Server = '',
    [string]$Code = '',
    [switch]$Quiet,
    [string]$InstallDir = (Join-Path $env:ProgramFiles 'PILI Print Station'),
    [string]$LogFile = (Join-Path $env:TEMP 'pili-print-station-setup.log')
)
$ErrorActionPreference = 'Stop'
$Here = $PSScriptRoot
function Write-Log([string]$text) {
    $text = $text -replace '…', '...' -replace '→', '>'
    Add-Content -Path $LogFile -Value ("{0:yyyy-MM-dd HH:mm:ss} {1}" -f (Get-Date), $text) -Encoding UTF8
}

# ── 0. Run as Administrator (the task runs as SYSTEM and the program goes to Program Files) ──
$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
$isAdmin = $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
Write-Log "Setup started from $Here as $([Security.Principal.WindowsIdentity]::GetCurrent().Name), administrator: $isAdmin, quiet: $Quiet."
if (-not $isAdmin) {
    # The elevated copy writes to the same log file (its TEMP may differ if another account is used for the prompt).
    $argList = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-WindowStyle', 'Hidden', '-File', "`"$PSCommandPath`"", '-LogFile', "`"$LogFile`"")
    if ($Server) { $argList += @('-Server', "`"$Server`"") }
    if ($Code) { $argList += @('-Code', "`"$Code`"") }
    if ($Quiet) { $argList += '-Quiet' }
    try {
        # -Wait: the self-extractor deletes these files when this process ends.
        $p = Start-Process -FilePath 'powershell.exe' -ArgumentList $argList -Verb RunAs -Wait -PassThru
        Write-Log "The administrator copy of the setup ended with code $($p.ExitCode)."
        exit $p.ExitCode
    } catch {
        Write-Log "Administrator rights were not given: $($_.Exception.Message)"
        if ($Quiet) { exit 1 }
        Add-Type -AssemblyName System.Windows.Forms
        [System.Windows.Forms.MessageBox]::Show('PILI Print Station needs administrator rights to install. Run the setup again and answer Yes.', 'PILI Print Station') | Out-Null
        exit 1
    }
}

$Setup = Get-Content (Join-Path $Here 'setup.json') -Raw | ConvertFrom-Json
if (-not $Server) { $Server = [string]$Setup.server_url }
$AgentDir = Join-Path $InstallDir 'agent'
$PhpExe = Join-Path $InstallDir 'php\php.exe'
$Config = Join-Path $AgentDir 'config.json'
$Paired = Test-Path $Config
Write-Log "Setup $($Setup.version) started. Install folder: $InstallDir. Already paired: $Paired."

# ── The work, step by step. $report is called with a short status line for the window. ──
function Install-PrintStation([string]$server, [string]$code, [scriptblock]$report) {
    $server = $server.Trim().TrimEnd('/')
    $code = $code.Trim()
    if (-not $server) { throw 'Type the server address, for example https://pos.example.com.' }
    if (-not $code -and -not (Test-Path $Config)) { throw 'Type the pairing code shown in PILI POS (Printers → Print stations → Install on a PC).' }

    & $report 'Stopping the print station (if it runs)…'
    foreach ($name in 'PILI-PrintAgent', 'PILI-VenueService') {
        if (Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue) { Stop-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue }
    }
    Get-CimInstance Win32_Process | Where-Object { ($_.ExecutablePath -and $_.ExecutablePath -like "$InstallDir\*") -or $_.CommandLine -like '*run-agent.cmd*' } |
        ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
    Start-Sleep -Seconds 1

    & $report 'Copying the program…'
    $unpacked = Join-Path $env:TEMP ('pili-setup-' + [guid]::NewGuid().ToString('N'))
    Expand-Archive -Path (Join-Path $Here 'payload.zip') -DestinationPath $unpacked -Force
    New-Item -ItemType Directory -Force $InstallDir | Out-Null
    # Keep this PC's key (config.json) and its local queue (data\) on an update.
    & robocopy $unpacked $InstallDir /E /NFL /NDL /NJH /NJS /NP /XD (Join-Path $unpacked 'agent\data') /XF config.json | Out-Null
    if ($LASTEXITCODE -ge 8) { throw "Copying the program failed (robocopy $LASTEXITCODE)." }
    Remove-Item $unpacked -Recurse -Force -ErrorAction SilentlyContinue

    # php.ini with this folder's path (a relative extension_dir would depend on the current folder).
    $ini = @(
        "; Written by PILI Print Station setup.",
        "extension_dir=`"$InstallDir\php\ext`"",
        'extension=curl', 'extension=mbstring', 'extension=openssl', 'extension=pdo_sqlite',
        'memory_limit=256M', 'date.timezone=Africa/Kigali', 'display_errors=Off', 'log_errors=On'
    )
    Set-Content -Path (Join-Path $InstallDir 'php\php.ini') -Value $ini -Encoding ASCII
    $check = & $PhpExe -r "foreach (['curl','mbstring','iconv','pdo_sqlite'] as `$e) if (!extension_loaded(`$e)) echo `$e, ' ';" 2>&1
    if ($LASTEXITCODE -ne 0 -or "$check".Trim()) { throw "PHP did not start correctly: $check" }

    if ($code) {
        & $report 'Connecting to PILI POS with the pairing code…'
        $out = & $PhpExe (Join-Path $AgentDir 'bin\pili-agent') pair $server $code "--config=$Config" 2>&1
        Write-Log "pair: $out"
        if ($LASTEXITCODE -ne 0) { throw ("$out".Trim()) }
        $script:StationName = ("$out" -replace '^.*print station "(.*)"\..*$', '$1').Trim()
    } else {
        $script:StationName = $null
    }

    & $report 'Installing the Windows task…'
    $script:TaskStartedAt = Get-Date
    $out = & powershell.exe -NoProfile -ExecutionPolicy Bypass -File (Join-Path $AgentDir 'install\install-agent.ps1') -Php $PhpExe 2>&1
    Write-Log "install-agent: $out"
    if ($LASTEXITCODE -ne 0) { throw ("Installing the task failed: " + ("$out".Trim())) }

    # Settings → Apps entry, and a Start menu shortcut to check the station.
    Copy-Item (Join-Path $Here 'setup.json') (Join-Path $InstallDir 'version.json') -Force
    $key = 'HKLM:\Software\Microsoft\Windows\CurrentVersion\Uninstall\PILIPrintStation'
    New-Item -Path $key -Force | Out-Null
    $uninstall = "powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$InstallDir\uninstall.ps1`""
    foreach ($pair in @(
            @('DisplayName', 'PILI Print Station'), @('DisplayVersion', [string]$Setup.version), @('Publisher', 'PILI POS'),
            @('InstallLocation', $InstallDir), @('UninstallString', $uninstall), @('DisplayIcon', "$PhpExe,0"))) {
        New-ItemProperty -Path $key -Name $pair[0] -Value $pair[1] -PropertyType String -Force | Out-Null
    }
    foreach ($flag in 'NoModify', 'NoRepair') { New-ItemProperty -Path $key -Name $flag -Value 1 -PropertyType DWord -Force | Out-Null }
    $shell = New-Object -ComObject WScript.Shell
    $lnk = $shell.CreateShortcut((Join-Path $env:ProgramData 'Microsoft\Windows\Start Menu\Programs\PILI Print Station status.lnk'))
    $lnk.TargetPath = Join-Path $InstallDir 'status.cmd'
    $lnk.WorkingDirectory = $InstallDir
    $lnk.Save()

    & $report 'Checking the connection…'
    # Connected only with proof: the agent logged its start after the install, kept running for 15 s (the supervisor
    # did not have to restart it) and logged no refusal or network failure.
    $logs = Join-Path $AgentDir 'data\logs'
    $log = Join-Path $logs ("agent-{0:yyyy-MM-dd}.log" -f (Get-Date))
    $since = $script:TaskStartedAt
    $deadline = (Get-Date).AddSeconds(30)
    $state = 'unknown'
    while ((Get-Date) -lt $deadline) {
        Start-Sleep -Seconds 3
        $supervisor = Join-Path $logs 'supervisor.log'
        if ((Test-Path $supervisor) -and (Get-Item $supervisor).LastWriteTime -gt $since) { $state = 'crashing'; break }
        $recent = if (Test-Path $log) { @(Get-Content $log -Tail 50 | Where-Object { $_ -match '^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)' -and [datetime]$Matches[1] -ge $since.AddSeconds(-1) }) } else { @() }
        if ($recent -match 'Unauthenticated') { $state = 'refused'; break }
        if ($recent -match 'Heartbeat failed|Lease failed') { $state = 'unreachable'; continue }
        if ($recent -match 'agent .* started' -and (Get-Date) -gt $since.AddSeconds(15)) { $state = 'ok'; break }
    }
    if ($state -eq 'crashing') {
        $errors = Join-Path $logs 'errors.log'
        $script:LastError = if (Test-Path $errors) { (Get-Content $errors -Tail 3) -join ' ' } else { '' }
        Write-Log "The agent stops at start-up: $($script:LastError)"
    }
    Write-Log "Final state: $state"
    return $state
}

function Get-ResultText([string]$state) {
    switch ($state) {
        'ok' { $(if ($script:StationName) { "Connected. This PC is now the print station `"$($script:StationName)`"." } else { 'Updated and connected. This PC is still the same print station.' }) + "`r`n`r`nIn PILI POS, Printers → Print stations shows it Online. Next: add its printers in Printers → Add printer." }
        'refused' { "The print station started, but PILI POS refused its key. In PILI POS, open Printers → Print stations → Install on a PC to get a new code, and run this setup again." }
        'unreachable' { "The print station is installed and running, but cannot reach PILI POS right now. Check the internet connection and the server address. It keeps trying by itself." }
        'crashing' { "The print station is installed but stops as soon as it starts: $($script:LastError)`r`n`r`nOpen the Start menu → PILI Print Station status and send the result to your technician." }
        default { "The print station is installed and running, but setup could not confirm the connection yet. In PILI POS, check that Printers → Print stations shows it Online within a minute." }
    }
}

# ── Silent install ──
if ($Quiet) {
    try {
        $state = Install-PrintStation $Server $Code { param($s) Write-Log $s }
        Write-Log (Get-ResultText $state)
        exit $(if ($state -eq 'ok') { 0 } else { 2 })
    } catch {
        Write-Log "FAILED: $($_.Exception.Message)"
        exit 1
    }
}

# ── The window ──
Add-Type -AssemblyName System.Windows.Forms, System.Drawing
[System.Windows.Forms.Application]::EnableVisualStyles()
$font = New-Object System.Drawing.Font('Segoe UI', 10)

$form = New-Object System.Windows.Forms.Form
$form.Text = 'PILI Print Station setup'
$form.Size = New-Object System.Drawing.Size(560, 470)
$form.StartPosition = 'CenterScreen'
$form.FormBorderStyle = 'FixedDialog'
$form.MaximizeBox = $false
$form.Font = $font
$form.TopMost = $true

function New-Label([string]$text, [int]$y, [int]$h = 24, [bool]$bold = $false) {
    $l = New-Object System.Windows.Forms.Label
    $l.Text = $text; $l.Location = New-Object System.Drawing.Point(24, $y); $l.Size = New-Object System.Drawing.Size(500, $h)
    if ($bold) { $l.Font = New-Object System.Drawing.Font('Segoe UI', 10, [System.Drawing.FontStyle]::Bold) }
    $form.Controls.Add($l); return $l
}

$title = New-Label 'This PC will print the kitchen, bar and cashier tickets of PILI POS.' 18 44 $true
$intro = if ($Paired) {
    'This PC is already a print station. To update the program, leave the code empty and press Install. To pair it with another station, type that station''s code.'
} else {
    'In PILI POS, open Printers → Print stations, add this PC (or press "Install on a PC") and type what it shows here.'
}
New-Label $intro 64 60 | Out-Null

New-Label 'Server address' 132 22 $true | Out-Null
$serverBox = New-Object System.Windows.Forms.TextBox
$serverBox.Location = New-Object System.Drawing.Point(24, 156); $serverBox.Size = New-Object System.Drawing.Size(496, 28); $serverBox.Text = $Server
$form.Controls.Add($serverBox)

New-Label 'Pairing code' 196 22 $true | Out-Null
$codeBox = New-Object System.Windows.Forms.TextBox
$codeBox.Location = New-Object System.Drawing.Point(24, 220); $codeBox.Size = New-Object System.Drawing.Size(220, 36)
$codeBox.Font = New-Object System.Drawing.Font('Consolas', 16, [System.Drawing.FontStyle]::Bold)
$codeBox.CharacterCasing = 'Upper'; $codeBox.MaxLength = 12; $codeBox.Text = $Code
$form.Controls.Add($codeBox)
New-Label 'Example: K7PM-4QXR. It works once, for 30 minutes.' 262 22 | Out-Null

$status = New-Label '' 296 70
$status.ForeColor = [System.Drawing.Color]::FromArgb(60, 60, 60)

$install = New-Object System.Windows.Forms.Button
$install.Text = 'Install'; $install.Location = New-Object System.Drawing.Point(320, 380); $install.Size = New-Object System.Drawing.Size(96, 34)
$cancel = New-Object System.Windows.Forms.Button
$cancel.Text = 'Cancel'; $cancel.Location = New-Object System.Drawing.Point(424, 380); $cancel.Size = New-Object System.Drawing.Size(96, 34)
$form.Controls.Add($install); $form.Controls.Add($cancel)
$form.AcceptButton = $install; $form.CancelButton = $cancel
$cancel.Add_Click({ $form.Close() })

$script:done = $false
$install.Add_Click({
    if ($script:done) { $form.Close(); return }
    $install.Enabled = $false; $cancel.Enabled = $false; $serverBox.Enabled = $false; $codeBox.Enabled = $false
    $status.ForeColor = [System.Drawing.Color]::FromArgb(60, 60, 60)
    try {
        $state = Install-PrintStation $serverBox.Text $codeBox.Text { param($s) $status.Text = $s; Write-Log $s; [System.Windows.Forms.Application]::DoEvents() }
        $status.Text = Get-ResultText $state
        $status.ForeColor = if ($state -eq 'ok') { [System.Drawing.Color]::FromArgb(4, 120, 87) } else { [System.Drawing.Color]::FromArgb(146, 64, 14) }
        $script:done = $true
        $install.Text = 'Close'; $install.Enabled = $true
    } catch {
        Write-Log "FAILED: $($_.Exception.Message)"
        $status.Text = $_.Exception.Message
        $status.ForeColor = [System.Drawing.Color]::FromArgb(185, 28, 28)
        $install.Enabled = $true; $cancel.Enabled = $true; $serverBox.Enabled = $true; $codeBox.Enabled = $true
        $codeBox.Focus()
    }
})

if ($Paired) { $codeBox.Select() } elseif ($Server) { $codeBox.Select() } else { $serverBox.Select() }
[void]$form.ShowDialog()
