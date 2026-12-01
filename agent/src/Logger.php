<?php

namespace PiliAgent;

/** One log file per day in data/logs, kept 14 days. Never logs the token or ticket contents. */
final class Logger
{
    public function __construct(private readonly ?string $dir, private readonly bool $echo = false, private readonly string $name = 'agent')
    {
        if ($dir !== null && ! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
    }

    public function info(string $message): void
    {
        $this->write('INFO', $message);
    }

    public function warning(string $message): void
    {
        $this->write('WARN', $message);
    }

    public function error(string $message): void
    {
        $this->write('ERROR', $message);
    }

    private function write(string $level, string $message): void
    {
        $line = sprintf("%s %-5s %s\n", date('Y-m-d H:i:s'), $level, $message);
        if ($this->echo) {
            fwrite(STDOUT, $line);
        }
        if ($this->dir !== null) {
            @file_put_contents($this->dir.DIRECTORY_SEPARATOR.$this->name.'-'.date('Y-m-d').'.log', $line, FILE_APPEND | LOCK_EX);
        }
    }

    public function prune(int $days = 14): void
    {
        foreach (glob(($this->dir ?? '.').DIRECTORY_SEPARATOR.$this->name.'-*.log') ?: [] as $file) {
            if (filemtime($file) < time() - $days * 86400) {
                @unlink($file);
            }
        }
    }
}
