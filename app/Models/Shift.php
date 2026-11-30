<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** A cashier's drawer session. Payments belong to the shift of the person who recorded them. */
#[Fillable(['user_id', 'status', 'opening_float', 'opened_at', 'closed_at', 'closed_by', 'expected_cash', 'counted_cash', 'variance', 'note'])]
class Shift extends Model
{
    protected $hidden = ['open_guard'];

    protected function casts(): array
    {
        return [
            'opening_float' => 'integer', 'expected_cash' => 'integer', 'counted_cash' => 'integer', 'variance' => 'integer',
            'opened_at' => 'datetime', 'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $shift) {
            if ($shift->getOriginal('status') === 'closed') {
                throw new LogicException('A closed shift cannot change.');
            }
        });
        static::deleting(fn () => throw new LogicException('Shifts are never deleted.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
