<?php

namespace PiliAgent\Transport;

use RuntimeException;

/**
 * Writes a ticket to a COM port: a USB printer that shows up as a virtual COM port, or a Bluetooth printer
 * paired with this PC (Windows creates an "outgoing" COM port for it in Bluetooth settings → More Bluetooth options → COM Ports).
 *
 * It runs in its own short-lived process (pili-agent serial-write), started by LocalPorts: opening a Bluetooth
 * COM port blocks while Windows connects, and a printer that is off or out of range would otherwise hold up
 * every other printer. The parent stops the process when it takes too long.
 */
final class SerialPort
{
    /** Exit code when bytes may already be on paper (the write broke part way). */
    public const EXIT_PARTIAL = 3;

    public static function valid(string $port): bool
    {
        return (bool) preg_match('/^COM[1-9][0-9]{0,2}$/i', $port);
    }

    /** @return int bytes written */
    public static function write(string $port, string $bytes, ?int $baud = null): int
    {
        if (! self::valid($port)) {
            throw new RuntimeException("not a COM port: {$port}");
        }
        $port = strtoupper($port);

        if ($baud !== null && PHP_OS_FAMILY === 'Windows') {
            // Speed and a write timeout for a USB virtual COM port. Bluetooth ports ignore the speed.
            exec(sprintf('mode %s: BAUD=%d PARITY=n DATA=8 STOP=1 to=on xon=off odsr=off octs=off dtr=on rts=on 2>&1', $port, $baud), $out, $code);
            if ($code !== 0) {
                throw new RuntimeException("cannot set {$port} to {$baud} baud: ".trim(implode(' ', $out)));
            }
        }

        $handle = @fopen(PHP_OS_FAMILY === 'Windows' ? '\\\\.\\'.$port : $port, 'r+b');
        if ($handle === false) {
            throw new RuntimeException("cannot open {$port}: printer off, out of range, not paired, or the port is used by another program");
        }
        stream_set_write_buffer($handle, 0);

        $written = 0;
        try {
            while ($written < strlen($bytes)) {
                $n = @fwrite($handle, substr($bytes, $written, 4096));
                if ($n === false || $n === 0) {
                    throw new PartialWrite("write to {$port} failed after {$written} of ".strlen($bytes).' bytes', $written);
                }
                $written += $n;
            }
            fflush($handle);
        } finally {
            fclose($handle);
        }

        return $written;
    }
}
