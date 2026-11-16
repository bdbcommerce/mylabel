<?php

namespace App\Services\Documents;

use App\Enums\ExpenseAllocationMethod;
use App\Models\GoodsReceiptExpense;
use App\Models\GoodsReceiptItem;
use Illuminate\Support\Collection;

/**
 * How one receipt expense is split over the receipt's accepted lines (S12 addendum §3):
 *
 * - basis per accepted line (qty_received > 0; rejected qty and 0-accepted lines get nothing): value = PO unit price
 *   excl. VAT (whole sum) × accepted qty; qty = accepted qty; weight = products.weight × accepted qty, refused when
 *   any accepted line's product has no weight; by hand = the typed incl.-VAT share, which must add up exactly to
 *   the expense amount.
 * - the incl.-VAT amount and the net amount (amount − its VAT, what goes into cost) are each split in proportion to
 *   the basis in whole sums by the largest-remainder method (rounded down, the sums left over one each to the largest
 *   fractions; tie: larger basis, then the first line), so shares are never negative and always add up exactly.
 */
class ReceiptExpenseAllocator
{
    /**
     * The allocation rows for $expense over $items (each with purchaseOrderItem and product loaded).
     *
     * @param  Collection<int, GoodsReceiptItem>  $items
     * @return list<array{goods_receipt_item_id: int, purchase_order_item_id: int, basis: float, amount: float, net_amount: float}>
     *
     * @throws TransitionNotAllowed
     */
    public function allocate(GoodsReceiptExpense $expense, Collection $items): array
    {
        $accepted = $items->filter(fn (GoodsReceiptItem $item): bool => Quantity::milli($item->qty_received) > 0)->sortBy('line_no')->values();

        if ($accepted->isEmpty()) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.expense_nothing_accepted'));
        }

        $amount = (int) round((float) $expense->amount);
        $net = (int) round($expense->netAmount());
        $bases = $this->bases($expense, $accepted, $amount);
        $keys = $accepted->pluck('id')->all();

        $gross = $expense->allocation_method === ExpenseAllocationMethod::Manual
            ? array_combine($keys, array_map(fn (float $basis): int => (int) round($basis), $bases))
            : self::split($amount, array_combine($keys, $bases));
        $netShares = self::split($net, array_combine($keys, $bases));

        return $accepted->values()->map(fn (GoodsReceiptItem $item, int $index): array => [
            'goods_receipt_item_id' => $item->id,
            'purchase_order_item_id' => (int) $item->purchase_order_item_id,
            'basis' => round($bases[$index], 3),
            'amount' => (float) $gross[$item->id],
            'net_amount' => (float) $netShares[$item->id],
        ])->all();
    }

    /**
     * Products of accepted lines without a weight (for the weight method's refusal), as SKUs / names.
     *
     * @param  Collection<int, GoodsReceiptItem>  $items
     * @return list<string>
     */
    public static function missingWeights(Collection $items): array
    {
        return $items->filter(fn (GoodsReceiptItem $item): bool => Quantity::milli($item->qty_received) > 0 && (float) ($item->product?->weight ?? 0) <= 0)
            ->map(fn (GoodsReceiptItem $item): string => (string) ($item->product?->sku ?: $item->product?->name ?: $item->purchaseOrderItem?->name))
            ->values()->all();
    }

    /**
     * Split a whole $total in proportion to $bases by the largest-remainder method (QA m2: never negative). The shares
     * add up to $total exactly.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, float|int>  $bases
     * @return array<TKey, int>
     */
    public static function split(int $total, array $bases): array
    {
        if ($bases === []) {
            return [];
        }

        $sum = array_sum($bases);

        if ($sum <= 0) {
            // No basis at all: everything on the first line (callers refuse this case before).
            $shares = array_map(fn (): int => 0, $bases);
            $shares[array_key_first($bases)] = $total;

            return $shares;
        }

        // Largest remainder: every line gets its exact share rounded down, then the sums left over go one each to the
        // lines with the largest fractions (tie: larger basis, then the earlier line). Never negative, adds up exactly,
        // and equals "whole sum, half up" whenever that already adds up.
        $shares = [];
        $fractions = [];
        $position = 0;

        foreach ($bases as $key => $basis) {
            $exact = $total * $basis / $sum;
            $shares[$key] = (int) floor($exact + 1e-9);
            $fractions[] = ['key' => $key, 'fraction' => round($exact - $shares[$key], 9), 'basis' => $basis, 'position' => $position++];
        }

        usort($fractions, fn (array $a, array $b): int => [$b['fraction'], $b['basis'], $a['position']] <=> [$a['fraction'], $a['basis'], $b['position']]);
        $left = $total - array_sum($shares);

        for ($index = 0; $left > 0; $index = ($index + 1) % count($fractions), $left--) {
            $shares[$fractions[$index]['key']]++;
        }

        return $shares;
    }

    /**
     * @param  Collection<int, GoodsReceiptItem>  $accepted
     * @return list<float>
     *
     * @throws TransitionNotAllowed
     */
    private function bases(GoodsReceiptExpense $expense, Collection $accepted, int $amount): array
    {
        return match ($expense->allocation_method) {
            ExpenseAllocationMethod::Value => $accepted->map(fn (GoodsReceiptItem $item): float => DocumentTotals::netUnitPrice($item->purchaseOrderItem->unit_price, $item->purchaseOrderItem->vat_rate) * Quantity::fromMilli(Quantity::milli($item->qty_received)))->all(),
            ExpenseAllocationMethod::Qty => $accepted->map(fn (GoodsReceiptItem $item): float => Quantity::fromMilli(Quantity::milli($item->qty_received)))->all(),
            ExpenseAllocationMethod::Weight => $this->weightBases($accepted),
            ExpenseAllocationMethod::Manual => $this->manualBases($expense, $accepted, $amount),
        };
    }

    /**
     * @param  Collection<int, GoodsReceiptItem>  $accepted
     * @return list<float>
     */
    private function weightBases(Collection $accepted): array
    {
        $missing = self::missingWeights($accepted);

        if ($missing !== []) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.weight_missing', ['products' => implode(', ', $missing)]));
        }

        return $accepted->map(fn (GoodsReceiptItem $item): float => (float) $item->product->weight * Quantity::fromMilli(Quantity::milli($item->qty_received)))->all();
    }

    /**
     * @param  Collection<int, GoodsReceiptItem>  $accepted
     * @return list<float>
     */
    private function manualBases(GoodsReceiptExpense $expense, Collection $accepted, int $amount): array
    {
        $shares = (array) ($expense->manual_shares ?? []);
        $acceptedLines = $accepted->pluck('purchase_order_item_id')->map(fn ($id): int => (int) $id)->all();

        foreach ($shares as $poItemId => $share) {
            if ((int) round((float) $share) !== 0 && ! in_array((int) $poItemId, $acceptedLines, true)) {
                throw new TransitionNotAllowed(__('goods_receipts.errors.manual_line_not_accepted'));
            }
        }

        $bases = $accepted->map(fn (GoodsReceiptItem $item): float => (float) (int) round((float) ($shares[$item->purchase_order_item_id] ?? $shares[(string) $item->purchase_order_item_id] ?? 0)))->all();
        $sum = (int) array_sum($bases);

        if ($sum !== $amount) {
            throw new TransitionNotAllowed(__('goods_receipts.errors.manual_sum', [
                'sum' => OfferDocument::money($sum),
                'amount' => OfferDocument::money($amount),
            ]));
        }

        return $bases;
    }
}
