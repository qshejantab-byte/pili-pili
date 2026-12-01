<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A note added to a closed day (for example, a correction made later and where it was recorded). */
#[Fillable(['day_close_id', 'note', 'created_by', 'created_at'])]
class DayCloseAddendum extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'day_close_addenda';

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Notes on a closed day never change.'));
        static::deleting(fn () => throw new LogicException('Notes on a closed day are never deleted.'));
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
