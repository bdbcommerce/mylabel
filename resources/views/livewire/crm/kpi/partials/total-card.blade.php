{{-- The total-score card (sales managers): formula, no-plan / empty notes, how many measures it is made of, bonus line. --}}
@php
    $fmt = \App\Services\Kpi\KpiScreens::class;
@endphp
<section class="flex min-w-0 flex-col gap-3 rounded-[14px] border border-primary/30 bg-primary-light/40 p-4" aria-labelledby="kpi-total{{ $suffix }}" data-kpi-total>
    <div>
        <h2 id="kpi-total{{ $suffix }}" class="text-[15px] font-bold">{{ __('kpi_ui.terms.total') }}</h2>
        <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ ($person['measures'] ?? []) !== [] ? trans_choice('kpi_ui.total_over', (int) ($person['scored_count'] ?? 0), ['n' => (int) ($person['scored_count'] ?? 0)]) : __('kpi_ui.total_def') }}</p>
    </div>
    @if ($person['total_state'] === 'ok')
        <div class="text-[32px] leading-none font-extrabold tabular-nums" data-kpi-total-value>{{ $fmt::percent($person['total']) }}</div>
        <p class="text-[12.5px] text-ink-soft tabular-nums" data-kpi-formula>{{ $person['formula'] }}</p>
    @else
        <div class="text-[32px] leading-none font-extrabold text-ink-soft" data-kpi-total-value>—</div>
        @if ($person['total_state'] === 'no_plan')
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2 text-[13px] text-warn-fg" role="status" data-kpi-no-plan>
                @foreach ($person['no_plan'] as $code)
                    <p>{{ __('kpi_ui.no_plan', ['kpi' => __("kpi_ui.names.{$code}"), 'month' => mb_strtolower($fmt::monthName($month))]) }}</p>
                @endforeach
            </div>
        @else
            <div class="rounded-[11px] bg-muted-bg px-3 py-2 text-[13px] text-ink-soft" data-kpi-empty-total>{{ __('kpi_ui.empty_total') }}</div>
        @endif
    @endif
    <p class="text-[12.5px] text-ink-soft">{{ __('kpi_ui.bonus') }}</p>
</section>
