<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** The customer receipt of a fully paid bill: its content is fixed when the bill is settled. */
#[Fillable(['bill_id', 'payload', 'created_at'])]
class Receipt extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['payload' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Receipts never change; reprints are copies.'));
        static::deleting(fn () => throw new LogicException('Receipts are never deleted.'));
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }
}
