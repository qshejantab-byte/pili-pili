<?php

namespace PiliAgent\Store;

use PDO;

/**
 * The agent's durable memory (SQLite, WAL, synchronous=FULL).
 *
 * jobs: every job the agent was given, and what happened to it. This is what stops double printing:
 *   - a job is written as "printing" BEFORE bytes go to the printer;
 *   - once "printed", a re-delivered copy of the same job id is acknowledged, never printed again.
 * The ack columns form the outbox: results not yet confirmed by the cloud are resent until accepted.
 * printers: the last printer list from the cloud, so health probes keep running while the cloud is unreachable.
 */
final class LocalStore
{
    public const STATE_RECEIVED = 'received';

    public const STATE_PRINTING = 'printing';

    public const STATE_PRINTED = 'printed';

    public const STATE_FAILED = 'failed';

    private PDO $db;

    public function __construct(string $path)
    {
        $this->db = new PDO('sqlite:'.$path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA synchronous = FULL');
        $this->db->exec('PRAGMA busy_timeout = 5000');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS jobs (
                job_id INTEGER PRIMARY KEY,
                printer_id INTEGER NOT NULL,
                lease_token TEXT NOT NULL,
                attempt INTEGER NOT NULL DEFAULT 1,
                payload TEXT NOT NULL,
                state TEXT NOT NULL CHECK (state IN ('received', 'printing', 'printed', 'failed')),
                error TEXT,
                retryable INTEGER NOT NULL DEFAULT 1,
                received_at REAL NOT NULL,
                printed_at REAL,
                ack TEXT NOT NULL DEFAULT 'none' CHECK (ack IN ('none', 'pending', 'done')),
                ack_attempts INTEGER NOT NULL DEFAULT 0,
                next_ack_at REAL NOT NULL DEFAULT 0,
                ack_note TEXT,
                updated_at REAL NOT NULL
            );
            CREATE INDEX IF NOT EXISTS jobs_ack ON jobs (ack, next_ack_at);
            CREATE TABLE IF NOT EXISTS printers (
                printer_id INTEGER PRIMARY KEY,
                data TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS kv (key TEXT PRIMARY KEY, value TEXT NOT NULL);
        SQL);
    }

    /**
     * Records a job handed out by the cloud. For a job seen before (the cloud re-delivered it, e.g. after a
     * lost acknowledgement), only the new lease token is stored and the previous state is returned.
     *
     * @param  array{id: int, printer_id: int, lease_token: string, attempt: int, payload: array<string, mixed>}  $job
     */
    public function recordLeased(array $job): ?string
    {
        $previous = $this->state($job['id']);
        if ($previous === null) {
            $this->db->prepare('INSERT INTO jobs (job_id, printer_id, lease_token, attempt, payload, state, received_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$job['id'], $job['printer_id'], $job['lease_token'], $job['attempt'], json_encode($job['payload']), self::STATE_RECEIVED, microtime(true), microtime(true)]);

            return null;
        }

        // A failed job comes back as a new attempt: print it again.
        if ($previous === self::STATE_FAILED) {
            $this->db->prepare("UPDATE jobs SET lease_token = ?, attempt = ?, state = 'received', error = NULL, ack = 'none', ack_attempts = 0, updated_at = ? WHERE job_id = ?")
                ->execute([$job['lease_token'], $job['attempt'], microtime(true), $job['id']]);

            return $previous;
        }

        $this->db->prepare('UPDATE jobs SET lease_token = ?, attempt = ?, updated_at = ? WHERE job_id = ?')
            ->execute([$job['lease_token'], $job['attempt'], microtime(true), $job['id']]);

        return $previous;
    }

    public function state(int $jobId): ?string
    {
        $stmt = $this->db->prepare('SELECT state FROM jobs WHERE job_id = ?');
        $stmt->execute([$jobId]);
        $state = $stmt->fetchColumn();

        return $state === false ? null : (string) $state;
    }

    /** Written before the first byte goes out, so a crash mid-print is detectable after restart. */
    public function markPrinting(int $jobId): void
    {
        $this->set($jobId, "state = 'printing', ack = 'none'");
    }

    public function markPrinted(int $jobId): void
    {
        $this->db->prepare("UPDATE jobs SET state = 'printed', error = NULL, printed_at = ?, ack = 'pending', next_ack_at = 0, ack_attempts = 0, updated_at = ? WHERE job_id = ?")
            ->execute([microtime(true), microtime(true), $jobId]);
    }

    public function markFailed(int $jobId, string $error, bool $retryable): void
    {
        $this->db->prepare("UPDATE jobs SET state = 'failed', error = ?, retryable = ?, ack = 'pending', next_ack_at = 0, ack_attempts = 0, updated_at = ? WHERE job_id = ?")
            ->execute([mb_substr($error, 0, 250), $retryable ? 1 : 0, microtime(true), $jobId]);
    }

    /** Re-sends the "printed" result for a job printed earlier (duplicate delivery). */
    public function requeueAck(int $jobId): void
    {
        $this->set($jobId, "ack = 'pending', next_ack_at = 0");
    }

    /**
     * After a restart: jobs left "printing" may or may not be on paper. They are reported as failed with a
     * clear reason; the cloud retries them and the retry is printed with a "check for a duplicate" banner.
     * Jobs received but never started are reported the same way so they go back to the queue at once.
     *
     * @return list<int> affected job ids
     */
    public function recoverAfterRestart(): array
    {
        $ids = $this->db->query("SELECT job_id, state FROM jobs WHERE state IN ('received', 'printing')")->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($ids as $id => $state) {
            $this->markFailed((int) $id, $state === self::STATE_PRINTING
                ? 'interrupted while printing (agent stopped); the ticket may be partly or fully printed'
                : 'agent stopped before printing', true);
        }

        return array_map('intval', array_keys($ids));
    }

    /** @return list<array{job_id: int, lease_token: string, state: string, error: ?string, retryable: int, ack_attempts: int}> */
    public function pendingAcks(int $limit = 50): array
    {
        $stmt = $this->db->prepare("SELECT job_id, lease_token, state, error, retryable, ack_attempts FROM jobs WHERE ack = 'pending' AND next_ack_at <= ? ORDER BY job_id LIMIT ?");
        $stmt->execute([microtime(true), $limit]);

        return array_map(fn (array $r) => [...$r, 'job_id' => (int) $r['job_id'], 'retryable' => (int) $r['retryable'], 'ack_attempts' => (int) $r['ack_attempts']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function ackDone(int $jobId, ?string $note = null): void
    {
        $this->db->prepare("UPDATE jobs SET ack = 'done', ack_note = ?, updated_at = ? WHERE job_id = ?")->execute([$note, microtime(true), $jobId]);
    }

    /** Exponential backoff for resending a result: 2, 4, 8 … 60 seconds. */
    public function ackRetryLater(int $jobId, string $error): void
    {
        $stmt = $this->db->prepare('SELECT ack_attempts FROM jobs WHERE job_id = ?');
        $stmt->execute([$jobId]);
        $attempts = (int) $stmt->fetchColumn() + 1;
        $delay = min(60, 2 ** $attempts);
        $this->db->prepare('UPDATE jobs SET ack_attempts = ?, next_ack_at = ?, ack_note = ?, updated_at = ? WHERE job_id = ?')
            ->execute([$attempts, microtime(true) + $delay, mb_substr($error, 0, 250), microtime(true), $jobId]);
    }

    public function outboxCount(): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM jobs WHERE ack = 'pending'")->fetchColumn();
    }

    /** Printed and acknowledged jobs are kept a week (to recognise late re-deliveries), then removed. */
    public function cleanup(int $days = 7): int
    {
        $stmt = $this->db->prepare("DELETE FROM jobs WHERE ack = 'done' AND updated_at < ?");
        $stmt->execute([microtime(true) - $days * 86400]);

        return $stmt->rowCount();
    }

    /** @param list<array<string, mixed>> $printers */
    public function savePrinters(array $printers): void
    {
        $this->db->beginTransaction();
        $this->db->exec('DELETE FROM printers');
        $insert = $this->db->prepare('INSERT INTO printers (printer_id, data) VALUES (?, ?)');
        foreach ($printers as $p) {
            $insert->execute([$p['id'], json_encode($p)]);
        }
        $this->db->commit();
    }

    /** @return list<array<string, mixed>> */
    public function printers(): array
    {
        return array_map(fn (string $d) => json_decode($d, true), $this->db->query('SELECT data FROM printers ORDER BY printer_id')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return array<string, int> */
    public function summary(): array
    {
        $rows = $this->db->query('SELECT state, COUNT(*) AS n FROM jobs GROUP BY state')->fetchAll(PDO::FETCH_KEY_PAIR);

        return [...array_map('intval', $rows), 'outbox' => $this->outboxCount()];
    }

    /** @return array<string, mixed>|null */
    public function job(int $jobId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM jobs WHERE job_id = ?');
        $stmt->execute([$jobId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    private function set(int $jobId, string $assignments): void
    {
        $this->db->prepare("UPDATE jobs SET {$assignments}, updated_at = ? WHERE job_id = ?")->execute([microtime(true), $jobId]);
    }
}
