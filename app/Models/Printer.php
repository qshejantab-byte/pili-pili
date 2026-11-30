<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A network thermal printer (ESC/POS over TCP). Paper widths follow POS_REBUILD_PLAN.md §5.1. */
#[Fillable(['name', 'ip', 'port', 'paper_mm', 'is_cashier', 'fallback_printer_id', 'active'])]
class Printer extends Model
{
    /** Paper width (mm) => characters per line. */
    public const PAPER_SIZES = [58 => 32, 80 => 48, 112 => 64];

    protected $hidden = ['created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['port' => 'integer', 'paper_mm' => 'integer', 'is_cashier' => 'boolean', 'active' => 'boolean'];
    }

    public function fallback(): BelongsTo
    {
        return $this->belongsTo(self::class, 'fallback_printer_id');
    }

    public function departments(): HasMany
    {
        return $this->hasMany(Department::class);
    }
}
