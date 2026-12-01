<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One operation recorded offline by the venue agent and replayed here, exactly once (op_id is unique).
 * applied: done. conflict: could not be applied safely; waits for a manager. rejected: invalid payload.
 * dismissed: a manager decided it must not be applied (the payload stays for the record).
 */
#[Fillable(['op_id', 'agent_id', 'device_id', 'user_id', 'sequence', 'type', 'payload', 'occurred_at', 'business_date', 'status',
    'conflict', 'message', 'result', 'notes', 'attempts', 'resolved_by', 'resolved_at', 'resolution_note'])]
class SyncOperation extends Model
{
    protected function casts(): array
    {
        return ['payload' => 'array', 'result' => 'array', 'notes' => 'array', 'occurred_at' => 'datetime', 'business_date' => 'date:Y-m-d', 'resolved_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $op) {
            if ($op->isDirty(['op_id', 'agent_id', 'device_id', 'user_id', 'sequence', 'type', 'payload', 'occurred_at', 'business_date'])) {
                throw new LogicException('What was done offline never changes.');
            }
            if (in_array($op->getOriginal('status'), ['applied', 'dismissed'], true)) {
                throw new LogicException('An applied or dismissed operation is final.');
            }
        });
        static::deleting(fn () => throw new LogicException('Sync operations are never deleted.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
