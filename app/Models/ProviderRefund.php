<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A refund request sent to a provider for one reversal. "requested" never means the money went back. */
#[Fillable(['payment_reversal_id', 'payment_id', 'provider', 'amount', 'state', 'provider_message', 'requested_by', 'completed_at'])]
class ProviderRefund extends Model
{
    protected function casts(): array
    {
        return ['amount' => 'integer', 'completed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $r) {
            if ($r->isDirty(['payment_reversal_id', 'payment_id', 'provider', 'amount', 'requested_by'])) {
                throw new LogicException('A provider refund request never changes what was requested.');
            }
            if ($r->isDirty('state') && $r->getOriginal('state') !== 'requested') {
                throw new LogicException('A provider refund is final once completed or failed.');
            }
        });
        static::deleting(fn () => throw new LogicException('Provider refunds are never deleted.'));
    }

    public function reversal(): BelongsTo
    {
        return $this->belongsTo(PaymentReversal::class, 'payment_reversal_id');
    }
}
