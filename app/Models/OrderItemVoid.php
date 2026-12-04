<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A permanent record of sent units cancelled: what, how many, at what price, why, and where the goods went. */
#[Fillable([
    'order_item_id', 'order_id', 'department_id', 'item_name', 'qty', 'unit_price', 'amount', 'void_reason_id', 'reason',
    'note', 'disposition', 'amendment_id', 'print_job_id', 'voided_by', 'business_date', 'client_uuid', 'created_at',
])]
class OrderItemVoid extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['qty' => 'integer', 'unit_price' => 'integer', 'amount' => 'integer', 'business_date' => 'date:Y-m-d', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $void) {
            if (array_diff(array_keys($void->getDirty()), ['print_job_id']) !== []) {
                throw new LogicException('Voids are permanent records.');
            }
        });
        static::deleting(fn () => throw new LogicException('Voids are never deleted.'));
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
