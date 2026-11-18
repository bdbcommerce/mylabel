<?php

namespace App\Services\Investments;

use App\Enums\GoodsReceiptStatus;
use App\Enums\InvestmentCarryStatus;
use App\Enums\InvestmentPayoutStatus;
use App\Enums\InvestmentPayoutType;
use App\Enums\InvestmentSettlementStatus;
use App\Models\GoodsReceipt;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentSettlement;
use App\Models\PurchaseOrder;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\GoodsReceiptView;
use Illuminate\Support\Collection;

/**
 * Read-only figures the S12b screens show (spec §3.1, §3.2, §3.6): the pool's landed cost (posted receipts of the
 * tagged POs, as the estimate counts it), contributions, the funded fraction, the principal bar (returned / tied /
 * free) and the chain's loss balance. Display only; the settlement engine is the source of truth for money owed.
 */
class InvestmentFigures
{
    public function __construct(private GoodsReceiptView $receipts) {}

    /**
     * @return array{cost: float, receipts: int, approved: int}
     */
    public function purchaseOrder(PurchaseOrder $purchaseOrder): array
    {
        $receipts = GoodsReceipt::query()->where('purchase_order_id', $purchaseOrder->id)->where('status', '!=', GoodsReceiptStatus::Cancelled)->get();
        $cost = $receipts->where('status', GoodsReceiptStatus::Posted)->sum(fn (GoodsReceipt $receipt): float => array_sum(array_map(
            fn (array $line): float => DocumentTotals::wholeSum($line['landed_total']), $this->receipts->landedCost($receipt)['lines'],
        )));

        return ['cost' => DocumentTotals::wholeSum($cost), 'receipts' => $receipts->count(), 'approved' => $receipts->where('status', GoodsReceiptStatus::Posted)->count()];
    }

    public function poolCost(InvestmentAgreement $agreement): float
    {
        return DocumentTotals::wholeSum($agreement->purchaseOrders()->get()->sum(fn (PurchaseOrder $purchaseOrder): float => $this->purchaseOrder($purchaseOrder)['cost']));
    }

    public static function contributed(InvestmentAgreement $agreement): float
    {
        return DocumentTotals::wholeSum((float) $agreement->contributions()->active()->sum('amount'));
    }

    public function fraction(InvestmentAgreement $agreement): float
    {
        $pool = $this->poolCost($agreement);

        return $pool > 0 ? min(1.0, self::contributed($agreement) / $pool) : 0.0;
    }

    /**
     * @return array{contributed: float, returned: float, tied: float, free: float}
     */
    public static function principal(InvestmentAgreement $agreement): array
    {
        $returned = (float) $agreement->payouts()->whereIn('type', [InvestmentPayoutType::PrincipalReturn, InvestmentPayoutType::Rollover])
            ->where('status', InvestmentPayoutStatus::Paid)->get()->sum(fn ($payout): float => InvestmentAccounts::consumed($payout));
        $tied = (float) InvestmentCarryItem::query()->where('status', InvestmentCarryStatus::Open)
            ->where(fn ($query) => $query->where('to_agreement_id', $agreement->id)->orWhere(fn ($query) => $query->where('from_agreement_id', $agreement->id)->whereNull('to_agreement_id')))
            ->get()->sum(fn (InvestmentCarryItem $item): float => (float) $item->cost_total * (float) $item->funded_fraction);

        return [
            'contributed' => self::contributed($agreement),
            'returned' => DocumentTotals::wholeSum($returned),
            'tied' => DocumentTotals::wholeSum($tied),
            'free' => InvestmentAccounts::principalCap($agreement),
        ];
    }

    public static function lossBalance(string $chainRootId): float
    {
        $last = InvestmentSettlement::query()->where('chain_root_id', $chainRootId)->where('status', InvestmentSettlementStatus::Approved)
            ->orderByDesc('approved_at')->orderByDesc('id')->first();

        return (float) ($last?->loss_carried_forward ?? 0) - (float) ($last?->loss_lapsed ?? 0);
    }

    /**
     * The chain an agreement belongs to, oldest first.
     *
     * @return Collection<int, InvestmentAgreement>
     */
    public static function chain(InvestmentAgreement $agreement): Collection
    {
        $root = $agreement->chainRootId();

        return InvestmentAgreement::query()->where(fn ($query) => $query->whereKey($root)->orWhere('chain_root_id', $root))
            ->orderBy('starts_on')->orderBy('created_at')->get(['id', 'number', 'status', 'starts_on', 'ends_on', 'submitted_at']);
    }
}
