<?php

namespace App\Services\Billing;

use App\Exceptions\PosConflict;
use App\Models\Bill;
use App\Models\Order;
use App\Models\OrderAmendment;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\ProviderRefund;
use App\Models\ProviderTransaction;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\User;
use App\Services\AccessGuard;
use App\Services\AuditLogger;
use App\Support\BusinessDay;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payments (POS_REBUILD_PLAN.md §5 step 6, §5.2).
 *
 * - Cash: the cashier enters what the customer handed over; the change is calculated; confirmed at once.
 * - MoMo / card: recorded as PENDING. A pending payment reserves its amount on the bill but is never counted
 *   as received. It is confirmed by someone with payments.confirm after checking the money arrived (phase 4),
 *   or by the provider's confirmation (phase 4b, through confirm(..., source: 'provider')). It can also fail,
 *   be cancelled, or expire after 15 minutes, which frees the amount.
 * - A bill can never be paid more than its total: amount ≤ total − confirmed − pending.
 * - The person recording a payment needs an open shift (plan §5 step 6).
 * - Locks: order, then bill, then payment. Every create carries a client UUID (a retried request records once).
 * - Phase 4b: a MoMo/card payment sent to MTN MoMo or Pesapal is "provider-managed". Only a verified provider
 *   answer confirms or fails it (confirm(..., source: 'provider') from ProviderVerifier); nobody can confirm it
 *   by hand, and it does not expire on a timer while the provider may still collect the money.
 */
