<?php

namespace App\Services\Payments\Providers;

/** The provider accepted (or definitely refused) a payment request. Accepted never means paid. */
final readonly class SubmitResult
{
    public function __construct(
        public bool $accepted,
        public ?string $providerReference = null,
        public ?string $redirectUrl = null,
        public ?string $reason = null,
    ) {}
}
