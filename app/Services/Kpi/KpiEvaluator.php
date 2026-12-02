<?php

namespace App\Services\Kpi;

use App\Enums\ClientInvoiceStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiCause;
use App\Enums\KpiCode;
use App\Enums\KpiEntryKind;
use App\Enums\KpiPeriodReason;
use App\Enums\KpiTrigger;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServiceTicketStatus;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\DocumentStatusHistory;
use App\Models\KpiEntry;
use App\Models\KpiSource;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\InvoiceBilling;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of the KPI ledger (S15a Part A review §1–§5). evaluate(source) is idempotent: it computes what should
 * be counted for the source now (target), compares it with what is counted (Σ of its rows) and writes one row of the
 * difference, or nothing. Running it twice writes nothing the second time.
 *
 * Target (D1, variant B):
 *  - no open streak: the source is fully paid (§1.1 orders, §1.2 ticket invoices) → Σ totals of its paid invoices, else 0;
 *  - open streak: Σ paid amounts of its issued-or-later invoices ("follow the money"), so a part un-payment takes back
 *    only the amount that left and returns when paid again.
 * Credit (§4): fixed at the streak's first plus (the order's manager; the ticket's latest → ready user, or for a
 * refusal fee the latest estimate sender, D2); every later row of the streak goes to the same user.
 * Month (§3.1): a plus → the later of the latest bank date and invoice issue date (M1–M3, D3) if open, else the event
 * month (M4: a basis after the event day → event month), else the next open month; a minus → the streak's latest plus
 * month while open (M5, rule 10), else the event month. Opening rows (no period, counted nowhere) are written only
 * for a source found fully paid by the go-live backfill, or by an event before the start month, with a basis before
 * the KPI start month; a live event with such a basis counts in the open month (reason before_start).
 *
 * Locks (review §5.2): company → order (or ticket → invoice) → invoices → kpi_sources → month row.
 */
class KpiEvaluator
{
    /**
     * The payment with the latest bank date found by the last plusPeriod() call (the completing payment of a plus).
     */
    private ?Payment $completingPayment = null;

    public function __construct(private InvoiceBilling $billing) {}

    /**
     * The go-live backfill (kpi:reconcile --all) is running: only then may a new streak with a basis before the KPI
     * start month become an opening row; a live event with such a basis counts in the current open month instead.
     */
    private bool $backfill = false;

    /**
     * Evaluate one source by its morph alias and key. Returns the row written, or null when nothing changed.
     */
    public function evaluate(string $sourceType, string $sourceId, ?KpiTrigger $trigger = null, bool $backfill = false): ?KpiEntry
    {
        $this->backfill = $backfill;

        return DB::transaction(function () use ($sourceType, $sourceId, $trigger): ?KpiEntry {
            if ($sourceType === (new Order)->getMorphClass()) {
                return $this->evaluateOrder($sourceId, $trigger);
            }

            if ($sourceType === (new ClientInvoice)->getMorphClass()) {
                return $this->evaluateTicketInvoice($sourceId, $trigger);
            }

            return null;
        });
    }

    private function evaluateOrder(string $orderId, ?KpiTrigger $trigger): ?KpiEntry
    {
        $companyId = Order::query()->whereKey($orderId)->value('company_id');

        if ($companyId !== null) {
            Company::withTrashed()->whereKey($companyId)->lockForUpdate()->first();
        }

        $order = Order::query()->whereKey($orderId)->lockForUpdate()->first();

        if ($order === null) {
            return null;
        }

        $invoices = ClientInvoice::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
        $source = $this->lockSource($order->getMorphClass(), (string) $order->id, KpiCode::SalesRevenue, $order->company_id, null);
        $target = $this->hasOpenStreak($source)
            ? $this->followTheMoney($invoices)
            : ($this->orderFullyPaid($order, $invoices) ? $this->fullAmount($invoices->where('status', ClientInvoiceStatus::Paid)) : $this->nothing());

        return $this->apply($source, $target, $trigger, fn (): array => $this->orderCredit($order));
    }

