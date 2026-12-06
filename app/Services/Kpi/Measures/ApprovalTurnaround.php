<?php

namespace App\Services\Kpi\Measures;

use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiMeasure;
use App\Enums\OrderStatus;
use App\Models\DocumentStatusHistory;
use App\Models\GoodsReceipt;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryWriteoff;
use App\Models\InvestmentPayout;
use App\Models\InvestmentSettlement;
use App\Models\Order;
use App\Models\PriceAgreement;
use App\Models\PurchaseOrder;
use App\Models\ServiceTicket;
use App\Models\SupplierInvoice;
use App\Services\Kpi\KpiMeasures;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * A1 — approval turnaround (addendum §5), the admins' queue as a team figure (any admin may decide, and the own-document
 * rule sends an item to another admin): every request decided in the month, in 12 streams of two classes. Class 1
 * (someone is waiting, ≤ class1_hours working hours): purchase orders, goods receipts, price agreements, credit requests,
 * supplier invoices with exceptions and prepayments, investment activations, settlements, write-offs and payouts.
 * Class 2 (reviews after the fact, ≤ class2_hours): service billing overrides, prepaid invoices whose goods differ.
 * A hit = decided within its class's limit. Items a sole admin decided on their own (self_approved / self_activated) are
 * left out and counted apart. A request still open at a month end and already past its limit is a miss in that month
 * with its age so far, counted once (its later decision only adds to the control figure decided_late_counted_earlier).
 * Investment items carry a flag: they are shown only to viewers with investments.view.
 */
class ApprovalTurnaround extends BaseMeasure
{
    public function measure(): KpiMeasure
    {
        return KpiMeasure::ApprovalTurnaround;
    }

    public function compute(string $period): array
    {
        [$from, $to] = self::bounds($period);
        $definition = KpiMeasures::definition($this->measure());
        $limits = [1 => (float) ($definition['class1_hours'] ?? 4), 2 => (float) ($definition['class2_hours'] ?? 18)];
        $row = self::blank();
        $row['control']['decided_late_counted_earlier'] = 0;
        $asOf = self::asOf($period);

        foreach ($this->streams($from, $to) as [$stream, $class, $model, $start, $end, $self]) {
            $limit = $limits[$class];
            // Addendum §5: a request still open at a month end and already past its limit is a miss in that month, with
            // its age so far; it is counted once, so a later month (or its decision) never counts it again.
            $countedBefore = $start->lt($from) && ($end === null || $end->gte($from)) && $this->hours->between($start, $from) > $limit;

            if ($end === null || $end->gte($to) || $end->gt($asOf)) {
                if (! $countedBefore && $start->lt($asOf) && ($hours = $this->hours->between($start, $asOf)) > $limit) {
                    $this->addItem($row, $stream, $model, $start, null, $hours, false, 'open');
                }

                continue;
            }

            if ($end->lt($from)) {
                continue;
            }

            if ($countedBefore) {
                $row['control']['decided_late_counted_earlier']++;

                continue;
            }

            if ($self) {
                $row['excluded']['self_decided'] = ($row['excluded']['self_decided'] ?? 0) + 1;

                continue;
            }

            $hours = $this->hours->between($start, $end);
            $hit = $hours <= $limit;
            $this->addItem($row, $stream, $model, $start, $end, $hours, $hit, $hit ? 'on_time' : 'late');
        }

        return self::finish($this->team($row));
    }

    /**
     * One counted request on the team row.
     *
     * @param  array<string, mixed>  $row
     */
    private function addItem(array &$row, string $stream, Model $model, CarbonInterface $start, ?CarbonInterface $end, float $hours, bool $hit, string $result): void
    {
        $row['denominator']++;
        $row['count']++;
        $row['numerator'] += $hit ? 1 : 0;
        $row['hits'] += $hit ? 1 : 0;
        $row['values'][] = $hours;
        $row['items'][] = [
            'type' => $model->getMorphClass(), 'id' => (string) $model->getKey(), 'number' => self::label($stream, $model),
            'title' => __("kpi.a1_stream.{$stream}"), 'stream' => $stream,
            'client' => $model->relationLoaded('company') ? ($model->company?->short_name ?: $model->company?->legal_name) : null,
            'date' => self::day($start), 'date2' => self::day($end),
            'result' => $result, 'value' => round($hours, 2), 'value_unit' => 'hours', 'hit' => $hit,
            'investment' => str_starts_with($stream, 'investment') ? true : null,
            // A settlement opens under its agreement (crm.investments.settlements.show).
            'agreement_id' => $model instanceof InvestmentSettlement ? (string) $model->investment_agreement_id : null,
        ];
    }

