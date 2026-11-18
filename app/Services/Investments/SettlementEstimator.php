<?php

namespace App\Services\Investments;

use App\Enums\ClientInvoiceStatus;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InvestmentCarryKind;
use App\Enums\InvestmentCarryStatus;
use App\Enums\InvestmentSettlementKind;
use App\Enums\PaymentStatus;
use App\Models\ClientInvoice;
use App\Models\DeliveryItem;
use App\Models\GoodsReceipt;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentCarryWriteoff;
use App\Models\InvestmentSettlement;
use App\Models\InvestmentSettlementLine;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\GoodsReceiptView;
use App\Services\Documents\Quantity;
use App\Services\Payments\CreditPosition;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The CRM estimate of a settlement (S12b review G13, G14, §8.2, §8.3, §8.5, §8.9). Read-only: it returns a plan, the
 * workflow stores it and applies the carry-over at approval.
 *  - Layers per product, oldest first: carried-in unsold items the agreement holds, then (period settlement only) the
 *    pool's posted receipt lines at S12 landed cost net of VAT, with the pool's funded fraction
 *    min(1, contributions / pool landed cost) (U1). Carried-in items keep their frozen fraction.
 *  - "Funded goods sell first": completed deliveries of the product (accepted qty, delivered by the cut-off, not before
 *    the layer arrived, not yet attributed to any settlement or carry item) consume the layers in time order.
 *  - A consumed sale counts only when its delivery's active client invoice is fully paid and the last allocated bank
 *    payment is dated on or before the cut-off (U4, N3); otherwise it becomes a pending sale (cost not deducted).
 *  - Carried-in pending sales paid by now are recognised; approved write-offs of held items are a cost; a written-off
 *    pending sale paid later is a recovery (revenue only).
 *  - Principal: released = (period: contributions) + tied principal of the held items − tied principal carried out;
 *    tied = cost × frozen fraction (N2, U3).
 */
class SettlementEstimator
{
    public function __construct(private GoodsReceiptView $receipts) {}