final class PaymentService
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly AccessGuard $guard,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{method: string, amount: int, tip?: int, tendered?: ?int, payer_phone?: ?string, provider_reference?: ?string, client_uuid: string, printer_id?: ?int}  $data
     * @return array{0: Payment, 1: bool} the payment and whether it was recorded now (false = replayed request)
     */
    public function record(User $actor, Bill $bill, array $data, ?Closure $onCreated = null): array
    {
        if ($existing = $this->replayed($bill, $data['client_uuid'])) {
            return [$existing, false];
        }

        $shift = Shift::query()->where('user_id', $actor->id)->where('status', 'open')->first();
        if ($shift === null) {
            throw PosConflict::because('no_open_shift');
        }
        $tip = (int) ($data['tip'] ?? 0);
        if ($tip > 0 && ! (Setting::current()?->tips_enabled ?? false)) {
            throw ValidationException::withMessages(['tip' => __('pos.billing.tips_off')]);
        }

        try {
            $payment = DB::transaction(function () use ($actor, $bill, $data, $shift, $tip, $onCreated) {
                [$order, $bill] = $this->lockOpenBill($bill);
                $available = $this->available($bill);
                $amount = $data['amount'];

                if ($amount < 1 || $amount > $available) {
                    throw ValidationException::withMessages(['amount' => __('pos.billing.amount_over_balance', ['max' => $available])]);
                }

                $cash = $data['method'] === 'cash';
                $tendered = $cash ? (int) ($data['tendered'] ?? $amount + $tip) : null;
                if ($cash && $tendered < $amount + $tip) {
                    throw ValidationException::withMessages(['tendered' => __('pos.billing.tendered_too_low', ['min' => $amount + $tip])]);
                }

                $payment = Payment::create([
                    'bill_id' => $bill->id,
                    'order_id' => $order->id,
                    'shift_id' => $shift->id,
                    'method' => $data['method'],
                    'status' => $cash ? 'confirmed' : 'pending',
                    'amount' => $amount,
                    'tip' => $tip,
                    'tendered' => $tendered,
                    'change_given' => $cash ? $tendered - $amount - $tip : null,
                    'payer_phone' => $data['payer_phone'] ?? null,
                    'provider_reference' => $this->cleanReference($data['provider_reference'] ?? null),
                    'confirmation_source' => $cash ? 'cashier' : null,
                    'recorded_by' => $actor->id,
                    'confirmed_by' => $cash ? $actor->id : null,
                    'confirmed_at' => $cash ? now() : null,
                    'business_date' => $cash ? BusinessDay::today() : null,
                    'expires_at' => $cash ? null : now()->addMinutes(Payment::PENDING_MINUTES),
                    'client_uuid' => $data['client_uuid'],
                ]);
                $this->audit->record('payment.recorded', $payment, after: $this->auditPayment($payment), context: ['bill' => $bill->label()]);

                if ($cash) {
                    $this->applyConfirmed($actor, $order, $bill, $payment, $data['printer_id'] ?? null);
                } elseif ($onCreated) {
                    $onCreated($payment); // e.g. the provider transaction, in the same database transaction
                }

                return $payment;
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($existing = $this->replayed($bill, $data['client_uuid'])) {
                return [$existing, false];
            }
            if (str_contains($e->getMessage(), 'provider_reference')) {
                throw ValidationException::withMessages(['provider_reference' => __('pos.billing.reference_used')]);
            }
            throw PosConflict::because('try_again');
        }

        return [$payment, true];
    }

    /**
     * Marks a MoMo/card payment as received.
     * - source "manual": someone with payments.confirm checked the merchant account or card terminal. Not allowed
     *   for provider-managed payments.
     * - source "provider": ProviderVerifier, after the provider's status API confirmed the transaction with a
     *   matching reference, amount and currency. No person confirms it ($actor null); the receipt is queued in the
     *   name of the cashier who started the payment.
     */
    public function confirm(?User $actor, Payment $payment, string $reference, string $source = 'manual'): Payment
    {
        if ($source !== 'provider' && ($actor === null || $this->isProviderManaged($payment))) {
            throw PosConflict::because('provider_managed');
        }
        $reference = $this->cleanReference($reference) ?? throw ValidationException::withMessages(['provider_reference' => __('validation.required', ['attribute' => 'reference'])]);

        try {
            return DB::transaction(function () use ($actor, $payment, $reference, $source) {
                [$order, $bill, $payment] = $this->lockPayment($payment);
                if (! $payment->isElectronic() || ! in_array($payment->status, ['pending', 'expired'], true)) {
                    throw PosConflict::because('payment_not_pending');
                }
                if ($payment->status === 'expired' || $bill->status !== 'open') {
                    // An expired payment no longer reserves its amount: there must still be room for it.
                    $room = $bill->status === 'open' ? $this->available($bill) + ($payment->status === 'pending' ? $payment->amount : 0) : 0;
                    if ($payment->amount > $room) {
                        throw PosConflict::because('payment_exceeds_balance');
                    }
                }
                if ($payment->provider_reference !== null && $payment->provider_reference !== $reference) {
                    throw ValidationException::withMessages(['provider_reference' => __('pos.billing.reference_mismatch')]);
                }

                $before = $payment->only(['status', 'provider_reference']);
                $payment->forceFill([
                    'status' => 'confirmed', 'provider_reference' => $reference, 'confirmation_source' => $source,
                    'confirmed_by' => $actor?->id, 'confirmed_at' => now(), 'business_date' => BusinessDay::today(),
                ])->save();
                $this->audit->record('payment.confirmed', $payment, $before, $payment->only(['status', 'provider_reference', 'confirmation_source']), ['bill' => $bill->label()], $actor);

                $this->applyConfirmed($actor ?? $payment->recorder()->firstOrFail(), $order, $bill, $payment, null);

                return $payment;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['provider_reference' => __('pos.billing.reference_used')]);
        }
    }

    /**
     * The money did not arrive (declined, wrong number…). Frees the reserved amount. By hand only for payments
     * that are not provider-managed; ProviderVerifier fails provider-managed ones from the provider's answer.
     */
    public function fail(?User $actor, Payment $payment, string $reason, string $source = 'manual'): Payment
    {
        if ($source !== 'provider' && ($actor === null || $this->isProviderManaged($payment))) {
            throw PosConflict::because('provider_managed');
        }

        return $this->finish($actor, $payment, 'failed', $reason);
    }

    /**
     * Called off by the cashier who started it, or by someone with payments.confirm. For provider-managed
     * payments, ElectronicPayments checks the provider first: a payment that already went through is never cancelled.
     */
    public function cancel(User $actor, Payment $payment): Payment
    {
        if ($payment->recorded_by !== $actor->id) {
            $this->guard->assertPermission($actor, 'payments.confirm');
        }

        return $this->finish($actor, $payment, 'cancelled', null);
    }

    /**
     * Expires pending payments older than PENDING_MINUTES on a locked bill. Provider-managed payments are left
     * pending: the provider may still collect the money, so only its verified answer closes them.
     */
    public function expireStale(Bill $bill): void
    {
        $stale = $bill->payments()->where('status', 'pending')->where('expires_at', '<', now())
            ->whereNotIn('id', ProviderTransaction::query()->select('payment_id'))->lockForUpdate()->get();
        foreach ($stale as $payment) {
            $payment->forceFill(['status' => 'expired'])->save();
            $this->audit->record('payment.expired', $payment, ['status' => 'pending'], ['status' => 'expired']);
        }
    }

    /** What can still be paid: total − confirmed − pending (after expiring stale pending payments). */
    public function available(Bill $bill): int
    {
        $this->expireStale($bill);
        $pending = (int) $bill->payments()->where('status', 'pending')->sum('amount');

        return max(0, $bill->total - $bill->netPaid() - $pending);
    }

    /**
     * Takes money back off a confirmed payment (payments.reverse). The payment itself never changes apart
     * from its reversed_total counter; the reversal is a new record.
     * - Cash: handed back from the drawer of the person reversing, who needs an open shift.
     * - MoMo/card: the POS records it and marks the refund as due; the money goes back through the provider
     *   (by hand today, automatically in phase 4b via markRefunded(..., 'provider')). Nothing here claims
     *   that a provider refund happened.
     * Allowed while the bill is not settled: on an open bill, or during an amendment of a paid bill.
     * A settled bill is corrected through an amendment (orders.amend_paid) first.
     *
     * @return array{0: PaymentReversal, 1: bool} the reversal and whether it was recorded now (false = replayed request)
     */
    public function reverse(User $actor, Payment $payment, int $amount, string $reason, string $uuid): array
    {
        if ($existing = PaymentReversal::where('client_uuid', $uuid)->first()) {
            if ($existing->payment_id !== $payment->id) {
                throw PosConflict::because('duplicate_request');
            }

            return [$existing, false];
        }

        try {
            return DB::transaction(function () use ($actor, $payment, $amount, $reason, $uuid) {
                [$order, $paidBill, $payment] = $this->lockPayment($payment);
                $current = Bill::query()->where('number', $paidBill->number)->orderByDesc('version')->lockForUpdate()->firstOrFail();

                $amendment = null;
                if ($order->status === 'amending') {
                    $amendment = OrderAmendment::where('order_id', $order->id)->where('status', 'open')->first();
                } elseif ($current->status !== 'open' || ! in_array($order->status, ['open', 'billed'], true)) {
                    throw PosConflict::because('reverse_needs_amendment');
                }
                if ($current->status !== 'open') {
                    throw PosConflict::because('reverse_needs_amendment');
                }
                if ($amount < 1 || $amount > $payment->reversible()) {
                    throw ValidationException::withMessages(['amount' => __('pos.billing.reverse_too_much', ['max' => $payment->reversible()])]);
                }

                $shift = Shift::query()->where('user_id', $actor->id)->where('status', 'open')->first();
                if ($payment->method === 'cash' && $shift === null) {
                    throw PosConflict::because('no_open_shift'); // the cash leaves a drawer: it must be someone's
                }

                $reversal = PaymentReversal::create([
                    'payment_id' => $payment->id,
                    'bill_id' => $paidBill->id,
                    'order_id' => $order->id,
                    'shift_id' => $shift?->id,
                    'amendment_id' => $amendment?->id,
                    'method' => $payment->method,
                    'amount' => $amount,
                    'reason' => $reason,
                    'refund_status' => $payment->method === 'cash' ? 'cash_returned' : 'refund_due',
                    'reversed_by' => $actor->id,
                    'business_date' => BusinessDay::today(),
                    'client_uuid' => $uuid,
                ]);
                $before = ['payment_reversed' => $payment->reversed_total, 'bill_net_paid' => $current->netPaid()];
                $payment->forceFill(['reversed_total' => $payment->reversed_total + $amount])->save();
                $paidBill->forceFill(['reversed_total' => $paidBill->reversed_total + $amount])->save();

                $this->audit->record('payment.reversed', $reversal, $before, [
                    'payment_reversed' => $payment->reversed_total, 'bill_net_paid' => $current->netPaid(), 'amount' => $amount,
                    'method' => $payment->method, 'refund_status' => $reversal->refund_status,
                ], ['payment_id' => $payment->id, 'bill' => $current->label(), 'reason' => $reason]);

                // A reversal that brings an over-paid bill back to its total settles it (outside amendments).
                $this->billing->settle($actor, $order, $current, null);

                return [$reversal, true];
            });
        } catch (UniqueConstraintViolationException) {
            $existing = PaymentReversal::where('client_uuid', $uuid)->first();
            if ($existing && $existing->payment_id === $payment->id) {
                return [$existing, false];
            }
            throw PosConflict::because('try_again');
        }
    }

    /**
     * Records that a MoMo/card refund really reached the customer.
     * - source "manual": staff made or checked it in the provider's portal and enter its reference. Allowed while
     *   the refund is due, requested from the provider, or failed there.
     * - source "provider": ProviderRefunds, once the provider's own status shows the money went back.
     */
    public function markRefunded(?User $actor, PaymentReversal $reversal, string $reference, string $source = 'manual'): PaymentReversal
    {
        return DB::transaction(function () use ($actor, $reversal, $reference, $source) {
            $reversal = PaymentReversal::query()->lockForUpdate()->findOrFail($reversal->id);
            if (! in_array($reversal->refund_status, PaymentReversal::REFUND_OPEN, true)) {
                throw PosConflict::because('refund_not_due');
            }
            $before = $reversal->refund_status;
            $reversal->forceFill([
                'refund_status' => 'refunded', 'refund_reference' => mb_strtoupper(trim($reference)), 'refund_source' => $source,
                'refunded_by' => $actor?->id, 'refunded_at' => now(),
            ])->save();
            $request = ProviderRefund::query()->where('payment_reversal_id', $reversal->id)->lockForUpdate()->first();
            if ($request?->state === 'requested') {
                $request->forceFill(['state' => 'completed', 'completed_at' => now(), 'provider_message' => $source === 'manual' ? 'Recorded by staff' : $request->provider_message])->save();
            }
            $this->audit->record('payment.refunded', $reversal, ['refund_status' => $before], $reversal->only(['refund_status', 'refund_reference', 'refund_source']), null, $actor);

            return $reversal;
        });
    }

    public function isProviderManaged(Payment $payment): bool
    {
        return ProviderTransaction::where('payment_id', $payment->id)->exists();
    }

    private function finish(?User $actor, Payment $payment, string $status, ?string $reason): Payment
    {
        return DB::transaction(function () use ($actor, $payment, $status, $reason) {
            [, $bill, $payment] = $this->lockPayment($payment);
            if (! in_array($payment->status, ['pending', 'expired'], true)) {
                throw PosConflict::because('payment_not_pending');
            }
            $before = $payment->status;
            $payment->forceFill(['status' => $status, 'failure_reason' => $reason])->save();
            $this->audit->record("payment.{$status}", $payment, ['status' => $before], ['status' => $status, 'reason' => $reason], ['bill' => $bill->label()], $actor);

            return $payment;
        });
    }

    private function applyConfirmed(User $actor, Order $order, Bill $bill, Payment $payment, ?int $printerId): void
    {
        $bill->forceFill(['paid_total' => $bill->paid_total + $payment->amount])->save();
        $this->billing->settle($actor, $order, $bill, $printerId);
    }

    /** @return array{0: Order, 1: Bill} */
    private function lockOpenBill(Bill $bill): array
    {
        $order = Order::query()->lockForUpdate()->findOrFail($bill->order_id);
        $bill = Bill::query()->lockForUpdate()->findOrFail($bill->id);
        if ($bill->status !== 'open') {
            throw PosConflict::because($bill->status === 'paid' ? 'bill_paid' : 'bill_superseded');
        }

        return [$order, $bill];
    }

    /** @return array{0: Order, 1: Bill, 2: Payment} */
    private function lockPayment(Payment $payment): array
    {
        $order = Order::query()->lockForUpdate()->findOrFail($payment->order_id);
        $bill = Bill::query()->lockForUpdate()->findOrFail($payment->bill_id);
        $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

        return [$order, $bill, $payment];
    }

    private function replayed(Bill $bill, string $uuid): ?Payment
    {
        $existing = Payment::where('client_uuid', $uuid)->first();
        if ($existing && $existing->bill_id !== $bill->id) {
            throw PosConflict::because('duplicate_request');
        }

        return $existing;
    }

    private function cleanReference(?string $reference): ?string
    {
        $reference = trim((string) $reference);

        return $reference === '' ? null : mb_strtoupper($reference);
    }

    /** @return array<string, mixed> */
    private function auditPayment(Payment $p): array
    {
        return $p->only(['method', 'status', 'amount', 'tip', 'tendered', 'change_given', 'provider_reference', 'shift_id']);
    }
}
