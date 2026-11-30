<?php

namespace PiliAgent\Transport;

final readonly class SendResult
{
    public function __construct(
        public bool $ok,
        public ?string $error = null,
        public int $elapsedMs = 0,
        /** Bytes the operating system accepted. A partial write means the ticket may be half printed. */
        public int $bytesWritten = 0,
        /** For health probes: the reply to the ESC/POS paper-status request, if the printer answered. */
        public ?int $statusByte = null,
    ) {}
}
