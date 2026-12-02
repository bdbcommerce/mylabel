<?php

namespace App\Services\Kpi;

use App\Enums\KpiCause;
use App\Enums\KpiEntryKind;
use App\Enums\KpiPeriodReason;
use App\Enums\KpiTrigger;
use App\Enums\OfferSource;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\KpiEntry;
use App\Models\Order;
use App\Models\ServiceTicket;
use App\Models\User;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The ledger list of the KPI screens (S15a spec §4.1, screen 2 notes, K19, K20): one person's (or the unassigned)
 * counted rows of a month, newest first, never opening rows; totals plus / minus / net; and each row prepared for
 * display with links only where the viewer may open the record (order / ticket / invoice / client policies,
 * payments.view). Access to the subject is checked here too (KpiAccess::canView).
 */
class KpiLedger
{
    public const KINDS = ['plus', 'minus'];

    /**
     * @return Builder<KpiEntry>
     */
    public function query(User $viewer, ?int $userId, string $period, string $kind = ''): Builder
    {
        $query = KpiEntry::query()->counted()->where('period', $period)
            ->when($userId === null, fn (Builder $query) => $query->whereNull('user_id'), fn (Builder $query) => $query->where('user_id', $userId))
            ->when($kind === 'plus', fn (Builder $query) => $query->where('amount', '>', 0))
            ->when($kind === 'minus', fn (Builder $query) => $query->where('amount', '<', 0))
            ->orderByDesc('id');

        if (! KpiAccess::canView($viewer, $userId)) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    /**
     * @return array{plus: float, plus_count: int, minus: float, minus_count: int, net: float, count: int}
     */
    public function totals(User $viewer, ?int $userId, string $period): array
    {
        $rows = $this->query($viewer, $userId, $period)->reorder()
            ->selectRaw('sum(case when amount > 0 then amount else 0 end) as plus, sum(case when amount > 0 then 1 else 0 end) as plus_count')
            ->selectRaw('sum(case when amount < 0 then amount else 0 end) as minus, sum(case when amount < 0 then 1 else 0 end) as minus_count')
            ->toBase()->first();

        $plus = (float) ($rows->plus ?? 0);
        $minus = (float) ($rows->minus ?? 0);

        return [
            'plus' => $plus,
            'plus_count' => (int) ($rows->plus_count ?? 0),
            'minus' => $minus,
            'minus_count' => (int) ($rows->minus_count ?? 0),
            'net' => $plus + $minus,
            'count' => (int) ($rows->plus_count ?? 0) + (int) ($rows->minus_count ?? 0),
        ];
    }

    /**
     * Display rows for a page of entries.
     *
     * @param  iterable<KpiEntry>  $entries
     * @return list<array<string, mixed>>
     */
    public function present(iterable $entries, User $viewer): array
    {
        $entries = collect($entries);

        if ($entries->isEmpty()) {
            return [];
        }

        $orderType = (new Order)->getMorphClass();
        $invoiceType = (new ClientInvoice)->getMorphClass();
        $orders = Order::query()->with(['offer:id,source', 'offer.tender:id,offer_id'])
            ->whereKey($entries->where('source_type', $orderType)->pluck('source_id')->unique()->all())->get()->keyBy('id');
        $invoices = ClientInvoice::withTrashed()->whereKey($entries->where('source_type', $invoiceType)->pluck('source_id')->unique()->all())->get()->keyBy('id');
        $tickets = ServiceTicket::query()->whereKey($entries->pluck('service_ticket_id')->filter()->unique()->all())->get()->keyBy('id');
        $companies = Company::withTrashed()->whereKey($entries->pluck('company_id')->filter()->unique()->all())->get()->keyBy('id');
        $linked = KpiEntry::query()->whereKey($entries->pluck('reverses_entry_id')->filter()->unique()->all())->get()->keyBy('id');
        $causers = User::query()->whereKey($entries->pluck('caused_by')->filter()->unique()->all())->pluck('name', 'id');
        $gate = Gate::forUser($viewer);
        $seesPayments = $viewer->can('payments.view');

        return $entries->map(function (KpiEntry $entry) use ($orderType, $orders, $invoices, $tickets, $companies, $linked, $causers, $gate, $seesPayments): array {
            $minus = (float) $entry->amount < 0;
            $other = $entry->reverses_entry_id !== null ? $linked->get($entry->reverses_entry_id) : null;
            $source = $this->source($entry, $orderType, $orders, $invoices, $tickets, $gate);
            $company = $entry->company_id !== null ? $companies->get($entry->company_id) : null;

            return [
                'id' => $entry->id,
                'recorded_at' => $entry->created_at ?? $entry->event_at,
                'amount' => (float) $entry->amount,
                'minus' => $minus,
                'source' => $source,
                'company' => $company === null ? null : [
                    'name' => $company->displayName(),
                    'url' => $gate->allows('viewAny', Company::class) && $gate->allows('view', $company) ? route('crm.clients.show', $company) : null,
                ],
                'new_client' => (bool) $entry->new_client,
                'bank_date' => $minus ? null : $entry->bank_date,
                'month' => KpiScreens::monthName((string) $entry->period),
                'why' => $this->why($entry, $other, $minus),
                'reason' => $this->reason($entry),
                'subs' => $this->subs($entry, $other, $minus),
                // QA 2026-12-02: no payment number at all without payments.view (the cause text stays).
                'payment' => $entry->payment_number === null || ! $seesPayments ? null : [
                    'number' => $entry->payment_number,
                    'url' => $entry->payment_id !== null ? route('crm.payments.show', $entry->payment_id) : null,
                ],
                'actor' => match (true) {
                    $entry->caused_by !== null => __('kpi_ui.ledger.actor', ['name' => $causers->get($entry->caused_by) ?? '—']),
                    $entry->trigger === KpiTrigger::Payment => __('kpi_ui.ledger.actor_1c'),
                    default => null,
                },
                'self' => (bool) $entry->self_caused,
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<string, Order>  $orders
     * @param  Collection<string, ClientInvoice>  $invoices
     * @param  Collection<string, ServiceTicket>  $tickets
     * @return array{number: string, url: ?string, label: string, invoice: ?array{number: ?string, url: ?string}, fee_only: bool}
     */
    private function source(KpiEntry $entry, string $orderType, Collection $orders, Collection $invoices, Collection $tickets, GateContract $gate): array
    {
        if ($entry->source_type === $orderType) {
            $order = $orders->get($entry->source_id);
            $label = match (true) {
                $order?->offer?->tender !== null => __('kpi_ui.source.order_tender'),
                $order?->offer?->source === OfferSource::Website => __('kpi_ui.source.order_website'),
                default => __('kpi_ui.source.order'),
            };

            return [
                'number' => $order->number ?? $entry->source_id,
                'url' => $order !== null && $gate->allows('viewAny', Order::class) && $gate->allows('view', $order) ? route('crm.orders.show', $order) : null,
                'label' => $label,
                'invoice' => null,
                'fee_only' => false,
            ];
        }

        $invoice = $invoices->get($entry->source_id);
        $ticket = $entry->service_ticket_id !== null ? $tickets->get($entry->service_ticket_id) : null;
        $ticketVisible = $ticket !== null && $gate->allows('viewAny', ServiceTicket::class) && $gate->allows('view', $ticket);

        return [
            'number' => $ticket->number ?? ($invoice->number ?? $entry->source_id),
            'url' => $ticketVisible ? route('crm.service-tickets.show', $ticket) : null,
            'label' => __('kpi_ui.source.ticket'),
            'invoice' => $invoice === null ? null : [
                'number' => $invoice->number,
                'url' => ! $invoice->trashed() && $gate->allows('viewAny', ClientInvoice::class) && $gate->allows('view', $invoice) ? route('crm.invoices.show', $invoice) : null,
            ],
            'fee_only' => ($entry->meta['fee_only'] ?? false) === true || $entry->cause === KpiCause::FeeOnly,
        ];
    }

    /**
     * Why the row landed in its month (kpi.month_why / kpi.partial).
     */
    private function why(KpiEntry $entry, ?KpiEntry $other, bool $minus): string
    {
        return match ($entry->reason) {
            KpiPeriodReason::BankDate => __('kpi_ui.why.bank_date'),
            KpiPeriodReason::IssueDate => __('kpi_ui.why.issue_date'),
            KpiPeriodReason::PlusMonth => __('kpi_ui.why.plus_month'),
            KpiPeriodReason::MonthClosed => __('kpi_ui.why.month_closed', ['month' => KpiScreens::monthName(
                $minus ? (string) ($other?->period ?? $entry->period) : ($entry->bank_date !== null ? $entry->bank_date->format('Y-m') : (string) $entry->period)
            )]),
            KpiPeriodReason::EventMonth => $minus ? __('kpi_ui.why.reversal_day') : __('kpi_ui.why.event_month'),
            default => $entry->reason->label(),
        };
    }

    private function reason(KpiEntry $entry): string
    {
        return match ($entry->cause) {
            KpiCause::AllocationRemoved => filled($entry->cause_text)
                ? __('kpi_ui.cause.allocation_removed_reason', ['reason' => $entry->cause_text])
                : __('kpi_ui.cause.allocation_removed'),
            KpiCause::FeeOnly => __('kpi_ui.cause.repair_paid'),
            default => __("kpi_ui.cause.{$entry->cause->value}"),
        };
    }

    /**
     * @return list<string>
     */
    private function subs(KpiEntry $entry, ?KpiEntry $other, bool $minus): array
    {
        $subs = [];

        if ($entry->cause === KpiCause::FeeOnly) {
            $subs[] = __('kpi_ui.cause.fee_only');
        }

        if ($minus && $other !== null) {
            if (abs((float) $entry->amount) < (float) $other->amount) {
                $subs[] = __('kpi_ui.ledger.partial', ['amount' => KpiScreens::whole(abs((float) $entry->amount)), 'total' => KpiScreens::whole($other->amount)]);
            }

            if ($other->period !== null && $other->period !== $entry->period) {
                $subs[] = __('kpi_ui.ledger.plus_in', ['month' => KpiScreens::monthName($other->period)]);
            }
        }

        if ($entry->kind === KpiEntryKind::Repaid && $other !== null) {
            $subs[] = __('kpi_ui.ledger.after_minus', ['date' => $other->created_at?->format('d.m') ?? '']);
        }

        return $subs;
    }
}
