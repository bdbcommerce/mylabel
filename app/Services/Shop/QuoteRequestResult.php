<?php

namespace App\Services\Shop;

/**
 * What the Sent screen shows after QuoteRequest::submit() (S4): the real offer number, the estimated total and the VAT
 * it contains (whole UZS incl. VAT; "price needed" lines count as 0), the line count, how many lines need a price,
 * and the names of products dropped because the shop no longer offers them.
 */
final readonly class QuoteRequestResult
{
    /**
     * @param  list<string>  $dropped
     */
    public function __construct(
        public string $offerNumber,
        public int $total,
        public int $vatTotal,
        public int $lineCount,
        public int $priceNeededCount,
        public array $dropped,
    ) {}

    /**
     * @return array{offer_number: string, total: int, vat_total: int, line_count: int, price_needed_count: int, dropped: list<string>}
     */
    public function toArray(): array
    {
        return [
            'offer_number' => $this->offerNumber,
            'total' => $this->total,
            'vat_total' => $this->vatTotal,
            'line_count' => $this->lineCount,
            'price_needed_count' => $this->priceNeededCount,
            'dropped' => $this->dropped,
        ];
    }
}
