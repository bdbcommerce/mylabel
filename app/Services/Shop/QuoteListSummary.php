<?php

namespace App\Services\Shop;

/**
 * The priced Quote List (QuoteList::summary()): lines in the order added, estimated total and the VAT it contains
 * (whole UZS; "price needed" lines count as 0) and the names of products dropped because the shop no longer offers
 * them (show them once as a notice).
 */
final readonly class QuoteListSummary
{
    /**
     * @param  list<QuoteListLine>  $lines
     * @param  list<string>  $dropped
     */
    public function __construct(
        public array $lines,
        public int $total,
        public int $vatTotal,
        public array $dropped,
    ) {}

    public function count(): int
    {
        return count($this->lines);
    }

    public function isEmpty(): bool
    {
        return $this->lines === [];
    }

    public function priceNeededCount(): int
    {
        return count(array_filter($this->lines, fn (QuoteListLine $line): bool => $line->needsPrice()));
    }
}
