<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A correction of a paid bill (orders.amend_paid): from the original paid bill to its amended final version. */
#[Fillable([
    'order_id', 'original_bill_id', 'final_bill_id', 'status', 'reason', 'original_total', 'final_total',
    'started_by', 'completed_by', 'client_uuid', 'started_at', 'completed_at',
])]
class OrderAmendment extends Model
{
    public $timestamps = false;

    protected $hidden = ['open_guard'];

    protected function casts(): array
    {
        return ['original_total' => 'integer', 'final_total' => 'integer', 'started_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $a) {
            if ($a->getOriginal('status') === 'completed') {
                throw new LogicException('A completed amendment never changes.');
            }
        });
        static::deleting(fn () => throw new LogicException('Amendments are never deleted.'));
    }

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }
}
