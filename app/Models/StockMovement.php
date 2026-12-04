<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the stock ledger. Written only by StockLedger and never changed afterwards.
 *
 * quantity is what happened (−600 g sold); balance_change is what it did to the balance. They differ in two cases:
 * - waste of a voided item: the stock already left when the item was sent, so the change is 0;
 * - an offline movement that happened before a count made later in the cloud: the count already saw it, so the
 *   change is 0 and counted_in_id names that count.
 */
class StockMovement extends Model
{
    public $timestamps = false; // created_at is set by the database: the real time of recording

    public const TYPES = ['opening', 'receive', 'sale', 'void_return', 'waste', 'adjust', 'count'];

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Stock movements are never changed. Record a correction instead.'));
        static::deleting(fn () => throw new \LogicException('Stock movements are never deleted.'));
    }

    protected function casts(): array
    {
        return ['business_date' => 'date', 'occurred_at' => 'datetime'];
    }

    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
