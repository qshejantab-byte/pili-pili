<?php

namespace PiliAgent\Transport;

/**
 * Talks to network printers (raw TCP, usually port 9100) with non-blocking sockets, all at the same time.
 * A dead or slow printer only waits out its own timeout; it never delays the others
 * (POS_REBUILD_PLAN.md §5 step 4: one broken printer never blocks the others).
 *
 * Limitation, stated plainly: a successful send means the printer accepted the bytes over TCP.
 * Raw port 9100 has no "printed" acknowledgement, so paper jams or an empty roll after acceptance
 * cannot be seen here. The paper-status probe (DLE EOT 4) is best effort and depends on the model.
 *
 * Tasks for printers connected to this PC by USB or Bluetooth (task 'transport' = usb_spooler, usb_serial,
 * bluetooth_serial) are handed to LocalPorts and printed at the same time as the network ones.
 */
final class ParallelSender
{
    /** @var list<resource> */
    private array $deferredClose = [];

    /** ESC/POS real-time status request: paper roll sensor (DLE EOT 4). */
    public const PAPER_STATUS_REQUEST = "\x10\x04\x04";

    private readonly LocalPorts $local;

    public function __construct(
        private readonly float $connectTimeout = 3.0,
        private readonly float $writeTimeout = 10.0,
        private readonly float $statusTimeout = 0.6,
        ?LocalPorts $local = null,
    ) {
        $this->local = $local ?? new LocalPorts;
    }

    /**
     * @param  array<string|int, array{ip?: ?string, port?: ?int, bytes: string, transport?: string, address?: ?string, baud_rate?: ?int}>  $tasks
     * @param  (callable(string|int, SendResult): void)|null  $onResult  called as soon as each printer is done,
     *                                                                   so a fast printer's result is saved before a slow one finishes
     * @return array<string|int, SendResult>
     */
    public function send(array $tasks, ?callable $onResult = null): array
    {
        // Printers this PC cannot reach: printed by a phone or tablet, or a network printer without an address.
        $unreachable = [];
        foreach ($tasks as $key => $task) {
            $transport = $task['transport'] ?? 'network';
            if (! LocalPorts::isLocal($task) && ($transport !== 'network' || empty($task['ip']))) {
                $unreachable[$key] = new SendResult(false, $transport === 'network' ? 'printer has no network address' : 'printed by a phone or tablet, not by this print service');
                if ($onResult) {
                    $onResult($key, $unreachable[$key]);
                }
            }
        }
        $tasks = array_diff_key($tasks, $unreachable);

        $local = array_filter($tasks, LocalPorts::isLocal(...));
        if ($local === []) {
            return $unreachable + $this->run($tasks, readStatus: false, onResult: $onResult);
        }

        // USB/Bluetooth processes start first and run while the network printers are served.
        $running = $this->local->start($local);
        $results = $this->run(array_diff_key($tasks, $local), readStatus: false, onResult: $onResult);

        return $unreachable + $results + $this->local->wait($running, $onResult);
    }

    /**
     * Where a task goes, from a printer as the cloud describes it (network address, or USB/Bluetooth port on this PC).
     *
     * @param  array<string, mixed>  $printer
     * @return array{transport: string, ip: ?string, port: int, address: ?string, baud_rate: ?int}
     */
    public static function target(array $printer): array
    {
        return [
            'transport' => (string) ($printer['transport'] ?? 'network'),
            'ip' => isset($printer['ip']) ? (string) $printer['ip'] : null,
            'port' => (int) ($printer['port'] ?? 9100),
            'address' => isset($printer['address']) ? (string) $printer['address'] : null,
            'baud_rate' => isset($printer['baud_rate']) ? (int) $printer['baud_rate'] : null,
        ];
    }

    /**
     * Health probe: connects, asks for the paper status and waits briefly for the answer.
     *
     * @param  array<string|int, array{ip: string, port: int}>  $printers
     * @return array<string|int, SendResult>
     */
    public function probe(array $printers): array
    {
        $tasks = array_map(fn (array $p) => [...$p, 'bytes' => self::PAPER_STATUS_REQUEST], $printers);

        return $this->run($tasks, readStatus: true);
    }

