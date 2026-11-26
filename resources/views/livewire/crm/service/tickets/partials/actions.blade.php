{{--
    A ticket's commands (spec §3), shared by the page and the list's quick view ($quick: only the primary next
    command + Open + intake receipt, C9). Actions a role can't perform are not rendered; a technician on a ticket not
    assigned to them sees the reason instead of work commands. Every command is re-checked on the server.
--}}
@php($quick = $quick ?? false)
@php($user = auth()->user())
@php($D = \App\Livewire\Crm\Service\TicketDialogs::class)
@php($S = \App\Enums\ServiceTicketStatus::class)
@php($canWork = \Illuminate\Support\Facades\Gate::allows('work', $ticket))
@php($canDesk = \Illuminate\Support\Facades\Gate::allows('frontDesk', $ticket))
@php($canAssign = \Illuminate\Support\Facades\Gate::allows('assign', $ticket))
@php($canBilling = $ticket->isOpen() && \Illuminate\Support\Facades\Gate::allows('changeBilling', $ticket) && \App\Livewire\Crm\Service\Concerns\ServiceTicketActions::billingChoices($ticket) !== [])
@php($status = $ticket->status)
@php($draft = $draft ?? null)
@php($draftTotal = $draftTotal ?? null)
@php($refusals = $refusals ?? \App\Services\ServiceTickets\TicketView::commandRefusals($ticket))

@if ($next = \App\Services\ServiceTickets\TicketView::nextStep($ticket, $user))
    <div class="rounded-[11px] border border-primary/20 bg-primary-light px-3 py-2.5 text-[13px] text-primary-dark" data-next-step>
        <span class="font-bold">{{ __('service_ui.next.label') }}</span> {{ $next }}
    </div>
@endif

@if ($ticket->isOpen() && ! $canWork && $user->can('service-tickets.manage') && ! \Illuminate\Support\Facades\Gate::allows('admin-only') && $ticket->technician_id !== null && in_array($status, [$S::New, $S::Diagnosing, $S::InProgress, $S::AwaitingParts], true))
    <p class="rounded-[11px] bg-canvas px-3 py-2 text-[12.5px] text-ink-soft" data-not-assigned>{{ __('service.errors.not_assigned_to_you') }}</p>
@endif

{{-- new --}}
@if ($status === $S::New && $canWork && $ticket->technician_id !== null)
    <x-crm.panel-action variant="primary" icon="check" :label="__('service_ui.actions.start.'.$ticket->type->value)" wire:click="startDiagnosis" wire:loading.attr="disabled" data-action="start" />
@endif

{{-- diagnosing --}}
@if ($status === $S::Diagnosing && $canWork)
    @if ($ticket->isPreSale())
        <x-crm.panel-action variant="primary" icon="check" :label="__('service_ui.actions.finish_test')" x-on:click="{{ $D::finishTest($ticket) }}" data-action="finish-test" />
        <x-crm.panel-action icon="wrench" :label="__('service_ui.actions.start_prep')" wire:click="startRepair" wire:loading.attr="disabled" data-action="start-repair" />
    @elseif ($ticket->isPaid())
        <x-crm.panel-action variant="primary" icon="invoices" :label="__('service_ui.actions.send_estimate')" x-on:click="{{ $D::sendEstimate($ticket, $user, $draft) }}" data-action="send-estimate"
                            :disabled="$refusals['send_estimate'] !== null" :hint="$refusals['send_estimate']" />
    @else
        <x-crm.panel-action variant="primary" icon="wrench" :label="__('service_ui.actions.start_repair')" wire:click="startRepair" wire:loading.attr="disabled" data-action="start-repair" />
    @endif
@endif

{{-- awaiting_approval --}}
@if ($status === $S::AwaitingApproval)
    @if ($canDesk)
        <x-crm.panel-action variant="primary" icon="check" :label="__('service_ui.actions.approved')" x-on:click="{{ $D::approve($ticket) }}" data-action="approved" />
        @unless ($quick)
            <x-crm.panel-action icon="close" :label="__('service_ui.actions.refused')" x-on:click="{{ $D::refuse($ticket) }}" data-action="refused" />
        @endunless
    @endif
    @if ($canWork && ! $quick)
        <x-crm.panel-action icon="edit" :label="__('service_ui.actions.reopen_estimate')" x-on:click="{{ $D::reopenEstimate($ticket) }}" data-action="reopen-estimate" />
    @endif
    @if ($ticket->contact?->phone)
        <a href="tel:{{ $ticket->contact->phone }}" class="text-center text-[12.5px] text-primary hover:underline" data-call>{{ $ticket->contact->name }} · {{ \App\Services\Settings\CompanyDetails::formatPhone($ticket->contact->phone) ?? $ticket->contact->phone }}</a>
    @endif
@endif

{{-- awaiting_parts --}}
@if ($status === $S::AwaitingParts && $canWork)
    <x-crm.panel-action variant="primary" icon="check" :label="__('service_ui.actions.parts_arrived')" wire:click="partsArrived" wire:loading.attr="disabled" data-action="parts-arrived" />
    @if ($ticket->isPreSale() && ! $quick)
        <x-crm.panel-action icon="check" :label="__('service_ui.actions.finish_test')" x-on:click="{{ $D::finishTest($ticket) }}" data-action="finish-test" />
    @endif
@endif