    private function evaluateTicketInvoice(string $invoiceId, ?KpiTrigger $trigger): ?KpiEntry
    {
        $head = ClientInvoice::withTrashed()->whereKey($invoiceId)->first(['id', 'company_id', 'service_ticket_id', 'order_id']);

        if ($head === null || $head->service_ticket_id === null || $head->order_id !== null) {
            return null;
        }

        if ($head->company_id !== null) {
            Company::withTrashed()->whereKey($head->company_id)->lockForUpdate()->first();
        }

        $ticket = ServiceTicket::query()->whereKey($head->service_ticket_id)->lockForUpdate()->first();
        $invoice = ClientInvoice::withTrashed()->whereKey($invoiceId)->lockForUpdate()->first();
        $source = $this->lockSource($invoice->getMorphClass(), (string) $invoice->id, KpiCode::ServiceRevenue, $invoice->company_id, (string) $invoice->service_ticket_id);
        $live = collect($invoice->trashed() ? [] : [$invoice]);

        $target = $this->hasOpenStreak($source)
            ? $this->followTheMoney($live)
            : ($this->ticketInvoiceFullyPaid($invoice) ? $this->fullAmount($live) : $this->nothing());

        return $this->apply($source, $target, $trigger, fn (): array => $this->ticketCredit($ticket));
    }

    /**
     * §1.1: an order is fully paid when it is delivered (nothing left to deliver), was not billed outside the CRM (E11),
     * has no billable delivery, no unbilled service line, no draft invoice, every active invoice paid (at least one),
     * all in UZS.
     *
     * @param  Collection<int, ClientInvoice>  $invoices
     */
    public function orderFullyPaid(Order $order, Collection $invoices): bool
    {
        if ($order->status !== OrderStatus::Delivered || $this->billing->isBilledOutsideCrm($order)) {
            return false;
        }

        $billable = Delivery::query()->where('order_id', $order->id)
            ->tap(fn (Builder $query) => InvoiceBilling::whereBillableDelivery($query))->exists();

        if ($billable || $this->billing->unbilledServiceLines($order)->isNotEmpty()) {
            return false;
        }

        $active = $invoices->reject(fn (ClientInvoice $invoice): bool => $invoice->status === ClientInvoiceStatus::Cancelled);

        if ($active->contains(fn (ClientInvoice $invoice): bool => $invoice->status !== ClientInvoiceStatus::Paid)) {
            return false;
        }

        return $active->isNotEmpty() && $active->every(fn (ClientInvoice $invoice): bool => self::isUzs($invoice));
    }

    /**
     * §1.2: a service-ticket invoice is fully paid when its status is paid, its total > 0 and it is in UZS (the ticket
     * need not be closed).
     */
    public function ticketInvoiceFullyPaid(ClientInvoice $invoice): bool
    {
        return ! $invoice->trashed()
            && $invoice->service_ticket_id !== null && $invoice->order_id === null
            && $invoice->status === ClientInvoiceStatus::Paid
            && DocumentTotals::wholeSum((float) $invoice->total) > 0
            && self::isUzs($invoice);
    }

    /**
     * @param  Collection<int, ClientInvoice>  $invoices  the paid invoices
     * @return array{amount: float, net: float, invoices: Collection<int, ClientInvoice>}
     */
    private function fullAmount(Collection $invoices): array
    {
        $invoices = $invoices->filter(fn (ClientInvoice $invoice): bool => $invoice->status === ClientInvoiceStatus::Paid)->values();

        return [
            'amount' => DocumentTotals::wholeSum($invoices->sum(fn (ClientInvoice $invoice): float => (float) $invoice->total)),
            'net' => DocumentTotals::wholeSum($invoices->sum(fn (ClientInvoice $invoice): float => (float) $invoice->subtotal)),
            'invoices' => $invoices,
        ];
    }

    /**
     * D1 variant B: while a streak is open, what is still paid on the source's issued-or-later UZS invoices (net pro rata).
     *
     * @param  Collection<int, ClientInvoice>  $invoices
     * @return array{amount: float, net: float, invoices: Collection<int, ClientInvoice>}
     */
    private function followTheMoney(Collection $invoices): array
    {
        $paying = $invoices->filter(fn (ClientInvoice $invoice): bool => in_array($invoice->status, [ClientInvoiceStatus::Issued, ClientInvoiceStatus::PartiallyPaid, ClientInvoiceStatus::Paid], true)
            && self::isUzs($invoice))->values();
        $amount = 0.0;
        $net = 0.0;

        foreach ($paying as $invoice) {
            $total = (float) $invoice->total;
            $paid = min((float) $invoice->paid_total, $total);
            $amount += $paid;
            $net += $total > 0 ? DocumentTotals::wholeSum($paid * (float) $invoice->subtotal / $total) : 0.0;
        }

        return [
            'amount' => DocumentTotals::wholeSum($amount),
            'net' => DocumentTotals::wholeSum($net),
            'invoices' => $paying->filter(fn (ClientInvoice $invoice): bool => (float) $invoice->paid_total > 0)->values(),
        ];
    }

