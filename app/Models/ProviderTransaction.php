<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One request sent to MTN MoMo or Pesapal for an electronic payment. It mirrors what the provider said; the
 * payment itself only changes through PaymentService. Amount, currency and references never change once set.
 */
#[Fillable(['payment_id', 'provider', 'environment', 'merchant_reference', 'provider_reference', 'financial_reference', 'amount', 'currency', 'payer',
    'payment_method', 'redirect_url', 'state', 'provider_status', 'reason', 'checks', 'last_checked_at', 'next_check_at', 'notified_at', 'last_error', 'last_response'])]
class ProviderTransaction extends Model
{
    /** Provider answers that end the attempt. */
    public const FINAL = ['successful', 'failed', 'reversed'];

    protected $hidden = ['last_response'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer', 'checks' => 'integer', 'last_response' => 'array',
            'last_checked_at' => 'datetime', 'next_check_at' => 'datetime', 'notified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $t) {
            foreach (['payment_id', 'provider', 'environment', 'merchant_reference', 'amount', 'currency'] as $fixed) {
                if ($t->isDirty($fixed)) {
                    throw new LogicException("A provider transaction's {$fixed} never changes.");
                }
            }
            foreach (['provider_reference', 'financial_reference'] as $ref) {
                if ($t->isDirty($ref) && $t->getOriginal($ref) !== null) {
                    throw new LogicException("A provider transaction's {$ref}, once known, never changes.");
                }
            }
            if ($t->isDirty('state') && in_array($t->getOriginal('state'), self::FINAL, true) && $t->state !== 'reversed') {
                throw new LogicException('A settled provider transaction only moves to reversed.');
            }
        });
        static::deleting(fn () => throw new LogicException('Provider transactions are never deleted.'));
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
