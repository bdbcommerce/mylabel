{{-- Month picker + state badge + sentence (S15a spec §4.1, K6, K7). $state from KpiScreens::monthState(). Optional $actions slot html. --}}
<div class="mb-4 flex flex-wrap items-center gap-x-3 gap-y-2" data-month-bar>
    <x-crm.month-picker :options="$options" :value="$month" class="w-full sm:w-auto"
                        :announce="\App\Services\Kpi\KpiScreens::monthLabel($month).', '.$state['label']" />
    <x-crm.badge :tone="$state['tone']" data-month-state="{{ $state['state'] }}">{{ $state['label'] }}</x-crm.badge>
    @if ($state['self_closed'] ?? false)<x-crm.badge tone="warn">{{ __('kpi_ui.close.self_closed_flag') }}</x-crm.badge>@endif
    <span class="min-w-0 text-[13px] text-ink-soft">{{ $state['sentence'] }}</span>
    @isset($actions)
        <div class="flex w-full flex-wrap gap-2 sm:ml-auto sm:w-auto">{!! $actions !!}</div>
    @endisset
</div>
