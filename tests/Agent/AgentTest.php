<?php

namespace Tests\Agent;

use PHPUnit\Framework\TestCase;
use PiliAgent\Agent;
use PiliAgent\Cloud\CloudClient;
use PiliAgent\Cloud\CloudException;
use PiliAgent\Logger;
use PiliAgent\Store\LocalStore;
use PiliAgent\Transport\ParallelSender;

/** The agent's delivery logic against a scripted cloud and the printer simulator. */
class AgentTest extends TestCase
{
    private string $dbPath;

    private FakeCloud $cloud;

    private LocalStore $store;

    protected function setUp(): void
    {
        $this->dbPath = sys_get_temp_dir().'/pili-agent-test-'.bin2hex(random_bytes(4)).'.sqlite';
        $this->cloud = new FakeCloud;
        $this->store = new LocalStore($this->dbPath);
    }

    protected function tearDown(): void
    {
        unset($this->store);
        gc_collect_cycles();
        foreach ([$this->dbPath, $this->dbPath.'-wal', $this->dbPath.'-shm'] as $f) {
            @unlink($f);
        }
    }

    private function agent(?LocalStore $store = null): Agent
    {
        return new Agent($this->cloud, $store ?? $this->store, new ParallelSender(connectTimeout: 1), new Logger(null), heartbeatSeconds: 3600);
    }

    /** @return array<string, mixed> */
    private function job(int $id, int $port, int $attempt = 1, array $payload = []): array
    {
        return [
            'id' => $id, 'printer_id' => 1, 'lease_token' => sprintf('00000000-0000-4000-8000-%012d', $id * 10 + $attempt),
            'lease_until' => '2026-11-30T10:00:30+02:00', 'attempt' => $attempt,
            'payload' => $payload ?: Payloads::order(), 'printer' => ['ip' => '127.0.0.1', 'port' => $port, 'codepage' => 'cp858'],
            'rerouted_from' => null,
        ];
    }

    public function test_a_leased_job_is_printed_and_confirmed_with_its_lease_token(): void
    {
        $printer = new FakePrinter;
        $this->cloud->toLease[] = [$this->job(7, $printer->port)];

        $stats = $this->agent()->tick();

        $this->assertSame(1, $stats['printed']);
        $this->assertCount(1, $printer->received());
        $this->assertSame([[7, ['lease_token' => '00000000-0000-4000-8000-000000000071', 'result' => 'printed']]], $this->cloud->acks);
        $this->assertSame(0, $this->store->outboxCount());
    }

    public function test_a_result_that_cannot_be_delivered_stays_in_the_outbox_and_is_sent_later(): void
    {
        $printer = new FakePrinter;
        $this->cloud->toLease[] = [$this->job(7, $printer->port)];
        $this->cloud->ackFailures = 2; // the internet drops just after printing

        $agent = $this->agent();
        $agent->tick();
        $this->assertSame(1, $this->store->outboxCount());
        $this->assertSame([], $this->cloud->acks);

        $this->cloud->ackFailures = 0;
        $this->store->job(7); // still printed locally
        $this->forceAckDue(7);
        $agent->tick();

        $this->assertSame(0, $this->store->outboxCount());
        $this->assertCount(1, $this->cloud->acks);
        $this->assertCount(1, $printer->received(), 'printed exactly once');
    }

    public function test_a_job_delivered_again_after_a_lost_confirmation_is_not_printed_twice(): void
    {
        $printer = new FakePrinter;
        $this->cloud->toLease[] = [$this->job(7, $printer->port)];
        $this->cloud->ackFailures = 99;
        $agent = $this->agent();
        $agent->tick();

        // The cloud never got "printed", its lease expired, and it hands the same job out again.
        $this->cloud->ackFailures = 0;
        $this->cloud->toLease[] = [$this->job(7, $printer->port, attempt: 2)];
        $stats = $agent->tick();

        $this->assertSame(1, $stats['duplicates']);
        $this->assertCount(1, $printer->received(), 'not printed a second time');
        $this->assertSame('00000000-0000-4000-8000-000000000072', end($this->cloud->acks)[1]['lease_token'], 'confirmed with the new lease');
        $this->assertSame('printed', end($this->cloud->acks)[1]['result']);
    }

    public function test_a_failed_print_is_reported_as_retryable_and_the_retry_is_marked(): void
    {
        $closed = FakePrinter::closedPort();
        $this->cloud->toLease[] = [$this->job(7, $closed)];
        $agent = $this->agent();
        $agent->tick();

        $this->assertSame('failed', $this->cloud->acks[0][1]['result']);
        $this->assertTrue($this->cloud->acks[0][1]['retryable']);

        $printer = new FakePrinter;
        $this->cloud->toLease[] = [$this->job(7, $printer->port, attempt: 2)];
        $agent->tick();

        $this->assertStringContainsString('RETRY - CHECK FOR A DUPLICATE', $printer->received()[0]);
        $this->assertSame('printed', end($this->cloud->acks)[1]['result']);
    }

