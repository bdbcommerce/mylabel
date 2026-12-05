{{-- The technicians' total card while there is no scored total yet ("Hozircha yoʻq"): from S15a-2 part 3 with the month
     the total starts (T1 and T2 scored); a month closed before part 3 keeps the first-version sentence. --}}
<section class="flex min-w-0 flex-col gap-3 rounded-[14px] border border-dashed border-line bg-white p-4" aria-labelledby="kpi-tech-total{{ $suffix }}" data-kpi-tech-total>
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 id="kpi-tech-total{{ $suffix }}" class="text-[15px] font-bold">{{ __('kpi_ui.terms.total') }}</h2>
        <x-crm.badge>{{ __('kpi_ui.badges.not_yet') }}</x-crm.badge>
    </div>
    @if (! empty($person['total_from']))
        <p class="text-[13px] text-ink-soft" data-kpi-total-from>{{ __('kpi_ui.tech_total_from', ['month' => \App\Services\Kpi\KpiScreens::monthInSentence($person['total_from'])]) }}</p>
    @else
        <p class="text-[13px] text-ink-soft">{{ __('kpi_ui.tech_total') }}</p>
    @endif
    <p class="text-[12.5px] text-ink-soft">{{ __('kpi_ui.bonus') }}</p>
</section>