    /**
     * @param  array<string|int, array{ip: string, port: int, bytes: string}>  $tasks
     * @return array<string|int, SendResult>
     */
    private function run(array $tasks, bool $readStatus, ?callable $onResult = null): array
    {
        $start = microtime(true);
        $results = [];
        $conns = [];
        $this->deferredClose = [];
        $reported = [];

        foreach ($tasks as $key => $task) {
            $errno = 0;
            $errstr = '';
            $socket = @stream_socket_client(
                sprintf('tcp://%s:%d', str_contains($task['ip'], ':') ? "[{$task['ip']}]" : $task['ip'], $task['port']),
                $errno, $errstr, $this->connectTimeout,
                STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
            );
            if ($socket === false) {
                $results[$key] = new SendResult(false, "connect: {$errstr} ({$errno})", self::ms($start));

                continue;
            }
            stream_set_blocking($socket, false);
            $conns[$key] = [
                'socket' => $socket,
                'state' => 'connecting',
                'bytes' => $task['bytes'],
                'offset' => 0,
                'deadline' => microtime(true) + $this->connectTimeout,
            ];
        }

        $this->report($results, $reported, $onResult);

        while ($conns !== []) {
            $write = [];
            $read = [];
            $except = [];
            foreach ($conns as $key => $c) {
                if ($c['state'] === 'reading') {
                    $read[$key] = $c['socket'];
                } else {
                    $write[$key] = $c['socket'];
                    $except[$key] = $c['socket']; // Windows reports a failed async connect here
                }
            }

            $r = $read ?: null;
            $w = $write ?: null;
            $e = $except ?: null;
            $ready = @stream_select($r, $w, $e, 0, 100_000);
            $now = microtime(true);

            if ($ready === false) {
                foreach ($conns as $key => $c) {
                    $results[$key] = $this->finish($c, false, 'select failed', $start);
                }
                break;
            }

            foreach ($e ?? [] as $socket) {
                $key = $this->keyOf($conns, $socket);
                if ($key !== null) {
                    $results[$key] = $this->finish($conns[$key], false, 'connect: refused or unreachable', $start);
                    unset($conns[$key]);
                }
            }

            foreach ($w ?? [] as $socket) {
                $key = $this->keyOf($conns, $socket);
                if ($key === null) {
                    continue;
                }
                $c = &$conns[$key];
                if ($c['state'] === 'connecting') {
                    if (@stream_socket_get_name($socket, true) === false) {
                        $results[$key] = $this->finish($c, false, 'connect: refused or unreachable', $start);
                        unset($conns[$key]);

                        continue;
                    }
                    $c['state'] = 'writing';
                    $c['deadline'] = $now + $this->writeTimeout;
                }

                $chunk = substr($c['bytes'], $c['offset'], 8192);
                $written = $chunk === '' ? 0 : @fwrite($socket, $chunk);
                if ($written === false) {
                    $results[$key] = $this->finish($c, false, 'write failed (connection lost)', $start);
                    unset($conns[$key]);

                    continue;
                }
                $c['offset'] += $written;
                if ($c['offset'] >= strlen($c['bytes'])) {
                    if ($readStatus) {
                        $c['state'] = 'reading';
                        $c['deadline'] = $now + $this->statusTimeout;
                    } else {
                        $results[$key] = $this->finish($c, true, null, $start);
                        unset($conns[$key]);
                    }
                }
                unset($c);
            }

            foreach ($r ?? [] as $socket) {
                $key = $this->keyOf($conns, $socket);
                if ($key === null) {
                    continue;
                }
                $byte = @fread($socket, 1);
                $status = $byte !== false && $byte !== '' ? ord($byte) : null;
                $results[$key] = $this->finish($conns[$key], true, null, $start, $status);
                unset($conns[$key]);
            }

            foreach ($conns as $key => $c) {
                if ($now >= $c['deadline']) {
                    $results[$key] = match ($c['state']) {
                        // No reply to the status request is normal for many printers: reachable, status unknown.
                        'reading' => $this->finish($c, true, null, $start),
                        'connecting' => $this->finish($c, false, 'connect: timed out', $start),
                        default => $this->finish($c, false, 'write: timed out (printer not accepting data)', $start),
                    };
                    unset($conns[$key]);
                }
            }
            $this->report($results, $reported, $onResult);
        }
        $this->report($results, $reported, $onResult);

        // Closing a socket that never connected blocks ~0.5 s on Windows (PHP waits for it to become
        // writable). Those are closed last, after every result is known, so they never delay a healthy printer.
        foreach ($this->deferredClose as $socket) {
            @fclose($socket);
        }
        $this->deferredClose = [];

        return $results;
    }

    /**
     * @param  array<string|int, SendResult>  $results
     * @param  array<string|int, true>  $reported
     */
    private function report(array $results, array &$reported, ?callable $onResult): void
    {
        if ($onResult === null) {
            return;
        }
        foreach ($results as $key => $result) {
            if (! isset($reported[$key])) {
                $reported[$key] = true;
                $onResult($key, $result);
            }
        }
    }

    /** @param array{socket: resource, offset: int} $c */
    private function finish(array $c, bool $ok, ?string $error, float $start, ?int $status = null): SendResult
    {
        $result = new SendResult($ok, $error, self::ms($start), $c['offset'], $status);
        if ($ok) {
            @fclose($c['socket']);
        } else {
            $this->deferredClose[] = $c['socket'];
        }

        return $result;
    }

    /** @param array<string|int, array{socket: resource}> $conns */
    private function keyOf(array $conns, mixed $socket): string|int|null
    {
        foreach ($conns as $key => $c) {
            if ($c['socket'] === $socket) {
                return $key;
            }
        }

        return null;
    }

    private static function ms(float $start): int
    {
        return (int) round((microtime(true) - $start) * 1000);
    }

    /** Reads the DLE EOT 4 reply: bits 5 and 6 set = paper roll end. */
    public static function paperOut(?int $statusByte): ?bool
    {
        if ($statusByte === null || ($statusByte & 0x93) !== 0x12) {
            return null; // no reply, or not a valid status byte
        }

        return ($statusByte & 0x60) === 0x60;
    }
}
