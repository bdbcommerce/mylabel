<?php

namespace App\Services\Payments;

use App\Enums\ClientInvoiceStatus;
use App\Enums\OrderStatus;
use App\Enums\RefundStatus;
use App\Enums\ServiceBilling;
use App\Enums\ServiceTicketStatus;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\ServiceTicket;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\InvoiceBilling;
use App\Services\Documents\OfferDocument;
use Illuminate\Support\Collection;

/**
 * A client's money position (S11 review §3 "Credit per company", §4.1), in whole UZS:
 *  - credit (D) = Σ unallocated part of confirmed incoming UZS payments − refunds held (requested: amount; paid:
 *    paid_amount). Outgoing payments linked to refunds are not subtracted again. May go negative.
 *  - owed (A) = Σ (total − paid_total) of issued / partly paid invoices;
 *  - unbilled (B) = Σ max(0, order total − its issued-or-later invoices) over accepted / delivered orders, E11 orders
 *    (delivered goods orders with no completed delivery, billed outside the CRM) excluded;
 *  - exposure = A + B − D (+ C, the order being accepted, in Part C); overdue = open invoices past their due date.
 * Display only in Part B (Moliya tab); Part C computes it inside the accept lock.
 */
class CreditPosition
{
    public static function credit(int $companyId): float
    {
        // creditable(): confirmed incoming UZS, never investment money (S12b G9, C1).
        $unallocated = (float) Payment::query()
            ->where('company_id', $companyId)
            ->creditable()
            ->sum('unallocated_amount');

        $held = (float) Refund::query()->where('company_id', $companyId)->where('status', RefundStatus::Requested)->sum('amount')
            + (float) Refund::query()->where('company_id', $companyId)->where('status', RefundStatus::Paid)->sum('paid_amount');

        return DocumentTotals::wholeSum($unallocated - $held);
    }

    /**
     * @return array{owed: float, overdue_amount: float, unbilled: float, credit: float, exposure: float, limit: ?float, headroom: ?float, over_limit: bool, overdue: Collection<int, ClientInvoice>, unbilled_orders: Collection<int, array{order: Order, amount: float}>, unbilled_tickets: Collection<int, array{ticket: ServiceTicket, amount: float}>}
     */
    public static function for(Company $company): array
    {
        $open = ClientInvoice::query()->where('company_id', $company->id)->whereIn('status', ClientInvoice::OPEN_STATUSES)->orderBy('due_date')->get();
        $owed = (float) $open->sum(fn (ClientInvoice $invoice): float => $invoice->remaining());
        $overdue = $open->filter(fn (ClientInvoice $invoice): bool => $invoice->isOverdue())->values();
        $unbilledOrders = self::unbilledOrders($company);
        $unbilledTickets = self::unbilledTickets($company);
        $unbilled = (float) $unbilledOrders->sum('amount') + (float) $unbilledTickets->sum('amount');
        $credit = self::credit($company->id);
        $exposure = DocumentTotals::wholeSum($owed + $unbilled - $credit);
        $limit = $company->credit_limit === null ? null : (float) $company->credit_limit;

        return [
            'owed' => DocumentTotals::wholeSum($owed),
            'overdue_amount' => DocumentTotals::wholeSum((float) $overdue->sum(fn (ClientInvoice $invoice): float => $invoice->remaining())),
            'unbilled' => DocumentTotals::wholeSum($unbilled),
            'credit' => $credit,
            'exposure' => $exposure,
            'limit' => $limit,
            'headroom' => $limit === null ? null : $limit - $exposure,
            'over_limit' => $limit !== null && $exposure > $limit,
            'overdue' => $overdue,
            'unbilled_orders' => $unbilledOrders,
            'unbilled_tickets' => $unbilledTickets,
        ];
    }

    /**
     * S14 (review §5, §8 default 6): B also holds the billable total of ready / closed paid service tickets with no
     * issued-or-later invoice (a draft doesn't bill them yet).
     *
     * @return Collection<int, array{ticket: ServiceTicket, amount: float}>
     */
    public static function unbilledTickets(Company $company): Collection
    {
        return ServiceTicket::query()
            ->where('company_id', $company->id)
            ->whereIn('status', [ServiceTicketStatus::Ready, ServiceTicketStatus::Closed])
            ->where('billing', ServiceBilling::Paid)
            ->where('total', '>', 0)
            ->tap(fn ($query) => InvoiceBilling::whereApprovedTicket($query))
            ->whereDoesntHave('clientInvoices', fn ($query) => $query->whereIn('status', [ClientInvoiceStatus::Issued, ClientInvoiceStatus::PartiallyPaid, ClientInvoiceStatus::Paid]))
            ->orderBy('created_at')
            ->get()
            ->map(fn (ServiceTicket $ticket): array => ['ticket' => $ticket, 'amount' => (float) $ticket->total])
            ->values();
    }

