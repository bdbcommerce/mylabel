<?php

namespace App\Livewire\Crm\Service\Concerns;

use App\Enums\ServiceBilling;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\ServiceTickets\ServiceTicketWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The commands of a service ticket's panel (spec §3), shared by the ticket page and the list's quick view. Every one
 * is called from x-crm.confirm-modal: a returned string is shown in the dialog (it stays open), null closes it.
 * ServiceTicketWorkflow authorises through ServiceTicketPolicy and re-checks the status under its lock; a viewer
 * outside the scope fails hard (404), a stale page gets the reason in the dialog.
 */
trait ServiceTicketActions
{
    public ?string $notice = null;

    abstract protected function panelTicket(): ?ServiceTicket;

    protected function afterPanelAction(): void {}

    /**
     * Runs before every command; a string stops it and is shown in the dialog (the page saves unsaved work first).
     */
    protected function beforePanelAction(): ?string
    {
        return null;
    }

    /**
     * The dialog requires a pick (no silent "nothing changed" success); picking the current technician is refused in
     * the dialog.
     */
    public function assignTechnician(ServiceTicketWorkflow $workflow, string $technicianId = ''): ?string
    {
        if (! ctype_digit($technicianId)) {
            return __('service_ui.assign.required');
        }

        if ((int) $technicianId === (int) $this->panelTicket()?->technician_id) {
            return __('service_ui.assign.unchanged');
        }

        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->assign($ticket, auth()->user(), (int) $technicianId), __('service_ui.flash.assigned'));
    }

    /**
     * @param  array<string, string>  $inputs  date (Y-m-d), time (H:i), address (typed)
     */
    public function rescheduleVisit(ServiceTicketWorkflow $workflow, array $inputs = [], string $address = '', string $technicianId = '', string $reason = ''): ?string
    {
        return $this->runTicket(function (ServiceTicket $ticket) use ($workflow, $inputs, $address, $technicianId, $reason): void {
            $scheduled = self::visitMoment($inputs['date'] ?? '', $inputs['time'] ?? '');
            $workflow->reschedule($ticket, auth()->user(), [
                'scheduled_at' => $scheduled,
                'site_address_id' => ctype_digit($address) ? (int) $address : null,
                'site_address_text' => ctype_digit($address) ? null : ($inputs['address'] ?? ''),
                'technician_id' => $technicianId === '' ? null : (int) $technicianId,
            ], $reason);
        }, __('service_ui.flash.rescheduled'));
    }

    public function startDiagnosis(ServiceTicketWorkflow $workflow): ?string
    {
        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->startDiagnosis($ticket, auth()->user()), __('service_ui.flash.started'));
    }

    public function sendEstimate(ServiceTicketWorkflow $workflow): ?string
    {
        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->sendEstimate($ticket, auth()->user()), __('service_ui.flash.estimate_sent'));
    }

    public function reopenEstimate(ServiceTicketWorkflow $workflow): ?string
    {
        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->reopenEstimate($ticket, auth()->user()), __('service_ui.flash.estimate_reopened'));
    }

    public function startRepair(ServiceTicketWorkflow $workflow): ?string
    {
        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->startRepair($ticket, auth()->user()), __('service_ui.flash.repair_started'));
    }

    /**
     * @param  array<string, string>  $inputs  name (another person)
     */
    public function recordApproval(ServiceTicketWorkflow $workflow, string $choice = '', array $inputs = [], string $method = '', string $comment = ''): ?string
    {
        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->clientApproved($ticket, auth()->user(), self::approver($choice, $inputs) + ['method' => $method, 'comment' => $comment]), __('service_ui.flash.approved'));
    }

    /**
     * @param  array<string, string>  $inputs  name (another person)
     * @param  list<string>  $checks  'fee' when the diagnosis fee is charged
     */
    public function recordRefusal(ServiceTicketWorkflow $workflow, string $choice = '', array $inputs = [], string $method = '', string $comment = '', array $checks = []): ?string
    {
        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->clientRefused($ticket, auth()->user(), self::approver($choice, $inputs) + [
            'method' => $method, 'comment' => $comment, 'fee' => in_array('fee', $checks, true),
        ]), __('service_ui.flash.refused'));
    }

    public function partsArrived(ServiceTicketWorkflow $workflow): ?string
    {
        $warnings = [];
        $result = $this->runTicket(function (ServiceTicket $ticket) use ($workflow, &$warnings): void {
            $warnings = $workflow->partsArrived($ticket, auth()->user())['warnings'];
        }, __('service_ui.flash.parts_arrived'));

        if ($result === null && $warnings !== []) {
            $this->notice = __('service_ui.flash.parts_arrived_short');
        }

        return $result;
    }

    public function waitForParts(ServiceTicketWorkflow $workflow): ?string
    {
        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->waitForParts($ticket, auth()->user()), __('service_ui.flash.waiting_parts'));
    }

    public function workDone(ServiceTicketWorkflow $workflow, string $resolution = '', string $diagnosis = ''): ?string
    {
        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->workDone($ticket, auth()->user(), ['resolution' => $resolution] + (trim($diagnosis) !== '' ? ['diagnosis' => $diagnosis] : [])), __('service_ui.flash.work_done'));
    }

    public function backToWork(ServiceTicketWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->backToWork($ticket, auth()->user(), $reason), __('service_ui.flash.back_to_work'));
    }

    /**
     * @param  array<string, string>  $inputs  recipient
     */
    public function handOver(ServiceTicketWorkflow $workflow, array $inputs = []): ?string
    {
        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->handOver($ticket, auth()->user(), [
            'recipient' => $inputs['recipient'] ?? '',
            'photos' => $this->slipPhotosForHandover(),
        ]), __('service_ui.flash.handed_over'));
    }

    /**
     * @param  array<string, string>  $inputs  confirmed_by
     */
    public function closeVisit(ServiceTicketWorkflow $workflow, array $inputs = []): ?string
    {
        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->closeVisit($ticket, auth()->user(), $inputs['confirmed_by'] ?? null), __('service_ui.flash.visit_closed'));
    }

    public function finishTest(ServiceTicketWorkflow $workflow, string $choice = '', string $diagnosis = ''): ?string
    {
        if (! in_array($choice, ['passed', 'failed'], true)) {
            return __('service.errors.resolution_required');
        }

        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->finishTest($ticket, auth()->user(), ['passed' => $choice === 'passed', 'diagnosis' => $diagnosis]), __('service_ui.flash.test_finished'));
    }

    public function cancelTicket(ServiceTicketWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->cancel($ticket, auth()->user(), $reason), __('service_ui.flash.cancelled'));
    }

    public function changeBilling(ServiceTicketWorkflow $workflow, string $choice = '', string $reason = ''): ?string
    {
        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->changeBilling($ticket, auth()->user(), $choice, $reason), __('service_ui.flash.billing_changed'));
    }

    public function reviewOverride(ServiceTicketWorkflow $workflow, string $comment = ''): ?string
    {
        return $this->runTicket(fn (ServiceTicket $ticket) => $workflow->reviewOverride($ticket, auth()->user(), $comment), __('service_ui.flash.override_reviewed'));
    }

    /**
     * Staff who can be assigned (technical service, admin), each with their open tickets or, for a visit, their
     * visits that day.
     *
     * @return Collection<int, array{value: string, label: string}>
     */
    public static function technicianOptions(?ServiceTicket $ticket = null): Collection
    {
        $technicians = ServiceTicketWorkflow::technicians();
        $day = $ticket?->isOnSite() ? $ticket->scheduled_at : null;
        $open = ServiceTicket::query()->open()->whereIn('technician_id', $technicians->pluck('id'))
            ->when($day !== null, fn ($query) => $query->whereBetween('scheduled_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()]))
            ->groupBy('technician_id')->selectRaw('technician_id, count(*) as aggregate')->pluck('aggregate', 'technician_id');

        return $technicians->map(fn (User $user): array => [
            'value' => (string) $user->id,
            'label' => $day === null
                ? __('service_ui.assign.option', ['name' => $user->name, 'count' => (int) ($open[$user->id] ?? 0)])
                : __('service_ui.assign.option_visit', ['name' => $user->name, 'count' => (int) ($open[$user->id] ?? 0), 'date' => $day->format('d.m')]),
        ])->values();
    }

    /**
     * Photos chosen for the handover (the page's upload field); none in the quick view.
     *
     * @return list<mixed>
     */
    protected function slipPhotosForHandover(): array
    {
        return [];
    }

    /**
     * @param  callable(ServiceTicket): mixed  $action
     */
    private function runTicket(callable $action, string $notice): ?string
    {
        $ticket = $this->panelTicket();

        if ($ticket === null) {
            return __('service.errors.gone');
        }

        if (($blocked = $this->beforePanelAction()) !== null) {
            return $blocked;
        }

        $ticket = $this->panelTicket() ?? $ticket;

        try {
            $action($ticket);
        } catch (TransitionNotAllowed $exception) {
            $this->addError('transition', $exception->getMessage());

            return $exception->getMessage();
        } catch (AuthorizationException $exception) {
            if (! $ticket->fresh()?->isVisibleTo(auth()->user())) {
                throw $exception;
            }

            return $exception->getMessage();
        }

        $this->resetErrorBag('transition');
        $this->notice = $notice;
        $this->afterPanelAction();

        return null;
    }

    /**
     * @param  array<string, string>  $inputs
     * @return array{contact_id?: int, name?: string}
     */
    private static function approver(string $choice, array $inputs): array
    {
        return ctype_digit($choice) ? ['contact_id' => (int) $choice] : ['name' => $inputs['name'] ?? ''];
    }

    private static function visitMoment(string $date, string $time): ?string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! preg_match('/^\d{2}:\d{2}$/', $time)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d H:i', "{$date} {$time}", (string) config('app.timezone'))->toDateTimeString();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The billing types the "Toʻlov turi…" dialog offers (not the current one; never contract, R10).
     *
     * @return list<ServiceBilling>
     */
    public static function billingChoices(ServiceTicket $ticket): array
    {
        return array_values(array_filter(ServiceBilling::selectable(), fn (ServiceBilling $billing): bool => $billing !== $ticket->billing
            && ($billing !== ServiceBilling::Paid || $ticket->company_id !== null)));
    }
}
