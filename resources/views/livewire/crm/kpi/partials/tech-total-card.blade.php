{{-- The technicians' total card while there is no scored total yet ("Hozircha yoʻq"). --}}
<section class="flex min-w-0 flex-col gap-3 rounded-[14px] border border-dashed border-line bg-white p-4" aria-labelledby="kpi-tech-total{{ $suffix }}" data-kpi-tech-total>
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 id="kpi-tech-total{{ $suffix }}" class="text-[15px] font-bold">{{ __('kpi_ui.terms.total') }}</h2>
        <x-crm.badge>{{ __('kpi_ui.badges.not_yet') }}</x-crm.badge>
    </div>
    <p class="text-[13px] text-ink-soft">{{ __('kpi_ui.tech_total') }}</p>
    <p class="text-[12.5px] text-ink-soft">{{ __('kpi_ui.bonus') }}</p>
</section>