    /**
     * The credit block (S11 Part C, review §4.1/§4.2, D2): for() plus C = the order being accepted (its total
     * recomputed from its lines, not yet in B because it is still new), and whether accepting is blocked:
     *  - the limit is set and A + B + C − D exceeds it (a limit of 0 = prepaid only: blocked unless credit covers it,
     *    user 2026-11-14);
     *  - any issued / partly paid invoice is past its due date (also with no limit, D2; no grace).
     * The signature changes when the result or its numbers change (the accept dialog is re-checked under lock).
     *
     * @return array<string, mixed>
     */
    public static function check(Company $company, ?Order $order = null): array
    {
        $position = self::for($company);
        $orderTotal = $order === null ? 0.0 : DocumentTotals::header($order->items()->get())['total'];
        $exposure = DocumentTotals::wholeSum($position['exposure'] + $orderTotal);
        $limit = $position['limit'];
        $overLimit = $limit !== null && $exposure > $limit;
        $overBy = $limit === null ? null : max(0.0, $exposure - $limit);

        return [
            ...$position,
            'order' => $order,
            'order_total' => $orderTotal,
            'exposure_with_order' => $exposure,
            'headroom_with_order' => $limit === null ? null : $limit - $exposure,
            'over_limit' => $overLimit,
            'over_by' => $overBy,
            'no_credit' => $overLimit && $limit <= 0,
            'blocked' => $overLimit || $position['overdue']->isNotEmpty(),
            'signature' => md5(implode('|', [
                (int) $overLimit, $exposure, (string) $limit,
                $position['overdue']->map(fn (ClientInvoice $invoice): string => $invoice->id.':'.$invoice->remaining())->implode(','),
            ])),
        ];
    }

    /**
     * The shared exposure table (spec §0 "crm.credit.summary") as [label, amount text] rows: A, B, C (when an order is
     * being accepted), D, exposure, limit, over by / headroom. Used by x-crm.credit-summary and the accept / override
     * dialogs, so the numbers and wording never drift.
     *
     * @param  array<string, mixed>  $check  check() or for()
     * @return list<array{0: string, 1: string, 2: string}> [label, amount, kind]
     */
    public static function rows(array $check, bool $withOrder): array
    {
        $money = fn (float $amount): string => ($amount < 0 ? '−' : '').OfferDocument::money(abs($amount));
        $exposure = $withOrder ? $check['exposure_with_order'] : $check['exposure'];
        $rows = [
            [__('credit.table.owed'), $money($check['owed']), 'plus'],
            ['+ '.__('credit.table.unbilled'), $money($check['unbilled']), 'plus'],
        ];

        if ($withOrder) {
            $rows[] = ['+ '.__('credit.table.this_order').($check['order'] !== null ? ' '.$check['order']->number : ''), $money($check['order_total']), 'plus'];
        }

        $rows[] = ['− '.__('credit.table.credit'), $money($check['credit']), 'minus'];
        $rows[] = ['= '.__('credit.table.exposure'), $money($exposure).' '.__('crm.documents.currency'), 'total'];
        $rows[] = [__('credit.table.limit'), $check['limit'] === null ? __('credit.table.no_limit') : $money($check['limit']), 'limit'];

        if ($check['limit'] !== null) {
            $headroom = $check['limit'] - $exposure;
            $rows[] = $headroom < 0
                ? [__('credit.table.over_by'), $money(-$headroom), 'over']
                : [__('credit.table.headroom'), $money($headroom), 'limit'];
        }

        return $rows;
    }

    /**
     * The check's numbers for the history row and the Telegram text (no models).
     *
     * @param  array<string, mixed>  $check
     * @return array<string, mixed>
     */
    public static function meta(array $check): array
    {
        return [
            'exposure' => $check['exposure_with_order'],
            'limit' => $check['limit'],
            'over_by' => $check['over_limit'] ? $check['over_by'] : null,
            'overdue' => $check['overdue']->map(fn (ClientInvoice $invoice): array => ['number' => $invoice->number, 'days' => $invoice->overdueDays(), 'amount' => $invoice->remaining()])->values()->all(),
        ];
    }

    /**
     * B per order: accepted / delivered orders' value not yet on an issued-or-later invoice (E11 orders excluded).
     *
     * @return Collection<int, array{order: Order, amount: float}>
     */
    public static function unbilledOrders(Company $company): Collection
    {
        $billing = app(InvoiceBilling::class);

        return Order::query()
            ->where('company_id', $company->id)
            ->whereIn('status', [OrderStatus::Accepted, OrderStatus::Delivered])
            ->withSum(['clientInvoices as invoiced_total' => fn ($query) => $query->whereIn('status', [ClientInvoiceStatus::Issued, ClientInvoiceStatus::PartiallyPaid, ClientInvoiceStatus::Paid])], 'total')
            ->orderBy('created_at')
            ->get()
            ->reject(fn (Order $order): bool => $billing->isBilledOutsideCrm($order))
            ->map(fn (Order $order): array => ['order' => $order, 'amount' => max(0.0, (float) $order->total - (float) $order->getAttribute('invoiced_total'))])
            ->filter(fn (array $row): bool => $row['amount'] > 0)
            ->values();
    }
}
