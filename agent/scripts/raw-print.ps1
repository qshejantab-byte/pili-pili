<#
  PILI POS agent: sends a ready-made ESC/POS ticket to a printer installed in Windows (usually USB),
  as RAW data, so the Windows driver does not change it.

    powershell -NoProfile -ExecutionPolicy Bypass -File raw-print.ps1 -Printer "XP-80" -Path C:\...\ticket.bin [-WaitSeconds 20]

  Exit codes: 0 the printer took the ticket; 2 the printer is not installed or cannot be opened;
  3 the printer reports a problem (offline, paper, error): the ticket was removed from the Windows queue;
  4 the ticket was still waiting in the Windows queue after WaitSeconds: it was removed, so it can be retried.
  The reason is written on the last line of the output.

  Why wait: Windows accepts a ticket even when the printer is unplugged or off, and keeps it in its queue.
  Waiting until the ticket leaves the queue is the only way to know the printer took it.
#>
param(
    [Parameter(Mandatory = $true)][string]$Printer,
    [Parameter(Mandatory = $true)][string]$Path,
    [int]$WaitSeconds = 20
)

$ErrorActionPreference = 'Stop'

Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;

public static class PiliRawPrinter
{
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    public class DOCINFO
    {
        [MarshalAs(UnmanagedType.LPWStr)] public string pDocName;
        [MarshalAs(UnmanagedType.LPWStr)] public string pOutputFile;
        [MarshalAs(UnmanagedType.LPWStr)] public string pDataType;
    }

    [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)]
    static extern bool OpenPrinter(string name, out IntPtr handle, IntPtr defaults);
    [DllImport("winspool.drv", SetLastError = true)]
    static extern bool ClosePrinter(IntPtr handle);
    [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)]
    static extern int StartDocPrinter(IntPtr handle, int level, [In] DOCINFO info);
    [DllImport("winspool.drv", SetLastError = true)]
    static extern bool EndDocPrinter(IntPtr handle);
    [DllImport("winspool.drv", SetLastError = true)]
    static extern bool StartPagePrinter(IntPtr handle);
    [DllImport("winspool.drv", SetLastError = true)]
    static extern bool EndPagePrinter(IntPtr handle);
    [DllImport("winspool.drv", SetLastError = true)]
    static extern bool WritePrinter(IntPtr handle, byte[] bytes, int count, out int written);

    // Returns the Windows job id.
    public static int Send(string printer, byte[] bytes)
    {
        IntPtr h;
        if (!OpenPrinter(printer, out h, IntPtr.Zero))
            throw new Exception("cannot open printer '" + printer + "' (error " + Marshal.GetLastWin32Error() + "): is it installed in Windows with this exact name?");
        try
        {
            int job = StartDocPrinter(h, 1, new DOCINFO { pDocName = "PILI POS ticket", pDataType = "RAW" });
            if (job <= 0) throw new Exception("Windows refused the ticket (error " + Marshal.GetLastWin32Error() + ")");
            try
            {
                StartPagePrinter(h);
                int written;
                if (!WritePrinter(h, bytes, bytes.Length, out written) || written != bytes.Length)
                    throw new Exception("write failed after " + written + " of " + bytes.Length + " bytes (error " + Marshal.GetLastWin32Error() + ")");
                EndPagePrinter(h);
            }
            finally { EndDocPrinter(h); }
            return job;
        }
        finally { ClosePrinter(h); }
    }
}
'@

try {
    $bytes = [System.IO.File]::ReadAllBytes($Path)
    $jobId = [PiliRawPrinter]::Send($Printer, $bytes)
} catch {
    $e = $_.Exception
    while ($e.InnerException) { $e = $e.InnerException } # PowerShell wraps the real reason
    Write-Output $e.Message
    exit 2
}

$deadline = (Get-Date).AddSeconds($WaitSeconds)
while ((Get-Date) -lt $deadline) {
    Start-Sleep -Milliseconds 250
    $job = Get-PrintJob -PrinterName $Printer -ID $jobId -ErrorAction SilentlyContinue
    if ($null -eq $job) { exit 0 } # left the queue: the printer took it

    $status = [string]$job.JobStatus
    if ($status -match 'Error|Offline|PaperOut|UserIntervention|Blocked') {
        Remove-PrintJob -PrinterName $Printer -ID $jobId -ErrorAction SilentlyContinue
        $printerStatus = (Get-Printer -Name $Printer -ErrorAction SilentlyContinue).PrinterStatus
        Write-Output "printer reports a problem ($status; printer: $printerStatus); ticket removed from the Windows queue"
        exit 3
    }
}

$job = Get-PrintJob -PrinterName $Printer -ID $jobId -ErrorAction SilentlyContinue
if ($null -eq $job) { exit 0 }
if ([string]$job.JobStatus -match 'Printing') { exit 0 } # being printed now
Remove-PrintJob -PrinterName $Printer -ID $jobId -ErrorAction SilentlyContinue
Write-Output "the printer did not take the ticket within $WaitSeconds s (off or unplugged?); ticket removed from the Windows queue"
exit 4
