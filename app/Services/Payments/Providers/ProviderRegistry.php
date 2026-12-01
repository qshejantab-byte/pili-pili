<?php

namespace App\Services\Payments\Providers;

/** Which provider handles which payment method: MoMo → MTN MoMo, Card → Pesapal. */
final class ProviderRegistry
{
    public function __construct(
        private readonly MtnMomoProvider $mtn,
        private readonly PesapalProvider $pesapal,
    ) {}

    public function forMethod(string $method): ?PaymentProvider
    {
        $provider = match ($method) {
            'momo' => $this->mtn,
            'card' => $this->pesapal,
            default => null,
        };

        return $provider?->ready() ? $provider : null;
    }

    public function byKey(string $key): PaymentProvider
    {
        return match ($key) {
            'mtn_momo' => $this->mtn,
            'pesapal' => $this->pesapal,
        };
    }

    /** @return array{momo: bool, card: bool} which methods are automatic right now */
    public function automatic(): array
    {
        return ['momo' => $this->mtn->ready(), 'card' => $this->pesapal->ready()];
    }
}
