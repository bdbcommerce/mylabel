<?php

namespace App\Policies;

use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\User;

/**
 * Purchase orders (S12 review G1, G2, G11, G38; user 2026-11-16 D2, D3). Everyone with purchase-orders.view sees every
 * PO (no own-records scope); money only for config crm.purchase_orders.money_visible_to (admin, purchase manager,
 * finance). purchase-orders.manage (purchase manager, admin) creates, edits drafts, submits, marks sent, reopens,
 * closes and cancels. purchase-orders.approve (admin) approves or returns a PO waiting for approval, never their own
 * (creator or submitter) unless they are the only admin (self_approved). Status checks here pick the buttons;
 * PurchaseOrderWorkflow re-checks them under the row lock.
 */
class PurchaseOrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('purchase-orders.view');
    }

    public function view(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->can('purchase-orders.view');
    }

    /**
     * Prices, line amounts and totals (D2). Not a permission: a role list, like full bank numbers.
     */
    public function viewMoney(User $user, ?PurchaseOrder $purchaseOrder = null): bool
    {
        return $user->can('purchase-orders.view') && $user->hasAnyRole((array) config('crm.purchase_orders.money_visible_to', []));
    }

    public function create(User $user): bool
    {
        return $user->can('purchase-orders.manage');
    }

    /**
     * Header fields (expected date, supplier ref, note, language): until the PO is cancelled (G7). The supplier and
     * the lines only in draft (updateLines).
     */
    public function update(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->can('purchase-orders.manage') && $purchaseOrder->status !== PurchaseOrderStatus::Cancelled;
    }

    public function updateLines(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->can('purchase-orders.manage') && $purchaseOrder->isDraft();
    }

    /**
     * Only a draft that was never submitted, by its creator or an admin.
     */
    public function delete(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->can('purchase-orders.manage') && $purchaseOrder->isDraft() && $purchaseOrder->submitted_at === null
            && ((int) $purchaseOrder->created_by === $user->id || $user->hasRole('admin'));
    }

    public function submit(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->can('purchase-orders.manage') && $purchaseOrder->isDraft();
    }

    /**
     * May decide at all: the Approve button shows (possibly disabled with the own-PO reason) and Return works.
     */
    public function decide(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $purchaseOrder->status === PurchaseOrderStatus::PendingApproval && $user->can('purchase-orders.approve');
    }

    public function approve(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $this->decide($user, $purchaseOrder) && (! $purchaseOrder->isOwnedBy($user) || self::isSoleAdmin($user));
    }

    public function returnToDraft(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $this->decide($user, $purchaseOrder);
    }

    /**
     * Take a waiting PO back to edit it before the admin acts: its creator or submitter.
     */
    public function withdraw(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $purchaseOrder->status === PurchaseOrderStatus::PendingApproval && $user->can('purchase-orders.manage') && $purchaseOrder->isOwnedBy($user);
    }

    public function markSent(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->can('purchase-orders.manage') && $purchaseOrder->status === PurchaseOrderStatus::Approved;
    }

    /**
     * Back to draft for changes; the workflow also refuses once any receipt exists.
     */
    public function reopen(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->can('purchase-orders.manage') && in_array($purchaseOrder->status, [PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent], true);
    }

    public function closeRemaining(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->can('purchase-orders.manage') && $purchaseOrder->status === PurchaseOrderStatus::PartiallyReceived;
    }

    public function cancel(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->can('purchase-orders.manage') && in_array($purchaseOrder->status, [
            PurchaseOrderStatus::Draft, PurchaseOrderStatus::PendingApproval, PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent,
        ], true);
    }

    /**
     * The only user holding the admin role (D3: then approving their own PO is allowed and logged).
     */
    public static function isSoleAdmin(User $user): bool
    {
        return PriceAgreementPolicy::isSoleAdmin($user);
    }
}
