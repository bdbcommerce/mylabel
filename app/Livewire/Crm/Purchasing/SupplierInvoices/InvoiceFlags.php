<?php

namespace App\Livewire\Crm\Purchasing\SupplierInvoices;

use App\Enums\SupplierInvoiceCheck;
use App\Enums\SupplierInvoiceParseState;
use App\Enums\SupplierInvoiceStatus;
use App\Models\SupplierInvoice;
use App\Services\Documents\SupplierInvoiceMatcher;
use App\Services\Documents\SupplierInvoiceWorkflow;

/**
 * The flags beside a supplier invoice's status on the list and the page (S13 Part C spec §0). Display only: every flag
 * is read from what the workflow stored (status, review_reasons, parse_state, prepayment / goods fields, due date).
 */
class InvoiceFlags
{
    /**
     * @return list<array{key: string, tone: string, label: string}>
     */
    public static function for(SupplierInvoice $invoice): array
    {
        $flags = [];
        $add = function (string $key, string $tone, string $label) use (&$flags): void {
            $flags[] = ['key' => $key, 'tone' => $tone, 'label' => $label];
        };
        $checks = (array) $invoice->review_reasons;
        $codes = array_column($checks, 'code');
        $beforeApproval = $invoice->isOpen() || $invoice->status === SupplierInvoiceStatus::Matched;

        if (SupplierInvoiceWorkflow::isReadingNow($invoice)) {
            $add('reading', 'info', __('supplier_invoices.ui.flags.reading'));
        } elseif ($invoice->parse_state === SupplierInvoiceParseState::Failed && $invoice->isOpen()) {
            $add('parse_failed', 'warn', __('supplier_invoices.ui.flags.parse_failed'));
        } elseif ($invoice->parse_state === SupplierInvoiceParseState::NotInvoice && $invoice->isOpen()) {
            $add('not_invoice', 'warn', __('supplier_invoices.ui.flags.not_invoice'));
        }

        if ($beforeApproval) {
            if (in_array(SupplierInvoiceCheck::Duplicate->value, $codes, true)) {
                $add('duplicate', 'bad', __('supplier_invoices.ui.flags.duplicate'));
            }

            if (in_array(SupplierInvoiceCheck::ForeignCurrency->value, $codes, true)) {
                $add('foreign', 'warn', __('supplier_invoices.ui.flags.foreign'));
            }

            $exceptions = array_values(array_filter(SupplierInvoiceMatcher::exceptions($checks), fn (array $check): bool => $check['code'] !== SupplierInvoiceCheck::BankMismatch->value));

            if ($exceptions !== []) {
                $add('exceptions', 'bad', trans_choice('supplier_invoices.ui.flags.exceptions', count($exceptions), ['count' => count($exceptions)]));
            }

            if (in_array(SupplierInvoiceCheck::BankMismatch->value, $codes, true)) {
                $add('bank', 'bad', __('supplier_invoices.ui.flags.bank'));
            }
        }

        if ($invoice->status === SupplierInvoiceStatus::Matched) {
            // QA nit: "with exceptions · admin" only when there are exceptions (a prepayment has its own flag).
            if ($invoice->has_exceptions) {
                $add('admin', 'bad', __('supplier_invoices.ui.flags.admin_decides'));
            } elseif (! $invoice->is_prepayment) {
                $days = $invoice->matched_at === null ? 0 : (int) $invoice->matched_at->copy()->setTimezone(config('app.timezone'))->startOfDay()->diffInDays(today());
                $add('waiting', 'warn', trans_choice('supplier_invoices.ui.flags.waiting_days', $days, ['days' => $days]));
            }
        }

        if ($invoice->is_prepayment) {
            $add('prepayment', 'violet', __('supplier_invoices.ui.flags.prepayment'));
        }

        if ($invoice->awaitsGoods()) {
            $add('awaits_goods', 'info', __('supplier_invoices.ui.flags.awaits_goods'));
        }

        if (filled($invoice->goods_mismatch)) {
            $add('goods_mismatch', 'bad', trans_choice('supplier_invoices.ui.flags.goods_mismatch', count((array) $invoice->goods_mismatch), ['count' => count((array) $invoice->goods_mismatch)]));
        }

        if ($invoice->auto_approved) {
            $add('auto', 'muted', __('supplier_invoices.ui.flags.auto'));
        }

        if ($invoice->approved_anyway) {
            $add('anyway', 'warn', __('supplier_invoices.ui.flags.anyway'));
        }

        if ($invoice->self_approved) {
            $add('self', 'warn', __('supplier_invoices.ui.flags.self'));
        }

        if (($days = self::overdueDays($invoice)) !== null) {
            $add('overdue', 'bad', trans_choice('supplier_invoices.ui.flags.overdue', $days, ['days' => $days]));
        }

        return $flags;
    }

    /**
     * Approved / part paid and Tashkent today past the due date: the days over, else null.
     */
    public static function overdueDays(SupplierInvoice $invoice): ?int
    {
        if (! in_array($invoice->status, SupplierInvoice::PAYABLE_STATUSES, true) || $invoice->due_date === null || ! today()->gt($invoice->due_date)) {
            return null;
        }

        return (int) $invoice->due_date->diffInDays(today());
    }
}
