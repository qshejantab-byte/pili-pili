<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** A table's order. Numbers restart each business date. Orders are never deleted; they end as paid or void. */
#[Fillable([
    'business_date', 'number', 'dining_table_id', 'waiter_id', 'opened_by', 'status', 'client_uuid', 'opened_at', 'closed_at',
])]
class Order extends Model
{
    /** Statuses that occupy the table (one per table, enforced by the database). */
    public const ACTIVE_STATUSES = ['open', 'billed'];

    /** Statuses that block day close: not finished financially. */
    public const UNRESOLVED_STATUSES = ['open', 'billed', 'amending'];

    protected $hidden = ['active_guard'];

    protected function casts(): array
    {
        return [
            'business_date' => 'date:Y-m-d',
            'number' => 'integer',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Orders are never deleted.'));
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'dining_table_id');
    }

    public function waiter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'waiter_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(OrderTransfer::class)->orderBy('id');
    }

    public function batches(): HasMany
    {
        return $this->hasMany(SendBatch::class);
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }
}
