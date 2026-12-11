<?php

namespace PiliAgent\Transport;

use RuntimeException;

/** A write that stopped part way: part of the ticket may be on paper. */
final class PartialWrite extends RuntimeException
{
    public function __construct(string $message, public readonly int $bytesWritten)
    {
        parent::__construct($message);
    }
}