    /**
     * A readable record label for every stream (QA: no blank rows): the document number, else the type with the
     * agreement number and the period (settlement) or the row id (write-off).
     */
    private static function label(string $stream, Model $model): string
    {
        return match (true) {
            $model instanceof InvestmentSettlement => trim(($model->agreement?->number ?? '').' · '.$model->period_from?->format('d.m.Y').'–'.$model->cut_off_on?->format('d.m.Y'), ' ·'),
            $model instanceof InvestmentCarryWriteoff => trim(($model->carryItem?->fromAgreement?->number ?? '').' · #'.$model->getKey(), ' ·'),
            filled($model->getAttribute('number')) => (string) $model->getAttribute('number'),
            default => __("kpi.a1_stream.{$stream}").' #'.$model->getKey(),
        };
    }

    /**
     * Every request with a decision before the month end or still open: [stream, class, model, start, end, self].
     *
     * @return list<array{0: string, 1: int, 2: Model, 3: CarbonInterface, 4: ?CarbonInterface, 5: bool}>
     */
    private function streams(CarbonInterface $from, CarbonInterface $to): array
    {
        $items = [];
        $decidedOrOpen = fn (string ...$ends) => function (Builder $query) use ($ends, $from): void {
            foreach ($ends as $end) {
                $query->orWhere($end, '>=', $from);
            }

            $query->orWhere(function (Builder $open) use ($ends): void {
                foreach ($ends as $end) {
                    $open->whereNull($end);
                }
            });
        };

        // Request cycles read from the history (a return or a withdrawal clears the start column; the history keeps it).
        $event = fn (DocumentHistoryEvent ...$events) => fn (DocumentStatusHistory $row): bool => in_array($row->event, $events, true);
        $status = fn (string $to) => fn (DocumentStatusHistory $row): bool => $row->to_status === $to && $row->from_status !== $to;
        $any = fn (callable ...$tests) => fn (DocumentStatusHistory $row): bool => collect($tests)->contains(fn (callable $test): bool => $test($row));
        $returned = $event(DocumentHistoryEvent::Returned);
        // A sole admin deciding their own request: the self_* event or meta flag on the deciding row.
        $self = fn (DocumentStatusHistory $row): bool => in_array($row->event, [DocumentHistoryEvent::SelfApproved, DocumentHistoryEvent::SelfActivated], true)
            || ! empty($row->meta['self_approved']) || ! empty($row->meta['self_activated']);
        $cycles = [
            ['purchase_order', new PurchaseOrder, $event(DocumentHistoryEvent::SubmittedForApproval), $any($event(DocumentHistoryEvent::Approved, DocumentHistoryEvent::SelfApproved), $returned), null],
            ['goods_receipt', new GoodsReceipt, $event(DocumentHistoryEvent::SubmittedForApproval), $any($status('posted'), $returned), $event(DocumentHistoryEvent::Withdrawn, DocumentHistoryEvent::Deleted)],
            ['price_agreement', new PriceAgreement, $event(DocumentHistoryEvent::Submitted), $any($status('active'), $returned), $event(DocumentHistoryEvent::Reopened, DocumentHistoryEvent::Deleted)],
            ['investment_agreement', new InvestmentAgreement, $event(DocumentHistoryEvent::Submitted), $any($status('active'), $returned), $event(DocumentHistoryEvent::Withdrawn)],
            ['investment_settlement', new InvestmentSettlement, $status('confirmed'), $any($status('approved'), $returned), null],
        ];

        foreach ($cycles as [$stream, $prototype, $isStart, $isEnd, $isCancel]) {
            array_push($items, ...$this->cycles($stream, $prototype, $isStart, $isEnd, $self, $isCancel, $to));
        }

        // Column-based streams (the start is never cleared): start, decision columns, the self flag.
        $simple = [
            ['investment_writeoff', 1, InvestmentCarryWriteoff::query()->with('carryItem.fromAgreement:id,number'), 'proposed_at', ['approved_at', 'rejected_at'], 'self_approved'],
            ['investment_payout', 1, InvestmentPayout::query()->with('company:id,legal_name,short_name'), 'created_at', ['approved_at', 'cancelled_at'], 'self_approved'],
            ['service_override', 2, ServiceTicket::query()->with('company:id,legal_name,short_name'), 'overridden_at', ['override_reviewed_at'], null],
        ];

        foreach ($simple as [$stream, $class, $query, $startColumn, $endColumns, $selfColumn]) {
            foreach ($query->whereNotNull($startColumn)->where($startColumn, '<', $to)->where($decidedOrOpen(...$endColumns))->get() as $model) {
                $start = $model->getAttribute($startColumn);
                $end = collect($endColumns)->map(fn (string $column) => $model->getAttribute($column))->filter(fn ($at) => $at !== null && $at->gte($start))->min();
                $isSelf = $selfColumn !== null && (bool) $model->getAttribute($selfColumn) && $end !== null && $end->equalTo($model->getAttribute($endColumns[0]));
                $items[] = [$stream, $class, $model, $start, $end, $isSelf];
            }
        }

        // Credit requests: orders.credit_approval_requested_at → credit_override_at or the order's normal accept.
        $orders = Order::query()->whereNotNull('credit_approval_requested_at')->where('credit_approval_requested_at', '<', $to)
            ->with('company:id,legal_name,short_name')->get(['id', 'number', 'company_id', 'status', 'credit_approval_requested_at', 'credit_override_at']);
        $accepts = $orders->isEmpty() ? collect() : DocumentStatusHistory::query()->where('documentable_type', (new Order)->getMorphClass())
            ->whereIn('documentable_id', $orders->pluck('id')->all())->where('to_status', OrderStatus::Accepted->value)->where('from_status', OrderStatus::New->value)
            ->get(['documentable_id', 'created_at'])->groupBy('documentable_id')->map(fn (Collection $rows) => $rows->pluck('created_at'));

        foreach ($orders as $order) {
            $start = $order->credit_approval_requested_at;
            $end = collect([$order->credit_override_at])->merge($accepts->get((string) $order->id, collect()))->filter(fn ($at) => $at !== null && $at->gte($start))->min();
            $items[] = ['credit_request', 1, $order, $start, $end, false];
        }

        // Supplier invoices with exceptions or a prepayment: matched_at → approved (anyway) / returned / rejected.
        $invoices = SupplierInvoice::query()->whereNotNull('matched_at')->where('matched_at', '<', $to)
            ->where(fn (Builder $query) => $query->where('has_exceptions', true)->orWhere('is_prepayment', true))
            ->where($decidedOrOpen('approved_at', 'rejected_at'))->with('company:id,legal_name,short_name')->get();
        $returns = $this->events($invoices, DocumentHistoryEvent::Returned);

        foreach ($invoices as $invoice) {
            $start = $invoice->matched_at;
            $end = collect([$invoice->approved_at, $invoice->rejected_at])->merge($returns->get((string) $invoice->id, collect()))
                ->filter(fn ($at) => $at !== null && $at->gte($start))->min();
            $items[] = [$invoice->is_prepayment ? 'supplier_invoice_prepayment' : 'supplier_invoice_exceptions', 1, $invoice, $start, $end,
                (bool) $invoice->self_approved && $end !== null && $invoice->approved_at !== null && $end->equalTo($invoice->approved_at)];
        }

        // Prepaid invoices whose goods differ (class 2): history goods_mismatch → reviewed.
        $siMorph = (new SupplierInvoice)->getMorphClass();
        $mismatch = DocumentStatusHistory::query()->where('documentable_type', $siMorph)
            ->whereIn('event', [DocumentHistoryEvent::GoodsMismatch->value, DocumentHistoryEvent::Reviewed->value])
            ->whereIn('documentable_id', DocumentStatusHistory::query()->where('documentable_type', $siMorph)->where('event', DocumentHistoryEvent::GoodsMismatch->value)
                ->where('created_at', '<', $to)->select('documentable_id'))
            ->orderBy('id')->get(['documentable_id', 'event', 'created_at'])->groupBy('documentable_id');
        $mismatchInvoices = $mismatch->isEmpty() ? collect() : SupplierInvoice::query()->whereKey($mismatch->keys()->all())->with('company:id,legal_name,short_name')->get()->keyBy('id');

        foreach ($mismatch as $id => $rows) {
            $start = null;
            $invoice = $mismatchInvoices->get($id);

            if ($invoice === null) {
                continue;
            }

            foreach ($rows as $row) {
                if ($row->event === DocumentHistoryEvent::GoodsMismatch) {
                    $start ??= $row->created_at;
                } elseif ($start !== null) {
                    $items[] = ['supplier_invoice_goods', 2, $invoice, $start, $row->created_at, false];
                    $start = null;
                }
            }

            if ($start !== null) {
                $items[] = ['supplier_invoice_goods', 2, $invoice, $start, null, false];
            }
        }

        return $items;
    }

