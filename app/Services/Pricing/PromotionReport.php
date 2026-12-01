<?php

namespace App\Services\Pricing;

use App\Models\AccountingCorrection;
use Illuminate\Support\Facades\DB;

/**
 * Promotions (price rules) and their cost to the venue.
 *
 * Accounting treatment (phase 4b, replacing the phase 6 assumption): a promotional price is the real selling
 * price, and the venue absorbs the discount. Sponsors are attribution only — "this offer is presented with X" —
 * and never owe the venue anything. So:
 *   sales = what customers were charged (unchanged), and the promotion cost = Σ (menu price − price charged)
 *   × units sold and not voided, for lines priced by a rule (hand-set prices excluded).
 * Nothing here is income or a receivable. Legacy sponsor amounts recorded before the correction are listed as
 * documented corrections (accounting_corrections), never as money owed.
 */
final class PromotionReport
{
    /** @return array{from: string, to: string, total_absorbed: int, units: int, rules: list<array<string, mixed>>, corrections: list<array<string, mixed>>} */
    public function between(string $from, string $to): array
    {
        $rows = DB::table('order_items AS l')
            ->join('orders AS o', 'o.id', '=', 'l.order_id')
            ->leftJoin('sponsors AS s', 's.id', '=', 'l.sponsor_id')
            ->whereBetween('o.business_date', [$from, $to])
            ->where('l.status', 'sent')
            ->whereNotNull('l.price_rule_id')
            ->whereNull('l.price_overridden_by')
            ->whereColumn('l.qty', '>', 'l.voided_qty')
            ->groupBy('l.price_rule_id', 'l.sponsor_id', 's.name', 'l.item_name', 'l.base_price', 'l.unit_price')
            ->orderBy('l.item_name')
            ->selectRaw("l.price_rule_id, l.sponsor_id, s.name AS sponsor,
                MAX(JSON_UNQUOTE(JSON_EXTRACT(l.pricing, '$.rule_name'))) AS rule_name,
                MAX(JSON_UNQUOTE(JSON_EXTRACT(l.pricing, '$.event'))) AS event_name,
                l.item_name, l.base_price, l.unit_price,
                SUM(l.qty - l.voided_qty) AS units, COUNT(DISTINCT l.order_id) AS orders")
            ->get();

        $lines = $rows->map(fn ($l) => [
            'rule_id' => (int) $l->price_rule_id, 'rule' => $l->rule_name, 'event' => in_array($l->event_name, [null, 'null'], true) ? null : $l->event_name,
            'sponsor' => $l->sponsor, 'item' => $l->item_name, 'units' => (int) $l->units, 'orders' => (int) $l->orders,
            'base_price' => (int) $l->base_price, 'unit_price' => (int) $l->unit_price,
            'sales' => (int) $l->units * (int) $l->unit_price,
            'absorbed' => (int) $l->units * max(0, (int) $l->base_price - (int) $l->unit_price),
        ]);

        $rules = $lines->groupBy('rule_id')->map(fn ($g) => [
            'rule_id' => $g->first()['rule_id'], 'rule' => $g->first()['rule'], 'event' => $g->first()['event'], 'sponsor' => $g->first()['sponsor'],
            'units' => $g->sum('units'), 'sales' => $g->sum('sales'), 'absorbed' => $g->sum('absorbed'), 'lines' => $g->values()->all(),
        ])->sortByDesc('absorbed')->values();

        return [
            'from' => $from, 'to' => $to,
            'total_absorbed' => (int) $rules->sum('absorbed'),
            'units' => (int) $rules->sum('units'),
            'rules' => $rules->all(),
            'corrections' => $this->corrections($from, $to),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function corrections(string $from, string $to): array
    {
        return AccountingCorrection::query()->whereBetween('business_date', [$from, $to])->orderBy('business_date')->get()
            ->map(fn (AccountingCorrection $c) => ['kind' => $c->kind, 'business_date' => $c->business_date?->toDateString(), 'summary' => $c->summary, 'details' => $c->details])
            ->values()->all();
    }
}
