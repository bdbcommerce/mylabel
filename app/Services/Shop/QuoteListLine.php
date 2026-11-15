<?php

namespace App\Services\Shop;

use App\Enums\PriceSource;
use App\Models\Product;

/**
 * One priced Quote List line (QuoteList::summary()). Amounts are whole UZS incl. VAT. unitPrice null = "price needed"
 * (the product has no Client price; the manager prices it). A SaaS line has its configuration: qty = months, unit price
 * = monthly price after the period discount, configuration = SaasQuote::configurationText().
 */
final readonly class QuoteListLine
{
    /**
     * @param  array<string, int|bool|string>|null  $saasValues
     */
    public function __construct(
        public string $key,
        public Product $product,
        public int $qty,
        public ?int $unitPrice,
        public int $lineTotal,
        public int $vatAmount,
        public PriceSource $priceSource,
        public ?array $saasValues = null,
        public ?int $months = null,
        public ?string $configuration = null,
    ) {}

    public function isSaas(): bool
    {
        return $this->saasValues !== null;
    }

    public function needsPrice(): bool
    {
        return $this->unitPrice === null;
    }
}
