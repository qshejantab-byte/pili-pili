<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Something a provider reported that does not fit our records (wrong amount, money received on a payment we had
 * closed, a transaction stuck pending…). The evidence is kept; nothing is forced. A person resolves it.
 */
#[Fillable(['provider', 'provider_transaction_id', 'payment_id', 'kind', 'reference', 'evidence', 'status', 'resolution', 'resolution_note', 'resolved_by', 'resolved_at'])]
class ReconciliationIncident extends Model
{
    public const KINDS = ['amount_mismatch', 'currency_mismatch', 'reference_mismatch', 'late_success', 'late_success_no_room', 'duplicate_reference', 'status_conflict',
        'provider_reversed', 'stuck_pending', 'unknown_reference', 'refund_unverified'];

    protected function casts(): array
    {
        return ['evidence' => 'array', 'resolved_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $i) {
            if ($i->isDirty(['provider', 'provider_transaction_id', 'payment_id', 'kind', 'reference', 'evidence'])) {
                throw new LogicException('Incident evidence never changes.');
            }
            if ($i->getOriginal('status') === 'resolved') {
                throw new LogicException('A resolved incident is final.');
            }
        });
        static::deleting(fn () => throw new LogicException('Incidents are never deleted.'));
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(ProviderTransaction::class, 'provider_transaction_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
