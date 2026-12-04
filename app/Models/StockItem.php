<?php

namespace App\Models;

use App\Support\Qty;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Something the venue counts: an ingredient (beef, rice, oil) or a product sold as it is (a bottle of Primus).
 * balance and min_level are in the base unit of `unit` (see App\Support\StockUnits); use Qty to read them.
 * The balance only changes through StockLedger, together with a movement.
 */
#[Fillable(['name', 'unit', 'min_level', 'active', 'created_by'])]
class StockItem extends Model
{
    protected function casts(): array
    {
        return ['active' => 'boolean', 'counted_at' => 'datetime'];
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function balanceMilli(): int
    {
        return Qty::fromDb($this->balance);
    }

    /**
     * unknown = never counted (no opening balance or count yet), so the number is not trusted;
     * out = nothing left (or less than nothing: sales were recorded beyond what was counted);
     * low = at or under the minimum; ok otherwise.
     */
    public function status(): string
    {
        $balance = $this->balanceMilli();

        return match (true) {
            $this->counted_at === null => 'unknown',
            $balance <= 0 => 'out',
            $this->min_level !== null && $balance <= Qty::fromDb($this->min_level) => 'low',
            default => 'ok',
        };
    }
}