    /**
     * Class-1 request cycles of one document type from its history: a start row, then the first deciding row (the end)
     * or a cancelling row (withdrawn / deleted / reopened: the cycle is dropped); a start with nothing after it is open.
     *
     * @return list<array{0: string, 1: int, 2: Model, 3: CarbonInterface, 4: ?CarbonInterface, 5: bool}>
     */
    private function cycles(string $stream, Model $prototype, callable $isStart, callable $isEnd, callable $isSelf, ?callable $isCancel, CarbonInterface $to): array
    {
        $morph = $prototype->getMorphClass();
        $starts = DocumentStatusHistory::query()->where('documentable_type', $morph)->where('created_at', '<', $to)
            ->where(fn (Builder $query) => $query->whereIn('event', [DocumentHistoryEvent::SubmittedForApproval->value, DocumentHistoryEvent::Submitted->value])
                ->orWhere(fn (Builder $confirmed) => $confirmed->where('to_status', 'confirmed')->whereColumn('from_status', '!=', 'to_status')))
            ->select('documentable_id');
        $rows = DocumentStatusHistory::query()->where('documentable_type', $morph)->whereIn('documentable_id', $starts)
            ->orderBy('id')->get(['documentable_id', 'event', 'from_status', 'to_status', 'meta', 'created_at'])->groupBy('documentable_id');

        if ($rows->isEmpty()) {
            return [];
        }

        $query = $prototype->newQuery()->whereKey($rows->keys()->all())->when($prototype instanceof InvestmentSettlement, fn (Builder $query) => $query->with('agreement:id,number'));
        $models = (method_exists($prototype, 'company') ? $query->with('company:id,legal_name,short_name') : $query)->get()
            ->keyBy(fn (Model $model): string => (string) $model->getKey());
        $items = [];

        foreach ($rows as $id => $own) {
            $model = $models->get((string) $id);
            $start = null;

            if ($model === null) {
                continue;
            }

            foreach ($own as $row) {
                if ($start === null) {
                    $start = $isStart($row) ? $row->created_at : null;

                    continue;
                }

                if ($isCancel !== null && $isCancel($row)) {
                    $start = null;
                } elseif ($isEnd($row)) {
                    $items[] = [$stream, 1, $model, $start, $row->created_at, $isSelf($row)];
                    $start = null;
                }
            }

            if ($start !== null) {
                $items[] = [$stream, 1, $model, $start, null, false];
            }
        }

        return $items;
    }

    /**
     * The times of one history event per model id.
     *
     * @param  Collection<int, Model>  $models
     * @return Collection<string, Collection<int, CarbonInterface>>
     */
    private function events(Collection $models, DocumentHistoryEvent $event): Collection
    {
        if ($models->isEmpty()) {
            return collect();
        }

        return DocumentStatusHistory::query()->where('documentable_type', $models->first()->getMorphClass())
            ->whereIn('documentable_id', $models->map(fn (Model $model): string => (string) $model->getKey())->all())
            ->where('event', $event->value)->get(['documentable_id', 'created_at'])
            ->groupBy('documentable_id')->map(fn (Collection $rows) => $rows->pluck('created_at'));
    }
}
