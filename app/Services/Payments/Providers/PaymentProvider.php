<?php

namespace App\Services\Payments\Providers;

use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\ProviderTransaction;

/**
 * One external payment provider. Implementations only talk to the provider and map its answers; they never
 * change internal payment state.
 */
interface PaymentProvider
{
    /** mtn_momo | pesapal */
    public function key(): string;

    /** Configured, switched on, and allowed to run in its environment. */
    public function ready(): bool;

    /** sandbox | production */
    public function environment(): string;

    public function currency(): string;

    /**
     * Sends the payment request. Returns accepted/refused; throws ProviderUnavailable when the outcome is unknown.
     *
     * @param  array{description: string, payer?: ?string, email?: ?string}  $context
     */
    public function submit(ProviderTransaction $transaction, array $context): SubmitResult;

    /** Asks the provider for the transaction's real status. Throws ProviderUnavailable when it cannot tell. */
    public function status(ProviderTransaction $transaction): ProviderStatus;

    /** Why this reversal cannot be refunded through the provider, or null when it can. */
    public function refundBlocker(Payment $payment, ProviderTransaction $transaction, PaymentReversal $reversal): ?string;

    public function refund(Payment $payment, ProviderTransaction $transaction, PaymentReversal $reversal): RefundResult;

    /** Best-effort cancellation of an unpaid request; false when the provider has no such operation. */
    public function cancel(ProviderTransaction $transaction): bool;
}
