<?php

namespace App\Services\Pricing;

use Illuminate\Support\Facades\DB;

/**
 * What each sponsor owes (POS_REBUILD_PLAN.md §5 step 9): for every sponsored unit sold and not voided,
 * the sponsor pays the difference between the base price and the price charged, frozen on the order line.
 * Orders count on their own business day, like sales in the day close.
 */
final class SponsorReport
{
    /** @return array{from: string, to: string, sponsors: list<array<string, mixed>>, total: int} */
    public function between(string $from, string $to): array
    {
        $rows = DB::table('order_items AS l')
            ->join('orders AS o', 'o.id', '=', 'l.order_id')
            ->join('sponsors AS s', 's.id', '=', 'l.sponsor_id')
            ->whereBetween('o.business_date', [$from, $to])
            ->where('l.status', 'sent')
            ->where('l.sponsor_share', '>', 0)
            ->whereColumn('l.qty', '>', 'l.voided_qty')
            ->groupBy('l.sponsor_id', 's.name', 'l.price_rule_id', 'l.item_name', 'l.base_price', 'l.unit_price', 'l.sponsor_share')
            ->orderBy('s.name')->orderBy('l.item_name')
            ->selectRaw("l.sponsor_id, s.name AS sponsor, l.price_rule_id,
                MAX(JSON_UNQUOTE(JSON_EXTRACT(l.pricing, '$.rule_name'))) AS rule_name,
                MAX(JSON_UNQUOTE(JSON_EXTRACT(l.pricing, '$.event'))) AS event_name,
                l.item_name, l.base_price, l.unit_price, l.sponsor_share,
                SUM(l.qty - l.voided_qty) AS units, COUNT(DISTINCT l.order_id) AS orders")
            ->get();

        $sponsors = $rows->groupBy('sponsor_id')->map(function ($lines) {
            $items = $lines->map(fn ($l) => [
                'rule_id' => (int) $l->price_rule_id, 'rule' => $l->rule_name, 'event' => $l->event_name === 'null' ? null : $l->event_name,
                'item' => $l->item_name, 'units' => (int) $l->units, 'orders' => (int) $l->orders,
                'base_price' => (int) $l->base_price, 'unit_price' => (int) $l->unit_price, 'share' => (int) $l->sponsor_share,
                'owed' => (int) $l->units * (int) $l->sponsor_share,
            ])->values();

            return [
                'id' => (int) $lines->first()->sponsor_id, 'name' => $lines->first()->sponsor,
                'units' => $items->sum('units'), 'owed' => $items->sum('owed'), 'lines' => $items,
            ];
        })->values();

        return ['from' => $from, 'to' => $to, 'sponsors' => $sponsors->all(), 'total' => (int) $sponsors->sum('owed')];
    }
}
