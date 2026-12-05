<?php

namespace App\Enums;

/**
 * Computed KPI measures (S15a-2; original review §2, addendum §1–§7): reports over existing documents, never ledger
 * rows. Their target, type and information-only period live in config/crm.php kpi.measures. Part 1: sales S2, S4,
 * S5 (information form) and the tender win rate.
 */
enum KpiMeasure: string
{
    case OverdueShare = 'overdue_share';
    case OfferWinRate = 'offer_win_rate';
    case PriceDiscipline = 'price_discipline';
    case TenderWinRate = 'tender_win_rate';
    // Part 2: operator O1–O4, finance F1–F6 (except the F-plan), courier D1, D3, D4 (D2 is the plan code
    // KpiCode::CompletedDeliveries).
    case OrderProcessing = 'order_processing';
    case DispatchTime = 'dispatch_time';
    case DeliveryAccuracy = 'delivery_accuracy';
    case WebsiteRequests = 'website_requests';
    case InvoicingSpeed = 'invoicing_speed';
    case PaymentBacklog = 'payment_backlog';
    case CompanyOverdue = 'company_overdue';
    case RefundTurnaround = 'refund_turnaround';
    case MonthClose = 'month_close';
    case SupplierInvoiceApproval = 'supplier_invoice_approval';
    case OnTimeDelivery = 'on_time_delivery';
    case Paperwork = 'paperwork';
    case DamageRate = 'damage_rate';

    public function label(): string
    {
        return __("kpi.measure.{$this->value}");
    }

    /**
     * The reviews' short code (S2, S4, S5; the tender win rate has none).
     */
    public function shortCode(): ?string
    {
        return match ($this) {
            self::OverdueShare => 'S2',
            self::OfferWinRate => 'S4',
            self::PriceDiscipline => 'S5',
            self::TenderWinRate => null,
            self::OrderProcessing => 'O1',
            self::DispatchTime => 'O2',
            self::DeliveryAccuracy => 'O3',
            self::WebsiteRequests => 'O4',
            self::InvoicingSpeed => 'F1',
            self::PaymentBacklog => 'F2',
            self::CompanyOverdue => 'F3',
            self::RefundTurnaround => 'F4',
            self::MonthClose => 'F5',
            self::SupplierInvoiceApproval => 'F6',
            self::OnTimeDelivery => 'D1',
            self::Paperwork => 'D3',
            self::DamageRate => 'D4',
        };
    }
}
