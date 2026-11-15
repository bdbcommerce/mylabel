<?php

namespace App\Services\Pricing;

use App\Enums\PriceSource;
use App\Models\PriceAgreement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * "Prices changed: agreement PA-… started/ended" (S8 review §6.4): a draft offer or a new order re-prices its
 * non-manual lines on every save; when the client's agreement in force changed since the last save, the editor says
 * so and names the lines whose price moved, so it is never silent. Sent offers and accepted orders are never saved
 * through this path, so they keep their prices.
 */
class RepriceNotice
{
    /**
     * The lines as they were before the save, for compare().
     *
     * @param  Collection<int, Model>  $items
     * @return array{agreement: ?string, prices: array<int, float>}
     */
    public static function snapshot(?string $agreementId, Collection $items): array
    {
        return [
            'agreement' => $agreementId,
            'prices' => $items->filter(fn (Model $item): bool => $item->getAttribute('price_source') !== PriceSource::Manual && $item->getAttribute('product_id') !== null)
                ->mapWithKeys(fn (Model $item): array => [(int) $item->getAttribute('product_id') => (float) $item->getAttribute('unit_price')])
                ->all(),
        ];
    }

    /**
     * The message, or null when the agreement didn't change or no automatic price moved.
     *
     * @param  array{agreement: ?string, prices: array<int, float>}  $before
     * @param  Collection<int, Model>  $items  the saved lines
     */
    public static function compare(array $before, ?string $agreementId, Collection $items): ?string
    {
        if ($before['agreement'] === $agreementId) {
            return null;
        }

        $changed = $items->filter(function (Model $item) use ($before): bool {
            $productId = (int) $item->getAttribute('product_id');

            return $item->getAttribute('price_source') !== PriceSource::Manual
                && array_key_exists($productId, $before['prices'])
                && round($before['prices'][$productId], 2) !== round((float) $item->getAttribute('unit_price'), 2);
        })->map(fn (Model $item): string => (string) $item->getAttribute('name'))->values();

        if ($changed->isEmpty()) {
            return null;
        }

        $started = $agreementId !== null ? PriceAgreement::withTrashed()->find($agreementId) : null;
        $ended = $before['agreement'] !== null ? PriceAgreement::withTrashed()->find($before['agreement']) : null;

        $message = $started !== null
            ? __('agreements.reprice.started', ['number' => $started->number])
            : __('agreements.reprice.ended', ['number' => $ended?->number ?? '—']);

        return $message.' '.trans_choice('agreements.reprice.lines', $changed->count(), ['count' => $changed->count(), 'lines' => $changed->take(5)->implode(', ')]);
    }
}