    /**
     * @return array<string, mixed>
     */
    public function estimate(InvestmentSettlement $settlement): array
    {
        $agreement = $settlement->agreement;
        $cutOff = Carbon::parse($settlement->cut_off_on->toDateString(), (string) config('app.timezone'))->endOfDay();
        $isPeriod = $settlement->kind === InvestmentSettlementKind::Period;

        $held = self::heldItems($agreement, $isPeriod);
        $pool = $isPeriod ? $this->poolLayers($agreement) : collect();
        $poolCost = DocumentTotals::wholeSum((float) $pool->sum('cost_total'));
        $contributions = $isPeriod ? DocumentTotals::wholeSum((float) $agreement->contributions()->active()->sum('amount')) : 0.0;
        $poolFraction = $poolCost > 0 ? round(min(1.0, $contributions / $poolCost), 6) : ($contributions > 0 ? 1.0 : 0.0);

        // Layers per product: held unsold items first (oldest), then the pool.
        $layers = [];

        foreach ($held->where('kind', InvestmentCarryKind::Unsold)->sortBy([['received_at', 'asc'], ['id', 'asc']]) as $item) {
            $layers[(int) $item->product_id][] = [
                'carry_item_id' => $item->id, 'goods_receipt_item_id' => $item->goods_receipt_item_id, 'product_id' => (int) $item->product_id,
                'milli' => Quantity::milli($item->qty), 'unit_cost' => (float) $item->landed_unit_cost, 'fraction' => (float) $item->funded_fraction,
                'cost' => (float) $item->cost_total, 'received_at' => $item->received_at?->toIso8601String(), 'consumed' => 0,
            ];
        }

        foreach ($pool->sortBy([['received_at', 'asc'], ['goods_receipt_item_id', 'asc']]) as $line) {
            $layers[$line['product_id']][] = $line + ['carry_item_id' => null, 'fraction' => $poolFraction, 'cost' => $line['cost_total'], 'consumed' => 0];
        }

        $sales = [];
        $pending = [];

        foreach ($layers as $productId => &$productLayers) {
            foreach ($this->deliveriesOf($productId, $settlement, $cutOff) as $delivery) {
                $available = $delivery['available'];

                foreach ($productLayers as &$layer) {
                    if ($available <= 0) {
                        break;
                    }

                    $left = $layer['milli'] - $layer['consumed'];

                    if ($left <= 0 || ($layer['received_at'] !== null && Carbon::parse($layer['received_at'])->gt($delivery['delivered_at']))) {
                        continue;
                    }

                    $take = min($left, $available);
                    $cost = self::costAt($layer, $layer['consumed'] + $take) - self::costAt($layer, $layer['consumed']);
                    $layer['consumed'] += $take;
                    $available -= $take;
                    $sale = self::sale($layer, $delivery, $take, $cost);
                    $paid = self::paidState($delivery['invoice'], $cutOff);

                    if ($paid['paid']) {
                        $sales[] = $sale + ['paid_on' => $paid['paid_on']];
                    } else {
                        $pending[] = $sale + ['reason' => $paid['reason'], 'carry_item_id' => null, 'origin_carry_item_id' => $layer['carry_item_id']];
                    }
                }
                unset($layer);
            }
        }
        unset($productLayers);

        // Held pending sales: recognised once paid, else they move on.
        foreach ($held->where('kind', InvestmentCarryKind::PendingSale) as $item) {
            $invoice = self::invoiceFor($item->delivery_item_id);
            $paid = self::paidState($invoice, $cutOff);
            $row = [
                'carry_item_id' => $item->id, 'product_id' => (int) $item->product_id, 'goods_receipt_item_id' => $item->goods_receipt_item_id,
                'delivery_item_id' => $item->delivery_item_id, 'order_item_id' => $item->order_item_id, 'client_invoice_id' => $invoice?->id ?? $item->client_invoice_id,
                'company_id' => $invoice?->company_id, 'qty' => (float) $item->qty, 'unit_cost' => (float) $item->landed_unit_cost,
                'cost_total' => (float) $item->cost_total, 'revenue_net' => (float) $item->revenue_net, 'fraction' => (float) $item->funded_fraction,
            ];

            if ($paid['paid']) {
                $sales[] = $row + ['paid_on' => $paid['paid_on']];
            } else {
                $pending[] = $row + ['reason' => $paid['reason']];
            }
        }

        $unsold = [];

        foreach ($layers as $productLayers) {
            foreach ($productLayers as $layer) {
                $left = $layer['milli'] - $layer['consumed'];

                if ($left > 0) {
                    $unsold[] = [
                        'carry_item_id' => $layer['carry_item_id'], 'goods_receipt_item_id' => $layer['goods_receipt_item_id'],
                        'product_id' => $layer['product_id'], 'qty' => Quantity::fromMilli($left), 'consumed_qty' => Quantity::fromMilli($layer['consumed']),
                        'unit_cost' => $layer['unit_cost'], 'cost_total' => DocumentTotals::wholeSum($layer['cost'] - self::costAt($layer, $layer['consumed'])),
                        'fraction' => $layer['fraction'], 'received_at' => $layer['received_at'],
                    ];
                }
            }
        }

        $consumedCarry = [];

        foreach ($layers as $productLayers) {
            foreach ($productLayers as $layer) {
                if ($layer['carry_item_id'] !== null) {
                    $consumedCarry[$layer['carry_item_id']] = Quantity::fromMilli($layer['consumed']);
                }
            }
        }

        $writeoffs = self::writeoffsDue($agreement, $isPeriod)->map(fn (InvestmentCarryWriteoff $writeoff): array => [
            'writeoff_id' => $writeoff->id, 'carry_item_id' => $writeoff->investment_carry_item_id, 'product_id' => (int) $writeoff->carryItem->product_id,
            'goods_receipt_item_id' => $writeoff->carryItem->goods_receipt_item_id, 'delivery_item_id' => $writeoff->carryItem->delivery_item_id,
            'qty' => (float) $writeoff->carryItem->qty, 'unit_cost' => (float) $writeoff->carryItem->landed_unit_cost,
            'cost_total' => (float) $writeoff->carryItem->cost_total, 'fraction' => (float) $writeoff->carryItem->funded_fraction,
        ])->values()->all();

        $recoveries = self::recoveriesDue($agreement, $cutOff)->map(fn (array $row): array => $row)->values()->all();

        $revenue = DocumentTotals::wholeSum(array_sum(array_column($sales, 'revenue_net')));
        $cost = DocumentTotals::wholeSum(array_sum(array_column($sales, 'cost_total')));
        $writeoffCost = DocumentTotals::wholeSum(array_sum(array_column($writeoffs, 'cost_total')));
        $recoveryRevenue = DocumentTotals::wholeSum(array_sum(array_column($recoveries, 'revenue_net')));
        $weighted = [...$sales, ...$writeoffs];
        $weightBase = array_sum(array_column($weighted, 'cost_total'));
        $fraction = $weightBase > 0
            ? round(array_sum(array_map(fn (array $row): float => $row['cost_total'] * $row['fraction'], $weighted)) / $weightBase, 6)
            : ($recoveries !== [] ? round(array_sum(array_column($recoveries, 'fraction')) / count($recoveries), 6) : $poolFraction);

        $tied = fn (array $rows): float => DocumentTotals::wholeSum(array_sum(array_map(fn (array $row): float => $row['cost_total'] * $row['fraction'], $rows)));
        $tiedIn = DocumentTotals::wholeSum($held->sum(fn (InvestmentCarryItem $item): float => (float) $item->cost_total * (float) $item->funded_fraction)) + $tied($writeoffs);
        $tiedOut = $tied([...$unsold, ...$pending]);
        $carryIn = DocumentTotals::wholeSum((float) $held->sum('cost_total'));

        foreach ($pending as &$row) {
            $row['client_credit'] = $row['company_id'] === null ? 0.0 : max(0.0, CreditPosition::credit((int) $row['company_id']));
        }
        unset($row);

        return [
            'revenue_net' => $revenue,
            'cost_of_sales' => $cost,
            'writeoff_cost' => $writeoffCost,
            'recovery_revenue' => $recoveryRevenue,
            'gross_margin' => DocumentTotals::wholeSum($revenue + $recoveryRevenue - $cost - $writeoffCost),
            'pool_landed_cost' => $poolCost,
            'contributions_total' => $contributions,
            'pool_fraction' => $poolFraction,
            'funded_fraction' => $fraction,
            'carry_in_value' => $carryIn,
            'carry_out_value' => DocumentTotals::wholeSum(array_sum(array_column([...$unsold, ...$pending], 'cost_total'))),
            'pending_sales_value' => DocumentTotals::wholeSum(array_sum(array_column($pending, 'revenue_net'))),
            'principal_tied' => $tiedOut,
            'principal_tied_in' => $tiedIn,
            'principal_released' => max(0.0, DocumentTotals::wholeSum($contributions + $tiedIn - $tiedOut)),
            'is_final' => ! $isPeriod && $unsold === [] && $pending === [],
            'sales' => $sales,
            'pending' => $pending,
            'unsold' => $unsold,
            'consumed_carry' => $consumedCarry,
            'held' => $held->pluck('id')->all(),
            'writeoffs' => $writeoffs,
            'recoveries' => $recoveries,
        ];
    }

