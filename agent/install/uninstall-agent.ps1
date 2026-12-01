<#
  Stops and removes the PILI POS agent tasks (print agent and, if installed, the venue service for offline use).
  Keeps config.json and data\ (delete them by hand if wanted).
  Run from an Administrator PowerShell:  powershell -ExecutionPolicy Bypass -File install\uninstall-agent.ps1
#>
param([string]$TaskName = 'PILI-PrintAgent', [string]$LanTaskName = 'PILI-VenueService')
$ErrorActionPreference = 'Stop'

foreach ($name in @($TaskName, $LanTaskName)) {
    if (Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue) {
        Stop-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue
        Unregister-ScheduledTask -TaskName $name -Confirm:$false
    }
}
Get-NetFirewallRule -DisplayName 'PILI POS venue service' -ErrorAction SilentlyContinue | Remove-NetFirewallRule
# Stop the runner and the agent (only processes running this agent).
Get-CimInstance Win32_Process | Where-Object { $_.CommandLine -like '*pili-agent*' -or $_.CommandLine -like '*run-agent.cmd*' } |
    ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
Write-Host "Removed the PILI POS agent tasks. Unsent results and offline operations stay in data\ and are sent when the agent is installed again."
