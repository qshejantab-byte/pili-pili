<?php

namespace App\Services\Orders;

use App\Models\PriceRule;

/** The price of an item at a moment: its base price, the price charged and the rule (if any) that decided it. */
final readonly class ResolvedPrice
{
    public function __construct(
        public int $basePrice,
        public int $unitPrice,
        public ?PriceRule $rule = null,
    ) {}

    /**
     * The pricing columns of an order line.
     * A hand-set price ($manualPrice) replaces the rule's price; the snapshot still records what the system offered.
     * sponsor_id is attribution only: the venue absorbs every promotional discount, so sponsor_share is always 0
     * (the column is kept for lines priced before phase 4b; see docs/PRICING.md, "Accounting treatment").
     *
     * @return array{base_price: int, unit_price: int, price_rule_id: ?int, sponsor_id: ?int, sponsor_share: int, pricing: ?array}
     */
    public function lineAttributes(?int $manualPrice = null): array
    {
        $manual = $manualPrice !== null && $manualPrice !== $this->unitPrice;

        return [
            'base_price' => $this->basePrice,
            'unit_price' => $manual ? $manualPrice : $this->unitPrice,
            'price_rule_id' => $this->rule?->id,
            'sponsor_id' => $this->rule?->sponsor_id,
            'sponsor_share' => 0,
            'pricing' => $this->rule?->snapshot($this->basePrice, $this->unitPrice),
        ];
    }

    /** For the menu: the price and a short label of the rule giving it. */
    public function forMenu(): array
    {
        return [
            'price' => $this->unitPrice,
            'base_price' => $this->basePrice,
            'rule' => $this->rule ? ['id' => $this->rule->id, 'name' => $this->rule->name, 'sponsor' => $this->rule->sponsor?->name] : null,
        ];
    }
}