    public function test_printers_are_independent_within_one_cycle(): void
    {
        $good = new FakePrinter;
        $this->cloud->toLease[] = [$this->job(1, FakePrinter::closedPort()), [...$this->job(2, $good->port), 'printer_id' => 2]];

        $stats = $this->agent()->tick();

        $this->assertSame(['printed' => 1, 'failed' => 1], array_intersect_key($stats, ['printed' => 0, 'failed' => 0]));
        $this->assertCount(1, $good->received());
    }

    public function test_an_unprintable_job_is_reported_as_not_retryable(): void
    {
        $printer = new FakePrinter;
        $this->cloud->toLease[] = [$this->job(7, $printer->port, payload: ['type' => 'invoice'])];

        $this->agent()->tick();

        $this->assertSame('failed', $this->cloud->acks[0][1]['result']);
        $this->assertFalse($this->cloud->acks[0][1]['retryable']);
        $this->assertSame([], $printer->received(0.2));
    }

    public function test_after_a_crash_mid_print_the_job_is_reported_failed_not_silently_dropped(): void
    {
        $this->store->recordLeased($this->job(7, 9100));
        $this->store->markPrinting(7); // the process died here

        $restarted = new LocalStore($this->dbPath);
        $agent = $this->agent($restarted);
        $agent->start();
        $agent->flushOutbox();

        $this->assertSame('failed', $this->cloud->acks[0][1]['result']);
        $this->assertStringContainsString('interrupted while printing', $this->cloud->acks[0][1]['error']);
        $this->assertTrue($this->cloud->acks[0][1]['retryable']);
    }

    public function test_a_refused_confirmation_is_not_resent_forever(): void
    {
        $printer = new FakePrinter;
        $this->cloud->toLease[] = [$this->job(7, $printer->port)];
        $this->cloud->refuseAcks = true; // e.g. a manager cancelled the job meanwhile (409)

        $this->agent()->tick();

        $this->assertSame(0, $this->store->outboxCount());
        $this->assertStringContainsString('refused', (string) $this->store->job(7)['ack_note']);
    }

    public function test_heartbeat_reports_printer_health_and_keeps_the_printer_list(): void
    {
        $ok = new FakePrinter;
        $empty = new FakePrinter(['--paper-out']);
        $this->cloud->printers = [
            ['id' => 1, 'name' => 'Kitchen', 'ip' => '127.0.0.1', 'port' => $ok->port, 'active' => true],
            ['id' => 2, 'name' => 'Bar', 'ip' => '127.0.0.1', 'port' => $empty->port, 'active' => true],
            ['id' => 3, 'name' => 'Off', 'ip' => '127.0.0.1', 'port' => FakePrinter::closedPort(), 'active' => true],
        ];
        $agent = $this->agent();
        $agent->heartbeat(); // first heartbeat learns the printers
        $agent->heartbeat(); // second one probes them

        $states = array_column(end($this->cloud->heartbeats)['printers'], 'state', 'printer_id');
        ksort($states);
        $this->assertSame([1 => 'online', 2 => 'paper_out', 3 => 'offline'], $states);
        $this->assertCount(3, $this->store->printers());
    }

    private function forceAckDue(int $jobId): void
    {
        (new \PDO('sqlite:'.$this->dbPath))->exec("UPDATE jobs SET next_ack_at = 0 WHERE job_id = {$jobId}");
    }
}

/** A scripted cloud: hands out the queued lease answers, records results and heartbeats. */
final class FakeCloud implements CloudClient
{
    /** @var list<list<array<string, mixed>>> */
    public array $toLease = [];

    /** @var list<array{int, array<string, mixed>}> */
    public array $acks = [];

    /** @var list<array<string, mixed>> */
    public array $heartbeats = [];

    /** @var list<array<string, mixed>> */
    public array $printers = [];

    public int $ackFailures = 0;

    public bool $refuseAcks = false;

    public function heartbeat(array $report): array
    {
        $this->heartbeats[] = $report;

        return ['printers' => $this->printers];
    }

    public function lease(int $max): array
    {
        return array_shift($this->toLease) ?? [];
    }

    public function ack(int $jobId, array $body): array
    {
        if ($this->ackFailures > 0) {
            $this->ackFailures--;
            throw new CloudException('network: connection reset');
        }
        if ($this->refuseAcks) {
            throw new CloudException('lease lost', 409, 'lease_lost');
        }
        $this->acks[] = [$jobId, $body];

        return ['status' => $body['result']];
    }
}