    /**
     * @return array{amount: float, net: float, invoices: Collection<int, ClientInvoice>}
     */
    private function nothing(): array
    {
        return ['amount' => 0.0, 'net' => 0.0, 'invoices' => collect()];
    }

    /**
     * Write the difference between the target and what is counted (one row or none) and move the source's state.
     *
     * @param  array{amount: float, net: float, invoices: Collection<int, ClientInvoice>}  $target
     * @param  callable(): array{0: ?int, 1: ?string, 2: array<string, mixed>}  $credit
     */
    private function apply(KpiSource $source, array $target, ?KpiTrigger $trigger, callable $credit): ?KpiEntry
    {
        $counted = DocumentTotals::wholeSum((float) $source->counted_amount);
        $delta = DocumentTotals::wholeSum($target['amount'] - $counted);
        $deltaNet = DocumentTotals::wholeSum($target['net'] - (float) $source->counted_net);
        $eventAt = CarbonImmutable::instance($source->dirty_at ?? now());
        $trigger = $source->dirty_trigger ?? $trigger ?? KpiTrigger::Reconcile;
        $causedBy = $source->dirty_by;
        $clean = ['dirty_at' => null, 'dirty_trigger' => null, 'dirty_by' => null, 'dirty_cause' => null, 'dirty_cause_text' => null, 'dirty_payment_id' => null, 'evaluated_at' => now()];
        $this->completingPayment = null;

        if ($delta === 0.0) {
            $source->forceFill($clean)->save();

            return null;
        }

        $meta = ['invoices' => $target['invoices']->map(fn (ClientInvoice $invoice): array => [
            'id' => $invoice->id, 'number' => $invoice->number, 'total' => (float) $invoice->total, 'paid' => (float) $invoice->paid_total,
        ])->values()->all()];
        $bankDate = null;
        $linked = null;
        $causeText = null;
        $newClient = false;
        $paymentId = null;
        $paymentNumber = null;

        if ($delta > 0 && $counted === 0.0) {
            // A new streak: the credited user is fixed now (snapshot), the month from the bank / issue date.
            [$userId, $userName, $creditMeta] = $credit();
            // Opening rows only for sources already fully paid before go-live: found by the backfill, or an event that
            // itself happened before the start month. A live event later counts in the open month (item 6, U1).
            // In a backfill run, a source marked by a live event after go-live is still evaluated as live.
            $allowOpening = ($this->backfill && $source->dirty_at === null) || KpiPeriods::isBeforeStart(KpiPeriods::of($eventAt));
            [$period, $reason, $bankDate] = $this->plusPeriod($target['invoices'], $eventAt, allowOpening: $allowOpening);
            $opening = $period === null;
            $kind = $opening ? KpiEntryKind::Opening : KpiEntryKind::FullyPaid;
            $cause = match (true) {
                $source->kpi_code === KpiCode::SalesRevenue => KpiCause::OrderPaid,
                ($creditMeta['fee_only'] ?? false) === true => KpiCause::FeeOnly,
                default => KpiCause::RepairPaid,
            };
            $newClient = ! $opening && $source->kpi_code === KpiCode::SalesRevenue && $this->isNewClient($source);
            $meta += $creditMeta;
            $source->forceFill([
                'streak' => $source->streak + 1,
                'streak_user_id' => $userId,
                'streak_user_name' => $userName,
                'streak_opening' => $opening,
            ]);
        } else {
            $userId = $source->streak_user_id;
            $userName = $source->streak_user_name;
            $opening = $source->streak_opening;

            if ($delta > 0) {
                $kind = $opening ? KpiEntryKind::Opening : KpiEntryKind::Repaid;
                $cause = KpiCause::Repaid;
                [$period, $reason, $bankDate] = $opening
                    ? [null, KpiPeriodReason::BeforeStart, null]
                    : $this->plusPeriod($target['invoices'], $eventAt, allowOpening: false);
                // A4: a re-paid plus follows the minus before it.
                $linked = KpiEntry::query()->where('kpi_source_id', $source->id)->where('amount', '<', 0)->max('id');
            } else {
                $kind = $opening ? KpiEntryKind::Opening : KpiEntryKind::Reversal;
                $cause = $source->dirty_cause ?? KpiCause::AllocationRemoved;
                $causeText = $source->dirty_cause_text;
                [$period, $reason] = $opening ? [null, KpiPeriodReason::BeforeStart] : $this->minusPeriod($source, $eventAt);
                $linked = $source->last_plus_entry_id;
                $paymentId = $source->dirty_payment_id;
                $paymentNumber = $paymentId !== null ? Payment::query()->whereKey($paymentId)->value('number') : null;
            }
        }

        if ($delta > 0 && $this->completingPayment !== null) {
            $paymentId = (string) $this->completingPayment->id;
            $paymentNumber = $this->completingPayment->number;
        }

        $entry = KpiEntry::query()->create([
            'kpi_source_id' => $source->id,
            'kpi_code' => $source->kpi_code,
            'source_type' => $source->source_type,
            'source_id' => $source->source_id,
            'seq' => $source->seq + 1,
            'streak' => $source->streak,
            'service_ticket_id' => $source->service_ticket_id,
            'company_id' => $source->company_id,
            'user_id' => $userId,
            'user_name' => $userName,
            'amount' => $delta,
            'amount_net' => $deltaNet,
            'kind' => $kind,
            'period' => $period,
            'reason' => $reason,
            'cause' => $cause,
            'cause_text' => $causeText,
            'payment_id' => $paymentId,
            'payment_number' => $paymentNumber,
            'new_client' => $newClient,
            'event_at' => $eventAt,
            'bank_date' => $bankDate,
            'reverses_entry_id' => $linked,
            'trigger' => $trigger,
            'caused_by' => $causedBy,
            'self_caused' => $causedBy !== null && $userId !== null && $causedBy === $userId,
            'meta' => $meta,
        ]);

        $source->forceFill([
            'counted_amount' => DocumentTotals::wholeSum($counted + $delta),
            'counted_net' => DocumentTotals::wholeSum((float) $source->counted_net + $deltaNet),
            'seq' => $source->seq + 1,
            ...$clean,
        ] + ($delta > 0 ? ['last_plus_period' => $period, 'last_plus_entry_id' => $entry->id] : []))->save();

        return $entry;
    }

