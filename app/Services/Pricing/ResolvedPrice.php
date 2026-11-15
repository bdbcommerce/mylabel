<?php

namespace App\Services\Pricing;

use App\Enums\PriceSource;

/**
 * A VAT-inclusive whole-sum unit price and the rule that produced it.
 */
final readonly class ResolvedPrice
{
    public function __construct(
        public float $unitPrice,
        public PriceSource $source,
        public ?string $priceAgreementId = null,
    ) {}
}
