<?php

namespace PiliAgent\Offline;

use RuntimeException;

/** A refusal the device shows to the user: a stable code (translated by the app), a message and an HTTP status. */
final class OfflineError extends RuntimeException
{
    public function __construct(public readonly string $codeName, string $message, public readonly int $status = 409, public readonly ?string $field = null)
    {
        parent::__construct($message);
    }
}
