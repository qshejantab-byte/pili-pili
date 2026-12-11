<?php

namespace Tests\Agent;

use PHPUnit\Framework\TestCase;
use PiliAgent\Transport\LocalPorts;
use PiliAgent\Transport\ParallelSender;
use PiliAgent\Transport\SerialPort;

/**
 * USB and Bluetooth printers on the print-service PC. The real print processes (PowerShell for the Windows queue,
 * pili-agent serial-write for COM ports) need hardware; here a small PHP script stands in for them.
 */
class LocalPortsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pili-local-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: []);
        rmdir($this->dir);
    }

    /**
     * A stand-in print process: copies the ticket file to <dir>/<address>.bin, or behaves as told by the address:
     * "fail" (exit 2 with a reason), "partial" (exit 3), "hang" (never ends).
     */
    private function ports(float $timeout = 10.0): LocalPorts
    {
        $script = $this->dir.DIRECTORY_SEPARATOR.'fake-port.php';
        file_put_contents($script, <<<'PHP'
            <?php
            [, $dir, $address, $file] = $argv;
            if ($address === 'hang') { sleep(30); }
            if ($address === 'fail') { echo "cannot open COM9: printer off\n"; exit(2); }
            if ($address === 'partial') { echo "write to COM8 failed after 10 of 99 bytes\n"; exit(3); }
            copy($file, $dir.DIRECTORY_SEPARATOR.$address.'.bin');
            PHP);

        return new LocalPorts(spoolerWait: $timeout, serialTimeout: $timeout,
            command: fn (array $task, string $file) => [PHP_BINARY, $script, $this->dir, $task['address'], $file]);
    }

    public function test_tickets_reach_usb_and_bluetooth_printers_unchanged(): void
    {
        $bytes = "\x1B@ticket\n".str_repeat("\x00\xFF", 5000)."\x1DVB\x03";

        $results = $this->ports()->send([
            'usb' => ['transport' => 'usb_spooler', 'address' => 'XP80', 'bytes' => $bytes],
            'bt' => ['transport' => 'bluetooth_serial', 'address' => 'COM5', 'bytes' => 'bt'],
        ]);

        $this->assertTrue($results['usb']->ok, (string) $results['usb']->error);
        $this->assertTrue($results['bt']->ok);
        $this->assertSame($bytes, file_get_contents($this->dir.DIRECTORY_SEPARATOR.'XP80.bin'));
        $this->assertSame('bt', file_get_contents($this->dir.DIRECTORY_SEPARATOR.'COM5.bin'));
    }

    public function test_a_failure_reports_the_reason_and_a_broken_write_may_be_on_paper(): void
    {
        $results = $this->ports()->send([
            'off' => ['transport' => 'bluetooth_serial', 'address' => 'fail', 'bytes' => 'x'],
            'cut' => ['transport' => 'usb_serial', 'address' => 'partial', 'bytes' => 'x'],
        ]);

        $this->assertFalse($results['off']->ok);
        $this->assertSame('cannot open COM9: printer off', $results['off']->error);
        $this->assertSame(0, $results['off']->bytesWritten);
        $this->assertFalse($results['cut']->ok);
        $this->assertGreaterThan(0, $results['cut']->bytesWritten, 'marks the retry "check for a duplicate"');
    }

    public function test_a_printer_that_never_answers_is_stopped_and_does_not_hold_up_the_others(): void
    {
        $seen = [];
        $start = microtime(true);

        $results = $this->ports(timeout: 2.0)->send([
            'stuck' => ['transport' => 'bluetooth_serial', 'address' => 'hang', 'bytes' => 'x'],
            'fine' => ['transport' => 'bluetooth_serial', 'address' => 'COM6', 'bytes' => 'y'],
        ], function ($key, $result) use (&$seen, $start) {
            $seen[$key] = microtime(true) - $start;
        });

        $this->assertFalse($results['stuck']->ok);
        $this->assertStringContainsString('no answer', (string) $results['stuck']->error);
        $this->assertTrue($results['fine']->ok);
        $this->assertLessThan($seen['stuck'], $seen['fine'], 'the working printer is reported first');
        $this->assertLessThan(6, microtime(true) - $start);
    }

    public function test_network_and_usb_printers_print_in_the_same_cycle(): void
    {
        $network = new FakePrinter;
        $results = (new ParallelSender(connectTimeout: 1, local: $this->ports()))->send([
            1 => ['transport' => 'network', 'ip' => '127.0.0.1', 'port' => $network->port, 'bytes' => 'net'],
            2 => ['transport' => 'usb_spooler', 'address' => 'Till', 'bytes' => 'usb'],
            3 => ['transport' => 'web_bluetooth', 'bytes' => 'phone'],
        ]);

        $this->assertTrue($results[1]->ok);
        $this->assertTrue($results[2]->ok);
        $this->assertFalse($results[3]->ok, 'a phone printer is never printed by the PC');
        $network->received();
        $this->assertSame(['net'], $network->receivedRaw());
        $this->assertSame('usb', file_get_contents($this->dir.DIRECTORY_SEPARATOR.'Till.bin'));
    }

    public function test_the_target_of_a_printer_comes_from_its_connection(): void
    {
        $this->assertSame(
            ['transport' => 'bluetooth_serial', 'ip' => null, 'port' => 9100, 'address' => 'COM5', 'baud_rate' => null],
            ParallelSender::target(['id' => 1, 'transport' => 'bluetooth_serial', 'ip' => null, 'address' => 'COM5']),
        );
        $this->assertSame('network', ParallelSender::target(['ip' => '10.0.0.1', 'port' => 9100])['transport'], 'an older cloud sends no transport');
        $this->assertTrue(SerialPort::valid('com12'));
        $this->assertFalse(SerialPort::valid('COM0'));
        $this->assertFalse(SerialPort::valid('/dev/ttyS0; rm'));
    }

    public function test_serial_write_reports_a_missing_port_clearly(): void
    {
        $file = $this->dir.DIRECTORY_SEPARATOR.'t.bin';
        file_put_contents($file, 'x');
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__, 2).'/agent/bin/pili-agent').' serial-write COM199 '.escapeshellarg($file).' 2>&1', $out, $code);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('cannot open COM199', implode("\n", $out));
    }
}
