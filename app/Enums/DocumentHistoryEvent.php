<?php

namespace App\Enums;

/**
 * A history entry that is not a status change: the status stays the same (from = to) and this says
 * what happened instead. Null event = an ordinary status change.
 */
enum DocumentHistoryEvent: string
{
    case Archived = 'archived';
    case Restored = 'restored';
    case Deleted = 'deleted';
    // A lead got its manager (Take, or an admin's assignment); the user is the one who did it.
    case Assigned = 'assigned';
    // A website draft moved to the company staff found it belongs to ("Belongs to existing company…", S4).
    case ClientChanged = 'client_changed';

    // Company card (S8): a money/risk field changed, meta {field, old, new}.
    case FieldChanged = 'field_changed';
    case ContactAdded = 'contact_added';
    case ContactDetached = 'contact_detached';
    case DefaultContactChanged = 'default_contact_changed';
    case PrimaryCompanyChanged = 'primary_company_changed';
    // Created although another company has the STIR (admin override, reason "branch"; comment = branch name).
    case CreatedAsBranch = 'created_as_branch';
    // 1C returned or sent the company's 1C id.
    case LinkedToOneC = 'linked_1c';
    // 1C sent a company archived in the CRM; it stays archived (S8 decision 9).
    case KeptArchivedFromOneC = 'kept_archived_1c';

    // Price agreements (S8).
    case Submitted = 'submitted';
    case Returned = 'returned';
    case Reopened = 'reopened';
    case Copied = 'copied';
    case EndedEarly = 'ended_early';
    case ReminderSent = 'reminder_sent';

    // Deliveries / order lines (S10): a pending delivery's lines, or an accepted order's quantities ("Reduce
    // quantity", "Close remaining"), changed; meta {lines: [{line_no, old, new}]}.
    case LinesChanged = 'lines_changed';
    // Signed-note photos added to a completed delivery by deliveries.manage; meta {photos: [attachment ids]}.
    case PhotosAdded = 'photos_added';

    // Client invoices (S11): a draft's due date, service ticks or note saved; a draft deleted (on the order: meta
    // {invoice_id, delivery}).
    case InvoiceDraftSaved = 'invoice_draft_saved';
    case InvoiceDraftDeleted = 'invoice_draft_deleted';
    // Credit block (S11 review §3, Part C): accepted over the block (meta {exposure, limit, overdue, self_override}),
    // and "Ask finance to approve" (meta {exposure, limit, overdue}).
    case CreditOverride = 'credit_override';
    case CreditApprovalRequested = 'credit_approval_requested';

    // Payments (S11 Part B): money applied to / removed from an invoice (meta {invoice|payment, amount, source});
    // a review flag cleared ("Koʻrib chiqildi", meta {flag}); a 1C change to a payment (meta {flag, old, new}); an
    // unknown payer found (meta {company}).
    case Allocated = 'allocated';
    case AllocationRemoved = 'allocation_removed';
    case Reviewed = 'reviewed';
    case ChangedInOneC = 'changed_1c';
    case PayerResolved = 'payer_resolved';

    // Purchase orders (S12 G37), set on the status rows themselves: draft → pending_approval (submitted_for_approval),
    // draft → approved under the threshold (auto_approved), pending_approval → approved by an admin (approved, or
    // self_approved for a sole admin's own PO, D3), pending_approval → draft by the creator (withdrawn). Returned and
    // reopened (above) are reused; lines_changed marks line edits of a PO that was submitted before.
    case SubmittedForApproval = 'submitted_for_approval';
    case AutoApproved = 'auto_approved';
    case Approved = 'approved';
    case SelfApproved = 'self_approved';
    case Withdrawn = 'withdrawn';
    // On a purchase order (S12 G37): one of its goods receipts was approved (posted) or cancelled; meta {receipt}.
    // Goods receipts themselves reuse submitted_for_approval, withdrawn, returned, approved / self_approved.
    case ReceiptPosted = 'receipt_posted';
    case ReceiptCancelled = 'receipt_cancelled';

    public function label(): string
    {
        return __("crm.documents.events.{$this->value}");
    }
}
