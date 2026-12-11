<?php

namespace PiliAgent;

use PiliAgent\Cloud\CloudClient;
use PiliAgent\Cloud\CloudException;
use PiliAgent\Discovery\DeviceDiscovery;
use PiliAgent\EscPos\EscPosEncoder;
use PiliAgent\EscPos\TicketComposer;
use PiliAgent\EscPos\UnsupportedJob;
use PiliAgent\Offline\LocalPrinting;
use PiliAgent\Offline\Sync;
use PiliAgent\Store\LocalStore;
use PiliAgent\Transport\LocalPorts;
use PiliAgent\Transport\ParallelSender;
use PiliAgent\Transport\SendResult;
use Throwable;

/**
 * The print service at the venue. One cycle:
 *   1. heartbeat (every few seconds): probe every printer in parallel and report health;
 *   2. send results still in the outbox;
 *   3. lease jobs (the cloud gives at most one job per printer at a time, in order);
 *   4. print them all in parallel, recording each result durably first;
 *   5. send the results;
 *   6. (phase 7) print the venue's own offline tickets, then synchronise offline work with the cloud.
 *
 * Delivery guarantee, stated plainly: a job is never printed twice by this agent because of a lost
 * answer or a re-delivery (it remembers what it printed). A job is printed again only if the agent
 * stopped while it was printing, and then the copy carries a "check for a duplicate" banner.
 * "Printed" means the printer accepted the bytes; raw TCP printing cannot confirm paper output.
 */
final class Agent
{
    private float $nextHeartbeatAt = 0;

    private float $pollSeconds;

    /** @var array<int, array{state: string, detail: string}> USB/Bluetooth printers: health from the last ticket (they cannot be probed cheaply) */
    private array $localHealth = [];

    private int $heartbeatSeconds;

    public function __construct(
        private readonly CloudClient $cloud,
        private readonly LocalStore $store,
        private readonly ParallelSender $sender,
        private readonly Logger $log,
        private readonly TicketComposer $composer = new TicketComposer,
        private readonly EscPosEncoder $encoder = new EscPosEncoder,
        float $pollSeconds = 1.5,
        int $heartbeatSeconds = 15,
        private readonly ?Sync $sync = null,
        private readonly ?LocalPrinting $localPrinting = null,
        private readonly ?DeviceDiscovery $discovery = null,
    ) {
        $this->pollSeconds = $pollSeconds;
        $this->heartbeatSeconds = $heartbeatSeconds;
    }

    public function pollSeconds(): float
    {
        return $this->pollSeconds;
    }

    /** Called once at start-up: report what an earlier crash left unfinished. */
    public function start(): void
    {
        $recovered = $this->store->recoverAfterRestart();
        if ($recovered !== []) {
            $this->log->warning('Recovered after restart, reporting as failed for retry: jobs '.implode(', ', $recovered));
        }
        $this->store->cleanup();
        $this->localPrinting?->recover();
    }

    /** @return array<string, mixed> */
    public function tick(): array
    {
        // Looking for printers on this PC runs in the background; this only starts or collects it.
        if ($this->discovery?->tick()) {
            $this->nextHeartbeatAt = 0; // a manager is waiting for the list: send it now
        }

        // Offline work first: it does not need the cloud, and must not wait behind a slow lease.
        $local = $this->localPrinting?->tick() ?? [];
        $sync = $this->sync?->tick() ?? [];
        $stats = ['printed' => 0, 'failed' => 0, 'duplicates' => 0, 'acked' => 0, 'local' => $local, 'sync' => $sync];

        if (microtime(true) >= $this->nextHeartbeatAt) {
            $this->heartbeat();
        }
        $stats['acked'] += $this->flushOutbox();

        try {
            $jobs = $this->cloud->lease(20);
        } catch (CloudException $e) {
            $this->log->warning('Lease failed: '.$e->getMessage());

            return $stats;
        }

        $tasks = [];
        $printerOf = [];
        foreach ($jobs as $job) {
            $previous = $this->store->recordLeased($job);

            if ($previous === LocalStore::STATE_PRINTED) {
                // Our earlier "printed" answer was lost and the cloud handed the job out again: do not print twice.
                $this->store->requeueAck($job['id']);
                $stats['duplicates']++;
                $this->log->info("Job {$job['id']} was already printed; confirming again instead of reprinting.");

                continue;
            }

            try {
                $layout = $this->composer->compose($job['payload'], [
                    'attempt' => $job['attempt'],
                    'rerouted_from' => $job['rerouted_from'] ?? null,
                ]);
                $bytes = $this->encoder->encode($layout, (string) ($job['printer']['codepage'] ?? 'cp858'));
            } catch (UnsupportedJob $e) {
                $this->store->markFailed($job['id'], 'cannot print: '.$e->getMessage(), false);
                $stats['failed']++;

                continue;
            } catch (Throwable $e) {
                $this->store->markFailed($job['id'], 'ticket error: '.$e->getMessage(), false);
                $stats['failed']++;

                continue;
            }

            $tasks[$job['id']] = [...ParallelSender::target($job['printer']), 'bytes' => $bytes];
            $printerOf[$job['id']] = $job['printer'];
            $this->store->markPrinting($job['id']);
        }

        if ($tasks !== []) {
            // Each result is saved the moment its printer is done: a fast printer's ticket is recorded as
            // printed even if a slow printer in the same cycle is still timing out (or the agent is stopped).
            $this->sender->send($tasks, function (int|string $jobId, SendResult $result) use (&$stats, $printerOf) {
                $this->rememberLocal($printerOf[$jobId], $result);
                if ($result->ok) {
                    $this->store->markPrinted((int) $jobId);
                    $stats['printed']++;

                    return;
                }
                $partial = $result->bytesWritten > 0 ? " after {$result->bytesWritten} bytes (the ticket may be partly printed)" : '';
                $this->store->markFailed((int) $jobId, $result->error.$partial, true);
                $stats['failed']++;
                $this->log->warning("Job {$jobId} failed: {$result->error}{$partial}");
            });
        }

        $stats['acked'] += $this->flushOutbox();

        return $stats;
    }

