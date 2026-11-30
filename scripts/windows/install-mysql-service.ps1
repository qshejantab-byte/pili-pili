<#
  Registers the PILI POS MySQL 8.4 instance (C:\mysql\8.4, port 3307) as an
  automatic Windows service named PILI-MySQL84.

  Run once from an Administrator PowerShell:
    powershell -ExecutionPolicy Bypass -File scripts\windows\install-mysql-service.ps1

  Only touches the PILI-MySQL84 service. XAMPP MariaDB (port 3306) and any
  XAMPP services are not read, stopped or changed.
#>
$ErrorActionPreference = 'Stop'

$ServiceName = 'PILI-MySQL84'
$MysqlBin    = 'C:\mysql\8.4\bin'
$Defaults    = 'C:\mysql\8.4\my.ini'
$RootCnf     = Join-Path $env:USERPROFILE '.pili-mysql84-root.cnf'
$Port        = 3307

$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Run this script from an Administrator PowerShell.'
}
foreach ($path in @("$MysqlBin\mysqld.exe", $Defaults)) {
    if (-not (Test-Path $path)) { throw "Missing: $path" }
}

$existing = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
if ($existing) {
    Write-Host "$ServiceName is already installed (status: $($existing.Status))."
    if ($existing.Status -ne 'Running') { Start-Service $ServiceName }
    Get-Service $ServiceName
    return
}

# A manually started mysqld on port 3307 must shut down cleanly first, or the service cannot bind the port.
$listening = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
if ($listening) {
    $owner = Get-Process -Id $listening[0].OwningProcess
    if ($owner.ProcessName -ne 'mysqld' -or $owner.Path -notlike 'C:\mysql\8.4\*') {
        throw "Port $Port is used by '$($owner.Path)', not PILI MySQL 8.4. Nothing was changed."
    }
    if (-not (Test-Path $RootCnf)) { throw "Cannot shut down the running instance cleanly: $RootCnf not found." }
    Write-Host 'Shutting down the manually started MySQL 8.4 instance...'
    & "$MysqlBin\mysqladmin.exe" "--defaults-extra-file=$RootCnf" shutdown
    if ($LASTEXITCODE -ne 0) { throw 'mysqladmin shutdown failed.' }
    $owner.WaitForExit(60000) | Out-Null
}

& "$MysqlBin\mysqld.exe" --install $ServiceName "--defaults-file=$Defaults"
if ($LASTEXITCODE -ne 0) { throw 'mysqld --install failed.' }

Set-Service -Name $ServiceName -StartupType Automatic
# Restart automatically after a crash (3 attempts, 1 minute apart).
sc.exe failure $ServiceName reset= 86400 actions= restart/60000/restart/60000/restart/60000 | Out-Null
Start-Service $ServiceName

Get-Service $ServiceName
Write-Host "Done. MySQL 8.4 now starts with Windows on 127.0.0.1:$Port."
