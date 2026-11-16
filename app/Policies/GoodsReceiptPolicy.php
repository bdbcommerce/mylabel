<?php

namespace App\Policies;

use App\Enums\PurchaseOrderStatus;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\User;

/**
 * Goods receipts (S12 review G38 as changed by the addendum §1–§2). Everyone with goods-receipts.view sees every
 * receipt (no scope); expenses and landed cost only for config crm.purchase_orders.money_visible_to (admin, purchase
 * manager, finance), like PO money. goods-receipts.manage (purchase manager, admin) creates, edits and deletes drafts
 * that aren't waiting and submits them; the submitter (or an approver) withdraws a waiting one. goods-receipts.approve
 * (admin) enters expenses while it waits, returns it with a comment or approves it, never their own (creator or
 * submitter) unless they are the only admin (self_approved); and cancels a posted one. Status checks here pick the
 * buttons; GoodsReceiptWorkflow re-checks them under the locks.
 */
class GoodsReceiptPolicy
{
    /**
     * PO statuses goods can still be received against.
     */
    public const RECEIVABLE = [PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent, PurchaseOrderStatus::PartiallyReceived];

    public function viewAny(User $user): bool
    {
        return $user->can('goods-receipts.view');
    }

    public function view(User $user, GoodsReceipt $receipt): bool
    {
        return $user->can('goods-receipts.view');
    }

    /**
     * Expenses and landed cost (D2 rule, addendum §2).
     */
    public function viewMoney(User $user, ?GoodsReceipt $receipt = null): bool
    {
        return $user->can('goods-receipts.view') && $user->hasAnyRole((array) config('crm.purchase_orders.money_visible_to', []));
    }

    /**
     * "Receive goods" on a PO; the workflow also needs open qty left.
     */
    public function create(User $user, ?PurchaseOrder $purchaseOrder = null): bool
    {
        return $user->can('goods-receipts.manage') && ($purchaseOrder === null || in_array($purchaseOrder->status, self::RECEIVABLE, true));
    }

    /**
     * Count / change a draft that isn't waiting for approval.
     */
    public function update(User $user, GoodsReceipt $receipt): bool
    {
        return $user->can('goods-receipts.manage') && $receipt->isDraft() && ! $receipt->isWaiting();
    }

    public function delete(User $user, GoodsReceipt $receipt): bool
    {
        return $this->update($user, $receipt);
    }

    public function submit(User $user, GoodsReceipt $receipt): bool
    {
        return $this->update($user, $receipt);
    }

    /**
     * Take a waiting receipt back: its submitter, or an approver.
     */
    public function withdraw(User $user, GoodsReceipt $receipt): bool
    {
        return $receipt->isWaiting()
            && (($user->can('goods-receipts.manage') && (int) $receipt->submitted_by === $user->id) || $user->can('goods-receipts.approve'));
    }

    /**
     * May decide at all: Approve shows (possibly disabled with the own-receipt reason), Return works.
     */
    public function decide(User $user, GoodsReceipt $receipt): bool
    {
        return $receipt->isWaiting() && $user->can('goods-receipts.approve');
    }

    public function approve(User $user, GoodsReceipt $receipt): bool
    {
        return $this->decide($user, $receipt) && (! $receipt->isOwnedBy($user) || PriceAgreementPolicy::isSoleAdmin($user));
    }

    public function returnToDraft(User $user, GoodsReceipt $receipt): bool
    {
        return $this->decide($user, $receipt);
    }

    /**
     * Add / change / remove expenses: an approver, while the receipt waits (Q18; the admin's own receipt too).
     */
    public function manageExpenses(User $user, GoodsReceipt $receipt): bool
    {
        return $this->decide($user, $receipt);
    }

    /**
     * Cancel a posted receipt (G20b): admin only.
     */
    public function cancel(User $user, GoodsReceipt $receipt): bool
    {
        return $receipt->isPosted() && $user->can('goods-receipts.approve');
    }
}
