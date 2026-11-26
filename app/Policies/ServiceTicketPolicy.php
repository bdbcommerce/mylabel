<?php

namespace App\Policies;

use App\Enums\LeadKind;
use App\Models\Lead;
use App\Models\ServiceTicket;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Service tickets (S14 Q4, spec §1):
 *  - view: service-tickets.view through ServiceTicket::visibleTo() (sales managers: own clients' tickets); out of
 *    scope = 404;
 *  - open / front desk (M = service-tickets.manage: operator, technical service, admin): open a ticket, record the
 *    client's approval or refusal, hand over, close a visit, cancel;
 *  - assign (A = service-tickets.assign: technical service, admin): assign / reassign the technician, reschedule a
 *    visit, override the billing at intake (C7);
 *  - work (T): only the assigned technician (who must hold service-tickets.manage), or an admin;
 *  - a sales manager may open a ticket only from a repair lead they can see (user 2026-11-26, A).
 * Status checks are re-done by ServiceTicketWorkflow under its locks.
 */
class ServiceTicketPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('service-tickets.view');
    }

    public function view(User $user, ServiceTicket $ticket): Response
    {
        return $ticket->isVisibleTo($user) ? Response::allow() : Response::denyAsNotFound();
    }

    public function create(User $user): bool
    {
        return $user->can('service-tickets.manage');
    }

    /**
     * "Open service ticket" on a repair lead (E11, user decision A): the lead must be visible to the user, open and of
     * the repair kind; the user either opens tickets anyway or works leads (sales managers).
     */
    public function createFromLead(User $user, Lead $lead): Response
    {
        if (! $lead->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        if ($lead->kind !== LeadKind::Repair || ! $lead->isOpen()) {
            return Response::deny(__('service.errors.lead_not_repair'));
        }

        return $user->can('service-tickets.manage') || ($user->can('service-tickets.view') && $user->can('leads.manage'))
            ? Response::allow()
            : Response::deny();
    }

    public function frontDesk(User $user, ServiceTicket $ticket): Response
    {
        if (! $ticket->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        return $user->can('service-tickets.manage') ? Response::allow() : Response::deny();
    }

    public function assign(User $user, ServiceTicket $ticket): Response
    {
        if (! $ticket->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        return self::isTechnical($user) ? Response::allow() : Response::deny();
    }

    /**
     * The technician's commands (diagnosis, lines, estimate, work done, test): the assigned technician or an admin.
     */
    public function work(User $user, ServiceTicket $ticket): Response
    {
        if (! $ticket->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        if (Gate::forUser($user)->allows('admin-only')) {
            return Response::allow();
        }

        if (! $user->can('service-tickets.manage')) {
            return Response::deny();
        }

        return (int) $ticket->technician_id === $user->id
            ? Response::allow()
            : Response::deny(__('service.errors.not_assigned_to_you'));
    }

    /**
     * Billing type change (screen 8): the technician or an admin; never on a pre-sale test (internal is fixed).
     */
    public function changeBilling(User $user, ServiceTicket $ticket): Response
    {
        if ($ticket->isPreSale()) {
            return $ticket->isVisibleTo($user) ? Response::deny(__('service.errors.pre_sale_billing_fixed')) : Response::denyAsNotFound();
        }

        return $this->work($user, $ticket);
    }

    /**
     * "Koʻrib chiqildi" on an override (C11): admin only.
     */
    public function reviewOverride(User $user, ServiceTicket $ticket): Response
    {
        if (! $ticket->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        return Gate::forUser($user)->allows('admin-only') ? Response::allow() : Response::deny();
    }

    /**
     * The intake receipt and handover slip: whoever may see the ticket.
     */
    public function print(User $user, ServiceTicket $ticket): Response
    {
        return $this->view($user, $ticket);
    }

    /**
     * C7: technical service and admin may override the billing at intake and assign technicians.
     */
    public static function isTechnical(User $user): bool
    {
        return $user->can('service-tickets.assign');
    }
}
