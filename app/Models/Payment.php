<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * Money received (or being received) for a bill.
 * - Cash is confirmed when the cashier records it.
 * - MoMo and card start "pending" and count as received only once confirmed (by a person with
 *   payments.confirm today, or by the provider in phase 4b). Pending reserves the amount on the bill.
 * Amounts never change; a payment only moves from pending to a final state. Reversals (phase 5) are new rows.
 */
#[Fillable([
    'bill_id', 'order_id', 'shift_id', 'method', 'status', 'amount', 'tip', 'tendered', 'change_given', 'reversed_total', 'payer_phone',
    'provider_reference', 'confirmation_source', 'recorded_by', 'confirmed_by', 'confirmed_at', 'failure_reason',
    'expires_at', 'business_date', 'client_uuid',
])]
class Payment extends Model
{
    public const METHODS = ['cash', 'momo', 'card'];

    public const ELECTRONIC = ['momo', 'card'];

    /** A pending electronic payment not confirmed within this time expires and frees the amount. */
    public const PENDING_MINUTES = 15;

    private const MUTABLE = ['status', 'provider_reference', 'confirmation_source', 'confirmed_by', 'confirmed_at', 'business_date', 'failure_reason', 'reversed_total', 'updated_at'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer', 'tip' => 'integer', 'tendered' => 'integer', 'change_given' => 'integer', 'reversed_total' => 'integer',
            'business_date' => 'date:Y-m-d',
            'confirmed_at' => 'datetime', 'expires_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $payment) {
            $changed = array_diff(array_keys($payment->getDirty()), self::MUTABLE);
            if ($changed !== []) {
                throw new LogicException('Payment amounts never change. Tried: '.implode(', ', $changed));
            }
            $from = $payment->getOriginal('status');
            if ($payment->isDirty('reversed_total')) {
                if ($from !== 'confirmed' || $payment->reversed_total < $payment->getOriginal('reversed_total') || $payment->reversed_total > $payment->amount) {
                    throw new LogicException('Only a confirmed payment can be reversed, never beyond its amount, and never undone.');
                }
            }
            if ($payment->isDirty('status') && ! in_array($from, ['pending', 'expired'], true)) {
                throw new LogicException("A {$from} payment is final.");
            }
            if ($payment->isDirty('provider_reference') && $payment->getOriginal('provider_reference') !== null) {
                throw new LogicException('A provider reference, once recorded, never changes.');
            }
        });
        static::deleting(fn () => throw new LogicException('Payments are never deleted.'));
    }

    /**
     * Pending payments that still hold their amount: within their 15 minutes, or provider-managed (those stay
     * pending until the provider's verified answer, however long that takes).
     */
    public function scopeReserving(Builder $query): void
    {
        $query->where('status', 'pending')->where(fn ($q) => $q->where('expires_at', '>', now())
            ->orWhereIn('id', ProviderTransaction::query()->select('payment_id')));
    }

    public function providerTransaction(): HasOne
    {
        return $this->hasOne(ProviderTransaction::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function reversible(): int
    {
        return $this->status === 'confirmed' ? $this->amount - $this->reversed_total : 0;
    }

    public function reversals(): HasMany
    {
        return $this->hasMany(PaymentReversal::class);
    }

    public function isElectronic(): bool
    {
        return in_array($this->method, self::ELECTRONIC, true);
    }
}
