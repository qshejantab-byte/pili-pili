<#
  Stops and removes the PILI POS print agent task. Keeps config.json and data\ (delete them by hand if wanted).
  Run from an Administrator PowerShell:  powershell -ExecutionPolicy Bypass -File install\uninstall-agent.ps1
#>
param([string]$TaskName = 'PILI-PrintAgent')
$ErrorActionPreference = 'Stop'

if (Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue) {
    Stop-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
    Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false
}
# Stop the runner and the agent (only processes running this agent).
Get-CimInstance Win32_Process | Where-Object { $_.CommandLine -like '*pili-agent*run*' -or $_.CommandLine -like '*run-agent.cmd*' } |
    ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
Write-Host "Removed '$TaskName'. Unsent results stay in data\agent.sqlite and are sent when the agent is installed again."
