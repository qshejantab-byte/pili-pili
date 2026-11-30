<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A network thermal printer (ESC/POS over TCP). Paper widths follow POS_REBUILD_PLAN.md §5.1. */
#[Fillable(['name', 'ip', 'port', 'paper_mm', 'codepage', 'is_cashier', 'fallback_printer_id', 'active'])]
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

    /** Character tables the agent can encode (see PiliAgent\EscPos\EscPosEncoder). */
    public const CODEPAGES = ['cp858', 'cp850', 'cp437', 'wpc1252'];

    public function status(): HasOne
    {
        return $this->hasOne(PrinterStatus::class);
    }

    /** Turned on, but the agent recently reported it unreachable or out of paper. */
    public function isDown(): bool
    {
        return (bool) $this->status?->isDown();
    }

    public function departments(): HasMany
    {
        return $this->hasMany(Department::class);
    }
}
