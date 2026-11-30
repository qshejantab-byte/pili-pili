<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The request is valid but the record is in the wrong state for it (409), e.g. adding to an order
 * that another device just closed. `code` lets the app react (reload, show a message).
 */
class PosConflict extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function because(string $reason, array $replace = []): self
    {
        return new self($reason, __("pos.conflict.{$reason}", $replace));
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->reason], 409);
    }
}
