<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * A customer bill. Its lines and amounts never change after creation: a change produces a new version
 * (same number, version + 1) or new bills (split), and the old bill is marked superseded.
 * Only the status, the confirmed paid total and their timestamps move, and only forwards.
 */
#[Fillable([
    'order_id', 'number', 'version', 'business_date', 'origin', 'origin_bill_id', 'status', 'locale',
    'subtotal', 'discount_type', 'discount_value', 'discount_reason', 'discount_by', 'discount',
    'service_charge_bp', 'service_charge_waived', 'service_charge', 'total', 'paid_total', 'created_by',
    'client_uuid', 'superseded_at', 'paid_at',
])]
class Bill extends Model
{
    /** Fields that may change after creation. Everything else is fixed. */
    private const MUTABLE = ['status', 'paid_total', 'superseded_at', 'paid_at', 'updated_at'];

    /** Allowed status changes. */
    private const TRANSITIONS = ['open' => ['paid', 'superseded'], 'paid' => [], 'superseded' => []];

    protected function casts(): array
    {
        return [
            'business_date' => 'date:Y-m-d', 'version' => 'integer', 'subtotal' => 'integer', 'discount_value' => 'integer',
            'discount' => 'integer', 'service_charge_bp' => 'integer', 'service_charge_waived' => 'boolean',
            'service_charge' => 'integer', 'total' => 'integer', 'paid_total' => 'integer',
            'superseded_at' => 'datetime', 'paid_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $bill) {
            $changed = array_diff(array_keys($bill->getDirty()), self::MUTABLE);
            if ($changed !== []) {
                throw new LogicException('Bill amounts and lines never change; create a new version. Tried: '.implode(', ', $changed));
            }
            if ($bill->isDirty('status')) {
                $from = $bill->getOriginal('status');
                if (! in_array($bill->status, self::TRANSITIONS[$from] ?? [], true)) {
                    throw new LogicException("A bill cannot go from {$from} to {$bill->status}.");
                }
            }
            if ($bill->paid_total < $bill->getOriginal('paid_total')) {
                throw new LogicException('The paid total of a bill never goes down (reversals are new records).');
            }
        });
        static::deleting(fn () => throw new LogicException('Bills are never deleted.'));
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BillLine::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(Receipt::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function label(): string
    {
        return $this->version > 1 ? "{$this->number} v{$this->version}" : $this->number;
    }

    public function balance(): int
    {
        return max(0, $this->total - $this->paid_total);
    }
}