    public function heartbeat(): void
    {
        $this->nextHeartbeatAt = microtime(true) + $this->heartbeatSeconds;
        $printers = array_values(array_filter($this->store->printers(), fn (array $p) => $p['active'] ?? true));

        $report = [];
        foreach ($printers as $p) {
            if (LocalPorts::isLocal($p)) {
                // Opening a Bluetooth or COM port only to check it would delay real tickets: report the last ticket's result.
                $report[] = ['printer_id' => (int) $p['id'], ...($this->localHealth[(int) $p['id']] ?? ['state' => 'unknown', 'detail' => 'checked when a ticket prints'])];
            }
        }
        $network = array_values(array_filter($printers, fn (array $p) => ! LocalPorts::isLocal($p)));
        if ($network !== []) {
            $probes = $this->sender->probe(array_column(array_map(fn ($p) => ['id' => $p['id'], 'ip' => $p['ip'], 'port' => (int) $p['port']], $network), null, 'id'));
            foreach ($probes as $printerId => $probe) {
                $paperOut = ParallelSender::paperOut($probe->statusByte);
                $report[] = [
                    'printer_id' => (int) $printerId,
                    'state' => ! $probe->ok ? 'offline' : ($paperOut === true ? 'paper_out' : 'online'),
                    'detail' => $probe->ok ? ($paperOut === null ? 'reachable; paper status not reported' : 'paper ok') : $probe->error,
                    'latency_ms' => $probe->elapsedMs,
                ];
            }
        }

        try {
            $config = $this->cloud->heartbeat([
                'version' => Version::VERSION,
                'hostname' => gethostname() ?: null,
                'outbox_pending' => $this->store->outboxCount(),
                ...($this->sync?->report() ?? []),
                'printers' => $report,
                // Printers installed in Windows and COM ports, so a manager can pick them in the app.
                ...(($devices = $this->discovery?->report()) ? ['devices' => $devices] : []),
            ]);
            if (! empty($config['find_devices'])) {
                $this->discovery?->requestNow(); // a manager pressed "Find printers"
            }
            $this->store->savePrinters($config['printers'] ?? []);
            $this->pollSeconds = (float) ($config['poll_seconds'] ?? $this->pollSeconds);
            $this->heartbeatSeconds = (int) ($config['heartbeat_seconds'] ?? $this->heartbeatSeconds);
        } catch (CloudException $e) {
            $this->log->warning('Heartbeat failed: '.$e->getMessage());
        }
    }

    /** @param array<string, mixed> $printer */
    private function rememberLocal(array $printer, SendResult $result): void
    {
        if (LocalPorts::isLocal($printer)) {
            $this->localHealth[(int) $printer['id']] = $result->ok
                ? ['state' => 'online', 'detail' => 'last ticket printed']
                : ['state' => 'offline', 'detail' => mb_substr('last ticket failed: '.$result->error, 0, 250)];
        }
    }

    /** Sends unconfirmed results. Returns how many the cloud accepted. */
    public function flushOutbox(): int
    {
        $accepted = 0;
        foreach ($this->store->pendingAcks() as $row) {
            $body = $row['state'] === LocalStore::STATE_PRINTED
                ? ['lease_token' => $row['lease_token'], 'result' => 'printed']
                : ['lease_token' => $row['lease_token'], 'result' => 'failed', 'error' => $row['error'], 'retryable' => (bool) $row['retryable']];

            try {
                $this->cloud->ack($row['job_id'], $body);
                $this->store->ackDone($row['job_id']);
                $accepted++;
            } catch (CloudException $e) {
                if ($e->retryable()) {
                    $this->store->ackRetryLater($row['job_id'], $e->getMessage());

                    continue; // the cloud is unreachable: keep the result and try again later
                }
                // Refused for good (e.g. the job was moved or cancelled meanwhile): keep a note, stop resending.
                $this->store->ackDone($row['job_id'], 'refused: '.($e->reason ?? $e->getMessage()));
                $this->log->warning("Result for job {$row['job_id']} refused by the cloud: {$e->getMessage()}");
            }
        }

        return $accepted;
    }
}
