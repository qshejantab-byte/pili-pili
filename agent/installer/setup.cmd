@echo off
rem Started by PILI-Print-Station-Setup.exe after it unpacks itself. Extra arguments go to setup.ps1 (-Server, -Code, -Quiet).
echo %DATE% %TIME% setup.cmd started in %~dp0 >> "%TEMP%\pili-print-station-setup.log"
powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File "%~dp0setup.ps1" %*
echo %DATE% %TIME% setup.cmd ended with code %ERRORLEVEL% >> "%TEMP%\pili-print-station-setup.log"
exit /b %ERRORLEVEL%
