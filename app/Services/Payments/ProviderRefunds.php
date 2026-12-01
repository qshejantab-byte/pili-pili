<?php

namespace App\Services\Payments;

use App\Exceptions\PosConflict;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\ProviderRefund;
use App\Models\ProviderTransaction;
use App\Models\ReconciliationIncident;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Billing\PaymentService;
use App\Services\Payments\Providers\ProviderRegistry;
use App\Services\Payments\Providers\ProviderStatus;
use App\Services\Payments\Providers\ProviderUnavailable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Sends the money of a MoMo/card reversal back through the provider, where the provider allows it.
 *
 * The internal reversal (PaymentService::reverse) is the accounting fact and is never undone. This class only
 * moves its refund_status: refund_due → refund_requested (the provider accepted the request — NOT refunded)
 * → refunded (the provider's status shows the money went back) or refund_failed (refused). Anything the provider
 * cannot do (MTN refunds, a second Pesapal refund, a partial mobile-money refund…) stays due and is settled by
 * hand with its reference.
 */
final class ProviderRefunds
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly PaymentService $payments,
        private readonly AuditLogger $audit,
    ) {}

    /** Why this reversal cannot be refunded automatically, or null when it can. */
    public function blocker(PaymentReversal $reversal): ?string
    {
        if ($reversal->refund_status !== 'refund_due') {
            return 'not_due';
        }
        $transaction = ProviderTransaction::where('payment_id', $reversal->payment_id)->first();
        if (! $transaction) {
            return 'not_provider_payment';
        }
        $provider = $this->providers->byKey($transaction->provider);
        if (! $provider->ready()) {
            return 'provider_not_configured';
        }

        return $provider->refundBlocker(Payment::findOrFail($reversal->payment_id), $transaction, $reversal);
    }

    public function request(User $actor, PaymentReversal $reversal): PaymentReversal
    {
        // 1. Claim the refund: the unique keys (one request per reversal; one per Pesapal payment) stop a
        //    concurrent or repeated click from sending a second request.
        try {
            [$request, $transaction] = DB::transaction(function () use ($actor, $reversal) {
                $reversal = PaymentReversal::query()->lockForUpdate()->findOrFail($reversal->id);
                if ($why = $this->blocker($reversal)) {
                    throw PosConflict::because('refund_not_possible', ['reason' => __("pos.payments.refund_blockers.{$why}")]);
                }
                $transaction = ProviderTransaction::where('payment_id', $reversal->payment_id)->firstOrFail();
                $request = ProviderRefund::create([
                    'payment_reversal_id' => $reversal->id, 'payment_id' => $reversal->payment_id, 'provider' => $transaction->provider,
                    'amount' => $reversal->amount, 'state' => 'requested', 'requested_by' => $actor->id,
                ]);
                $reversal->forceFill(['refund_status' => 'refund_requested'])->save();

                return [$request, $transaction];
            });
        } catch (UniqueConstraintViolationException) {
            throw PosConflict::because('refund_not_possible', ['reason' => __('pos.payments.refund_blockers.one_refund_only')]);
        }

        // 2. Send it (outside the database transaction).
        $provider = $this->providers->byKey($transaction->provider);
        $payment = Payment::findOrFail($reversal->payment_id);
        try {
            $result = $provider->refund($payment, $transaction, $reversal->refresh());
        } catch (ProviderUnavailable $e) {
            // Unknown outcome. Pesapal allows a single request, so it is not sent again: a person checks the
            // provider's portal and records the result.
            ReconciliationIncident::firstOrCreate(
                ['provider_transaction_id' => $transaction->id, 'kind' => 'refund_unverified'],
                ['provider' => $transaction->provider, 'payment_id' => $payment->id, 'reference' => $transaction->financial_reference,
                    'evidence' => ['reversal_id' => $reversal->id, 'amount' => $reversal->amount, 'error' => $e->getMessage()], 'status' => 'open'],
            );
            $request->forceFill(['provider_message' => mb_substr('No answer: '.$e->getMessage(), 0, 255)])->save();
            $this->audit->record('payment.refund_requested', $reversal, ['refund_status' => 'refund_due'], ['refund_status' => 'refund_requested', 'answer' => 'unknown'], ['provider' => $transaction->provider], $actor);

            return $reversal->refresh();
        }

        DB::transaction(function () use ($actor, $reversal, $request, $result, $transaction) {
            $request = ProviderRefund::query()->lockForUpdate()->findOrFail($request->id);
            $reversal = PaymentReversal::query()->lockForUpdate()->findOrFail($reversal->id);
            if ($result->accepted) {
                $request->forceFill(['provider_message' => $result->message])->save();
                $this->audit->record('payment.refund_requested', $reversal, ['refund_status' => 'refund_due'], ['refund_status' => 'refund_requested'],
                    ['provider' => $transaction->provider, 'message' => $result->message], $actor);
            } else {
                $request->forceFill(['state' => 'failed', 'provider_message' => $result->message])->save();
                $reversal->forceFill(['refund_status' => 'refund_failed'])->save();
                $this->audit->record('payment.refund_failed', $reversal, ['refund_status' => 'refund_requested'], ['refund_status' => 'refund_failed'],
                    ['provider' => $transaction->provider, 'message' => $result->message], $actor);
            }
        });

        return $reversal->refresh();
    }

    /**
     * Checks requested refunds against the provider. Pesapal reports a refunded payment as REVERSED; only a
     * full refund can be recognised that way. A partial refund stays "requested" until staff record it.
     */
    public function verify(ProviderRefund $request): void
    {
        if ($request->state !== 'requested') {
            return;
        }
        $transaction = ProviderTransaction::where('payment_id', $request->payment_id)->firstOrFail();
        try {
            $status = $this->providers->byKey($transaction->provider)->status($transaction);
        } catch (ProviderUnavailable) {
            return;
        }
        if ($status->state === ProviderStatus::REVERSED && $request->amount === $transaction->amount) {
            $reversal = PaymentReversal::findOrFail($request->payment_reversal_id);
            if ($reversal->refund_status === 'refund_requested') {
                $this->payments->markRefunded(null, $reversal, "{$transaction->financial_reference}-REVERSED", 'provider');
            }
        }
    }
}