    /**
     * Open carry items the agreement holds: the ones carried into it (period settlement), or its own in run-off.
     *
     * @return Collection<int, InvestmentCarryItem>
     */
    public static function heldItems(InvestmentAgreement $agreement, bool $isPeriod): Collection
    {
        return InvestmentCarryItem::query()
            ->where('status', InvestmentCarryStatus::Open)
            ->when($isPeriod, fn ($query) => $query->where('to_agreement_id', $agreement->id),
                fn ($query) => $query->where('from_agreement_id', $agreement->id)->whereNull('to_agreement_id'))
            ->orderBy('id')
            ->get();
    }

    /**
     * Approved write-offs of items the agreement holds, not yet taken into a settlement.
     *
     * @return Collection<int, InvestmentCarryWriteoff>
     */
    public static function writeoffsDue(InvestmentAgreement $agreement, bool $isPeriod): Collection
    {
        return InvestmentCarryWriteoff::query()
            ->whereNotNull('approved_at')
            ->whereNull('investment_settlement_id')
            ->whereHas('carryItem', fn ($query) => $isPeriod
                ? $query->where('to_agreement_id', $agreement->id)
                : $query->where('from_agreement_id', $agreement->id)->whereNull('to_agreement_id'))
            ->with('carryItem')
            ->orderBy('id')
            ->get();
    }

