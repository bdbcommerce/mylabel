<?php

namespace App\Enums;

/**
 * KPI measures of the first version (S15a Part A + B, user 2026-12-02 N3):
 *  - sales_revenue (S1): ledger, fully paid orders, credited to the order's manager;
 *  - new_paying_clients (S3): companies whose first sales plus lands in the month for that manager (from the ledger);
 *  - service_revenue (T3): ledger, fully paid service-ticket invoices, credited to the technician (N1);
 *  - company_revenue (A2): every non-opening ledger row of the month, information only (U7), plan on the company row.
 */
enum KpiCode: string
{
    case SalesRevenue = 'sales_revenue';
    case NewPayingClients = 'new_paying_clients';
    case ServiceRevenue = 'service_revenue';
    case CompanyRevenue = 'company_revenue';
    // D2 (S15a-2 part 2): a courier's completed deliveries against a plan count; computed from deliveries, not the ledger.
    case CompletedDeliveries = 'completed_deliveries';

    public function label(): string
    {
        return __("kpi.code.{$this->value}");
    }

    /**
     * Ledger codes are the only ones written to kpi_entries; the others are computed from them.
     *
     * @return list<self>
     */
    public static function ledgerCodes(): array
    {
        return [self::SalesRevenue, self::ServiceRevenue];
    }

    /**
     * The company row (plan with no user) exists only for company revenue; every other code is planned per person.
     */
    public function isCompanyWide(): bool
    {
        return $this === self::CompanyRevenue;
    }

    /**
     * Money in whole UZS incl. VAT, or a count.
     */
    /**
     * The unit word after a fact ("ta mijoz", "ta yetkazish", "soʻm").
     */
    public function unitLabel(int|float $count = 0): string
    {
        return match ($this) {
            self::NewPayingClients => __('kpi_ui.units.clients'),
            // ru 3 plural forms (QA retest): "1 доставка, 2 доставки, 5 доставок".
            self::CompletedDeliveries => trans_choice('kpi_ui.units.deliveries', (int) $count),
            default => __('crm.documents.currency'),
        };
    }

    /**
     * The short unit after a plan value ("ta" for a count, else the currency).
     */
    public function unitShort(): string
    {
        return $this->isCount() ? __('kpi_ui.units.count_short') : __('crm.documents.currency');
    }

    public function isCount(): bool
    {
        return $this === self::NewPayingClients || $this === self::CompletedDeliveries;
    }
}
