<?php

namespace PiliAgent\Discovery;

use Closure;

/**
 * Finds the printers this PC can reach, so a manager picks them in the app instead of typing names:
 * printers installed in Windows, and COM ports (USB-serial printers, Bluetooth printers paired with this PC).
 *
 * The look-up (agent/scripts/list-devices.ps1, about a second) runs in its own process in the background:
 * tick() starts it when due and picks up the answer on a later tick, so printing never waits for it.
 * Read-only: it never changes or prints anything.
 */
final class DeviceDiscovery
{
    /** @var array{printers: list<array<string, mixed>>, ports: list<array<string, mixed>>}|null */
    private ?array $devices = null;

    private ?string $foundAt = null;

    private float $nextRunAt = 0;

    /** A manager asked to look again; the next finished look-up answers it. */
    private bool $requested = false;

    /** The last look-up answered that request: the heartbeat says so once, so the app stops waiting. */
    private bool $answered = false;

    /** @var array{proc: resource, out: string, started: float, requested: bool}|null */
    private ?array $running = null;

    /** @var Closure(): list<string> */
    private Closure $command;

    /** @param (Closure(): list<string>)|null $command the process to run (tests replace it) */
    public function __construct(
        private readonly int $everySeconds = 60,
        private readonly float $timeout = 30.0,
        ?Closure $command = null,
    ) {
        $this->command = $command ?? fn () => [
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
            '-File', dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'list-devices.ps1',
        ];
    }

    public static function supported(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    /** Look again at the next tick (the manager pressed "Find printers"). */
    public function requestNow(): void
    {
        if (! $this->requested) {
            $this->requested = true;
            $this->nextRunAt = 0;
        }
    }

    /**
     * Starts a look-up when due, or collects a finished one. Never waits.
     *
     * @return bool true when a look-up a manager asked for just finished (send a heartbeat now)
     */
    public function tick(): bool
    {
        if ($this->running !== null) {
            $wasRequested = $this->running['requested'];
            $this->collect();
            if ($this->running === null && $wasRequested) {
                $this->answered = true;

                return true;
            }

            return false;
        }
        if (microtime(true) < $this->nextRunAt) {
            return false;
        }
        $this->nextRunAt = microtime(true) + $this->everySeconds;

        $out = tempnam(sys_get_temp_dir(), 'pili');
        if ($out === false) {
            return false;
        }
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $proc = @proc_open(($this->command)(), [0 => ['file', $null, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $null, 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if (! is_resource($proc)) {
            @unlink($out);

            return false;
        }
        $this->running = ['proc' => $proc, 'out' => $out, 'started' => microtime(true), 'requested' => $this->requested];
        $this->requested = false;

        return false;
    }

    /** Waits for a running look-up to finish (diagnostics: pili-agent devices). */
    public function wait(): void
    {
        while ($this->running !== null) {
            $this->collect();
            if ($this->running !== null) {
                usleep(100_000);
            }
        }
    }

    /**
     * What was found last, for the heartbeat. Null until the first look-up finished.
     *
     * @return array{printers: list<array<string, mixed>>, ports: list<array<string, mixed>>, found_at: string, answer?: true}|null
     */
    public function report(): ?array
    {
        if ($this->devices === null) {
            return null;
        }
        $report = [...$this->devices, 'found_at' => $this->foundAt];
        if ($this->answered) {
            $this->answered = false;
            $report['answer'] = true;
        }

        return $report;
    }

    private function collect(): void
    {
        $r = $this->running;
        $status = proc_get_status($r['proc']);
        if ($status['running']) {
            if (microtime(true) - $r['started'] < $this->timeout) {
                return;
            }
            proc_terminate($r['proc']);
        }
        proc_close($r['proc']);
        $this->running = null;

        $json = json_decode((string) @file_get_contents($r['out']), true);
        @unlink($r['out']);
        if (! is_array($json)) {
            return; // keep the last good answer
        }
        $this->devices = [
            'printers' => self::clean($json['printers'] ?? [], ['name', 'driver', 'port', 'via', 'status']),
            'ports' => self::clean($json['ports'] ?? [], ['port', 'via', 'name', 'address']),
        ];
        $this->foundAt = gmdate('c');
    }

    /**
     * PowerShell gives an object instead of a list when there is exactly one.
     *
     * @param  list<string>  $keys
     * @return list<array<string, mixed>>
     */
    private static function clean(mixed $rows, array $keys): array
    {
        if (! is_array($rows)) {
            return [];
        }
        if ($rows !== [] && ! array_is_list($rows)) {
            $rows = [$rows];
        }
        $out = [];
        foreach (array_slice($rows, 0, 50) as $row) {
            if (is_array($row)) {
                $out[] = array_map(fn ($v) => is_scalar($v) ? mb_substr((string) $v, 0, 120) : null, array_intersect_key($row + array_fill_keys($keys, null), array_flip($keys)));
            }
        }

        return $out;
    }
}
