<?php

namespace App\Services\Payments;

use App\Exceptions\PosConflict;
use App\Models\Bill;
use App\Models\Payment;
use App\Models\ProviderTransaction;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Billing\PaymentService;
use App\Services\Payments\Providers\ProviderRegistry;
use App\Services\Payments\Providers\ProviderStatus;
use App\Services\Payments\Providers\ProviderUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Automatic MoMo (MTN) and card (Pesapal) payments, built on PaymentService:
 *
 * 1. PaymentService::record() validates the bill, the balance, the shift and the client UUID, and creates the
 *    PENDING payment; in the same database transaction a provider transaction gets a fresh merchant reference.
 * 2. The request is sent to the provider (outside the database transaction).
 * 3. The payment stays pending. Only ProviderVerifier, after a status query, confirms or fails it.
 *
 * A retried cashier request (same client UUID) returns the same payment and never sends a second request.
 */
final class ElectronicPayments
{
    /** The cashier's "Check now" asks the provider at most this often per payment. */
    private const CHECK_THROTTLE_SECONDS = 5;

    public function __construct(
        private readonly PaymentService $payments,
        private readonly ProviderRegistry $providers,
        private readonly ProviderVerifier $verifier,
        private readonly AuditLogger $audit,
    ) {}

    /** Is this payment method handled by a provider right now? */
    public function automatic(string $method): bool
    {
        return $this->providers->forMethod($method) !== null;
    }

    /**
     * @param  array{method: string, amount: int, tip?: int, payer_phone?: ?string, payer_email?: ?string, client_uuid: string}  $data
     * @return array{0: Payment, 1: bool}
     */
    public function initiate(User $actor, Bill $bill, array $data): array
    {
        $provider = $this->providers->forMethod($data['method']) ?? throw PosConflict::because('provider_unavailable');
        $phone = $this->msisdn($data['payer_phone'] ?? null);
        if ($data['method'] === 'momo' && $phone === null) {
            throw ValidationException::withMessages(['payer_phone' => __('pos.payments.phone_required')]);
        }
        if ($data['method'] === 'card' && $phone === null && blank($data['payer_email'] ?? null)) {
            throw ValidationException::withMessages(['payer_phone' => __('pos.payments.contact_required')]);
        }

        [$payment, $created] = $this->payments->record($actor, $bill, [...$data, 'payer_phone' => $phone, 'provider_reference' => null],
            function (Payment $payment) use ($provider, $phone) {
                ProviderTransaction::create([
                    'payment_id' => $payment->id,
                    'provider' => $provider->key(),
                    'environment' => $provider->environment(),
                    'merchant_reference' => (string) Str::uuid(), // MTN requires a UUID v4 X-Reference-Id
                    'amount' => $payment->amount,
                    'currency' => $provider->currency(),
                    'payer' => $phone,
                    'state' => 'created',
                    'next_check_at' => now()->addSeconds(30),
                ]);
            });
        if (! $created) {
            return [$payment, false];
        }

        $transaction = ProviderTransaction::where('payment_id', $payment->id)->firstOrFail();
        $label = $bill->label();
        try {
            $result = $provider->submit($transaction, ['description' => __('pos.payments.description', ['bill' => $label]), 'payer' => $phone, 'email' => $data['payer_email'] ?? null]);
        } catch (ProviderUnavailable $e) {
            // Unknown outcome: MTN may have received it (the poll will tell); Pesapal never gave a payment page, so
            // nobody can pay it — the poll fails it once it has no tracking id.
            $transaction->forceFill(['state' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 255), 'next_check_at' => now()->addSeconds(20)])->save();
            $this->audit->record('payment.provider_unreachable', $transaction, null, ['error' => $transaction->last_error], ['payment_id' => $payment->id], $actor);

            return [$payment->refresh(), true];
        }

        if (! $result->accepted) {
            $transaction->forceFill(['state' => 'failed', 'reason' => $result->reason, 'next_check_at' => null])->save();
            $this->payments->fail(null, $payment, mb_substr('Provider refused: '.($result->reason ?? ''), 0, 255), 'provider');
            $this->audit->record('payment.provider_refused', $transaction, null, ['reason' => $result->reason], ['payment_id' => $payment->id], $actor);

            return [$payment->refresh(), true];
        }

        $transaction->forceFill([
            'state' => 'pending',
            'provider_reference' => $result->providerReference,
            'redirect_url' => $result->redirectUrl,
            'next_check_at' => now()->addSeconds(20),
        ])->save();
        $this->audit->record('payment.provider_requested', $transaction, null,
            ['provider' => $transaction->provider, 'environment' => $transaction->environment, 'amount' => $transaction->amount, 'currency' => $transaction->currency],
            ['payment_id' => $payment->id, 'bill' => $label], $actor);

        return [$payment->refresh(), true];
    }

    /** The cashier's "Check now": a fresh status query (throttled). */
    public function check(Payment $payment): Payment
    {
        $transaction = ProviderTransaction::where('payment_id', $payment->id)->first() ?? throw PosConflict::because('provider_managed');
        if (! $transaction->last_checked_at || $transaction->last_checked_at->lt(now()->subSeconds(self::CHECK_THROTTLE_SECONDS))) {
            $this->verifier->verify($transaction, 'cashier');
        }

        return $payment->refresh();
    }

    /**
     * Calls off a provider payment. The provider is asked first: money that already arrived is applied, never
     * cancelled. If the customer approves later anyway, the success opens an incident instead of a payment.
     */
    public function cancel(User $actor, Payment $payment): Payment
    {
        $transaction = ProviderTransaction::where('payment_id', $payment->id)->firstOrFail();
        $provider = $this->providers->byKey($transaction->provider);
        try {
            $status = $provider->status($transaction);
        } catch (ProviderUnavailable) {
            throw PosConflict::because('provider_unreachable_cannot_cancel');
        }
        if (in_array($status->state, [ProviderStatus::SUCCESSFUL, ProviderStatus::FAILED, ProviderStatus::REVERSED], true)) {
            $this->verifier->apply($transaction, $status, 'cancel');
            if ($payment->refresh()->status === 'confirmed') {
                throw PosConflict::because('payment_already_received');
            }

            return $payment;
        }
        try {
            $provider->cancel($transaction);
        } catch (ProviderUnavailable) {
            // Best effort: the payment is cancelled on our side either way, and a late success becomes an incident.
        }

        return DB::transaction(function () use ($actor, $payment, $transaction) {
            $cancelled = $this->payments->cancel($actor, $payment);
            ProviderTransaction::query()->whereKey($transaction->id)->update(['next_check_at' => now()->addMinutes(2)]);

            return $cancelled;
        });
    }

    /** Rwanda numbers in the international form the providers expect: 2507XXXXXXXX. */
    public function msisdn(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '07') && strlen($digits) === 10) {
            $digits = '250'.substr($digits, 1);
        } elseif (str_starts_with($digits, '7') && strlen($digits) === 9) {
            $digits = '250'.$digits;
        }

        return preg_match('/^\d{11,15}$/', $digits) ? $digits : null;
    }
}