    /**
     * S3 (spec §10 A5, coordinator 2026-12-02): the flag sits on a client's first-ever counted sales row only. A company
     * that ever had a sales row (any source, any kind incl. opening, even fully taken back since) is never new again.
     */
    private function isNewClient(KpiSource $source): bool
    {
        return $source->company_id !== null && ! KpiEntry::query()
            ->where('company_id', $source->company_id)->where('kpi_code', KpiCode::SalesRevenue)->exists();
    }

    /**
     * M1–M4 (+ D3): the later of the latest bank date (paid_at of a confirmed payment with an active allocation on the
     * paying invoices) and the latest issue date; a basis after the event day → the event month; a closed basis month
     * → the event month, else the next open one. allowOpening: a new streak whose basis is before the start month is
     * an opening row (no period).
     *
     * @param  Collection<int, ClientInvoice>  $invoices
     * @return array{0: ?string, 1: KpiPeriodReason, 2: ?string}
     */
    private function plusPeriod(Collection $invoices, CarbonImmutable $eventAt, bool $allowOpening): array
    {
        $payment = $invoices->isEmpty() ? null : Payment::query()
            ->where('status', PaymentStatus::Confirmed)->whereNotNull('paid_at')
            ->whereHas('allocations', fn (Builder $allocations) => $allocations->active()
                ->where('allocatable_type', (new ClientInvoice)->getMorphClass())
                ->whereIn('allocatable_id', $invoices->pluck('id')->all()))
            ->orderByDesc('paid_at')->orderByDesc('id')->first(['id', 'number', 'paid_at']);
        $this->completingPayment = $payment;
        $bank = $payment !== null ? CarbonImmutable::instance($payment->paid_at)->setTimezone(config('app.timezone')) : null;
        $issued = $invoices->max(fn (ClientInvoice $invoice): ?CarbonInterface => $invoice->issued_at);
        $issued = $issued !== null ? CarbonImmutable::instance($issued)->setTimezone(config('app.timezone')) : null;

        [$basis, $reason] = match (true) {
            $bank !== null && ($issued === null || $bank->toDateString() >= $issued->toDateString()) => [$bank, KpiPeriodReason::BankDate],
            $issued !== null => [$issued, KpiPeriodReason::IssueDate],
            default => [$eventAt, KpiPeriodReason::EventMonth],
        };
        $bankDate = $bank?->toDateString();

        if ($allowOpening && KpiPeriods::isBeforeStart(KpiPeriods::of($basis))) {
            return [null, KpiPeriodReason::BeforeStart, $bankDate];
        }

        if ($basis->toDateString() > $eventAt->toDateString()) {
            [$basis, $reason] = [$eventAt, KpiPeriodReason::EventMonth];
        }

        return [...$this->settle(KpiPeriods::of($basis), $reason, $eventAt), $bankDate];
    }

