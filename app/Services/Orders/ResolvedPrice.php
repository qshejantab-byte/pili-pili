<?php

namespace App\Services\Orders;

final readonly class ResolvedPrice
{
    public function __construct(
        public int $basePrice,
        public int $unitPrice,
    ) {}
}
