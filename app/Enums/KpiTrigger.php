<?php

namespace App\Enums;

/**
 * What marked a KPI source for evaluation (S15a Part A review §2.2, the four hooks), or the reconcile run that
 * evaluated it without a mark.
 */
enum KpiTrigger: string
{
    case Payment = 'payment';
    case InvoiceIssued = 'invoice_issued';
    case InvoiceCancelled = 'invoice_cancelled';
    case OrderDelivered = 'order_delivered';
    case Reconcile = 'reconcile';
    case Backfill = 'backfill';

    public function label(): string
    {
        return __("kpi.trigger.{$this->value}");
    }
}
