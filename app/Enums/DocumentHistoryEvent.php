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

    // Investment agreements (S12b). Reused: submitted, returned, withdrawn, ended_early (on the active → ended row).
    // self_activated marks the draft → active row of a sole admin's own agreement; end_date_changed meta {old, new};
    // renewed on the source, meta {renewal}; scan_uploaded / scan_removed meta {name}; po_tagged / po_untagged meta
    // {purchase_order} (on the agreement only, never on the PO: purchase managers read PO history, G10);
    // contribution_linked / contribution_unlinked / contribution_changed_1c meta {payment, amount, old?}.
    case SelfActivated = 'self_activated';
    case EndDateChanged = 'end_date_changed';
    case Renewed = 'renewed';
    case ScanUploaded = 'scan_uploaded';
    case ScanRemoved = 'scan_removed';
    case PurchaseOrderTagged = 'po_tagged';
    case PurchaseOrderUntagged = 'po_untagged';
    case ContributionLinked = 'contribution_linked';
    case ContributionUnlinked = 'contribution_unlinked';
    case ContributionChangedInOneC = 'contribution_changed_1c';
    // On a payment (S12b G9): linked to / unlinked from an investment agreement as a contribution, meta {agreement}.
    case InvestmentLinked = 'investment_linked';
    case InvestmentUnlinked = 'investment_unlinked';
    // S12b Part B. On the agreement: a run-off quarter skipped (meta {old, new}), carry-over moved to a renewal (meta
    // {renewal, items}), run-off ended by agreement (meta {taken_over, released}, also on that settlement), the chain's
    // loss balance lapsed at the chain end (meta {amount}), closed / reopened from closed (status rows). On a carry
    // item: write-off proposed / approved / rejected (meta {reason}); on a payout: linked to its 1C payment.
    case QuarterSkipped = 'quarter_skipped';
    case CarryOverMoved = 'carry_over_moved';
    case RunOffEndedByAgreement = 'run_off_ended_by_agreement';
    case LossLapsed = 'loss_lapsed';
    case WriteoffProposed = 'writeoff_proposed';
    case WriteoffApproved = 'writeoff_approved';
    case WriteoffRejected = 'writeoff_rejected';
    case PaymentLinked = 'payment_linked';
    // A run-off agreement whose last open item cleared: its final settlement is due today (meta {old, new}).
    case FinalSettlementDue = 'final_settlement_due';

    // Supplier invoices (S13). Reused on the status rows: auto_approved (every check passed, approver null), approved,
    // self_approved (sole admin), returned (matched → needs_review, "Send back"), reopened (approved → matched).
    // approved_anyway marks matched → approved past exceptions (U3, meta {checks}); edited = header / lines saved
    // (meta {fields}); prepayment_marked / _unmarked (U1, comment = reason); goods_arrived = posted receipts now cover a
    // prepaid invoice, goods_mismatch = they never will (meta {lines}).
    case ApprovedAnyway = 'approved_anyway';
    case Edited = 'edited';
    case PrepaymentMarked = 'prepayment_marked';
    case PrepaymentUnmarked = 'prepayment_unmarked';
    case GoodsArrived = 'goods_arrived';
    case GoodsMismatch = 'goods_mismatch';
    // S13 part B: the reader filled the invoice from its file (meta {confidence, pages}); an admin asked to read it again.
    case Parsed = 'parsed';
    case ReparseRequested = 'reparse_requested';

    // E-documents (S13b). On the e-document: matched automatically (system), linked / unlinked by hand (comment = the
    // unlink reason), polling stopped after 60 days, replaced by a corrected / additional document (meta {by}). On the
    // delivery / client invoice: the same matched / linked / unlinked rows, meta {e_document, type}.
    case EDocumentMatched = 'e_doc_matched';
    case EDocumentLinked = 'e_doc_linked';
    case EDocumentUnlinked = 'e_doc_unlinked';
    case EDocumentTrackingStopped = 'e_doc_tracking_stopped';
    case EDocumentSuperseded = 'e_doc_superseded';

    public function label(): string
    {
        return __("crm.documents.events.{$this->value}");
    }
}
