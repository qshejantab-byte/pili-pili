<?php

namespace PiliAgent\Transport;

use Closure;

/**
 * Prints on printers connected to this PC rather than the network:
 *   usb_spooler       a USB printer installed in Windows (address = its Windows printer name), raw bytes through the Windows queue;
 *   usb_serial        a USB printer that shows up as a COM port (address = COM3);
 *   bluetooth_serial  a Bluetooth printer paired with this PC, through its outgoing COM port (address = COM5).
 *
 * Each ticket is printed by its own short-lived process with a time limit, so all printers work at the same time
 * and a printer that is off (a Bluetooth connection attempt can take many seconds) never delays the others.
 */
final class LocalPorts
{
    public const TRANSPORTS = ['usb_spooler', 'usb_serial', 'bluetooth_serial'];

    /** @var Closure(array<string, mixed>, string): list<string> */
    private Closure $command;

    /**
     * @param  float  $spoolerWait  seconds a ticket may wait in the Windows queue before it counts as not printed
     * @param  float  $serialTimeout  seconds to open a COM port and write a ticket
     * @param  (Closure(array<string, mixed>, string): list<string>)|null  $command  the process to start for a task (tests replace it)
     */
    public function __construct(
        private readonly float $spoolerWait = 20.0,
        private readonly float $serialTimeout = 20.0,
        ?Closure $command = null,
    ) {
        $this->command = $command ?? $this->defaultCommand(...);
    }

    /** @param array<string, mixed> $task */
    public static function isLocal(array $task): bool
    {
        return in_array($task['transport'] ?? 'network', self::TRANSPORTS, true);
    }

    /**
     * Starts one process per task and returns at once.
     *
     * @param  array<string|int, array{transport: string, address: string, baud_rate?: ?int, bytes: string}>  $tasks
     * @return array<string|int, array<string, mixed>> running work for wait()
     */
    public function start(array $tasks): array
    {
        $running = [];
        foreach ($tasks as $key => $task) {
            $started = microtime(true);
            $in = tempnam(sys_get_temp_dir(), 'pili');
            $out = tempnam(sys_get_temp_dir(), 'pili');
            if ($in === false || $out === false || file_put_contents($in, $task['bytes']) === false) {
                $running[$key] = ['result' => new SendResult(false, 'cannot write a temporary file'), 'files' => array_filter([$in, $out])];

                continue;
            }
            $proc = @proc_open(($this->command)($task, $in), [0 => ['file', $in, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out, 'a']], $pipes, null, null, ['bypass_shell' => true]);
            if (! is_resource($proc)) {
                $running[$key] = ['result' => new SendResult(false, 'cannot start the print process'), 'files' => [$in, $out]];

                continue;
            }
            $limit = $task['transport'] === 'usb_spooler' ? $this->spoolerWait + 15 : $this->serialTimeout;
            $running[$key] = ['proc' => $proc, 'files' => [$in, $out], 'started' => $started, 'deadline' => $started + $limit, 'task' => $task];
        }

        return $running;
    }

    /**
     * Waits for the processes started by start(). Calls $onResult as soon as each printer is done.
     *
     * @param  array<string|int, array<string, mixed>>  $running
     * @param  (callable(string|int, SendResult): void)|null  $onResult
     * @return array<string|int, SendResult>
     */
    public function wait(array $running, ?callable $onResult = null): array
    {
        $results = [];
        while ($running !== []) {
            foreach ($running as $key => $r) {
                $result = $r['result'] ?? $this->poll($r);
                if ($result === null) {
                    continue;
                }
                foreach ($r['files'] as $file) {
                    @unlink($file);
                }
                unset($running[$key]);
                $results[$key] = $result;
                if ($onResult) {
                    $onResult($key, $result);
                }
            }
            if ($running !== []) {
                usleep(50_000);
            }
        }

        return $results;
    }

    /**
     * @param  array<string|int, array<string, mixed>>  $tasks
     * @return array<string|int, SendResult>
     */
    public function send(array $tasks, ?callable $onResult = null): array
    {
        return $this->wait($this->start($tasks), $onResult);
    }

    /** @param array<string, mixed> $r */
    private function poll(array $r): ?SendResult
    {
        $status = proc_get_status($r['proc']);
        $elapsed = (int) round((microtime(true) - $r['started']) * 1000);
        $serial = $r['task']['transport'] !== 'usb_spooler';

        if ($status['running']) {
            if (microtime(true) < $r['deadline']) {
                return null;
            }
            proc_terminate($r['proc']);
            proc_close($r['proc']);

            // A COM write cut off part way may have printed part of the ticket.
            return new SendResult(false, ($serial ? 'no answer from '.$r['task']['address'].' (printer off or out of range?)' : 'the Windows print queue did not answer').' after '.round($elapsed / 1000).' s', $elapsed, $serial ? 1 : 0);
        }
        proc_close($r['proc']);

        $code = (int) $status['exitcode'];
        if ($code === 0) {
            return new SendResult(true, null, $elapsed, strlen($r['task']['bytes']));
        }
        $output = trim((string) @file_get_contents($r['files'][1]));
        $lines = preg_split('/\R/', $output) ?: [];
        $reason = trim((string) end($lines)) ?: "print process ended with code {$code}";

        return new SendResult(false, mb_substr($reason, 0, 240), $elapsed, $code === SerialPort::EXIT_PARTIAL ? 1 : 0);
    }

    /**
     * @param  array<string, mixed>  $task
     * @return list<string>
     */
    private function defaultCommand(array $task, string $file): array
    {
        if ($task['transport'] === 'usb_spooler') {
            return [
                'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
                '-File', dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'raw-print.ps1',
                '-Printer', (string) $task['address'], '-Path', $file, '-WaitSeconds', (string) (int) $this->spoolerWait,
            ];
        }

        return [
            PHP_BINARY, dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'pili-agent',
            'serial-write', (string) $task['address'], $file, ...(empty($task['baud_rate']) ? [] : [(string) (int) $task['baud_rate']]),
        ];
    }
}
