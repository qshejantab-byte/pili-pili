<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line of an order. The item name, department and price are snapshotted when the line is added,
 * so later menu or price changes never alter it. Once sent, a line is immutable
 * (corrections in phase 5 are recorded as voids, never edits). Lines are never deleted.
 */
#[Fillable([
    'order_id', 'item_id', 'department_id', 'item_name', 'qty', 'note', 'base_price', 'unit_price',
    'price_overridden_by', 'status', 'send_batch_id', 'added_by', 'client_uuid', 'voided_by', 'voided_at',
])]
class OrderItem extends Model
{
    public const MAX_QTY = 999;

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'base_price' => 'integer',
            'unit_price' => 'integer',
            'voided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $line) {
            $was = $line->getOriginal('status');
            if ($was === 'void') {
                throw new LogicException('A voided order line cannot change.');
            }
            if ($was === 'sent') {
                throw new LogicException('A sent order line cannot change.');
            }
        });
        static::deleting(fn () => throw new LogicException('Order lines are never deleted.'));
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function lineTotal(): int
    {
        return $this->qty * $this->unit_price;
    }
}
