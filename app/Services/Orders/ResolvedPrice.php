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

    /** What the sponsor owes per unit: the discount, when the rule has a sponsor. */
    public function sponsorShare(): int
    {
        return $this->rule?->sponsor_id !== null ? max(0, $this->basePrice - $this->unitPrice) : 0;
    }

    /**
     * The pricing columns of an order line. A hand-set price ($manualPrice) replaces the rule's price and the
     * sponsor pays nothing; the snapshot still records what the system offered.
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
            'sponsor_share' => $manual ? 0 : $this->sponsorShare(),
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
