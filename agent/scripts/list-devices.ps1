<#
  PILI POS agent: lists what printers this PC can reach, so they can be picked in the app instead of typed in.

    powershell -NoProfile -ExecutionPolicy Bypass -File list-devices.ps1

  Prints one line of JSON:
    printers: printers installed in Windows (name, driver, port, status), virtual ones (PDF, OneNote, XPS, Fax) left out;
    ports:    COM ports: USB-serial printers, and Bluetooth printers paired with this PC (their outgoing port,
              with the name of the paired device). Incoming Bluetooth ports cannot print and are left out.
  Read-only: nothing is changed or printed.
#>
$ErrorActionPreference = 'SilentlyContinue'
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8 # device names may hold any character

$virtual = '^(PORTPROMPT:|nul:|FILE:|XPSPort:|SHRFAX:|PDF|OneNote|Microsoft Print|Microsoft XPS|Fax)'
$printers = @(Get-Printer | Where-Object { $_.PortName -notmatch $virtual -and $_.Name -notmatch $virtual -and $_.DriverName -notmatch 'Microsoft (Print To PDF|XPS|Shared Fax)|OneNote' } | ForEach-Object {
    $port = [string]$_.PortName
    $via = if ($port -match '^USB') { 'usb' } elseif ($port -match '^COM\d+') { 'com' } elseif ($port -match '^(IP_|TCPIP|WSD|\d+\.\d+\.\d+\.\d+)') { 'network' } elseif ($port -match '^BTH|Bluetooth') { 'bluetooth' } else { 'other' }
    [pscustomobject]@{ name = $_.Name; driver = $_.DriverName; port = $port; via = $via; status = [string]$_.PrinterStatus }
})

# Names of paired Bluetooth devices, by address.
$btNames = @{}
Get-PnpDevice -Class Bluetooth | Where-Object { $_.InstanceId -match 'DEV_([0-9A-F]{12})' } | ForEach-Object {
    $null = $_.InstanceId -match 'DEV_([0-9A-F]{12})'
    $btNames[$Matches[1]] = $_.FriendlyName
}

$ports = @(Get-CimInstance Win32_PnPEntity -Filter "PNPClass='Ports'" | Where-Object { $_.Name -match '\((COM\d+)\)' } | ForEach-Object {
    $null = $_.Name -match '\((COM\d+)\)'
    $com = $Matches[1]
    $id = [string]$_.PNPDeviceID
    if ($id -like 'BTHENUM*') {
        if ($id -match '&([0-9A-F]{12})_' -and $Matches[1] -ne '000000000000') {
            $mac = $Matches[1]
            $device = $btNames[$mac]
            [pscustomobject]@{ port = $com; via = 'bluetooth'; name = $(if ($device) { $device } else { 'Bluetooth device ' + $mac }); address = $mac }
        } # else: an incoming port, nothing can be printed through it
    } elseif ($id -notmatch '^ACPI|AMT|^PCI') {
        # USB-serial adapters and printers with a virtual COM port (built-in PC serial ports are left out).
        [pscustomobject]@{ port = $com; via = 'usb'; name = ($_.Name -replace '\s*\(COM\d+\)', ''); address = $null }
    }
})

[pscustomobject]@{ printers = $printers; ports = $ports } | ConvertTo-Json -Depth 3 -Compress