{{-- in_progress --}}
@if ($status === $S::InProgress && $canWork)
    @if ($ticket->isPreSale())
        <x-crm.panel-action variant="primary" icon="check" :label="__('service_ui.actions.finish_test')" x-on:click="{{ $D::finishTest($ticket) }}" data-action="finish-test" />
    @else
        <x-crm.panel-action variant="primary" icon="check" :label="__('service_ui.actions.work_done')" x-on:click="{{ $D::workDone($ticket, $draftTotal) }}" data-action="work-done"
                            :disabled="$refusals['work_done'] !== null" :hint="$refusals['work_done']" />
    @endif
    {{-- Spec §3: only when a goods line is short. --}}
    @if (! $quick && $ticket->items->contains(fn ($item) => $item->isShort()))
        <x-crm.panel-action icon="box" :label="__('service_ui.actions.wait_parts')" wire:click="waitForParts" wire:loading.attr="disabled" data-action="wait-parts" />
    @endif
@endif

{{-- ready --}}
@if ($status === $S::Ready)
    @if ($canDesk)
        @if ($ticket->isOnSite())
            <x-crm.panel-action variant="primary" icon="check" :label="__('service_ui.actions.close_visit')" x-on:click="{{ $D::closeVisit($ticket) }}" data-action="close-visit" />
        @else
            @unless ($quick)
                @include('livewire.crm.service.tickets.partials.slip-photos', ['field' => 'slipPhotos', 'picked' => $slipPhotos ?? [], 'existing' => $ticket->attachments->where('kind', \App\Enums\AttachmentKind::HandoverSlip)->count()])
            @endunless
            <x-crm.panel-action variant="primary" icon="check" :label="__('service_ui.actions.hand_over')" x-on:click="{{ $D::handOver($ticket, count($slipPhotos ?? [])) }}" data-action="hand-over" />
        @endif
    @endif
    @if ($canWork && ! $quick)
        <x-crm.panel-action icon="sync" :label="__('service_ui.actions.back_to_work')" x-on:click="{{ $D::backToWork($ticket) }}" data-action="back-to-work" />
    @endif
@endif

{{-- Create invoice (finance, admin; ready / closed paid tickets) --}}
@if (in_array($status, [$S::Ready, $S::Closed], true) && \App\Services\ServiceTickets\TicketView::canInvoice($ticket, $user))
    <x-crm.panel-action :variant="$canDesk ? 'secondary' : 'primary'" icon="invoices" :label="__('invoices.actions.create')" wire:click="createTicketInvoice({{ \Illuminate\Support\Js::from($ticket->id) }})" wire:loading.attr="disabled" data-action="create-invoice"
                        :hint="$quick ? null : __('service_ui.invoice.create_hint')" />
@endif

@unless ($quick)
    @if ($ticket->isOpen() && $canAssign)
        <x-crm.panel-action icon="customers" :label="__('service_ui.actions.assign')" x-on:click="{{ $D::assign($ticket) }}" data-action="assign" />
    @endif
    @if ($ticket->isOnSite() && $status === $S::New && $canAssign)
        <x-crm.panel-action icon="edit" :label="__('service_ui.actions.reschedule')" x-on:click="{{ $D::reschedule($ticket) }}" data-action="reschedule" />
    @endif
    @if ($canBilling)
        <x-crm.panel-action icon="price-types" :label="__('service_ui.actions.billing')" x-on:click="{{ $D::billing($ticket) }}" data-action="billing" />
    @endif
@else
    @if ($ticket->isOpen() && $canAssign && $ticket->technician_id === null)
        <x-crm.panel-action icon="customers" :label="__('service_ui.actions.assign')" x-on:click="{{ $D::assign($ticket) }}" data-action="assign" />
    @endif
@endunless

@if ($ticket->type === \App\Enums\ServiceTicketType::Repair && $ticket->company_id !== null && \Illuminate\Support\Facades\Gate::allows('print', $ticket))
    <div class="mt-1">
        <div class="mb-1.5 text-[11.5px] font-bold tracking-wide text-ink-soft uppercase">{{ __('service_ui.print.receipt') }}</div>
        <div class="grid grid-cols-2 gap-2">
            <x-crm.panel-action icon="printer" :label="__('crm.offer_ui.print')" :href="route('crm.service-tickets.receipt', $ticket)" target="_blank" rel="noopener" data-action="receipt-print" />
            <x-crm.panel-action icon="download" :label="__('crm.offer_ui.pdf')" :href="route('crm.service-tickets.receipt', [$ticket, 'pdf' => 1])" data-action="receipt-pdf" data-guard-skip />
        </div>
    </div>
    @if (in_array($status, [$S::Ready, $S::Closed], true) && ! $quick)
        <div class="mt-1">
            <div class="mb-1.5 text-[11.5px] font-bold tracking-wide text-ink-soft uppercase">{{ __('service_ui.print.handover') }}</div>
            <div class="grid grid-cols-2 gap-2">
                <x-crm.panel-action icon="printer" :label="__('crm.offer_ui.print')" :href="route('crm.service-tickets.handover', $ticket)" target="_blank" rel="noopener" data-action="handover-print" />
                <x-crm.panel-action icon="download" :label="__('crm.offer_ui.pdf')" :href="route('crm.service-tickets.handover', [$ticket, 'pdf' => 1])" data-action="handover-pdf" data-guard-skip />
            </div>
        </div>
    @endif
@endif

@if (! $quick && $canDesk && in_array($status, [$S::New, $S::Diagnosing, $S::AwaitingApproval, $S::AwaitingParts], true))
    <div class="mt-1 border-t border-dashed border-line pt-3">
        <x-crm.panel-action variant="danger" icon="close" :label="__('service_ui.actions.cancel')" x-on:click="{{ $D::cancel($ticket) }}" data-action="cancel" />
    </div>
@endif
