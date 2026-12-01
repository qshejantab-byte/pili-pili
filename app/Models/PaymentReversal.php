<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Money taken back off a payment. The original payment is never changed apart from its reversed_total counter.
 * refund_status says what happened to the money (docs/BILLING.md, phase 4b):
 *   cash_returned      cash handed back from a drawer (final)
 *   refund_due         MoMo/card: the customer is owed the money; nothing sent to the provider yet
 *   refund_requested   a refund request was accepted by the provider; NOT yet refunded
 *   refund_failed      the provider refused or failed the request; still owed, settled by hand
 *   refunded           the money reached the customer: confirmed by the provider, or recorded by staff (final)
 */
#[Fillable([
    'payment_id', 'bill_id', 'order_id', 'shift_id', 'amendment_id', 'method', 'amount', 'reason', 'refund_status',
    'refund_reference', 'refund_source', 'refunded_by', 'refunded_at', 'reversed_by', 'business_date', 'client_uuid',
])]
class PaymentReversal extends Model
{
    /** Refunds still owed to the customer. */
    public const REFUND_OPEN = ['refund_due', 'refund_requested', 'refund_failed'];

    /** Allowed moves of refund_status. */
    private const TRANSITIONS = [
        'refund_due' => ['refund_requested', 'refunded'],
        'refund_requested' => ['refunded', 'refund_failed'],
        'refund_failed' => ['refunded'],
    ];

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
            if ($reversal->isDirty('refund_status') && ! in_array($reversal->refund_status, self::TRANSITIONS[$reversal->getOriginal('refund_status')] ?? [], true)) {
                throw new LogicException("A refund cannot move from {$reversal->getOriginal('refund_status')} to {$reversal->refund_status}.");
            }
        });
        static::deleting(fn () => throw new LogicException('Reversals are never deleted.'));
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function reverser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
