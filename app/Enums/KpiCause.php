<?php

namespace App\Enums;

/**
 * What a KPI ledger row records happened (S15a spec §9 "reason code"): a plus because an order / repair invoice became
 * fully paid, a refusal fee was paid, or money came back (repaid); a minus because finance removed an allocation, 1C
 * cancelled / lowered / re-assigned a payment, or an invoice was cancelled.
 */
enum KpiCause: string
{
    case OrderPaid = 'order_paid';
    case Repaid = 'repaid';
    case RepairPaid = 'repair_paid';
    case FeeOnly = 'fee_only';
    case OneCCancelled = 'onec_cancelled';
    case OneCLowered = 'onec_lowered';
    case PayerChanged = 'payer_changed';
    case AllocationRemoved = 'allocation_removed';
    case InvoiceCancelled = 'invoice_cancelled';

    public function label(): string
    {
        return __("kpi.cause.{$this->value}");
    }
}
