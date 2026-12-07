<?php

namespace PiliAgent\Offline;

use PDO;

/**
 * Durable memory for offline operation (SQLite file offline.sqlite, WAL, synchronous=FULL).
 * Shared by the two agent processes: "lan" (answers the venue devices) and "run" (prints and synchronises).
 *
 * Tables:
 *   kv           the cloud snapshot and small values
 *   orders       the venue's open orders as JSON documents (cloud orders from the snapshot + orders made offline)
 *   outbox       every offline operation, in order, until the cloud has answered it
 *   local_jobs   tickets, bills and receipts to print at the venue while the cloud cannot be reached
 *   sessions     PIN sessions of the devices (only a hash of the token is stored)
 *   login_fails  failed PIN attempts per username (5 → locked for 15 minutes)
 *
 * Every change is written in one transaction together with its outbox operation and its print jobs,
 * so after a power cut the order, the operation and the ticket are either all there or all absent.
 */
final class OfflineStore
{
    public readonly PDO $db;

    public function __construct(string $path)
    {
        $this->db = new PDO('sqlite:'.$path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA synchronous = FULL');
        $this->db->exec('PRAGMA busy_timeout = 10000');
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS kv (key TEXT PRIMARY KEY, value TEXT NOT NULL);
            CREATE TABLE IF NOT EXISTS orders (
                key TEXT PRIMARY KEY, table_id INTEGER NOT NULL, status TEXT NOT NULL, doc TEXT NOT NULL, local INTEGER NOT NULL DEFAULT 0, updated_at REAL NOT NULL
            );
            CREATE TABLE IF NOT EXISTS outbox (
                seq INTEGER PRIMARY KEY AUTOINCREMENT,
                op_id TEXT NOT NULL UNIQUE,
                idempotency_key TEXT NOT NULL UNIQUE,
                type TEXT NOT NULL,
                user_id INTEGER,
                device_id INTEGER,
                occurred_at TEXT NOT NULL,
                business_date TEXT NOT NULL,
                refs TEXT NOT NULL DEFAULT '{}',
                payload TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'applied', 'conflict', 'rejected')),
                retries INTEGER NOT NULL DEFAULT 0,
                next_try_at REAL NOT NULL DEFAULT 0,
                last_error TEXT,
                answer TEXT,
                created_at REAL NOT NULL,
                done_at REAL
            );
            CREATE INDEX IF NOT EXISTS outbox_status ON outbox (status, seq);
            CREATE TABLE IF NOT EXISTS local_jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                op_seq INTEGER NOT NULL,
                kind TEXT NOT NULL,
                printer_id INTEGER NOT NULL,
                original_printer_id INTEGER NOT NULL,
                payload TEXT NOT NULL,
                state TEXT NOT NULL DEFAULT 'queued' CHECK (state IN ('queued', 'printing', 'printed', 'failed', 'handed_over')),
                attempts INTEGER NOT NULL DEFAULT 0,
                maybe_duplicate INTEGER NOT NULL DEFAULT 0,
                error TEXT,
                next_try_at REAL NOT NULL DEFAULT 0,
                created_at REAL NOT NULL,
                printed_at REAL
            );
            CREATE INDEX IF NOT EXISTS local_jobs_state ON local_jobs (state, next_try_at);
            CREATE TABLE IF NOT EXISTS sessions (
                token_hash TEXT PRIMARY KEY, user_id INTEGER NOT NULL, device_id INTEGER NOT NULL, last_used_at REAL NOT NULL, expires_at REAL NOT NULL
            );
            CREATE TABLE IF NOT EXISTS login_fails (username TEXT PRIMARY KEY, count INTEGER NOT NULL, locked_until REAL NOT NULL DEFAULT 0, updated_at REAL NOT NULL);
            CREATE TABLE IF NOT EXISTS stock_used (
                op_seq INTEGER NOT NULL, stock_item_id INTEGER NOT NULL, quantity INTEGER NOT NULL CHECK (quantity > 0),
                PRIMARY KEY (op_seq, stock_item_id)
            );
            CREATE TABLE IF NOT EXISTS stock_returned (
                op_seq INTEGER NOT NULL, stock_item_id INTEGER NOT NULL, quantity INTEGER NOT NULL CHECK (quantity > 0),
                PRIMARY KEY (op_seq, stock_item_id)
            );
        SQL);
    }

    /** Runs $fn in one write transaction (BEGIN IMMEDIATE: the other process waits instead of failing half way). */
    public function write(callable $fn): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $fn();
            $this->db->exec('COMMIT');

            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    // ── Key/value and snapshot ──

    public function get(string $key): ?string
    {
        $stmt = $this->db->prepare('SELECT value FROM kv WHERE key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    public function put(string $key, string $value): void
    {
        $this->db->prepare('INSERT INTO kv (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
    }

    /** @return array<string, mixed>|null */
    public function snapshot(): ?array
    {
        $raw = $this->get('snapshot');

        return $raw === null ? null : json_decode($raw, true);
    }

    /**
     * Stores a new snapshot. The open orders are replaced by the cloud's only when no offline operation is waiting
     * (otherwise the venue's own, newer copy is kept until everything has been sent).
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function saveSnapshot(array $snapshot): bool
    {
        return $this->write(function () use ($snapshot) {
            $orders = $snapshot['orders'] ?? [];
            unset($snapshot['orders']);
            $this->put('snapshot', json_encode($snapshot));
            $this->put('snapshot_at', (string) microtime(true));
            if ($this->pendingCount() > 0) {
                return false;
            }
            $this->db->exec('DELETE FROM orders');
            foreach ($orders as $order) {
                $this->saveOrder(OrderDoc::fromCloud($order), false);
            }

            return true;
        });
    }

    // ── Orders ──

    /** @return array<string, mixed>|null */
    public function order(string $key): ?array
    {
        $stmt = $this->db->prepare('SELECT doc FROM orders WHERE key = ?');
        $stmt->execute([$key]);
        $doc = $stmt->fetchColumn();

        return $doc === false ? null : json_decode($doc, true);
    }

    /** @return array<string, mixed>|null the open or billed order of a table */
    public function activeOrderOfTable(int $tableId): ?array
    {
        $stmt = $this->db->prepare("SELECT doc FROM orders WHERE table_id = ? AND status IN ('open', 'billed') ORDER BY updated_at DESC LIMIT 1");
        $stmt->execute([$tableId]);
        $doc = $stmt->fetchColumn();

        return $doc === false ? null : json_decode($doc, true);
    }

    /** @return list<array<string, mixed>> */
    public function orders(): array
    {
        return array_map(fn ($d) => json_decode($d, true), $this->db->query('SELECT doc FROM orders ORDER BY updated_at')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param array<string, mixed> $doc */
    public function saveOrder(array $doc, bool $local): void
    {
        $this->db->prepare('INSERT INTO orders (key, table_id, status, doc, local, updated_at) VALUES (?, ?, ?, ?, ?, ?)
            ON CONFLICT(key) DO UPDATE SET table_id = excluded.table_id, status = excluded.status, doc = excluded.doc, local = MAX(local, excluded.local), updated_at = excluded.updated_at')
            ->execute([$doc['key'], $doc['table']['id'], $doc['status'], json_encode($doc), $local ? 1 : 0, microtime(true)]);
    }

    /** Next offline order number of a business day ("L1", "L2"…): the cloud gives the real number when it syncs. */
    public function nextLocalNumber(string $businessDate): string
    {
        $n = (int) ($this->get("local_number:{$businessDate}") ?? 0) + 1;
        $this->put("local_number:{$businessDate}", (string) $n);

        return 'L'.$n;
    }

    // ── Outbox ──

    /**
     * Appends an operation. Must be called inside write(). Returns its sequence number.
     *
     * @param  array<string, mixed>  $op
     */
    public function addOperation(array $op): int
    {
        $this->db->prepare('INSERT INTO outbox (op_id, idempotency_key, type, user_id, device_id, occurred_at, business_date, refs, payload, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$op['op_id'], $op['idempotency_key'], $op['type'], $op['user_id'], $op['device_id'], $op['occurred_at'], $op['business_date'],
                json_encode($op['refs'] ?? []), json_encode($op['payload']), microtime(true)]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<string, mixed>|null an operation already recorded with this idempotency key (a device retry) */
    public function operationByKey(string $key): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM outbox WHERE idempotency_key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> pending operations, oldest first, that may be sent now */
    public function dueOperations(int $limit): array
    {
        $stmt = $this->db->prepare("SELECT * FROM outbox WHERE status = 'pending' ORDER BY seq LIMIT ?");
        $stmt->execute([$limit]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows !== [] && (float) $rows[0]['next_try_at'] > microtime(true)) {
            return []; // backing off after a failed attempt
        }

        return $rows;
    }

    /** @param array<string, mixed> $answer */
    public function markAnswered(int $seq, string $status, array $answer): void
    {
        $this->db->prepare('UPDATE outbox SET status = ?, answer = ?, last_error = NULL, done_at = ? WHERE seq = ?')
            ->execute([$status, json_encode($answer), microtime(true), $seq]);
    }

    /** Exponential backoff for the whole queue (the oldest operation blocks the others): 2, 4 … 60 s. */
    public function markRetry(int $seq, string $error): void
    {
        $stmt = $this->db->prepare('SELECT retries FROM outbox WHERE seq = ?');
        $stmt->execute([$seq]);
        $retries = (int) $stmt->fetchColumn() + 1;
        $this->db->prepare('UPDATE outbox SET retries = ?, next_try_at = ?, last_error = ? WHERE seq = ?')
            ->execute([$retries, microtime(true) + min(60, 2 ** $retries), mb_substr($error, 0, 250), $seq]);
    }

    public function pendingCount(): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM outbox WHERE status = 'pending'")->fetchColumn();
    }

    /** Operations the cloud keeps for a manager (conflict) or refused (rejected), still listed locally. */
    public function failedCount(): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM outbox WHERE status IN ('conflict', 'rejected') OR (status = 'pending' AND retries >= 5)")->fetchColumn();
    }

    public function oldestPendingDate(): ?string
    {
        $date = $this->db->query("SELECT MIN(business_date) FROM outbox WHERE status = 'pending'")->fetchColumn();

        return $date ?: null;
    }

    // ── Provisional stock (phase 8) ──

    /**
     * What an offline Send used, per stock item, in thousandths of the base unit. Must be called inside write(),
     * in the same transaction as the Send operation, so the two can never disagree after a crash.
     *
     * @param  array<int, int>  $used  stock item id => quantity
     */
    public function addStockUse(int $opSeq, array $used): void
    {
        $insert = $this->db->prepare('INSERT INTO stock_used (op_seq, stock_item_id, quantity) VALUES (?, ?, ?)');
        foreach ($used as $stockItemId => $quantity) {
            $insert->execute([$opSeq, $stockItemId, $quantity]);
        }
    }

    /** What an offline void gave back to the stock ("back to stock"), in the same transaction as the void. */
    public function addStockReturn(int $opSeq, array $returned): void
    {
        $insert = $this->db->prepare('INSERT INTO stock_returned (op_seq, stock_item_id, quantity) VALUES (?, ?, ?)');
        foreach ($returned as $stockItemId => $quantity) {
            $insert->execute([$opSeq, $stockItemId, $quantity]);
        }
    }

    /**
     * Stock used at the venue that the last snapshot's levels do not include yet: Sends the cloud has not applied,
     * and Sends applied after that snapshot was taken, minus what offline voids gave back the same way.
     *
     * @return array<int, int> stock item id => quantity
     */
    public function stockUsedSinceSnapshot(): array
    {
        $since = (float) ($this->get('snapshot_at') ?? 0);
        $total = [];
        foreach (['stock_used' => 1, 'stock_returned' => -1] as $table => $sign) {
            $stmt = $this->db->prepare("SELECT u.stock_item_id, SUM(u.quantity) FROM {$table} u JOIN outbox o ON o.seq = u.op_seq
                WHERE o.status != 'applied' OR o.done_at > ? GROUP BY u.stock_item_id");
            $stmt->execute([$since]);
            foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $quantity) {
                $total[(int) $id] = ($total[(int) $id] ?? 0) + $sign * (int) $quantity;
            }
        }

        return $total;
    }

    /** @return list<array<string, mixed>> */
    public function recentOperations(int $limit = 50): array
    {
        $stmt = $this->db->prepare('SELECT seq, op_id, type, user_id, occurred_at, business_date, status, retries, last_error, answer FROM outbox ORDER BY seq DESC LIMIT ?');
        $stmt->execute([$limit]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ── Local print jobs ──

    /** @param array<string, mixed> $payload  Must be called inside write(). */
    public function addJob(int $opSeq, string $kind, int $printerId, array $payload): void
    {
        $this->db->prepare('INSERT INTO local_jobs (op_seq, kind, printer_id, original_printer_id, payload, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$opSeq, $kind, $printerId, $printerId, json_encode($payload), microtime(true)]);
    }

    /** @return list<array<string, mixed>> */
    public function dueJobs(int $limit = 20): array
    {
        $stmt = $this->db->prepare("SELECT * FROM local_jobs WHERE state IN ('queued', 'failed') AND next_try_at <= ? ORDER BY id LIMIT ?");
        $stmt->execute([microtime(true), $limit]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function jobsOf(int $opSeq): array
    {
        $stmt = $this->db->prepare('SELECT * FROM local_jobs WHERE op_seq = ? ORDER BY id');
        $stmt->execute([$opSeq]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function setJob(int $id, array $values): void
    {
        $sets = implode(', ', array_map(fn ($k) => "{$k} = ?", array_keys($values)));
        $this->db->prepare("UPDATE local_jobs SET {$sets} WHERE id = ?")->execute([...array_values($values), $id]);
    }

    /**
     * After a restart: a job left "printing" may already be on paper. It is printed again with a
     * "check for a duplicate" banner, never silently dropped.
     */
    public function recoverJobs(): int
    {
        return $this->db->exec("UPDATE local_jobs SET state = 'queued', maybe_duplicate = 1, error = 'agent stopped while printing' WHERE state = 'printing'");
    }

    /** @return array<string, int> */
    public function jobCounts(): array
    {
        return array_map('intval', $this->db->query('SELECT state, COUNT(*) FROM local_jobs GROUP BY state')->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** @return list<array<string, mixed>> */
    public function recentJobs(int $limit = 30): array
    {
        $stmt = $this->db->prepare('SELECT id, kind, printer_id, original_printer_id, state, attempts, maybe_duplicate, error, created_at, printed_at FROM local_jobs ORDER BY id DESC LIMIT ?');
        $stmt->execute([$limit]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ── Sessions and PIN attempts ──

    public function addSession(string $token, int $userId, int $deviceId, int $idleMinutes): void
    {
        $this->db->prepare('INSERT INTO sessions (token_hash, user_id, device_id, last_used_at, expires_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([hash('sha256', $token), $userId, $deviceId, microtime(true), microtime(true) + 12 * 3600]);
        $this->db->prepare('DELETE FROM sessions WHERE expires_at < ?')->execute([microtime(true)]);
    }

    /** @return array{user_id: int, device_id: int}|null an active session (idle sessions end like in the cloud) */
    public function session(string $token, int $idleMinutes): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM sessions WHERE token_hash = ?');
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $now = microtime(true);
        if ($row === false || $row['expires_at'] < $now || $row['last_used_at'] < $now - $idleMinutes * 60) {
            return null;
        }
        $this->db->prepare('UPDATE sessions SET last_used_at = ? WHERE token_hash = ?')->execute([$now, $row['token_hash']]);

        return ['user_id' => (int) $row['user_id'], 'device_id' => (int) $row['device_id']];
    }

    public function endSession(string $token): void
    {
        $this->db->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([hash('sha256', $token)]);
    }

    public function lockedUntil(string $username): float
    {
        $stmt = $this->db->prepare('SELECT locked_until FROM login_fails WHERE username = ?');
        $stmt->execute([mb_strtolower($username)]);

        return (float) $stmt->fetchColumn();
    }

    /** Records a wrong PIN. Returns true when this attempt locks the username. */
    public function loginFailed(string $username, int $max, int $lockMinutes): bool
    {
        $name = mb_strtolower($username);
        $stmt = $this->db->prepare('SELECT count FROM login_fails WHERE username = ?');
        $stmt->execute([$name]);
        $count = (int) $stmt->fetchColumn() + 1;
        $locked = $count >= $max;
        $this->db->prepare('INSERT INTO login_fails (username, count, locked_until, updated_at) VALUES (?, ?, ?, ?)
            ON CONFLICT(username) DO UPDATE SET count = excluded.count, locked_until = excluded.locked_until, updated_at = excluded.updated_at')
            ->execute([$name, $locked ? 0 : $count, $locked ? microtime(true) + $lockMinutes * 60 : 0, microtime(true)]);

        return $locked;
    }

    public function loginSucceeded(string $username): void
    {
        $this->db->prepare('DELETE FROM login_fails WHERE username = ?')->execute([mb_strtolower($username)]);
    }
}