    /**
     * M5 / rule 10: the streak's latest plus month while it is open, else the event month (or the next open one).
     *
     * @return array{0: string, 1: KpiPeriodReason}
     */
    private function minusPeriod(KpiSource $source, CarbonImmutable $eventAt): array
    {
        if ($source->last_plus_period !== null && KpiPeriods::lockOpen($source->last_plus_period)) {
            return [$source->last_plus_period, KpiPeriodReason::PlusMonth];
        }

        return $this->settle(KpiPeriods::of($eventAt), KpiPeriodReason::EventMonth, $eventAt);
    }

    /**
     * The candidate month if it is open (locked), else the event month, else the first open month after it.
     *
     * @return array{0: string, 1: KpiPeriodReason}
     */
    private function settle(string $candidate, KpiPeriodReason $reason, CarbonImmutable $eventAt): array
    {
        if (KpiPeriods::lockOpen($candidate)) {
            return [$candidate, $reason];
        }

        $period = max(KpiPeriods::of($eventAt), KpiPeriods::startMonth() ?? '');
        // A live event whose basis month is before the KPI start month (coordinator 2026-12-02, item 6).
        $fallback = KpiPeriods::isBeforeStart($candidate) ? KpiPeriodReason::BeforeStart : KpiPeriodReason::MonthClosed;

        for ($tries = 0; $tries < 36; $tries++, $period = KpiPeriods::next($period)) {
            if (KpiPeriods::lockOpen($period)) {
                return [$period, $period === KpiPeriods::of($eventAt) && $reason === KpiPeriodReason::EventMonth ? KpiPeriodReason::EventMonth : $fallback];
            }
        }

        // Unreachable in practice (the current month is never closed): the current month.
        return [KpiPeriods::current(), KpiPeriodReason::MonthClosed];
    }

    /**
     * §4.1: the order's manager (null = company total only, U9), with the name as text.
     *
     * @return array{0: ?int, 1: ?string, 2: array<string, mixed>}
     */
    private function orderCredit(Order $order): array
    {
        $user = $order->manager_id !== null ? User::query()->find($order->manager_id) : null;

        return [$user?->id, $user?->name, ['credit' => 'order_manager']];
    }

    /**
     * §4.2 (N1, D2): the user of the ticket's latest → ready status row; when that row is a refusal (diagnosis fee only),
     * the user of the latest estimate_sent row; none = company total only.
     *
     * @return array{0: ?int, 1: ?string, 2: array<string, mixed>}
     */
    private function ticketCredit(?ServiceTicket $ticket): array
    {
        if ($ticket === null) {
            return [null, null, ['credit' => 'none']];
        }

        $history = DocumentStatusHistory::query()
            ->where('documentable_type', $ticket->getMorphClass())->where('documentable_id', $ticket->id);
        $ready = (clone $history)->where('to_status', ServiceTicketStatus::Ready->value)
            ->where(fn (Builder $query) => $query->whereNull('from_status')->orWhere('from_status', '!=', ServiceTicketStatus::Ready->value))
            ->orderByDesc('id')->first();
        $credit = 'ready';
        $row = $ready;

        if ($ready !== null && $ready->event === DocumentHistoryEvent::ClientRefused) {
            $credit = 'estimate_sent';
            $row = (clone $history)->where('event', DocumentHistoryEvent::EstimateSent->value)->orderByDesc('id')->first();
        }

        $user = $row?->user_id !== null ? User::query()->find($row->user_id) : null;

        return [$user?->id, $user?->name, [
            'credit' => $user !== null ? $credit : 'none',
            'history_id' => $row?->id,
            'fee_only' => $ready !== null && $ready->event === DocumentHistoryEvent::ClientRefused,
        ]];
    }

    private function lockSource(string $type, string $id, KpiCode $code, ?int $companyId, ?string $ticketId): KpiSource
    {
        $now = now();
        DB::table('kpi_sources')->insertOrIgnore([
            'source_type' => $type, 'source_id' => $id, 'kpi_code' => $code->value, 'company_id' => $companyId,
            'service_ticket_id' => $ticketId, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return KpiSource::query()->where('source_type', $type)->where('source_id', $id)->lockForUpdate()->firstOrFail();
    }

    private function hasOpenStreak(KpiSource $source): bool
    {
        return DocumentTotals::wholeSum((float) $source->counted_amount) !== 0.0;
    }

    private static function isUzs(ClientInvoice $invoice): bool
    {
        return strtoupper((string) ($invoice->currency ?: 'UZS')) === 'UZS';
    }
}
