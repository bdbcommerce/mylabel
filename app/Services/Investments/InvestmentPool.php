<?php

namespace App\Services\Investments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\PurchaseOrderStatus;
use App\Models\GoodsReceipt;
use App\Models\InvestmentAgreement;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The agreement's pool = the POs tagged to it (S12b review G10, G11). Admin or finance (investments.manage) tag a PO
 * to an active agreement, or remove the tag, until any receipt of that PO is approved; one PO belongs to at most one
 * agreement (several investors per period each have their own POs). The tag is logged on the agreement only and
 * written without touching the PO's updated_at, so purchase managers never see it (PO history, edit conflicts,
 * payloads: PurchaseOrder hides the columns).
 */
class InvestmentPool
{
    public function __construct(private StatusRecorder $history) {}

    /**
     * @throws TransitionNotAllowed
     */
    public function tag(InvestmentAgreement $agreement, PurchaseOrder $purchaseOrder, User $actor): void
    {
        Gate::forUser($actor)->authorize('tagPurchaseOrders', $agreement);

        DB::transaction(function () use ($agreement, $purchaseOrder, $actor): void {
            $lockedAgreement = $this->lockAgreement($agreement);
            Gate::forUser($actor)->authorize('tagPurchaseOrders', $lockedAgreement);
            $locked = $this->lockPurchaseOrder($purchaseOrder);

            if ($locked->investment_agreement_id === $lockedAgreement->id) {
                return;
            }

            if ($locked->investment_agreement_id !== null) {
                throw new TransitionNotAllowed(__('investments.errors.po_in_other_agreement', [
                    'number' => InvestmentAgreement::query()->whereKey($locked->investment_agreement_id)->value('number'),
                ]));
            }

            if ($locked->status === PurchaseOrderStatus::Cancelled) {
                throw new TransitionNotAllowed(__('investments.errors.po_cancelled'));
            }

            $this->assertNoApprovedReceipt($locked);
            self::writeTag($locked, $lockedAgreement, $actor);
            $this->history->event($lockedAgreement, $lockedAgreement->status, DocumentHistoryEvent::PurchaseOrderTagged, $actor, null, null, ['purchase_order' => $locked->number]);
        });
    }

    /**
     * @throws TransitionNotAllowed
     */
    public function untag(PurchaseOrder $purchaseOrder, User $actor): void
    {
        $agreement = InvestmentAgreement::query()->find($purchaseOrder->investment_agreement_id);

        if ($agreement === null) {
            return;
        }

        Gate::forUser($actor)->authorize('tagPurchaseOrders', $agreement);

        DB::transaction(function () use ($agreement, $purchaseOrder, $actor): void {
            $lockedAgreement = $this->lockAgreement($agreement);
            Gate::forUser($actor)->authorize('tagPurchaseOrders', $lockedAgreement);
            $locked = $this->lockPurchaseOrder($purchaseOrder);

            if ($locked->investment_agreement_id !== $lockedAgreement->id) {
                return;
            }

            $this->assertNoApprovedReceipt($locked);
            self::writeTag($locked, null, null);
            $this->history->event($lockedAgreement, $lockedAgreement->status, DocumentHistoryEvent::PurchaseOrderUntagged, $actor, null, null, ['purchase_order' => $locked->number]);
        });
    }

    /**
     * Whether the tag may still change: no receipt of the PO was ever approved (a later cancelled one counts too).
     */
    public static function tagLocked(PurchaseOrder $purchaseOrder): bool
    {
        return GoodsReceipt::query()->where('purchase_order_id', $purchaseOrder->id)->whereNotNull('approved_at')->exists();
    }

    /**
     * Write the tag columns directly (no model events, no updated_at bump).
     */
    public static function writeTag(PurchaseOrder $purchaseOrder, ?InvestmentAgreement $agreement, ?User $actor): void
    {
        $values = [
            'investment_agreement_id' => $agreement?->id,
            'investment_tagged_by' => $agreement === null ? null : $actor?->id,
            'investment_tagged_at' => $agreement === null ? null : now(),
        ];

        PurchaseOrder::withTrashed()->whereKey($purchaseOrder->id)->toBase()->update($values);
        $purchaseOrder->forceFill($values)->syncOriginalAttributes(array_keys($values));
    }

    /**
     * @throws TransitionNotAllowed
     */
    private function assertNoApprovedReceipt(PurchaseOrder $purchaseOrder): void
    {
        if (self::tagLocked($purchaseOrder)) {
            throw new TransitionNotAllowed(__('investments.errors.po_receipt_approved', ['number' => $purchaseOrder->number]));
        }
    }

    private function lockAgreement(InvestmentAgreement $agreement): InvestmentAgreement
    {
        $locked = InvestmentAgreement::query()->whereKey($agreement->id)->lockForUpdate()->first();

        if ($locked === null) {
            throw new TransitionNotAllowed(__('investments.errors.gone'));
        }

        return $locked;
    }

    private function lockPurchaseOrder(PurchaseOrder $purchaseOrder): PurchaseOrder
    {
        $locked = PurchaseOrder::query()->whereKey($purchaseOrder->id)->lockForUpdate()->first();

        if ($locked === null) {
            throw new TransitionNotAllowed(__('purchase_orders.errors.gone'));
        }

        return $locked;
    }
}
