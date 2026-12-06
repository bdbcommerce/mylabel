<?php

namespace App\Services\Documents;

use App\Enums\PriceSource;
use Illuminate\Database\Eloquent\Model;

/**
 * Lines with no price (user 2026-12-06, "block 0 price offers / orders"): unit price 0 that nobody typed by hand.
 * An offer with such a line can't be sent and an order can't be accepted (also not by "Accept anyway"); a hand-typed 0
 * (price_source manual) is allowed. Never checked on saving drafts, customer acceptance via the link (it creates a new
 * order) or tender Won (likewise), deliveries or invoices.
 */
class UnpricedLines
{
    public static function isUnpriced(mixed $unitPrice, PriceSource|string|bool|null $source): bool
    {
        $manual = $source === true || $source === PriceSource::Manual || $source === PriceSource::Manual->value;

        return ! $manual && (float) (is_numeric(str_replace(' ', '', (string) $unitPrice)) ? str_replace(' ', '', (string) $unitPrice) : 0) == 0.0;
    }

    /**
     * Saved lines (offer_items / order_items) without a price.
     *
     * @param  iterable<Model>  $items
     */
    public static function count(iterable $items): int
    {
        $count = 0;

        foreach ($items as $item) {
            if (self::isUnpriced($item->getAttribute('unit_price'), $item->getAttribute('price_source'))) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Editor lines (Livewire arrays with unit_price + manual): the key of the first unpriced one and how many there are.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{count: int, first: ?string}
     */
    public static function inEditor(array $lines): array
    {
        $unpriced = array_values(array_filter($lines, fn (array $line): bool => ($line['product_id'] ?? null) !== null
            && self::isUnpriced($line['unit_price'] ?? 0, (bool) ($line['manual'] ?? false))));

        return ['count' => count($unpriced), 'first' => $unpriced === [] ? null : (string) $unpriced[0]['key']];
    }

    public static function offerMessage(int $count): string
    {
        return trans_choice('unpriced.offer_send', $count, ['count' => $count]);
    }

    public static function orderMessage(int $count): string
    {
        return trans_choice('unpriced.order_accept', $count, ['count' => $count]);
    }
}
