<?php

namespace Tests\Agent;

/** Starts agent/bin/fake-printer on a free local port for a test, and reads what it received. */
final class FakePrinter
{
    /** @var resource */
    private $process;

    public readonly int $port;

    public readonly string $dir;

    /** @param list<string> $flags e.g. ['--paper-out'] */
    public function __construct(array $flags = [])
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pili-fake-printer-'.bin2hex(random_bytes(4));
        $command = [PHP_BINARY, dirname(__DIR__, 2).'/agent/bin/fake-printer', "--port={$this->port}", "--out={$this->dir}", ...$flags];
        $this->process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $ready = fgets($pipes[1]);
        if (! str_starts_with((string) $ready, 'READY')) {
            throw new \RuntimeException('Fake printer did not start: '.$ready.stream_get_contents($pipes[2]));
        }
    }

    /** @return list<string> texts of received tickets, oldest first (waits briefly for slow writes) */
    public function received(float $wait = 1.0): array
    {
        $deadline = microtime(true) + $wait;
        $files = [];
        do {
            $files = glob($this->dir.'/job-*.txt') ?: [];
            if ($files !== [] || microtime(true) > $deadline) {
                break;
            }
            usleep(50_000);
        } while (true);
        usleep(100_000);
        $files = glob($this->dir.'/job-*.txt') ?: [];
        sort($files);

        return array_map('file_get_contents', $files);
    }

    /** @return list<string> */
    public function receivedRaw(): array
    {
        $files = glob($this->dir.'/job-*.bin') ?: [];
        sort($files);

        return array_map('file_get_contents', $files);
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function __destruct()
    {
        $this->stop();
    }

    /** A port where nothing listens (connection refused at once). */
    public static function closedPort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        return $port;
    }
}
