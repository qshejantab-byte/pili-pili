<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One line of an order. The item name, department and price are snapshotted when the line is added,
 * so later menu, price or price-rule changes never alter it (the rule is copied into `pricing`). Once sent, a line is immutable
 * (corrections in phase 5 are recorded as voids, never edits). Lines are never deleted.
 */
#[Fillable([
    'order_id', 'item_id', 'department_id', 'item_name', 'qty', 'voided_qty', 'note', 'base_price', 'unit_price',
    'price_overridden_by', 'price_rule_id', 'sponsor_id', 'sponsor_share', 'pricing', 'status', 'send_batch_id', 'amendment_id', 'added_by', 'client_uuid', 'voided_by', 'voided_at',
])]
class OrderItem extends Model
{
    public const MAX_QTY = 999;

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'voided_qty' => 'integer',
            'base_price' => 'integer',
            'unit_price' => 'integer',
            'sponsor_share' => 'integer',
            'pricing' => 'array',
            'voided_at' => 'datetime',
        ];
    }

    /** The rule that set the price (as it was named then), unless the price was set by hand. */
    public function priceLabel(): ?string
    {
        return $this->price_overridden_by === null ? ($this->pricing['rule_name'] ?? null) : null;
    }

    protected static function booted(): void
    {
        static::updating(function (self $line) {
            $was = $line->getOriginal('status');
            if ($was === 'void') {
                throw new LogicException('A voided order line cannot change.');
            }
            if ($was === 'sent') {
                // Only the void counter of a sent line may move, and only upwards (voids are separate records).
                $changed = array_diff(array_keys($line->getDirty()), ['voided_qty', 'updated_at']);
                if ($changed !== [] || $line->voided_qty < $line->getOriginal('voided_qty') || $line->voided_qty > $line->qty) {
                    throw new LogicException('A sent order line cannot change.');
                }
            }
        });
        static::deleting(fn () => throw new LogicException('Order lines are never deleted.'));
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** The kitchen/bar ticket this item was sent on. */
    public function printJob(): BelongsTo
    {
        return $this->belongsTo(PrintJob::class);
    }

    /** Tickets printed again for this item alone. */
    public function reprintJobs(): HasMany
    {
        return $this->hasMany(PrintJob::class, 'order_item_id');
    }

    /** Quantity still standing after voids of sent units. */
    public function activeQty(): int
    {
        return $this->qty - $this->voided_qty;
    }

    public function lineTotal(): int
    {
        return $this->activeQty() * $this->unit_price;
    }

    public function voids(): HasMany
    {
        return $this->hasMany(OrderItemVoid::class);
    }
}
