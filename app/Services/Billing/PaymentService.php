<?php

namespace App\Services\Billing;

use App\Exceptions\PosConflict;
use App\Models\Bill;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\User;
use App\Services\AccessGuard;
use App\Services\AuditLogger;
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
    public function record(User $actor, Bill $bill, array $data): array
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
            $payment = DB::transaction(function () use ($actor, $bill, $data, $shift, $tip) {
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
                    'expires_at' => $cash ? null : now()->addMinutes(Payment::PENDING_MINUTES),
                    'client_uuid' => $data['client_uuid'],
                ]);
                $this->audit->record('payment.recorded', $payment, after: $this->auditPayment($payment), context: ['bill' => $bill->label()]);

                if ($cash) {
                    $this->applyConfirmed($actor, $order, $bill, $payment, $data['printer_id'] ?? null);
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
     * Marks a MoMo/card payment as received. Manual today (payments.confirm, after checking the merchant
     * account or card terminal); phase 4b calls this with source "provider" from the verified webhook.
     */
    public function confirm(User $actor, Payment $payment, string $reference, string $source = 'manual'): Payment
    {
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
                    'confirmed_by' => $actor->id, 'confirmed_at' => now(),
                ])->save();
                $this->audit->record('payment.confirmed', $payment, $before, $payment->only(['status', 'provider_reference', 'confirmation_source']), ['bill' => $bill->label()]);

                $this->applyConfirmed($actor, $order, $bill, $payment, null);

                return $payment;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['provider_reference' => __('pos.billing.reference_used')]);
        }
    }

    /** The money did not arrive (declined, wrong number…). Frees the reserved amount. */
    public function fail(User $actor, Payment $payment, string $reason): Payment
    {
        return $this->finish($actor, $payment, 'failed', $reason);
    }

    /** Called off by the cashier who started it, or by someone with payments.confirm. */
    public function cancel(User $actor, Payment $payment): Payment
    {
        if ($payment->recorded_by !== $actor->id) {
            $this->guard->assertPermission($actor, 'payments.confirm');
        }

        return $this->finish($actor, $payment, 'cancelled', null);
    }

    /** Expires pending payments older than PENDING_MINUTES on a locked bill. */
    public function expireStale(Bill $bill): void
    {
        $stale = $bill->payments()->where('status', 'pending')->where('expires_at', '<', now())->lockForUpdate()->get();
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

        return max(0, $bill->total - $bill->paid_total - $pending);
    }

    private function finish(User $actor, Payment $payment, string $status, ?string $reason): Payment
    {
        return DB::transaction(function () use ($payment, $status, $reason) {
            [, $bill, $payment] = $this->lockPayment($payment);
            if (! in_array($payment->status, ['pending', 'expired'], true)) {
                throw PosConflict::because('payment_not_pending');
            }
            $before = $payment->status;
            $payment->forceFill(['status' => $status, 'failure_reason' => $reason])->save();
            $this->audit->record("payment.{$status}", $payment, ['status' => $before], ['status' => $status, 'reason' => $reason], ['bill' => $bill->label()]);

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
