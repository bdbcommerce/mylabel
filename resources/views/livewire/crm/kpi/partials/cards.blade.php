{{--
    The person's KPI cards (S15a spec screens 2, 3, 4-person, 8A–B): $person = KpiPersonCards::build(). Sales manager:
    total card first (formula, no-plan / empty notes, bonus line); technician: the plain T3 card + "not yet" total card;
    fact-only: the fact card(s). Then the "how is it scored" disclosure (scored pages only, K30) and the
    "Keyinroq qoʻshiladi" line (K9).
--}}
@php($fmt = \App\Services\Kpi\KpiScreens::class)
<div class="@container mb-4">
    <div class="grid grid-cols-1 gap-3 @2xl:grid-cols-2 @4xl:grid-cols-3" data-kpi-cards>
        @if ($person['kind'] === 'sales')
            <section class="flex min-w-0 flex-col gap-3 rounded-[14px] border border-primary/30 bg-primary-light/40 p-4" aria-labelledby="kpi-total" data-kpi-total>
                <div>
                    <h2 id="kpi-total" class="text-[15px] font-bold">{{ __('kpi_ui.terms.total') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('kpi_ui.total_def') }}</p>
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
        @endif

        @foreach ($person['cards'] as $card)
            <x-crm.kpi-card :code="$card['code']" :kpi="$card['kpi']" :mode="$card['mode']" wire:key="kpi-card-{{ $card['code'] }}" />
        @endforeach

        @if ($person['kind'] === 'tech')
            <section class="flex min-w-0 flex-col gap-3 rounded-[14px] border border-dashed border-line bg-white p-4" aria-labelledby="kpi-tech-total" data-kpi-tech-total>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="kpi-tech-total" class="text-[15px] font-bold">{{ __('kpi_ui.terms.total') }}</h2>
                    <x-crm.badge>{{ __('kpi_ui.badges.not_yet') }}</x-crm.badge>
                </div>
                <p class="text-[13px] text-ink-soft">{{ __('kpi_ui.tech_total') }}</p>
                <p class="text-[12.5px] text-ink-soft">{{ __('kpi_ui.bonus') }}</p>
            </section>
        @endif
    </div>
</div>

@if ($person['kind'] === 'sales')
    <details class="mb-4 rounded-[14px] border border-line bg-white" data-kpi-how>
        <summary class="flex min-h-11 cursor-pointer items-center px-4 text-sm font-semibold">{{ __('kpi_ui.how.title') }}</summary>
        <p class="border-t border-line px-4 py-3 text-[13px] leading-relaxed text-ink-soft">{{ __('kpi_ui.how.body') }}</p>
    </details>
@endif

@if (in_array($person['kind'], ['sales', 'tech'], true))
    <p class="mb-4 text-[12.5px] text-ink-soft" data-kpi-later><b>{{ __('kpi_ui.later.label') }}</b> {{ __('kpi_ui.later.'.$person['kind']) }}</p>
@endif
