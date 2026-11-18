<?php

namespace App\Livewire\Crm\Purchasing\Concerns;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\GoodsReceipt;
use App\Models\InvestmentAgreement;
use App\Models\PurchaseOrder;
use App\Services\Documents\GoodsReceiptWorkflow;
use App\Services\Documents\PurchaseOrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Investments\InvestmentPool;
use Closure;

/**
 * The commands of a purchase order's panel (S12 spec §3.4), shared by the PO page and the list's quick view. Each
 * goes through PurchaseOrderWorkflow, which authorises on the locked row (no right = 403) and re-checks the status; a
 * PO that merely moved on gets the reason back in the dialog. Called from x-crm.confirm-modal: a returned string is
 * shown in the dialog, null closes it.
 */
trait PurchaseOrderPanelActions
{
    public ?string $notice = null;

    abstract protected function panelPurchaseOrder(): ?PurchaseOrder;

    protected function afterPanelAction(): void {}

    /**
     * S12b G10 (spec §3.7): tag the PO to an active agreement (admin, finance), while no receipt is approved.
     */
    public function tagToAgreement(InvestmentPool $pool, string $agreementId = ''): ?string
    {
        $agreement = InvestmentAgreement::query()->find($agreementId);

        if ($agreement === null) {
            return __('investments_ui.po.pick');
        }

        return $this->runOnPurchaseOrder(function (PurchaseOrder $purchaseOrder) use ($pool, $agreement): string {
            $pool->tag($agreement, $purchaseOrder, auth()->user());

            return __('investments_ui.po.tagged', ['number' => $agreement->number]);
        });
    }

    public function untagFromAgreement(InvestmentPool $pool): ?string
    {
        return $this->runOnPurchaseOrder(function (PurchaseOrder $purchaseOrder) use ($pool): string {
            $pool->untag($purchaseOrder, auth()->user());

            return __('investments_ui.po.untagged');
        });
    }

    public function submitPurchaseOrder(PurchaseOrderWorkflow $workflow): ?string
    {
        return $this->runOnPurchaseOrder(function (PurchaseOrder $purchaseOrder) use ($workflow): string {
            $submitted = $workflow->submit($purchaseOrder, auth()->user());

            return __($submitted->status === PurchaseOrderStatus::PendingApproval ? 'purchasing.flash.submitted_pending' : 'purchasing.flash.submitted_auto');
        });
    }

    public function withdrawPurchaseOrder(PurchaseOrderWorkflow $workflow): ?string
    {
        return $this->runOnPurchaseOrder(fn (PurchaseOrder $purchaseOrder): string => tap(__('purchasing.flash.withdrawn'), fn () => $workflow->withdraw($purchaseOrder, auth()->user())));
    }

    public function approvePurchaseOrder(PurchaseOrderWorkflow $workflow): ?string
    {
        return $this->runOnPurchaseOrder(fn (PurchaseOrder $purchaseOrder): string => tap(__('purchasing.flash.approved'), fn () => $workflow->approve($purchaseOrder, auth()->user())));
    }

    public function returnPurchaseOrder(PurchaseOrderWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->runOnPurchaseOrder(fn (PurchaseOrder $purchaseOrder): string => tap(__('purchasing.flash.returned'), fn () => $workflow->returnToDraft($purchaseOrder, auth()->user(), $reason)));
    }

    public function markPurchaseOrderSent(PurchaseOrderWorkflow $workflow): ?string
    {
        return $this->runOnPurchaseOrder(fn (PurchaseOrder $purchaseOrder): string => tap(__('purchasing.flash.sent'), fn () => $workflow->markSent($purchaseOrder, auth()->user())));
    }

    public function reopenPurchaseOrder(PurchaseOrderWorkflow $workflow, string $reason = ''): ?string
    {
        $purchaseOrder = $this->panelPurchaseOrder();
        $error = $this->runOnPurchaseOrder(fn (PurchaseOrder $po): string => tap(__('purchasing.flash.reopened'), fn () => $workflow->reopen($po, auth()->user(), $reason)));

        if ($error === null && $purchaseOrder !== null) {
            session()->flash('status', __('purchasing.flash.reopened'));
            $this->redirectRoute('crm.purchase-orders.edit', $purchaseOrder, navigate: false);
        }

        return $error;
    }

    public function closePurchaseOrder(PurchaseOrderWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->runOnPurchaseOrder(fn (PurchaseOrder $purchaseOrder): string => tap(__('purchasing.flash.closed'), fn () => $workflow->closeRemaining($purchaseOrder, auth()->user(), $reason)));
    }

    public function cancelPurchaseOrder(PurchaseOrderWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->runOnPurchaseOrder(fn (PurchaseOrder $purchaseOrder): string => tap(__('purchasing.flash.cancelled'), fn () => $workflow->cancel($purchaseOrder, auth()->user(), $reason)));
    }

    public function deletePurchaseOrder(PurchaseOrderWorkflow $workflow): ?string
    {
        $error = $this->runOnPurchaseOrder(fn (PurchaseOrder $purchaseOrder): string => tap(__('purchasing.flash.deleted'), fn () => $workflow->delete($purchaseOrder, auth()->user())));

        if ($error === null) {
            session()->flash('status', __('purchasing.flash.deleted'));
            $this->redirectRoute('crm.purchase-orders', navigate: false);
        }

        return $error;
    }

    /**
     * "Receive goods" (Q10): opens the viewer's own open draft receipt of this PO if there is one, else creates the
     * numbered draft and opens it.
     */
    public function receiveGoods(GoodsReceiptWorkflow $receipts): ?string
    {
        $purchaseOrder = $this->panelPurchaseOrder();

        if ($purchaseOrder === null) {
            return __('purchase_orders.errors.gone');
        }

        $existing = GoodsReceipt::query()->where('purchase_order_id', $purchaseOrder->id)->where('status', GoodsReceiptStatus::Draft)
            ->whereNull('submitted_at')->where('created_by', auth()->id())->latest()->first();

        if ($existing !== null) {
            session()->flash('status', __('purchasing.flash.draft_opened'));
            $this->redirectRoute('crm.goods-receipts.show', $existing, navigate: false);

            return null;
        }

        try {
            $receipt = $receipts->create($purchaseOrder, auth()->user());
        } catch (TransitionNotAllowed $exception) {
            $this->addError('transition', $exception->getMessage());

            return $exception->getMessage();
        }

        $this->redirectRoute('crm.goods-receipts.show', $receipt, navigate: false);

        return null;
    }

    /**
     * @param  Closure(PurchaseOrder): string  $action  returns the success notice
     */
    private function runOnPurchaseOrder(Closure $action): ?string
    {
        $purchaseOrder = $this->panelPurchaseOrder();

        if ($purchaseOrder === null) {
            return __('purchase_orders.errors.gone');
        }

        $this->resetErrorBag('transition');

        try {
            $this->notice = $action($purchaseOrder);
        } catch (TransitionNotAllowed $exception) {
            return $exception->getMessage();
        }

        $this->afterPanelAction();

        return null;
    }
}
