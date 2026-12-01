<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** The Owner allowed an unfinished order to stay open past the close of its business day (plan §5 step 8). */
#[Fillable(['order_id', 'from_date', 'reason', 'outstanding', 'approved_by', 'created_at'])]
class CarryOver extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['from_date' => 'date:Y-m-d', 'outstanding' => 'integer', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Carry-overs are permanent records.'));
        static::deleting(fn () => throw new LogicException('Carry-overs are never deleted.'));
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
