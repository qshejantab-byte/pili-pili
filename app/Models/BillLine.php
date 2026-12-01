<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A bill line: a quantity of one order line, at that line's snapshotted price. Never changes. */
#[Fillable(['bill_id', 'order_item_id', 'item_name', 'note', 'qty', 'unit_price', 'line_total'])]
class BillLine extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['qty' => 'integer', 'unit_price' => 'integer', 'line_total' => 'integer'];
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    /** The price rule shown under the line (from the order line's frozen snapshot), if a rule set the price. */
    public function priceLabel(): ?string
    {
        return $this->orderItem?->priceLabel();
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Bill lines never change.'));
        static::deleting(fn () => throw new LogicException('Bill lines are never deleted.'));
    }
}
