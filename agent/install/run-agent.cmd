@echo off
rem Supervisor for the PILI POS agent, started by the Windows tasks "PILI-PrintAgent" (run) and
rem "PILI-VenueService" (lan). If the agent ever exits (crash, update, lost database file), it is restarted after 5 seconds.
setlocal
set "AGENT_DIR=%~dp0.."
set "COMMAND=%~1"
if "%COMMAND%"=="" set "COMMAND=run"
if "%PILI_PHP%"=="" set "PILI_PHP=C:\php\8.5\php.exe"
if not exist "%AGENT_DIR%\data\logs" mkdir "%AGENT_DIR%\data\logs"

:loop
"%PILI_PHP%" "%AGENT_DIR%\bin\pili-agent" %COMMAND% --config="%AGENT_DIR%\config.json"
echo %DATE% %TIME% agent %COMMAND% exited with code %ERRORLEVEL%, restarting in 5 s >> "%AGENT_DIR%\data\logs\supervisor.log"
timeout /t 5 /nobreak >nul
goto loop
