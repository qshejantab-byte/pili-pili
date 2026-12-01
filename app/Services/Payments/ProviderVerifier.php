<?php

namespace App\Services\Payments;

use App\Exceptions\PosConflict;
use App\Models\Bill;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProviderTransaction;
use App\Models\ReconciliationIncident;
use App\Services\AuditLogger;
use App\Services\Billing\PaymentService;
use App\Services\Payments\Providers\ProviderRegistry;
use App\Services\Payments\Providers\ProviderStatus;
use App\Services\Payments\Providers\ProviderUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns a provider's verified answer into the right internal transition. Every path ends here: the MTN
 * callback, the Pesapal IPN, the customer's browser return, the cashier's "Check now" and the scheduled
 * reconciliation. None of them is trusted on its own: each one only triggers a fresh status query.
 *
 * Rules:
 * - SUCCESSFUL confirms the payment only when the provider's reference, amount and currency match the attempt
 *   exactly. A mismatch opens an incident and leaves the payment pending (it still blocks the day close).
 * - FAILED fails a pending payment. It never touches a confirmed one (that is an incident).
 * - A success reported for a payment we already failed or cancelled is never applied silently: incident.
 * - PENDING / INVALID / unknown answers change nothing but the next check time.
 * - All changes happen under row locks (order → bill → payment → provider transaction), so concurrent
 *   callbacks, polls and workers apply a result once. A duplicate answer is a no-op.
 */
