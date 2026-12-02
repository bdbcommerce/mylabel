<?php

namespace App\Services\Kpi;

use App\Enums\DocumentHistoryEvent;
use App\Enums\ServiceBilling;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Models\DocumentStatusHistory;
use App\Models\KpiMonth;
use App\Models\ServiceTicket;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ticket mix per technician and month (S15a addendum §2.3 / §9, spec §9; the guard against cherry-picking paid
 * tickets): tickets whose last → ready status row falls in the month, grouped by the user of that row, by type and
 * billing, plus how many were self-assigned (the latest "assigned" event before that row was made by the same
 * technician). Admin + finance only; a closed month is read from its snapshot.
 */
class KpiTicketMix
{
    /**
     * @return list<array<string, mixed>>
     *
     * @throws AuthorizationException
     */
    public function forPeriod(string $period, User $viewer): array
    {
        if (! KpiAccess::seesAll($viewer)) {
            throw new AuthorizationException;
        }

        $month = KpiMonth::query()->where('period', $period)->first();

        if ($month !== null && $month->isClosed() && is_array($month->snapshot) && array_key_exists('ticket_mix', $month->snapshot)) {
            return $month->snapshot['ticket_mix'];
        }

        return $this->compute($period);
    }

    /**
     * Live figures (no access check: the month close stores them in the snapshot).
     *
     * @return list<array{user_id: ?int, name: ?string, total: int, self_assigned: int, by_type: array<string, int>, by_billing: array<string, int>, matrix: array<string, array<string, int>>}>
     */
    public function compute(string $period): array
    {
        $type = (new ServiceTicket)->getMorphClass();
        $readyRows = fn (): Builder => DocumentStatusHistory::query()->where('documentable_type', $type)
            ->where('to_status', ServiceTicketStatus::Ready->value)
            ->where(fn (Builder $query) => $query->whereNull('from_status')->orWhere('from_status', '!=', ServiceTicketStatus::Ready->value));

        $ticketIds = $readyRows()->where('created_at', '>=', KpiPeriods::start($period))->where('created_at', '<', KpiPeriods::end($period))
            ->distinct()->pluck('documentable_id');

        if ($ticketIds->isEmpty()) {
            return [];
        }

        // The last → ready row of each ticket, kept only when it is in this month.
        $ready = $readyRows()->whereIn('documentable_id', $ticketIds->all())->orderBy('id')
            ->get(['id', 'documentable_id', 'user_id', 'created_at'])->keyBy('documentable_id')
            ->filter(fn (DocumentStatusHistory $row): bool => $row->created_at->gte(KpiPeriods::start($period)) && $row->created_at->lt(KpiPeriods::end($period)));
        $assigned = DocumentStatusHistory::query()->where('documentable_type', $type)->whereIn('documentable_id', $ready->keys()->all())
            ->where('event', DocumentHistoryEvent::Assigned->value)->orderBy('id')->get(['id', 'documentable_id', 'user_id'])->groupBy('documentable_id');
        $tickets = ServiceTicket::query()->whereKey($ready->keys()->all())->get(['id', 'type', 'billing'])->keyBy('id');
        $names = User::query()->whereKey($ready->pluck('user_id')->filter()->unique()->all())->pluck('name', 'id');
        $rows = [];

        foreach ($ready as $ticketId => $row) {
            $ticket = $tickets->get($ticketId);

            if ($ticket === null) {
                continue;
            }

            $key = $row->user_id ?? 0;
            $ticketType = $ticket->type instanceof ServiceTicketType ? $ticket->type->value : (string) $ticket->type;
            $billing = $ticket->billing instanceof ServiceBilling ? $ticket->billing->value : (string) $ticket->billing;
            $lastAssign = $assigned->get($ticketId)?->filter(fn (DocumentStatusHistory $event): bool => $event->id < $row->id)->last();

            $rows[$key] ??= ['user_id' => $row->user_id, 'name' => $row->user_id !== null ? $names->get($row->user_id) : null, 'total' => 0, 'self_assigned' => 0, 'by_type' => [], 'by_billing' => [], 'matrix' => []];
            $rows[$key]['total']++;
            $rows[$key]['self_assigned'] += $row->user_id !== null && $lastAssign?->user_id === $row->user_id ? 1 : 0;
            $rows[$key]['by_type'][$ticketType] = ($rows[$key]['by_type'][$ticketType] ?? 0) + 1;
            $rows[$key]['by_billing'][$billing] = ($rows[$key]['by_billing'][$billing] ?? 0) + 1;
            $rows[$key]['matrix'][$ticketType][$billing] = ($rows[$key]['matrix'][$ticketType][$billing] ?? 0) + 1;
        }

        return collect($rows)->sortBy(fn (array $row): string => (string) $row['name'])->values()->all();
    }
}
