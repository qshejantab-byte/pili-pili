<?php

namespace PiliAgent\Offline;

use PiliAgent\Cloud\CloudClient;
use PiliAgent\Cloud\CloudException;
use PiliAgent\Logger;

/**
 * Keeps the venue and the cloud in step. Runs inside the agent's "run" loop.
 *
 * pull: every 30 s, fetch the snapshot (users, devices, tables, menu prices, printers, open orders).
 * push: send the outbox oldest first. The cloud applies each operation in a database transaction and answers
 *       only after the commit; an operation without an answer (lost connection) is simply sent again, and the
 *       cloud recognises it by op_id. "conflict" and "rejected" answers are final here: the cloud keeps them
 *       for a manager (Sync issues screen). The queue never skips ahead: order matters (open → items → send).
 *
 * Printing and syncing are separate. An operation that printed something (send, bill, receipt) waits until
 * each of its tickets has been tried at least once at the venue; it then tells the cloud which printers already
 * printed, so the cloud records those as printed and queues only the others (no double tickets).
 */
final class Sync
{
    public const PULL_SECONDS = 30;

    private float $nextPullAt = 0;

    public function __construct(
        private readonly CloudClient $cloud,
        private readonly OfflineStore $store,
        private readonly Logger $log,
        private readonly int $pullSeconds = self::PULL_SECONDS,
    ) {}

    /** @return array{pulled: bool, sent: int, applied: int, conflicts: int} */
    public function tick(): array
    {
        $pulled = false;
        if (microtime(true) >= $this->nextPullAt) {
            // A fresh snapshot means the internet is back: stop waiting and send the outbox now.
            if ($pulled = $this->pull()) {
                $this->store->db->exec("UPDATE outbox SET next_try_at = 0 WHERE status = 'pending'");
            }
        }

        return ['pulled' => $pulled, ...$this->push()];
    }

    public function pull(): bool
    {
        try {
            $snapshot = $this->cloud->snapshot();
        } catch (CloudException $e) {
            $this->nextPullAt = microtime(true) + min(10, $this->pullSeconds); // the internet is down: try again soon
            $this->store->put('cloud_error', $e->getMessage());

            return false;
        }
        $this->nextPullAt = microtime(true) + $this->pullSeconds;
        $replacedOrders = $this->store->saveSnapshot($snapshot);
        $this->store->put('cloud_ok_at', (string) microtime(true));
        $this->store->put('cloud_error', '');
        if (! $replacedOrders) {
            $this->log->info('Snapshot saved; venue orders kept until the offline operations are sent.');
        }

        return true;
    }

    /** @return array{sent: int, applied: int, conflicts: int} */
    public function push(): array
    {
        $stats = ['sent' => 0, 'applied' => 0, 'conflicts' => 0];
        $batch = [];
        foreach ($this->store->dueOperations(50) as $row) {
            $payload = json_decode($row['payload'], true);
            $jobs = $this->store->jobsOf((int) $row['seq']);
            if (array_filter($jobs, fn ($j) => in_array($j['state'], ['queued', 'printing'], true)) !== []) {
                break; // its tickets are being printed: wait, and keep the order of operations
            }
            if ($jobs !== []) { // whatever printed here must not be printed again by the cloud
                $payload['printed_printer_ids'] = array_values(array_unique(array_map(fn ($j) => (int) $j['original_printer_id'],
                    array_filter($jobs, fn ($j) => $j['state'] === 'printed'))));
                unset($payload['printer_ids']);
            }
            $batch[(int) $row['seq']] = [
                'op_id' => $row['op_id'], 'sequence' => (int) $row['seq'], 'type' => $row['type'], 'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null,
                'device_id' => $row['device_id'] !== null ? (int) $row['device_id'] : null, 'occurred_at' => $row['occurred_at'], 'business_date' => $row['business_date'],
                'payload' => $payload,
            ];
        }
        if ($batch === []) {
            return $stats;
        }

        try {
            $results = $this->cloud->pushOperations(array_values($batch), [
                'pending' => $this->store->pendingCount(), 'failed' => $this->store->failedCount(), 'oldest_date' => $this->store->oldestPendingDate(),
            ]);
        } catch (CloudException $e) {
            $this->store->markRetry(array_key_first($batch), $e->getMessage());
            $this->store->put('cloud_error', $e->getMessage());

            return $stats;
        }

        $answered = [];
        foreach ($results as $result) {
            $answered[$result['op_id']] = $result;
        }
        foreach ($batch as $seq => $op) {
            $result = $answered[$op['op_id']] ?? null;
            if ($result === null || ! in_array($result['status'] ?? null, ['applied', 'conflict', 'rejected'], true)) {
                break; // not processed (e.g. the request was cut short): resend from here next time
            }
            $this->store->write(function () use ($seq, $result) {
                $this->store->markAnswered($seq, $result['status'], $result);
                // Tickets still unprinted at the venue now belong to the cloud's print queue (it sends them back to us).
                foreach ($this->store->jobsOf($seq) as $job) {
                    if (in_array($job['state'], ['queued', 'failed'], true)) {
                        $this->store->setJob((int) $job['id'], ['state' => 'handed_over']);
                    }
                }
            });
            $stats['sent']++;
            $stats[$result['status'] === 'applied' ? 'applied' : 'conflicts']++;
            if ($result['status'] !== 'applied') {
                $this->log->warning("Offline operation {$op['type']} #{$seq} needs a manager: {$result['status']} ".($result['conflict'] ?? '').' '.($result['message'] ?? ''));
            }
        }
        $this->store->put('last_sync_at', (string) microtime(true));

        return $stats;
    }

    /** What the agent reports in its heartbeat (the cloud blocks shift and day close while work is pending). */
    public function report(): array
    {
        return ['offline_pending' => $this->store->pendingCount(), 'offline_failed' => $this->store->failedCount(), 'offline_oldest_date' => $this->store->oldestPendingDate()];
    }
}
