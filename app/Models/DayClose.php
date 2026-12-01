<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A closed business day with its totals frozen (snapshot). It never changes; later corrections are new
 * records on a later day, and notes are added as addenda.
 */
#[Fillable(['business_date', 'snapshot', 'cash_variance', 'closed_by', 'note', 'client_uuid', 'closed_at'])]
class DayClose extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['business_date' => 'date:Y-m-d', 'snapshot' => 'array', 'cash_variance' => 'integer', 'closed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A closed day never changes. Add a note instead.'));
        static::deleting(fn () => throw new LogicException('Day closes are never deleted.'));
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function addenda(): HasMany
    {
        return $this->hasMany(DayCloseAddendum::class);
    }
}
