{{--
    KPI section links (S15a spec §0.2, K3): separate routes, so a nav of links with aria-current; below sm the labelled
    select ("Boʻlim") that navigates on change, as on the company card. Users with one section see no nav. The month
    close link carries the "months to close" count.
--}}
@php($sections = \App\Services\Kpi\KpiScreens::sections(auth()->user()))
@if (count($sections) > 1)
    @php($pending = isset($sections['close']) ? app(\App\Services\Kpi\KpiMonthClose::class)->pending(auth()->user()) : ['count' => 0, 'late' => false])
    <nav class="mb-4 hidden flex-wrap gap-0.5 rounded-[12px] border border-line bg-white p-1 sm:inline-flex" aria-label="{{ __('kpi_ui.sections.label') }}" data-kpi-sections>
        @foreach ($sections as $key => $route)
            <a href="{{ route($route) }}" @if ($current === $key) aria-current="page" @endif wire:key="kpi-section-{{ $key }}" data-kpi-section="{{ $key }}"
               @class(['inline-flex min-h-9 items-center gap-1.5 rounded-[9px] px-3.5 text-[13px] font-semibold', 'bg-primary-light text-primary-dark' => $current === $key, 'text-ink-soft hover:bg-muted-bg' => $current !== $key])>
                <span>{{ __("kpi_ui.sections.{$key}") }}</span>
                @if ($key === 'close' && $pending['count'] > 0)
                    <span @class(['rounded-full px-1.5 text-[11px] font-bold', 'bg-primary text-white' => ! $pending['late'], 'bg-amber-400 text-ink' => $pending['late']]) aria-hidden="true">{{ $pending['count'] }}</span>
                    <span class="sr-only">, {{ trans_choice('crm.nav.badge.kpi', $pending['count'], ['count' => $pending['count']]) }}</span>
                @endif
            </a>
        @endforeach
    </nav>
    <div class="mb-4 sm:hidden">
        <label for="kpi-section-select" class="mb-1 block text-[13px] font-semibold text-ink-soft">{{ __('kpi_ui.sections.select') }}</label>
        <select id="kpi-section-select" x-data x-on:change="window.location.href = $event.target.value" data-kpi-section-select
                class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary">
            @foreach ($sections as $key => $route)
                <option value="{{ route($route) }}" @selected($current === $key)>{{ __("kpi_ui.sections.{$key}") }}@if ($key === 'close' && $pending['count'] > 0) ({{ $pending['count'] }})@endif</option>
            @endforeach
        </select>
    </div>
@endif