final class ProviderVerifier
{
    /** MTN: a request MTN never received is reported as not found; after this long it cannot be paid. */
    private const NOT_FOUND_GRACE_MINUTES = 10;

    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly PaymentService $payments,
        private readonly AuditLogger $audit,
    ) {}

    /** Queries the provider and applies the answer. Returns the transaction as it now stands. */
    public function verify(ProviderTransaction $transaction, string $trigger): ProviderTransaction
    {
        $provider = $this->providers->byKey($transaction->provider);
        try {
            $status = $provider->status($transaction);
        } catch (ProviderUnavailable $e) {
            $this->noteError($transaction, $e->getMessage());

            return $transaction->refresh();
        }

        return $this->apply($transaction, $status, $trigger);
    }

    public function apply(ProviderTransaction $transaction, ProviderStatus $status, string $trigger): ProviderTransaction
    {
        return DB::transaction(function () use ($transaction, $status, $trigger) {
            $payment = Payment::query()->findOrFail($transaction->payment_id);
            Order::query()->lockForUpdate()->findOrFail($payment->order_id);
            Bill::query()->lockForUpdate()->findOrFail($payment->bill_id);
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $t = ProviderTransaction::query()->lockForUpdate()->findOrFail($transaction->id);

            $t->forceFill([
                'provider_status' => $status->providerStatus,
                'checks' => $t->checks + 1,
                'last_checked_at' => now(),
                'next_check_at' => $this->nextCheck($t),
                'last_error' => null,
                'last_response' => [...$status->evidence, 'trigger' => $trigger],
                'payment_method' => $t->payment_method ?? $status->paymentMethod,
            ]);

            $final = in_array($t->state, ProviderTransaction::FINAL, true) ? $t->state : null;
            $same = [ProviderStatus::SUCCESSFUL => 'successful', ProviderStatus::FAILED => 'failed', ProviderStatus::REVERSED => 'reversed'][$status->state] ?? null;
            if ($final && $same !== $final && ! ($final === 'successful' && $same === 'reversed')) {
                // The provider now contradicts an answer it gave before (or a stale answer arrived out of order).
                // Keep both and let a person look; never flip a settled state.
                if ($same !== null) {
                    $this->incident($t, $payment, 'status_conflict', ['was' => $final, 'reported' => $status->evidence, 'trigger' => $trigger]);
                }
                $t->next_check_at = null;
                $t->save();

                return $t;
            }

            match ($status->state) {
                ProviderStatus::SUCCESSFUL => $this->succeeded($t, $payment, $status, $trigger),
                ProviderStatus::FAILED => $this->failed($t, $payment, $status, $trigger),
                ProviderStatus::REVERSED => $this->reversed($t, $payment, $status),
                ProviderStatus::NOT_FOUND => $this->notFound($t, $payment, $trigger),
                default => $this->stillPending($t, $payment),
            };
            $t->save();

            return $t;
        });
    }

    private function succeeded(ProviderTransaction $t, Payment $payment, ProviderStatus $status, string $trigger): void
    {
        $evidence = ['expected' => ['reference' => $t->merchant_reference, 'amount' => $t->amount, 'currency' => $t->currency], 'reported' => $status->evidence];
        $mismatch = match (true) {
            $status->merchantReference !== null && $status->merchantReference !== $t->merchant_reference => 'reference_mismatch',
            $status->amount !== $t->amount => 'amount_mismatch',
            $status->currency !== $t->currency => 'currency_mismatch',
            blank($status->financialReference) => 'reference_mismatch',
            default => null,
        };
        if ($mismatch) {
            $t->state = 'mismatch';
            $t->next_check_at = null; // a person decides; polling cannot fix it
            $this->incident($t, $payment, $mismatch, $evidence);

            return;
        }

        $usedElsewhere = ProviderTransaction::query()->where('provider', $t->provider)->where('financial_reference', $status->financialReference)
            ->whereKeyNot($t->id)->exists();
        if ($usedElsewhere) {
            // The provider's transaction id already settled another payment: never counted twice.
            $t->state = 'mismatch';
            $t->next_check_at = null;
            $this->incident($t, $payment, 'duplicate_reference', $evidence);

            return;
        }

        $t->state = 'successful';
        $t->financial_reference ??= $status->financialReference;
        $t->next_check_at = null;
        if ($payment->status === 'confirmed') {
            return; // duplicate callback, poll or IPN: already applied once
        }
        if (in_array($payment->status, ['failed', 'cancelled'], true)) {
            // Money arrived for a payment we had closed. Never applied silently: a person decides.
            $this->incident($t, $payment, 'late_success', $evidence + ['payment_status' => $payment->status]);

            return;
        }
        try {
            $this->payments->confirm(null, $payment, (string) $status->financialReference, 'provider');
            $this->audit->record('payment.provider_verified', $t, null, ['state' => 'successful', 'financial_reference' => $t->financial_reference],
                ['provider' => $t->provider, 'trigger' => $trigger, 'payment_id' => $payment->id]);
        } catch (PosConflict $e) {
            // The bill has no room left for it (e.g. paid meanwhile in cash): the customer paid twice.
            $this->incident($t, $payment, 'late_success_no_room', $evidence + ['conflict' => $e->getMessage()]);
        } catch (ValidationException) {
            // The provider's transaction id already settled another payment: never counted twice.
            $t->state = 'mismatch';
            $this->incident($t, $payment, 'duplicate_reference', $evidence);
        }
    }

    private function failed(ProviderTransaction $t, Payment $payment, ProviderStatus $status, string $trigger): void
    {
        $t->state = 'failed';
        $t->reason = $status->reason;
        $t->next_check_at = null;
        if (in_array($payment->status, ['pending', 'expired'], true)) {
            $this->payments->fail(null, $payment, mb_substr('Provider: '.($status->reason ?? $status->providerStatus), 0, 255), 'provider');
        } elseif ($payment->status === 'confirmed') {
            $this->incident($t, $payment, 'status_conflict', ['reported' => $status->evidence, 'payment_status' => 'confirmed', 'trigger' => $trigger]);
        }
    }

    private function reversed(ProviderTransaction $t, Payment $payment, ProviderStatus $status): void
    {
        $previous = $t->getOriginal('state');
        $t->state = 'reversed';
        $t->next_check_at = null;
        if (in_array($payment->status, ['pending', 'expired'], true)) {
            $this->payments->fail(null, $payment, 'Provider: reversed before settlement', 'provider');

            return;
        }
        // A confirmed payment reversed at the provider: either our own refund request (ProviderRefunds settles it)
        // or a reversal nobody asked for, which a person must look at.
        if ($payment->status === 'confirmed' && $previous === 'successful' && ! $payment->reversals()->whereIn('refund_status', ['refund_requested'])->exists()) {
            $this->incident($t, $payment, 'provider_reversed', ['reported' => $status->evidence]);
        }
    }

    private function notFound(ProviderTransaction $t, Payment $payment, string $trigger): void
    {
        // Never received by the provider (e.g. the request timed out before reaching it): nobody can pay it.
        if ($t->created_at->lt(now()->subMinutes(self::NOT_FOUND_GRACE_MINUTES)) && in_array($payment->status, ['pending', 'expired'], true)) {
            $t->state = 'failed';
            $t->reason = 'Not received by the provider';
            $t->next_check_at = null;
            $this->payments->fail(null, $payment, 'Provider: request not received', 'provider');
        }
    }

    private function stillPending(ProviderTransaction $t, Payment $payment): void
    {
        if (in_array($t->state, ['created', 'submitted', 'error'], true)) {
            $t->state = 'pending';
        }
        if (in_array($payment->status, ['failed', 'cancelled'], true)) {
            return; // closed on our side; a later success will open an incident
        }
        if ($t->created_at->lt(now()->subMinutes((int) config('payments.stuck_after_minutes')))) {
            $this->incident($t, $payment, 'stuck_pending', ['provider_status' => $t->provider_status, 'since' => $t->created_at->toIso8601String()]);
        }
    }

    /** @param array<string, mixed> $evidence */
    private function incident(ProviderTransaction $t, Payment $payment, string $kind, array $evidence): void
    {
        $incident = ReconciliationIncident::firstOrCreate(
            ['provider_transaction_id' => $t->id, 'kind' => $kind],
            ['provider' => $t->provider, 'payment_id' => $payment->id, 'reference' => $t->provider_reference ?? $t->merchant_reference, 'evidence' => $evidence, 'status' => 'open'],
        );
        if ($incident->wasRecentlyCreated) {
            $this->audit->record('payment.incident_opened', $incident, null, ['kind' => $kind], ['provider' => $t->provider, 'payment_id' => $payment->id]);
        }
    }

    private function noteError(ProviderTransaction $t, string $message): void
    {
        ProviderTransaction::query()->whereKey($t->id)->update([
            'last_error' => mb_substr($message, 0, 255),
            'last_checked_at' => now(),
            'next_check_at' => $this->nextCheck($t),
            'checks' => DB::raw('checks + 1'),
        ]);
    }

    private function nextCheck(ProviderTransaction $t)
    {
        $backoff = config('payments.poll_backoff');

        return now()->addSeconds($backoff[min($t->checks, count($backoff) - 1)]);
    }
}
