<#
  Removes PILI Print Station from this PC (Settings → Apps → PILI Print Station → Uninstall).
  Stops and removes the Windows tasks, the firewall rule, the Start menu shortcut and the program folder.
#>
$ErrorActionPreference = 'Stop'
$InstallDir = $PSScriptRoot
Add-Type -AssemblyName System.Windows.Forms

$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Start-Process powershell.exe -Verb RunAs -ArgumentList @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-WindowStyle', 'Hidden', '-File', "`"$PSCommandPath`"")
    exit
}

$answer = [System.Windows.Forms.MessageBox]::Show(
    "Remove PILI Print Station from this PC?`r`n`r`nThis PC stops printing PILI POS tickets. Tickets waiting for this station go to each printer's backup printer.`r`nIn PILI POS, also remove the station in Printers → Print stations if you do not install it on another PC.",
    'PILI Print Station', 'YesNo', 'Warning')
if ($answer -ne 'Yes') { exit }

foreach ($name in 'PILI-PrintAgent', 'PILI-VenueService') {
    if (Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue) {
        Stop-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue
        Unregister-ScheduledTask -TaskName $name -Confirm:$false
    }
}
Get-CimInstance Win32_Process | Where-Object { ($_.ExecutablePath -and $_.ExecutablePath -like "$InstallDir\*") -or $_.CommandLine -like '*run-agent.cmd*' } |
    ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
Get-NetFirewallRule -DisplayName 'PILI POS venue service' -ErrorAction SilentlyContinue | Remove-NetFirewallRule
Remove-Item 'HKLM:\Software\Microsoft\Windows\CurrentVersion\Uninstall\PILIPrintStation' -Recurse -Force -ErrorAction SilentlyContinue
Remove-Item (Join-Path $env:ProgramData 'Microsoft\Windows\Start Menu\Programs\PILI Print Station status.lnk') -Force -ErrorAction SilentlyContinue
[Environment]::SetEnvironmentVariable('PILI_PHP', $null, 'Machine')

# The folder holds this script: delete it from a separate process once this one has ended.
Start-Process cmd.exe -WindowStyle Hidden -ArgumentList "/c timeout /t 3 /nobreak >nul & rmdir /s /q `"$InstallDir`""
[System.Windows.Forms.MessageBox]::Show('PILI Print Station was removed from this PC.', 'PILI Print Station') | Out-Null
