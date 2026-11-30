<?php

namespace App\Services\Orders;

use App\Models\Item;
use Carbon\CarbonInterface;

/**
 * Resolves the price of an item at a moment in time (POS_REBUILD_PLAN.md §5.2).
 * Today: the item's base price. Phase 6 adds event and time rules (and their sponsor) here,
 * so every caller already goes through this one place.
 */
final class PriceResolver
{
    public function resolve(Item $item, CarbonInterface $at): ResolvedPrice
    {
        return new ResolvedPrice(basePrice: $item->base_price, unitPrice: $item->base_price);
    }
}
