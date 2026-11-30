<?php

namespace Tests\Agent;

use PHPUnit\Framework\TestCase;
use PiliAgent\Transport\ParallelSender;

/** Real TCP against the printer simulator. */
class TransportTest extends TestCase
{
    public function test_bytes_reach_the_printer_unchanged(): void
    {
        $printer = new FakePrinter;
        $bytes = "\x1B@hello\n".str_repeat('x', 100_000)."\x1DVB\x03";

        $result = (new ParallelSender)->send(['a' => ['ip' => '127.0.0.1', 'port' => $printer->port, 'bytes' => $bytes]])['a'];

        $this->assertTrue($result->ok, (string) $result->error);
        $this->assertSame(strlen($bytes), $result->bytesWritten);
        $printer->received();
        $this->assertSame([$bytes], $printer->receivedRaw());
    }

    /** Windows retries a refused connect for about 2 s, so the bound is the connect timeout, not "instant". */
    public function test_a_refused_connection_fails_within_the_connect_timeout(): void
    {
        $start = microtime(true);
        $result = (new ParallelSender(connectTimeout: 1))->send(['a' => ['ip' => '127.0.0.1', 'port' => FakePrinter::closedPort(), 'bytes' => 'x']])['a'];

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('connect', (string) $result->error);
        // 1 s timeout + up to 0.5 s for Windows to close the unconnected socket (done after all results).
        $this->assertLessThan(2.5, microtime(true) - $start);
    }

    public function test_an_unreachable_printer_does_not_delay_the_others(): void
    {
        $good = new FakePrinter;
        $sender = new ParallelSender(connectTimeout: 1.5);
        $start = microtime(true);

        $results = $sender->send([
            'dead' => ['ip' => '10.255.255.1', 'port' => 9100, 'bytes' => 'x'], // non-routable: the connection hangs
            'refused' => ['ip' => '127.0.0.1', 'port' => FakePrinter::closedPort(), 'bytes' => 'x'],
            'good' => ['ip' => '127.0.0.1', 'port' => $good->port, 'bytes' => "ticket\n"],
        ]);

        $this->assertTrue($results['good']->ok);
        $this->assertLessThan(600, $results['good']->elapsedMs, 'the healthy printer finished while the dead one was still waiting');
        $this->assertFalse($results['dead']->ok);
        $this->assertFalse($results['refused']->ok);
        $this->assertLessThan(3.5, microtime(true) - $start, 'bounded by the connect timeout');
        $this->assertCount(1, $good->received());
    }

    public function test_each_result_is_reported_as_soon_as_its_printer_is_done(): void
    {
        $good = new FakePrinter;
        $start = microtime(true);
        $reportedAt = [];

        (new ParallelSender(connectTimeout: 1.5))->send([
            'dead' => ['ip' => '10.255.255.1', 'port' => 9100, 'bytes' => 'x'],
            'good' => ['ip' => '127.0.0.1', 'port' => $good->port, 'bytes' => "ticket\n"],
        ], function ($key) use (&$reportedAt, $start) {
            $reportedAt[$key] = microtime(true) - $start;
        });

        $this->assertSame(['good', 'dead'], array_keys($reportedAt), 'the healthy printer is reported first');
        $this->assertLessThan(0.6, $reportedAt['good'], 'without waiting for the dead printer');
        $this->assertGreaterThan(1.2, $reportedAt['dead']);
    }

    public function test_probe_reads_the_paper_status_when_the_printer_reports_it(): void
    {
        $ok = new FakePrinter;
        $empty = new FakePrinter(['--paper-out']);

        $probes = (new ParallelSender)->probe([
            'ok' => ['ip' => '127.0.0.1', 'port' => $ok->port],
            'empty' => ['ip' => '127.0.0.1', 'port' => $empty->port],
            'off' => ['ip' => '127.0.0.1', 'port' => FakePrinter::closedPort()],
        ]);

        $this->assertTrue($probes['ok']->ok);
        $this->assertFalse(ParallelSender::paperOut($probes['ok']->statusByte));
        $this->assertTrue(ParallelSender::paperOut($probes['empty']->statusByte));
        $this->assertFalse($probes['off']->ok);
        $this->assertSame([], $ok->received(0.2), 'a probe never prints anything');
        $this->assertNull(ParallelSender::paperOut(null), 'no reply = unknown');
        $this->assertNull(ParallelSender::paperOut(0xFF), 'not a status byte = unknown');
    }

    public function test_a_printer_that_drops_the_connection_mid_ticket_is_a_failure(): void
    {
        $printer = new FakePrinter(['--drop-after=2000']);
        $bytes = str_repeat('y', 8_000_000);

        $result = (new ParallelSender(writeTimeout: 5))->send(['a' => ['ip' => '127.0.0.1', 'port' => $printer->port, 'bytes' => $bytes]])['a'];

        $this->assertFalse($result->ok);
        $this->assertGreaterThan(0, $result->bytesWritten);
        $this->assertLessThan(strlen($bytes), $result->bytesWritten);
    }
}
