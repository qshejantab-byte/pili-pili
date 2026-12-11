<#
  Builds PILI-Print-Station-Setup.exe: one file a venue manager downloads and runs on the print station PC.
  It bundles a trimmed PHP 8.5 (no PHP install needed on the PC), the agent and the setup wizard (setup.ps1),
  packed with IExpress (built into Windows: nothing to download).

    powershell -ExecutionPolicy Bypass -File agent\installer\build-installer.ps1 [-ServerUrl https://pos.example.com] [-PhpDir C:\xampp\php]

  -ServerUrl   the address the wizard suggests (default: APP_URL from .env). The manager can change it in the wizard.
  -PhpDir      a PHP 8.5 x64 for Windows with curl, mbstring, openssl and pdo_sqlite in ext\ (default: C:\xampp\php).

  Output: agent\installer\dist\PILI-Print-Station-Setup.exe, also copied to storage\app\downloads so that
  PILI POS offers it in Printers → Print stations (/downloads/pili-print-station-setup.exe).
  On a production server, copy dist\PILI-Print-Station-Setup.exe to storage/app/downloads/ there.
#>
param(
    [string]$ServerUrl = '',
    [string]$PhpDir = 'C:\xampp\php'
)
$ErrorActionPreference = 'Stop'
$Root = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$AgentSrc = Join-Path $Root 'agent'
$Build = Join-Path $PSScriptRoot 'build'
$Payload = Join-Path $Build 'payload'
$Stage = Join-Path $Build 'stage'
$Dist = Join-Path $PSScriptRoot 'dist'
$Exe = Join-Path $Dist 'PILI-Print-Station-Setup.exe'
# IExpress fails to write its output on some non-system drives: build in TEMP, then move it.
$TmpExe = Join-Path $env:TEMP 'PILI-Print-Station-Setup.exe'

if (-not $ServerUrl) {
    $line = Get-Content (Join-Path $Root '.env') | Where-Object { $_ -match '^APP_URL=' } | Select-Object -First 1
    $ServerUrl = ($line -replace '^APP_URL=', '').Trim('"', "'", ' ')
}
$Version = ((Get-Content (Join-Path $AgentSrc 'src\Version.php') -Raw) -replace "(?s).*VERSION = '([^']+)'.*", '$1')
Write-Host "Building PILI Print Station $Version for $ServerUrl"

Remove-Item $Build -Recurse -Force -ErrorAction SilentlyContinue
New-Item -ItemType Directory -Force $Payload, $Stage, $Dist | Out-Null

# ── 1. PHP: only what the agent needs ──
$phpOut = Join-Path $Payload 'php'
New-Item -ItemType Directory -Force (Join-Path $phpOut 'ext') | Out-Null
foreach ($f in 'php.exe', 'php8ts.dll', 'libcrypto-3-x64.dll', 'libssl-3-x64.dll', 'libssh2.dll', 'nghttp2.dll', 'libsqlite3.dll', 'brotlicommon.dll', 'brotlidec.dll') {
    Copy-Item (Join-Path $PhpDir $f) $phpOut
}
foreach ($f in 'license.txt', 'LICENSE') { if (Test-Path (Join-Path $PhpDir $f)) { Copy-Item (Join-Path $PhpDir $f) (Join-Path $phpOut 'PHP-LICENSE.txt') } }
foreach ($ext in 'curl', 'mbstring', 'openssl', 'pdo_sqlite') { Copy-Item (Join-Path $PhpDir "ext\php_$ext.dll") (Join-Path $phpOut 'ext') }
# Visual C++ runtime, app-local, so the PC needs no redistributable installed.
foreach ($f in 'vcruntime140.dll', 'vcruntime140_1.dll') {
    $src = Join-Path $env:SystemRoot "System32\$f"
    if (Test-Path $src) { Copy-Item $src $phpOut } else { Write-Warning "$f not found: the PC will need the Visual C++ 2015-2022 runtime." }
}

# ── 2. The agent (no key, no local data) ──
$agentOut = Join-Path $Payload 'agent'
New-Item -ItemType Directory -Force $agentOut | Out-Null
foreach ($d in 'bin', 'src', 'install', 'scripts') { Copy-Item (Join-Path $AgentSrc $d) $agentOut -Recurse }
Copy-Item (Join-Path $AgentSrc 'bootstrap.php') $agentOut
Copy-Item (Join-Path $PSScriptRoot 'uninstall.ps1'), (Join-Path $PSScriptRoot 'status.cmd') $Payload

# PowerShell 5.1 reads a file without BOM as ANSI: save every script as UTF-8 with BOM (accents, arrows).
$utf8Bom = New-Object System.Text.UTF8Encoding($true)
Get-ChildItem $Payload -Recurse -Filter *.ps1 | ForEach-Object {
    [IO.File]::WriteAllText($_.FullName, [IO.File]::ReadAllText($_.FullName), $utf8Bom)
}
# cmd.exe misreads batch files with LF line endings (whatever the checkout did): force CRLF.
function ConvertTo-Crlf([string]$path) {
    $text = [IO.File]::ReadAllText($path) -replace "`r`n", "`n" -replace "`n", "`r`n"
    [IO.File]::WriteAllText($path, $text, (New-Object System.Text.UTF8Encoding($false)))
}
Get-ChildItem $Payload -Recurse -Filter *.cmd | ForEach-Object { ConvertTo-Crlf $_.FullName }

# ── 3. Check the bundle on its own: its PHP starts and loads every extension ──
$testIni = Join-Path $phpOut 'php.ini'
Set-Content $testIni -Encoding ASCII -Value @("extension_dir=`"$phpOut\ext`"", 'extension=curl', 'extension=mbstring', 'extension=openssl', 'extension=pdo_sqlite')
$check = & (Join-Path $phpOut 'php.exe') -n -c $testIni -r "foreach (['curl','mbstring','iconv','pdo_sqlite','openssl'] as `$e) if (!extension_loaded(`$e)) echo `$e, ' '; echo PHP_VERSION;" 2>&1
Remove-Item $testIni
if ($LASTEXITCODE -ne 0 -or "$check" -notmatch '^8\.5\.\d+$') { throw "The bundled PHP does not work on its own: $check" }
Write-Host "Bundled PHP $check with curl, mbstring, iconv, pdo_sqlite, openssl."

# ── 4. Stage: payload.zip + wizard ──
Compress-Archive -Path (Join-Path $Payload '*') -DestinationPath (Join-Path $Stage 'payload.zip') -CompressionLevel Optimal
[IO.File]::WriteAllText((Join-Path $Stage 'setup.ps1'), [IO.File]::ReadAllText((Join-Path $PSScriptRoot 'setup.ps1')), $utf8Bom)
Copy-Item (Join-Path $PSScriptRoot 'setup.cmd') $Stage
ConvertTo-Crlf (Join-Path $Stage 'setup.cmd')
@{ server_url = $ServerUrl; version = $Version; built_at = (Get-Date).ToString('s') } | ConvertTo-Json | Set-Content (Join-Path $Stage 'setup.json') -Encoding ASCII

# ── 5. IExpress: a self-extracting exe that runs setup.cmd (hidden window: the wizard is a normal window) ──
$sed = Join-Path $Build 'installer.sed'
@"
[Version]
Class=IEXPRESS
SEDVersion=3
[Options]
PackagePurpose=InstallApp
ShowInstallProgramWindow=1
HideExtractAnimation=1
UseLongFileName=1
InsideCompressed=0
CAB_FixedSize=0
CAB_ResvCodeSigning=0
RebootMode=N
InstallPrompt=%InstallPrompt%
DisplayLicense=%DisplayLicense%
FinishMessage=%FinishMessage%
TargetName=%TargetName%
FriendlyName=%FriendlyName%
AppLaunched=%AppLaunched%
PostInstallCmd=%PostInstallCmd%
AdminQuietInstCmd=%AdminQuietInstCmd%
UserQuietInstCmd=%UserQuietInstCmd%
SourceFiles=SourceFiles
[Strings]
InstallPrompt=
DisplayLicense=
FinishMessage=
TargetName=$TmpExe
FriendlyName=PILI Print Station $Version
AppLaunched=cmd.exe /c .\setup.cmd
PostInstallCmd=<None>
AdminQuietInstCmd=
UserQuietInstCmd=
FILE0="setup.cmd"
FILE1="setup.ps1"
FILE2="setup.json"
FILE3="payload.zip"
[SourceFiles]
SourceFiles0=$Stage\
[SourceFiles0]
%FILE0%=
%FILE1%=
%FILE2%=
%FILE3%=
"@ | Set-Content $sed -Encoding ASCII

Remove-Item $Exe, $TmpExe -Force -ErrorAction SilentlyContinue
# IExpress does not accept a quoted path: use the short (8.3) path when the folder has spaces.
$sedArg = if ($sed -match ' ') { (New-Object -ComObject Scripting.FileSystemObject).GetFile($sed).ShortPath } else { $sed }
# Right after payload.zip is written, antivirus may still hold it and IExpress fails: wait, and try up to 3 times.
for ($attempt = 1; $attempt -le 3 -and -not (Test-Path $TmpExe); $attempt++) {
    Start-Sleep -Seconds (3 * $attempt)
    $p = Start-Process -FilePath (Join-Path $env:SystemRoot 'System32\iexpress.exe') -ArgumentList '/N', '/Q', $sedArg -Wait -PassThru
}
if (-not (Test-Path $TmpExe)) { throw "IExpress did not build the installer (exit $($p.ExitCode))." }
Move-Item $TmpExe $Exe -Force

# ── 6. Offer it from this server ──
$downloads = Join-Path $Root 'storage\app\downloads'
New-Item -ItemType Directory -Force $downloads | Out-Null
Copy-Item $Exe $downloads -Force

$size = '{0:N1} MB' -f ((Get-Item $Exe).Length / 1MB)
$hash = (Get-FileHash $Exe -Algorithm SHA256).Hash
Write-Host "Built $Exe ($size)"
Write-Host "SHA-256 $hash"
Write-Host "Copied to $downloads (served at $ServerUrl/downloads/pili-print-station-setup.exe)"
