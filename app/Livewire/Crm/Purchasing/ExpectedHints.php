<?php

namespace App\Livewire\Crm\Purchasing;

use App\Enums\PurchaseOrderStatus;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\PurchaseOrderExpectations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * "Expected" hints (S12 G31, spec §3.10) for the product card, the order editor and the order accept preview: the
 * open qty of approved / sent / partly received POs. Only for users with purchase-orders.view; information only (no
 * effect on availability, never on the shop). Text "expected 10 (PO-…, 20 Nov)" names the earliest expected PO.
 */
final class ExpectedHints
{
    /**
     * @param  list<int>  $productIds
     * @return array<int, string> one short hint per product that has expected stock
     */
    public static function for(array $productIds, ?User $viewer): array
    {
        if ($viewer === null || ! $viewer->can('purchase-orders.view')) {
            return [];
        }

        return collect(app(PurchaseOrderExpectations::class)->forProducts($productIds, $viewer))
            ->map(fn (array $rows): string => __('purchasing.expected.hint', [
                'qty' => trim(OfferDocument::quantity(array_sum(array_column($rows, 'open'))).' '.Product::unitLabel($rows[0]['unit'])),
                'number' => $rows[0]['number'],
                'date' => self::date($rows[0]['expected_at']),
            ]))->all();
    }

    /**
     * Rows for the product card: each expected PO plus the POs still waiting for approval (listed as not counted).
     *
     * @return array{rows: list<array{purchase_order_id: string, number: string, expected_at: ?string, open: float, unit: string}>, total: float, pending: Collection<int, PurchaseOrder>}|null
     */
    public static function card(int $productId, ?User $viewer): ?array
    {
        if ($viewer === null || ! $viewer->can('purchase-orders.view')) {
            return null;
        }

        $rows = app(PurchaseOrderExpectations::class)->forProducts([$productId], $viewer)[$productId] ?? [];
        $pending = PurchaseOrder::query()->where('status', PurchaseOrderStatus::PendingApproval)
            ->whereHas('items', fn ($query) => $query->where('product_id', $productId))->orderBy('submitted_at')->get(['id', 'number', 'expected_at', 'status']);

        if ($rows === [] && $pending->isEmpty()) {
            return null;
        }

        return ['rows' => $rows, 'total' => array_sum(array_column($rows, 'open')), 'pending' => $pending];
    }

    public static function date(?string $date): string
    {
        return $date === null ? __('purchasing.expected.no_date') : Carbon::parse($date)->translatedFormat('j M');
    }
}