    /**
     * The pool: posted receipts of the tagged POs, one layer per receipt line with accepted qty, at landed cost.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function poolLayers(InvestmentAgreement $agreement): Collection
    {
        return GoodsReceipt::query()
            ->whereIn('purchase_order_id', $agreement->purchaseOrders()->select('id'))
            ->where('status', GoodsReceiptStatus::Posted)
            ->with('items')
            ->orderBy('received_at')
            ->get()
            ->flatMap(function (GoodsReceipt $receipt): array {
                $products = $receipt->items->pluck('product_id', 'id');

                return array_map(fn (array $line): array => [
                    'goods_receipt_item_id' => $line['goods_receipt_item_id'],
                    'product_id' => (int) $products[$line['goods_receipt_item_id']],
                    'milli' => Quantity::milli($line['qty']),
                    'unit_cost' => round($line['landed_total'] / max($line['qty'], 0.001), 2),
                    'cost_total' => DocumentTotals::wholeSum((float) $line['landed_total']),
                    'received_at' => ($receipt->received_at ?? $receipt->approved_at)?->toIso8601String(),
                ], $this->receipts->landedCost($receipt)['lines']);
            })
            ->values();
    }

    /**
     * Completed deliveries of a product up to the cut-off with qty not yet attributed elsewhere, oldest first.
     *
     * @return list<array{delivery_item: DeliveryItem, delivered_at: CarbonInterface, available: int, invoice: ?ClientInvoice}>
     */
    private function deliveriesOf(int $productId, InvestmentSettlement $settlement, CarbonInterface $cutOff): array
    {
        $items = DeliveryItem::query()
            ->whereHas('orderItem', fn ($query) => $query->where('product_id', $productId))
            ->whereHas('delivery', fn ($query) => $query->completed()->where('delivered_at', '<=', $cutOff))
            ->where('qty_accepted', '>', 0)
            ->with(['delivery', 'orderItem'])
            ->get()
            ->sortBy(fn (DeliveryItem $item): string => $item->delivery->delivered_at?->format('YmdHis').str_pad((string) $item->id, 10, '0', STR_PAD_LEFT));

        $attributed = self::attributedMilli($items->pluck('id')->all(), $settlement->id);
        $rows = [];

        foreach ($items as $item) {
            $available = Quantity::milli($item->qty_accepted) - ($attributed[$item->id] ?? 0);

            if ($available > 0) {
                $rows[] = ['delivery_item' => $item, 'delivered_at' => $item->delivery->delivered_at, 'available' => $available, 'invoice' => self::invoiceFor($item->id)];
            }
        }

        return $rows;
    }

    /**
     * Qty of these delivery lines already attributed to funded goods: sale lines of other settlements and pending-sale
     * carry items (any status), so two investors of one product never count the same sale.
     *
     * @param  list<int>  $deliveryItemIds
     * @return array<int, int>
     */
    private static function attributedMilli(array $deliveryItemIds, int $exceptSettlementId): array
    {
        $milli = [];
        $add = function (int $id, mixed $qty) use (&$milli): void {
            $milli[$id] = ($milli[$id] ?? 0) + Quantity::milli($qty);
        };

        // A sale line of a recognised pending-sale item is already counted through that item.
        InvestmentSettlementLine::query()->whereIn('delivery_item_id', $deliveryItemIds)->where('kind', 'sale')
            ->where(fn ($query) => $query->whereNull('investment_carry_item_id')
                ->orWhereHas('carryItem', fn ($query) => $query->where('kind', '!=', InvestmentCarryKind::PendingSale)))
            ->where('investment_settlement_id', '!=', $exceptSettlementId)
            ->get(['delivery_item_id', 'qty'])->each(fn ($line) => $add((int) $line->delivery_item_id, $line->qty));
        InvestmentCarryItem::query()->whereIn('delivery_item_id', $deliveryItemIds)->where('kind', InvestmentCarryKind::PendingSale)
            ->get(['delivery_item_id', 'qty'])->each(fn ($item) => $add((int) $item->delivery_item_id, $item->qty));

        return $milli;
    }

    public static function invoiceFor(?int $deliveryItemId): ?ClientInvoice
    {
        if ($deliveryItemId === null) {
            return null;
        }

        $deliveryId = DeliveryItem::query()->whereKey($deliveryItemId)->value('delivery_id');

        return $deliveryId === null ? null : ClientInvoice::query()->where('delivery_id', $deliveryId)
            ->where('status', '!=', ClientInvoiceStatus::Cancelled)->latest('issued_at')->first();
    }

