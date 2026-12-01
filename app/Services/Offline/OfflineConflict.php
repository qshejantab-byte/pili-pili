<?php

namespace App\Services\Offline;

use RuntimeException;

/** An offline operation that cannot be applied safely as it is; it is kept for a manager (see OfflineReplay). */
final class OfflineConflict extends RuntimeException
{
    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }
}
