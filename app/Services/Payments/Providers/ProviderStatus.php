<?php

namespace App\Services\Payments\Providers;

/**
 * A provider's answer about one transaction, mapped to one internal vocabulary. Mapping only: it never
 * changes a payment by itself (ProviderVerifier decides, PaymentService applies).
 */
final readonly class ProviderStatus
{
    public const SUCCESSFUL = 'successful';

    public const FAILED = 'failed';

    public const PENDING = 'pending';

    public const REVERSED = 'reversed';

    public const NOT_FOUND = 'not_found';

    /** @param array<string, mixed> $evidence sanitised fields worth keeping (never tokens or keys) */
    public function __construct(
        public string $state,
        public string $providerStatus,
        public ?int $amount = null,
        public ?string $currency = null,
        public ?string $financialReference = null,
        public ?string $merchantReference = null,
        public ?string $reason = null,
        public ?string $paymentMethod = null,
        public array $evidence = [],
    ) {}
}
