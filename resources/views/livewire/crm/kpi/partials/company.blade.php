{{--
    Company paid revenue (S15a spec screens 3-admin, 4): fact, company plan, achievement (information only, no score),
    and the three-part split that always sums to the fact: orders with a manager · service · unassigned (K22).
    $company = KpiScoring company row (live or snapshot); $counts = ledger counts for the sub-lines; $teamLink.
--}}
@php($fmt = \App\Services\Kpi\KpiScreens::class)
@php($fact = (float) ($company['fact'] ?? 0))
@php($plan = isset($company['plan']) ? (float) $company['plan'] : null)
@php($achievement = isset($company['achievement']) ? (float) $company['achievement'] : null)
@php($unassigned = (float) ($company['unassigned'] ?? 0))
@php($unassignedService = (float) ($company['unassigned_service'] ?? 0))
@php($unassignedSales = (float) ($company['unassigned_sales'] ?? ($unassigned - $unassignedService)))
@php($sales = (float) ($company['sales'] ?? 0) - $unassignedSales)
@php($service = (float) ($company['service'] ?? 0) - $unassignedService)
<section class="mb-4 overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="kpi-company-heading" data-kpi-company>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 border-b border-line px-4 py-3">
        <h2 id="kpi-company-heading" class="text-[16px] font-bold">{{ __('kpi_ui.names.company_revenue') }}</h2>
        @if ($info ?? false)<x-crm.badge>{{ __('kpi_ui.badges.info_only') }}</x-crm.badge>@else<span class="text-[12.5px] text-ink-soft">{{ __('kpi_ui.company.incl_vat') }}</span>@endif
        @if ($teamLink ?? null)<a href="{{ $teamLink }}" class="ml-auto inline-flex min-h-11 items-center rounded-[9px] border border-line px-3 text-[13px] font-semibold hover:bg-muted-bg sm:min-h-8">{{ __('kpi_ui.company.open_team') }}</a>@endif
    </div>
    <div class="grid gap-4 px-4 py-4 sm:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)] sm:items-center">
        <div>
            <div class="text-[28px] leading-none font-extrabold tabular-nums" data-company-fact>{{ $fmt::whole($fact) }} <small class="text-[13px] font-semibold text-ink-soft">{{ __('crm.documents.currency') }}</small></div>
            @if ($plan !== null)
                <div class="relative mt-4 mb-5 h-2 rounded-full bg-muted-bg" aria-hidden="true">
                    <i class="absolute inset-y-0 left-0 rounded-full bg-primary" style="width: {{ number_format(max(0, min(100, ($achievement ?? 0) / 150 * 100)), 2, '.', '') }}%"></i>
                    <span class="absolute -top-1 h-4 w-0.5 bg-ink" style="left: 66.67%"><span class="absolute top-4.5 -translate-x-1/2 text-[10px] whitespace-nowrap text-ink-soft">{{ __('kpi_ui.bar.plan') }}</span></span>
                    <span class="absolute top-3.5 right-0 text-[10px] whitespace-nowrap text-ink-soft">150&nbsp;%</span>
                </div>
            @endif
        </div>
        <dl class="grid grid-cols-2 gap-2">
            <div><dt class="text-[11px] font-bold tracking-wide text-ink-soft uppercase">{{ __('kpi_ui.company.plan') }}</dt><dd class="mt-0.5 font-semibold tabular-nums">@if ($plan === null)<span class="text-ink-soft">{{ __('kpi_ui.flags.not_set') }}</span>@else{{ $fmt::whole($plan) }}@endif</dd></div>
            <div><dt class="text-[11px] font-bold tracking-wide text-ink-soft uppercase">{{ __('kpi_ui.terms.achievement') }}</dt><dd class="mt-0.5 font-semibold tabular-nums" data-company-achievement>{{ $fmt::percent($achievement) }}</dd></div>
        </dl>
    </div>
    @if (filled($company['plan_changes'] ?? []))
        @php($change = collect($company['plan_changes'])->last())
        <p class="mx-4 mb-3 rounded-[9px] bg-canvas px-3 py-2 text-[12.5px]">{{ __('kpi_ui.plan_changed', ['old' => $change['old'] === null ? '—' : $fmt::whole($change['old']), 'new' => $change['new'] === null ? '—' : $fmt::whole($change['new']), 'date' => $change['at'] ? \Illuminate\Support\Carbon::parse($change['at'])->timezone(config('app.timezone'))->format('d.m.Y') : '']) }}</p>
    @endif
    <dl class="grid border-t border-line sm:grid-cols-3" data-company-split>
        <div class="border-b border-line px-4 py-3 sm:border-r sm:border-b-0">
            <dt class="text-[12.5px] text-ink-soft">{{ __('kpi_ui.company.split_sales') }}</dt>
            <dd class="mt-0.5 font-bold tabular-nums">{{ $fmt::whole($sales) }}</dd>
            @isset($counts)<dd class="text-[12px] text-ink-soft">{{ trans_choice('kpi_ui.company.split_sales_note', $counts['sales_plus'], ['n' => $counts['sales_plus']]) }}@if ($counts['sales_minus'] > 0) · {{ trans_choice('kpi_ui.company.minus_rows', $counts['sales_minus'], ['n' => $counts['sales_minus']]) }}@endif</dd>@endisset
        </div>
        <div class="border-b border-line px-4 py-3 sm:border-r sm:border-b-0">
            <dt class="text-[12.5px] text-ink-soft">{{ __('kpi_ui.company.split_service') }}</dt>
            <dd class="mt-0.5 font-bold tabular-nums">{{ $fmt::whole($service) }}</dd>
            @isset($counts)<dd class="text-[12px] text-ink-soft">{{ trans_choice('kpi_ui.company.split_service_note', $counts['service_plus'], ['n' => $counts['service_plus']]) }}</dd>@endisset
        </div>
        <div class="px-4 py-3">
            <dt class="text-[12.5px] text-ink-soft">{{ __('kpi_ui.company.split_unassigned') }}</dt>
            <dd class="mt-0.5 font-bold tabular-nums">@if ($unassignedLink ?? null)<a href="{{ $unassignedLink }}" class="inline-flex min-h-11 items-center text-primary-dark underline sm:min-h-0" data-unassigned-link>{{ $fmt::whole($unassigned) }}</a>@else{{ $fmt::whole($unassigned) }}@endif</dd>
            <dd class="text-[12px] text-ink-soft">{{ __('kpi_ui.company.split_unassigned_note') }}</dd>
        </div>
    </dl>
</section>