    /**
     * §8.3: fully paid, and every allocated payment's bank date on or before the cut-off.
     *
     * @return array{paid: bool, paid_on: ?string, reason: ?string}
     */
    public static function paidState(?ClientInvoice $invoice, CarbonInterface $cutOff): array
    {
        if ($invoice === null || $invoice->status === ClientInvoiceStatus::Draft) {
            return ['paid' => false, 'paid_on' => null, 'reason' => 'no_invoice'];
        }

        if ($invoice->status !== ClientInvoiceStatus::Paid) {
            return ['paid' => false, 'paid_on' => null, 'reason' => $invoice->status === ClientInvoiceStatus::PartiallyPaid ? 'partly_paid' : 'unpaid'];
        }

        $last = $invoice->allocations()->active()
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->where('payments.status', PaymentStatus::Confirmed)
            ->max('payments.paid_at');
        $paidAt = $last !== null ? Carbon::parse($last) : $invoice->issued_at;

        if ($paidAt === null || $paidAt->gt($cutOff)) {
            return ['paid' => false, 'paid_on' => $paidAt?->toDateString(), 'reason' => 'paid_after_cut_off'];
        }

        return ['paid' => true, 'paid_on' => $paidAt->toDateString(), 'reason' => null];
    }

    /**
     * Written-off pending sales of the chain whose invoice is now paid (§8.9 recovery), not recovered yet.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private static function recoveriesDue(InvestmentAgreement $agreement, CarbonInterface $cutOff): Collection
    {
        return InvestmentCarryWriteoff::query()
            ->whereNotNull('approved_at')->whereNotNull('investment_settlement_id')->whereNull('recovered_in_settlement_id')
            ->whereHas('carryItem', fn ($query) => $query->where('chain_root_id', $agreement->chainRootId())->where('kind', InvestmentCarryKind::PendingSale))
            ->with('carryItem')
            ->get()
            ->filter(fn (InvestmentCarryWriteoff $writeoff): bool => self::paidState(self::invoiceFor($writeoff->carryItem->delivery_item_id), $cutOff)['paid'])
            ->map(fn (InvestmentCarryWriteoff $writeoff): array => [
                'writeoff_id' => $writeoff->id, 'carry_item_id' => $writeoff->investment_carry_item_id, 'product_id' => (int) $writeoff->carryItem->product_id,
                'delivery_item_id' => $writeoff->carryItem->delivery_item_id, 'qty' => (float) $writeoff->carryItem->qty,
                'revenue_net' => (float) $writeoff->carryItem->revenue_net, 'fraction' => (float) $writeoff->carryItem->funded_fraction,
            ]);
    }

    /**
     * The whole-UZS cost of the first $milli of a layer: the layer total split by quantity, rounded cumulatively, so the
     * chunks sold and the remainder carried always add up to the layer total exactly (never a rounded unit cost × qty).
     *
     * @param  array<string, mixed>  $layer
     */
    private static function costAt(array $layer, int $milli): float
    {
        return $layer['milli'] > 0 ? DocumentTotals::wholeSum((float) $layer['cost'] * $milli / $layer['milli']) : 0.0;
    }

    /**
     * @param  array<string, mixed>  $layer
     * @param  array<string, mixed>  $delivery
     * @return array<string, mixed>
     */
    private static function sale(array $layer, array $delivery, int $milli, float $cost): array
    {
        $qty = Quantity::fromMilli($milli);
        $orderItem = $delivery['delivery_item']->orderItem;
        $netUnit = (float) $orderItem->qty > 0 ? ((float) $orderItem->line_total - (float) $orderItem->vat_amount) / (float) $orderItem->qty : 0.0;

        return [
            'product_id' => $layer['product_id'], 'goods_receipt_item_id' => $layer['goods_receipt_item_id'], 'carry_item_id' => $layer['carry_item_id'],
            'delivery_item_id' => $delivery['delivery_item']->id, 'order_item_id' => $orderItem->id, 'client_invoice_id' => $delivery['invoice']?->id,
            'company_id' => $delivery['delivery_item']->delivery->company_id, 'qty' => $qty, 'unit_cost' => $layer['unit_cost'],
            'cost_total' => $cost, 'revenue_net' => DocumentTotals::wholeSum($netUnit * $qty),
            'fraction' => $layer['fraction'], 'received_at' => $layer['received_at'],
        ];
    }
}
