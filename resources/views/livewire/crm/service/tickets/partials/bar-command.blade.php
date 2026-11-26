{{--
    The technician's next command next to Save in the sticky bar (screen 5): the same command as the panel's primary
    one, for the states where the lines are edited. Guards and dialogs as in partials.actions; the command saves
    unsaved lines first (a save that needs re-approval asks first, see show.blade.php).
--}}
@php($D = \App\Livewire\Crm\Service\TicketDialogs::class)
@php($S = \App\Enums\ServiceTicketStatus::class)
@php($button = 'inline-flex min-h-11 flex-1 cursor-pointer items-center justify-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:cursor-not-allowed disabled:opacity-60 sm:min-h-10 sm:flex-none sm:text-[13px]')
@if (\Illuminate\Support\Facades\Gate::allows('work', $ticket))
    @if ($ticket->status === $S::Diagnosing)
        @if ($ticket->isPreSale())
            <button type="button" class="{{ $button }}" x-on:click="{{ $D::finishTest($ticket) }}" data-action="finish-test" data-bar-command>{{ __('service_ui.actions.finish_test') }}</button>
        @elseif ($ticket->isPaid())
            <button type="button" class="{{ $button }}" x-on:click="{{ $D::sendEstimate($ticket, auth()->user(), $draft) }}" @disabled($refusals['send_estimate'] !== null)
                    @if ($refusals['send_estimate']) title="{{ $refusals['send_estimate'] }}" aria-describedby="bar-command-reason" @endif data-action="send-estimate" data-bar-command>{{ __('service_ui.actions.send_estimate') }}</button>
        @else
            <button type="button" class="{{ $button }}" wire:click="startRepair" wire:loading.attr="disabled" data-action="start-repair" data-bar-command>{{ __('service_ui.actions.start_repair') }}</button>
        @endif
    @elseif ($ticket->status === $S::InProgress)
        @if ($ticket->isPreSale())
            <button type="button" class="{{ $button }}" x-on:click="{{ $D::finishTest($ticket) }}" data-action="finish-test" data-bar-command>{{ __('service_ui.actions.finish_test') }}</button>
        @else
            <button type="button" class="{{ $button }}" x-on:click="{{ $D::workDone($ticket, $draftTotal) }}" @disabled($refusals['work_done'] !== null)
                    @if ($refusals['work_done']) title="{{ $refusals['work_done'] }}" aria-describedby="bar-command-reason" @endif data-action="work-done" data-bar-command>{{ __('service_ui.actions.work_done') }}</button>
        @endif
    @elseif ($ticket->status === $S::AwaitingParts)
        <button type="button" class="{{ $button }}" wire:click="partsArrived" wire:loading.attr="disabled" data-action="parts-arrived" data-bar-command>{{ __('service_ui.actions.parts_arrived') }}</button>
    @endif
    @php($barReason = match (true) { $ticket->status === $S::Diagnosing && $ticket->isPaid() && ! $ticket->isPreSale() => $refusals['send_estimate'], $ticket->status === $S::InProgress && ! $ticket->isPreSale() => $refusals['work_done'], default => null })
    @if ($barReason)
        <p id="bar-command-reason" class="w-full text-[12.5px] text-ink-soft sm:text-right" data-bar-reason>{{ $barReason }}</p>
    @endif
@endif
