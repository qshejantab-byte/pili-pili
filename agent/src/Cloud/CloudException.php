<?php

namespace PiliAgent\Cloud;

final class CloudException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly ?string $reason = null)
    {
        parent::__construct($message);
    }

    /** Network problems and server errors are worth retrying; a refusal (4xx) is not. */
    public function retryable(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 500;
    }
}
