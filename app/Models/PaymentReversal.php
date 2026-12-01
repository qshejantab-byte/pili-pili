<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Money taken back off a payment. The original payment is never changed apart from its reversed_total counter.
 * refund_status says what happened to the money: cash handed back, or a MoMo/card refund still to be made
 * (refund_due) or made (refunded) through the provider.
 */
#[Fillable([
    'payment_id', 'bill_id', 'order_id', 'shift_id', 'amendment_id', 'method', 'amount', 'reason', 'refund_status',
    'refund_reference', 'refund_source', 'refunded_by', 'refunded_at', 'reversed_by', 'business_date', 'client_uuid',
])]
class PaymentReversal extends Model
{
    private const MUTABLE = ['refund_status', 'refund_reference', 'refund_source', 'refunded_by', 'refunded_at', 'updated_at'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'business_date' => 'date:Y-m-d', 'refunded_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $reversal) {
            if (array_diff(array_keys($reversal->getDirty()), self::MUTABLE) !== []) {
                throw new LogicException('Reversals are permanent records.');
            }
            if ($reversal->isDirty('refund_status') && ! ($reversal->getOriginal('refund_status') === 'refund_due' && $reversal->refund_status === 'refunded')) {
                throw new LogicException('A refund can only move from due to done.');
            }
        });
        static::deleting(fn () => throw new LogicException('Reversals are never deleted.'));
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function reverser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
