<?php

namespace App\Services\ServiceTickets;

use App\Enums\EquipmentStatus;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Models\Equipment;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Policies\ServiceTicketPolicy;
use App\Services\Documents\InvoiceBilling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * The service list chips (spec screen 2) and the sidebar badges per role (C2):
 *  - admin: unreviewed overrides + unassigned open tickets (amber);
 *  - technical service: assigned to me in new / diagnosing / in_progress, awaiting_parts whose parts are now all
 *    available, and unassigned open tickets (indigo);
 *  - front desk (service-tickets.manage without assign: operators): awaiting_approval + ready;
 *  - sales managers, finance: none.
 * Equipment (amber, equipment.manage): failed pre-sale units waiting for a decision + serial conflicts.
 */
class ServiceQueues
{
    public const CHIPS = ['mine', 'open', 'unassigned', 'approval', 'parts', 'parts_old', 'ready', 'visits', 'pre_sale', 'to_invoice', 'overrides', 'closed', 'cancelled', 'all'];

    /**
     * The chips this user gets (role-only chips left out).
     *
     * @return list<string>
     */
    public static function chipsFor(User $user): array
    {
        return array_values(array_filter(self::CHIPS, fn (string $chip): bool => match ($chip) {
            'mine' => ServiceTicketPolicy::isTechnical($user),
            'unassigned' => $user->can('service-tickets.manage'),
            'to_invoice' => $user->can('client-invoices.manage'),
            'overrides' => Gate::forUser($user)->allows('admin-only'),
            default => true,
        }));
    }

    /**
     * The default chip (C8): technical service "Mening", everyone else "Ochiq".
     */
    public static function defaultChip(User $user): string
    {
        return ServiceTicketPolicy::isTechnical($user) && ! Gate::forUser($user)->allows('admin-only') ? 'mine' : 'open';
    }

    /**
     * @param  Builder<ServiceTicket>  $query
     * @return Builder<ServiceTicket>
     */
    public static function chip(Builder $query, string $chip, User $user): Builder
    {
        $flagDays = (int) config('crm.service.parts_waiting_flag_days', 14);

        return match ($chip) {
            'mine' => $query->open()->where('technician_id', $user->id),
            'open' => $query->open(),
            'unassigned' => $query->open()->whereNull('technician_id'),
            'approval' => $query->where('status', ServiceTicketStatus::AwaitingApproval),
            'parts' => $query->where('status', ServiceTicketStatus::AwaitingParts),
            'parts_old' => $query->where('status', ServiceTicketStatus::AwaitingParts)
                ->whereHas('items', fn (Builder $items) => $items->whereNotNull('short_since')->where('short_since', '<=', now()->subDays($flagDays))),
            'ready' => $query->where('status', ServiceTicketStatus::Ready),
            'visits' => $query->open()->where('type', ServiceTicketType::OnSite),
            'pre_sale' => $query->open()->where('type', ServiceTicketType::PreSale),
            'to_invoice' => $query->tap(fn (Builder $tickets) => InvoiceBilling::whereBillableTicket($tickets)),
            'overrides' => $query->unreviewedOverride(),
            'closed' => $query->where('status', ServiceTicketStatus::Closed),
            'cancelled' => $query->where('status', ServiceTicketStatus::Cancelled),
            default => $query,
        };
    }

    /**
     * Queue chips list oldest first, visits by slot, the rest newest change first.
     *
     * @param  Builder<ServiceTicket>  $query
     * @return Builder<ServiceTicket>
     */
    public static function order(Builder $query, string $chip): Builder
    {
        return match ($chip) {
            'visits' => $query->orderBy('scheduled_at'),
            'approval', 'parts', 'parts_old', 'ready', 'unassigned', 'to_invoice', 'overrides', 'mine' => $query->orderBy('updated_at'),
            default => $query->latest('updated_at'),
        };
    }

    /**
     * @return array{tickets: int, tickets_warn: bool, equipment: int}
     */
    public static function badgeFor(User $user): array
    {
        $tickets = 0;
        $warn = false;

        if ($user->can('service-tickets.view')) {
            if (Gate::forUser($user)->allows('admin-only')) {
                $tickets = ServiceTicket::query()->where(fn (Builder $query) => $query
                    ->whereIn('id', ServiceTicket::query()->unreviewedOverride()->select('id'))
                    ->orWhereIn('id', ServiceTicket::query()->open()->whereNull('technician_id')->select('id')))->count();
                $warn = $tickets > 0;
            } elseif (ServiceTicketPolicy::isTechnical($user)) {
                $tickets = ServiceTicket::query()->where(fn (Builder $query) => $query
                    ->where(fn (Builder $mine) => $mine->where('technician_id', $user->id)->whereIn('status', [ServiceTicketStatus::New, ServiceTicketStatus::Diagnosing, ServiceTicketStatus::InProgress]))
                    ->orWhere(fn (Builder $arrived) => $arrived->where('technician_id', $user->id)->where('status', ServiceTicketStatus::AwaitingParts)
                        ->whereDoesntHave('items', fn (Builder $items) => $items->whereNotNull('short_since')))
                    ->orWhere(fn (Builder $unassigned) => $unassigned->open()->whereNull('technician_id')))->count();
            } elseif ($user->can('service-tickets.manage')) {
                $tickets = ServiceTicket::query()->whereIn('status', [ServiceTicketStatus::AwaitingApproval, ServiceTicketStatus::Ready])->count();
            }
        }

        $equipment = $user->can('equipment.manage')
            ? Equipment::query()->where(fn (Builder $query) => $query
                ->where(fn (Builder $failed) => $failed->whereNotNull('test_failed_at')->whereNull('test_decision')->where('status', EquipmentStatus::Reserved))
                ->orWhereNotNull('serial_conflict_kind'))->count()
            : 0;

        return ['tickets' => $tickets, 'tickets_warn' => $warn, 'equipment' => $equipment];
    }
}
