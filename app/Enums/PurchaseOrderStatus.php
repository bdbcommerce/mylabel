<?php

namespace App\Enums;

/**
 * Lifecycle status of a purchase order.
 *
 * PendingApproval is used only for POs above the approval threshold. A PO under the threshold goes straight to
 * Approved (auto-approved: approved_at set, approved_by null). See PurchaseOrder.
 */
enum PurchaseOrderStatus: string
{
    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Sent = 'sent';
    case PartiallyReceived = 'partially_received';
    case Received = 'received';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __("crm.status.purchase_order.{$this->value}");
    }

    /**
     * Badge tone by the status's role in the lifecycle:
     * muted = not started, info = in progress, warn = needs attention,
     * ok = terminal success, bad = terminal failure.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Draft => 'muted',
            self::PendingApproval => 'warn',
            self::Approved => 'info',
            self::Sent => 'info',
            self::PartiallyReceived => 'info',
            self::Received => 'ok',
            self::Closed => 'muted',
            self::Cancelled => 'bad',
        };
    }
}
