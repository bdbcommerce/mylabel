<?php

namespace App\Policies;

use App\Enums\SupplierInvoiceStatus;
use App\Models\SupplierInvoice;
use App\Models\User;

/**
 * Supplier invoices (S13 review §3, §8; user U1, U3). View: supplier-invoices.view (admin, purchase manager,
 * finance; prices inside, S12 D2). manage (purchase manager, admin) creates, edits, marks prepayment and confirms the
 * match of new / needs-review invoices. approve (finance, admin) sends a matched invoice back, approves a clean one,
 * reopens an approved one. override (admin only) approves anyway past exceptions or a prepayment. Approving is never
 * for a preparer (creator, CRM user behind the Telegram sender, matcher, prepayment marker) unless the sole admin.
 * Purchase managers never get approve / override (SoD). Status checks here pick the buttons; SupplierInvoiceWorkflow
 * re-checks them under the locks.
 */
class SupplierInvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('supplier-invoices.view');
    }

    public function view(User $user, SupplierInvoice $invoice): bool
    {
        return $user->can('supplier-invoices.view');
    }

    public function create(User $user): bool
    {
        return $user->can('supplier-invoices.manage');
    }

    /**
     * Edit header / lines, mark or unmark prepayment: new and needs-review only.
     */
    public function update(User $user, SupplierInvoice $invoice): bool
    {
        return $user->can('supplier-invoices.manage') && $invoice->isOpen();
    }

    public function confirm(User $user, SupplierInvoice $invoice): bool
    {
        return $this->update($user, $invoice);
    }

    /**
     * May act on a matched invoice at all (Approve shows, possibly disabled with the own-invoice reason).
     */
    public function decide(User $user, SupplierInvoice $invoice): bool
    {
        return $invoice->status === SupplierInvoiceStatus::Matched && $user->can('supplier-invoices.approve');
    }

    public function sendBack(User $user, SupplierInvoice $invoice): bool
    {
        return $this->decide($user, $invoice);
    }

    public function approve(User $user, SupplierInvoice $invoice): bool
    {
        return $this->decide($user, $invoice) && $this->notPreparer($user, $invoice);
    }

    /**
     * U3 / U1: admin only (supplier-invoices.override), same SoD rule.
     */
    public function approveAnyway(User $user, SupplierInvoice $invoice): bool
    {
        return $this->decide($user, $invoice) && $user->can('supplier-invoices.override') && $this->notPreparer($user, $invoice);
    }

    public function reopen(User $user, SupplierInvoice $invoice): bool
    {
        return $invoice->status === SupplierInvoiceStatus::Approved && $user->can('supplier-invoices.approve');
    }

    /**
     * Before approval: manage or approve; approved (not yet paid): approve.
     */
    public function reject(User $user, SupplierInvoice $invoice): bool
    {
        return match ($invoice->status) {
            SupplierInvoiceStatus::New, SupplierInvoiceStatus::NeedsReview, SupplierInvoiceStatus::Matched => $user->can('supplier-invoices.manage') || $user->can('supplier-invoices.approve'),
            SupplierInvoiceStatus::Approved => $user->can('supplier-invoices.approve'),
            default => false,
        };
    }

    /**
     * "Read again" from the Telegram file (S13 part B): admin only (supplier-invoices.override, the admin-only invoice
     * permission), open invoices only.
     */
    public function reparse(User $user, SupplierInvoice $invoice): bool
    {
        return $invoice->isOpen() && $user->can('supplier-invoices.override');
    }

    /**
     * "Koʻrib chiqildi" on a prepaid invoice's post-receipt differences (spec §3.5): admin (override).
     */
    public function reviewDifferences(User $user, SupplierInvoice $invoice): bool
    {
        return $user->can('supplier-invoices.override') && filled($invoice->goods_mismatch);
    }

    private function notPreparer(User $user, SupplierInvoice $invoice): bool
    {
        return ! $invoice->isPreparedBy($user) || PriceAgreementPolicy::isSoleAdmin($user);
    }
}
