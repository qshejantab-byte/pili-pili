<?php

namespace PiliAgent\Offline;

use PiliAgent\EscPos\EscPosEncoder;
use PiliAgent\EscPos\TicketComposer;
use PiliAgent\Logger;
use PiliAgent\Transport\ParallelSender;
use PiliAgent\Transport\SendResult;
use Throwable;

/**
 * Prints the tickets, bills and receipts made at the venue during an outage (local_jobs), in parallel per printer.
 * Same guarantees as cloud jobs: the job is marked "printing" before any byte leaves; after a crash it is
 * printed again with a "check for a duplicate" banner. A printer that keeps failing hands its jobs to its
 * backup printer after 3 tries (marked "printed here instead of …"), like the cloud does.
 */
final class LocalPrinting
{
    public function __construct(
        private readonly OfflineStore $store,
        private readonly ParallelSender $sender,
        private readonly Logger $log,
        private readonly TicketComposer $composer = new TicketComposer,
        private readonly EscPosEncoder $encoder = new EscPosEncoder,
    ) {}

    /** Call once at start-up. */
    public function recover(): void
    {
        if (($n = $this->store->recoverJobs()) > 0) {
            $this->log->warning("{$n} venue ticket(s) were being printed when the agent stopped: printing again with a duplicate warning.");
        }
    }

    /** @return array{printed: int, failed: int} */
    public function tick(): array
    {
        $stats = ['printed' => 0, 'failed' => 0];
        $snapshot = $this->store->snapshot();
        if ($snapshot === null) {
            return $stats;
        }
        $tickets = new LocalTickets($snapshot);

        $tasks = [];
        $busy = [];
        foreach ($this->store->dueJobs() as $job) {
            $printer = $tickets->printer((int) $job['printer_id']);
            if ($printer === null || isset($busy[$printer['id']])) {
                continue; // one job per printer per cycle keeps the order of tickets on each printer
            }
            $original = $tickets->printer((int) $job['original_printer_id']);
            try {
                $payload = json_decode($job['payload'], true);
                $layout = $this->composer->compose($payload, [
                    'attempt' => $job['maybe_duplicate'] ? 2 : 1,
                    'rerouted_from' => $job['printer_id'] !== $job['original_printer_id'] ? ($original['name'] ?? null) : null,
                ]);
                $bytes = $this->encoder->encode($layout, (string) ($printer['codepage'] ?? 'cp858'));
            } catch (Throwable $e) {
                $this->store->setJob((int) $job['id'], ['state' => 'failed', 'error' => 'cannot print: '.$e->getMessage(), 'attempts' => 99, 'next_try_at' => PHP_INT_MAX]);
                $stats['failed']++;

                continue;
            }
            $busy[$printer['id']] = true;
            $this->store->setJob((int) $job['id'], ['state' => 'printing', 'attempts' => (int) $job['attempts'] + 1]);
            $tasks[$job['id']] = ['ip' => (string) $printer['ip'], 'port' => (int) $printer['port'], 'bytes' => $bytes, 'job' => $job, 'printer' => $printer];
        }
        if ($tasks === []) {
            return $stats;
        }

        $this->sender->send(array_map(fn ($t) => ['ip' => $t['ip'], 'port' => $t['port'], 'bytes' => $t['bytes']], $tasks),
            function (int|string $id, SendResult $result) use ($tasks, &$stats) {
                $job = $tasks[$id]['job'];
                if ($result->ok) {
                    $this->store->setJob((int) $id, ['state' => 'printed', 'printed_at' => microtime(true), 'error' => null]);
                    $stats['printed']++;

                    return;
                }
                $attempts = (int) $job['attempts'] + 1;
                $values = ['state' => 'failed', 'error' => mb_substr((string) $result->error, 0, 250), 'next_try_at' => microtime(true) + min(30, 5 * $attempts)];
                $backup = $tasks[$id]['printer']['fallback_printer_id'] ?? null;
                if ($attempts >= 3 && $backup && (int) $job['printer_id'] === (int) $job['original_printer_id']) {
                    $values += ['printer_id' => (int) $backup, 'next_try_at' => 0];
                    $this->log->warning("Venue job {$id}: printer unreachable, sending to its backup printer.");
                }
                if ($result->bytesWritten > 0) {
                    $values['maybe_duplicate'] = 1; // part of it may be on paper
                }
                $this->store->setJob((int) $id, $values);
                $stats['failed']++;
            });

        return $stats;
    }
}
