<?php

namespace App\Services\Kpi\Measures;

use App\Enums\DocumentHistoryEvent;
use App\Enums\KpiMeasure;
use App\Enums\ServiceBilling;
use App\Enums\ServiceTicketType;
use App\Models\DocumentStatusHistory;
use App\Models\ServiceTicket;
use App\Models\ServiceTicketItem;
use App\Services\Kpi\WorkingHours;

/**
 * T4 — billing overrides, "lost billing" (addendum §1), a ceiling with two parts; the worse part is the figure (spec
 * §13.1). Base: repair and on-site tickets whose last → ready row falls in the month, credited to the user of that row
 * (pre-sale tests are never billed). (a) tickets switched away from paid — a billing_changed event from paid to warranty
 * or internal, or opened with an intake override where the warranty rule gave paid and the ticket was opened as
 * warranty / internal — ÷ the base tickets; (b) Σ line_total of the non-billable lines (with a reason) on the base
 * tickets billed paid ÷ Σ line_total of all their lines. A switch towards paid is never counted.
 */
class BillingOverrides extends BaseMeasure
{
    public function __construct(WorkingHours $hours, private FinishedTickets $tickets)
    {
        parent::__construct($hours);
    }

    public function measure(): KpiMeasure
    {
        return KpiMeasure::BillingOverrides;
    }

    public function compute(string $period): array
    {
        $done = $this->tickets->forPeriod($period, [ServiceTicketType::Repair->value, ServiceTicketType::OnSite->value]);

        if ($done->isEmpty()) {
            return [];
        }

        $ids = $done->map(fn (array $entry): string => (string) $entry['ticket']->id)->all();
        $lost = [ServiceBilling::Warranty->value, ServiceBilling::Internal->value];
        $switched = DocumentStatusHistory::query()->where('documentable_type', (new ServiceTicket)->getMorphClass())->whereIn('documentable_id', $ids)
            ->where(fn ($query) => $query->where('event', DocumentHistoryEvent::BillingChanged->value)->orWhereNull('from_status'))
            ->get(['documentable_id', 'event', 'from_status', 'meta'])
            ->filter(fn (DocumentStatusHistory $row): bool => $row->event === DocumentHistoryEvent::BillingChanged
                ? ($row->meta['from'] ?? null) === ServiceBilling::Paid->value && in_array($row->meta['to'] ?? null, $lost, true)
                : ! empty($row->meta['override']) && ($row->meta['billing_rule'] ?? null) === ServiceBilling::Paid->value && in_array($row->meta['billing'] ?? null, $lost, true))
            ->pluck('documentable_id')->unique()->flip();
        $lines = ServiceTicketItem::query()->whereIn('service_ticket_id', $ids)
            ->get(['service_ticket_id', 'line_total', 'is_billable', 'non_billable_reason'])->groupBy('service_ticket_id');
        $result = [];
        $parts = [];

        foreach ($done as ['ticket' => $ticket, 'ready' => $ready]) {
            $userId = (int) $ready->user_id;
            $isSwitched = $switched->has($ticket->id);
            $own = $lines->get($ticket->id, collect());
            $paid = $ticket->billing === ServiceBilling::Paid;
            $all = $paid ? (float) $own->sum('line_total') : 0.0;
            $lostAmount = $paid ? (float) $own->filter(fn (ServiceTicketItem $line): bool => ! $line->is_billable && filled($line->non_billable_reason))->sum('line_total') : 0.0;
            $hit = $isSwitched || $lostAmount > 0;

            $parts[$userId] ??= ['switched' => 0, 'tickets' => 0, 'lost' => 0.0, 'paid' => 0.0];
            $parts[$userId]['tickets']++;
            $parts[$userId]['switched'] += $isSwitched ? 1 : 0;
            $parts[$userId]['lost'] += $lostAmount;
            $parts[$userId]['paid'] += $all;

            self::add($result, $userId, FinishedTickets::item($ticket, match (true) {
                $isSwitched => 'billing_switched',
                $lostAmount > 0 => 'non_billable',
                default => 'clean',
            }, $ready->created_at, null, ['value' => $lostAmount > 0 ? round($lostAmount, 2) : null]), $hit);
        }

        foreach ($parts as $userId => $part) {
            $switchShare = $part['switched'] * 100 / $part['tickets'];
            $lineShare = $part['paid'] > 0 ? $part['lost'] * 100 / $part['paid'] : null;
            // The worse part is the figure (and the score); numerator / denominator follow it.
            [$numerator, $denominator] = $lineShare !== null && $lineShare > $switchShare
                ? [$part['lost'], $part['paid']]
                : [(float) $part['switched'], (float) $part['tickets']];
            $result[$userId]['numerator'] = $numerator;
            $result[$userId]['denominator'] = $denominator;
            $result[$userId]['parts'] = ['billing_switched' => round($switchShare, 4), 'non_billable' => $lineShare !== null ? round($lineShare, 4) : null];
        }

        return self::finish($result);
    }
}
