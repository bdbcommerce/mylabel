<span class="inline-flex flex-wrap items-center gap-1">
    <x-crm.badge :tone="$agreement->stateTone()" data-state="{{ $agreement->displayState() }}">{{ $agreement->stateLabel() }}</x-crm.badge>
    @if (($days = $agreement->endsInDays()) !== null && ! $agreement->isScheduled())
        <x-crm.badge tone="warn" data-ends-in="{{ $days }}">{{ trans_choice('agreements.ends_in', $days, ['count' => $days]) }}</x-crm.badge>
    @endif
</span>
