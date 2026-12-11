@echo off
rem PILI Print Station status (Start menu shortcut). Shows the task, the local queue and the last lines of the log.
setlocal
rem The key and the local database are readable by Administrators only.
net session >nul 2>&1 || (powershell -NoProfile -Command "Start-Process -FilePath '%~f0' -Verb RunAs" & exit /b)
set "ROOT=%~dp0"
title PILI Print Station status
echo PILI Print Station
echo ==================
schtasks /Query /TN PILI-PrintAgent /FO LIST 2>nul | findstr /B /C:"Status"
echo.
"%ROOT%php\php.exe" "%ROOT%agent\bin\pili-agent" status --config="%ROOT%agent\config.json" 2>&1
echo.
echo Last lines of today's log:
powershell -NoProfile -Command "$f = Join-Path '%ROOT%agent\data\logs' ('agent-{0:yyyy-MM-dd}.log' -f (Get-Date)); if (Test-Path $f) { Get-Content $f -Tail 15 } else { 'No log yet today.' }"
echo.
echo Printers this PC can see:
"%ROOT%php\php.exe" "%ROOT%agent\bin\pili-agent" devices 2>&1
echo.
pause
