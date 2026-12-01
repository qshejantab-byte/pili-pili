<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\ProviderRefund;
use App\Models\ProviderTransaction;

/** How payments, provider attempts and refunds are shown to staff (never secrets, never raw provider bodies). */
final class PaymentView
{
    /** Provider-managed payments stay pending until verified; others show "expired" once their 15 minutes pass. */
    public static function status(Payment $p): string
    {
        $managed = $p->relationLoaded('providerTransaction') ? $p->providerTransaction !== null : ProviderTransaction::where('payment_id', $p->id)->exists();

        return $p->status === 'pending' && ! $managed && $p->expires_at?->isPast() ? 'expired' : $p->status;
    }

    /** A pending payment reserves its amount: on the timer, or until the provider answers. */
    public static function reserves(Payment $p): bool
    {
        return $p->status === 'pending' && (self::status($p) === 'pending');
    }

    /** @return array<string, mixed>|null */
    public static function provider(Payment $p): ?array
    {
        $t = $p->relationLoaded('providerTransaction') ? $p->providerTransaction : ProviderTransaction::where('payment_id', $p->id)->first();
        if (! $t) {
            return null;
        }

        return [
            'name' => $t->provider, 'environment' => $t->environment, 'state' => $t->state, 'provider_status' => $t->provider_status,
            'merchant_reference' => $t->merchant_reference, 'provider_reference' => $t->provider_reference, 'financial_reference' => $t->financial_reference,
            'amount' => $t->amount, 'currency' => $t->currency, 'payment_method' => $t->payment_method,
            // The payment page link only while it can still be used.
            'redirect_url' => $p->status === 'pending' ? $t->redirect_url : null,
            'reason' => $t->reason, 'last_error' => $t->last_error, 'checks' => $t->checks,
            'last_checked_at' => $t->last_checked_at?->toIso8601String(), 'notified_at' => $t->notified_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function refund(PaymentReversal $r, ProviderRefunds $refunds): array
    {
        $request = ProviderRefund::where('payment_reversal_id', $r->id)->first();

        return [
            'provider_refund' => $request ? ['state' => $request->state, 'message' => $request->provider_message, 'requested_at' => $request->created_at->toIso8601String()] : null,
            'auto_refund_blocker' => in_array($r->refund_status, PaymentReversal::REFUND_OPEN, true) && $r->method !== 'cash' ? $refunds->blocker($r) : null,
        ];
    }
}
