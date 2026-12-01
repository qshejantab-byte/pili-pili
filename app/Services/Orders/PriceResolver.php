<?php

namespace App\Services\Orders;

use App\Models\Item;
use App\Models\PriceRule;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The one place prices are decided (POS_REBUILD_PLAN.md §5 step 2). Order entry, amendments and the menu all
 * come through here; sent lines, bills and receipts never ask again — they use the line's snapshot.
 *
 * Selection order, fully deterministic:
 *   1. candidates: active rules for the item, or for its category, whose schedule covers the moment
 *      (event rules: the event is switched on and starts_at ≤ t < ends_at; weekly rules: the window that
 *      opened on a ticked weekday, within valid_from…valid_until);
 *   2. the most specific wins: an event rule beats a weekly rule, an item rule beats a category rule;
 *   3. then the higher priority; then the older rule (lower id).
 * Exactly one rule prices a line. Rules never stack.
 */
final class PriceResolver
{
    public function resolve(Item $item, CarbonInterface $at): ResolvedPrice
    {
        return $this->pick($item, $this->candidatesFor([$item->id], [$item->category_id]), $at);
    }

    /**
     * Prices many items at once (one query), e.g. for the menu.
     *
     * @param  Collection<int, Item>  $items
     * @return array<int, ResolvedPrice> keyed by item id
     */
    public function resolveMany(Collection $items, CarbonInterface $at): array
    {
        $rules = $this->candidatesFor($items->pluck('id')->all(), $items->pluck('category_id')->unique()->all());

        return $items->mapWithKeys(fn (Item $i) => [$i->id => $this->pick($i, $rules, $at)])->all();
    }

    /** Every rule that would apply to the item at that moment, best first (for explanations). */
    public function ranked(Item $item, CarbonInterface $at, ?Collection $rules = null): Collection
    {
        $rules ??= $this->candidatesFor([$item->id], [$item->category_id]);

        return $rules
            ->filter(fn (PriceRule $r) => ($r->item_id === $item->id || ($r->item_id === null && $r->category_id === $item->category_id)) && $r->appliesAt($at))
            ->sort(fn (PriceRule $a, PriceRule $b) => $a->rankKey() <=> $b->rankKey())
            ->values();
    }

    private function pick(Item $item, Collection $rules, CarbonInterface $at): ResolvedPrice
    {
        $rule = $this->ranked($item, $at, $rules)->first();

        return new ResolvedPrice($item->base_price, $rule ? $rule->priceFor($item->base_price) : $item->base_price, $rule);
    }

    /** @param list<int> $itemIds @param list<int> $categoryIds */
    private function candidatesFor(array $itemIds, array $categoryIds): Collection
    {
        return PriceRule::query()
            ->where('active', true)
            ->where(fn ($q) => $q->whereIn('item_id', $itemIds)->orWhereIn('category_id', $categoryIds))
            ->with(['event', 'sponsor:id,name,active'])
            ->get();
    }
}
