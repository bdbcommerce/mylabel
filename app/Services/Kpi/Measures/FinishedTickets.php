<?php

namespace App\Services\Kpi\Measures;

use App\Enums\ServiceTicketStatus;
use App\Models\DocumentStatusHistory;
use App\Models\KpiMonth;
use App\Models\ServiceTicket;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\WorkingHours;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Service tickets whose work was finished in a month, for the technician measures (addendum §1, S15a-2 part 3): the
 * ticket's last → ready status row falls in the month; the credit goes to the user of that row ("Ish bajarildi" /
 * "Testni yakunlash"), never to the current technician_id. Each entry carries the ticket's status rows in order, so
 * waiting intervals (awaiting_approval / awaiting_parts) can be taken out. A ticket with an earlier → ready row in a
 * closed month is left out (it counts in that month's snapshot, once). A fixed number of queries per month.
 */
class FinishedTickets
{
    /**
     * Statuses whose time is waiting for the client or for parts.
     */
    public const WAITING = [ServiceTicketStatus::AwaitingApproval, ServiceTicketStatus::AwaitingParts];

    public function __construct(private WorkingHours $hours) {}

    /**
     * @param  list<string>  $types  ServiceTicketType values
     * @return Collection<int, array{ticket: ServiceTicket, ready: DocumentStatusHistory, rows: Collection<int, DocumentStatusHistory>}>
     */
    public function forPeriod(string $period, array $types): Collection
    {
        $from = KpiPeriods::start($period);
        $to = KpiPeriods::end($period);
        $morph = (new ServiceTicket)->getMorphClass();
        $ids = self::readyRows($morph)->where('created_at', '>=', $from)->where('created_at', '<', $to)->distinct()->pluck('documentable_id');

        if ($ids->isEmpty()) {
            return collect();
        }

        $tickets = ServiceTicket::query()->whereKey($ids->all())->whereIn('type', $types)
            ->with('company:id,legal_name,short_name')->get()->keyBy('id');

        if ($tickets->isEmpty()) {
            return collect();
        }

        $rows = self::statusRows($morph, $tickets->keys()->all());
        $closed = KpiMonth::query()->whereNotNull('closed_at')->pluck('period')->flip();

        return $tickets->map(function (ServiceTicket $ticket) use ($rows, $from, $to, $closed): ?array {
            $own = $rows->get($ticket->id, collect());
            $readyRows = $own->filter(fn (DocumentStatusHistory $row): bool => $row->to_status === ServiceTicketStatus::Ready->value);
            $ready = $readyRows->last();

            if ($ready === null || $ready->user_id === null || $ready->created_at->lt($from) || $ready->created_at->gte($to)) {
                return null;
            }

            // QA: counted once per measure. An earlier → ready row in a closed month keeps the ticket there (the month's
            // snapshot has it); "back to work" and ready again later never counts it a second time.
            if ($readyRows->contains(fn (DocumentStatusHistory $row): bool => $row->id !== $ready->id && $closed->has(KpiPeriods::of($row->created_at)))) {
                return null;
            }

            return ['ticket' => $ticket, 'ready' => $ready, 'rows' => $own];
        })->filter()->values();
    }

    /**
     * The status rows (not events on an unchanged status) of the tickets, in order, by ticket id.
     *
     * @param  list<string>  $ticketIds
     * @return Collection<string, Collection<int, DocumentStatusHistory>>
     */
    public static function statusRows(string $morph, array $ticketIds): Collection
    {
        return DocumentStatusHistory::query()->where('documentable_type', $morph)->whereIn('documentable_id', $ticketIds)
            ->where(fn (Builder $query) => $query->whereNull('from_status')->orWhereColumn('from_status', '!=', 'to_status'))
            ->orderBy('id')->get(['id', 'documentable_id', 'from_status', 'to_status', 'event', 'user_id', 'created_at'])
            ->groupBy('documentable_id');
    }

    /**
     * Working hours from $start to $end minus the time spent in awaiting_approval / awaiting_parts in between (each
     * interval = a status row to that status until the next status row). Returns [hours, waiting hours].
     *
     * @param  Collection<int, DocumentStatusHistory>  $rows
     * @return array{0: float, 1: float}
     */
    public function hoursWithoutWaiting(Collection $rows, CarbonInterface $start, CarbonInterface $end): array
    {
        $waiting = 0.0;
        $values = array_map(fn (ServiceTicketStatus $status): string => $status->value, self::WAITING);
        $list = $rows->values();

        foreach ($list as $index => $row) {
            if (! in_array($row->to_status, $values, true)) {
                continue;
            }

            $next = $list->get($index + 1);
            $from = CarbonImmutable::instance($row->created_at);
            $until = $next !== null ? CarbonImmutable::instance($next->created_at) : CarbonImmutable::instance($end);
            $from = $from->lt($start) ? CarbonImmutable::instance($start) : $from;
            $until = $until->gt($end) ? CarbonImmutable::instance($end) : $until;

            if ($until->gt($from)) {
                $waiting += $this->hours->between($from, $until);
            }
        }

        $total = $this->hours->between($start, $end);

        return [max(0.0, $total - $waiting), $waiting];
    }

    /**
     * @return array<string, mixed>
     */
    public static function item(ServiceTicket $ticket, string $result, ?CarbonInterface $date, ?CarbonInterface $date2, array $extra = []): array
    {
        return array_merge([
            'type' => $ticket->getMorphClass(), 'id' => (string) $ticket->id, 'number' => $ticket->number,
            'client' => $ticket->company?->short_name ?: $ticket->company?->legal_name,
            'date' => $date?->copy()->setTimezone(config('app.timezone'))->toDateString(),
            'date2' => $date2?->copy()->setTimezone(config('app.timezone'))->toDateString(),
            'result' => $result, 'value' => null,
        ], $extra);
    }

    private static function readyRows(string $morph): Builder
    {
        return DocumentStatusHistory::query()->where('documentable_type', $morph)->where('to_status', ServiceTicketStatus::Ready->value)
            ->where(fn (Builder $query) => $query->whereNull('from_status')->orWhere('from_status', '!=', ServiceTicketStatus::Ready->value));
    }
}
