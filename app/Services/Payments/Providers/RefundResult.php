<?php

namespace App\Services\Payments\Providers;

/** The provider accepted a refund request (still to be completed) or refused it. Accepted never means refunded. */
final readonly class RefundResult
{
    public function __construct(
        public bool $accepted,
        public ?string $message = null,
    ) {}
}
