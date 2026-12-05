{{--
    One KPI card (S15a spec §0.2, §3, §5, K8, K10, K16): name + definition → fact (largest) → decorative bar (0–150 %,
    ticks at 70 % and the plan) → a dl with plan / achievement / score. Every state the bar shows is also text.
    mode: scored (sales manager: plan, achievement, score with weight, 70 % / cap flags, how much is missing),
    plain (technician: plan + achievement, no score, no 70 % tick), fact (operator / admin who manages an order: fact
    only, no plan). $kpi is one entry of KpiScoring people[].kpis (values may come back from JSON as int).
--}}
@props(['code', 'kpi', 'mode' => 'scored', 'id' => null])

@php($id ??= 'kpi-card-'.$code.'-'.substr(md5(json_encode($kpi)), 0, 6))
@php($kpiCode = \App\Enums\KpiCode::tryFrom((string) $code))
@php($isCount = (bool) $kpiCode?->isCount())
@php($fact = (float) ($kpi['fact'] ?? 0))
@php($plan = isset($kpi['plan']) ? (float) $kpi['plan'] : null)
@php($achievement = isset($kpi['achievement']) ? (float) $kpi['achievement'] : null)
@php($score = isset($kpi['score']) ? (float) $kpi['score'] : null)
@php($threshold = (float) config('crm.kpi.threshold_pct', 70))
@php($cap = (float) config('crm.kpi.cap_pct', 150))
@php($low = $mode === 'scored' && $achievement !== null && $achievement < $threshold)
@php($capped = $mode === 'scored' && $achievement !== null && $achievement > $cap)
@php($noPlan = $mode !== 'fact' && $plan === null)
@php($changes = $kpi['plan_changes'] ?? [])
@php($lastChange = $changes === [] ? null : end($changes))
@php($fmt = \App\Services\Kpi\KpiScreens::class)
<section {{ $attributes->class('flex min-w-0 flex-col gap-3 rounded-[14px] border border-line bg-white p-4') }} aria-labelledby="{{ $id }}" data-kpi-card="{{ $code }}">
    <div class="flex flex-wrap items-start justify-between gap-2">
        <div class="min-w-0">
            <h2 id="{{ $id }}" class="text-[15px] leading-snug font-bold">{{ __("kpi_ui.names.{$code}") }}</h2>
            <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __("kpi_ui.defs.{$code}") }}</p>
        </div>
        @if ($low)<x-crm.badge tone="bad" data-flag="low">{{ __('kpi_ui.flags.low') }}</x-crm.badge>@endif
        @if ($capped)<x-crm.badge tone="ok" data-flag="cap">{{ __('kpi_ui.flags.cap') }}</x-crm.badge>@endif
        @if ($noPlan)<x-crm.badge tone="warn" data-flag="no-plan">{{ __('kpi_ui.flags.no_plan') }}</x-crm.badge>@endif
    </div>

    <div class="text-[26px] leading-none font-extrabold tabular-nums" data-kpi-fact>
        {{ $fmt::whole($fact) }} <small class="text-[13px] font-semibold text-ink-soft">{{ $kpiCode?->unitLabel($fact) ?? __('crm.documents.currency') }}</small>
    </div>

    @if ($mode !== 'fact' && $plan !== null)
        @php($fill = max(0, min(100, ($achievement ?? 0) / $cap * 100)))
        <div class="relative mt-2 mb-6 h-2 rounded-full bg-muted-bg" aria-hidden="true">
            <i @class(['absolute inset-y-0 left-0 rounded-full', 'bg-red-400' => $low, 'bg-primary' => ! $low]) style="width: {{ number_format($fill, 2, '.', '') }}%"></i>
            @if ($mode === 'scored')<span class="absolute -top-1 h-4 w-px bg-ink-soft" style="left: {{ number_format($threshold / $cap * 100, 2, '.', '') }}%"><span class="absolute top-4.5 -translate-x-1/2 text-[10px] whitespace-nowrap text-ink-soft">{{ $fmt::whole($threshold) }}&nbsp;%</span></span>@endif
            <span class="absolute -top-1 h-4 w-0.5 bg-ink" style="left: {{ number_format(100 / $cap * 100, 2, '.', '') }}%"><span class="absolute top-4.5 -translate-x-1/2 text-[10px] whitespace-nowrap text-ink-soft">{{ __('kpi_ui.bar.plan') }}</span></span>
            <span class="absolute top-3.5 right-0 text-[10px] whitespace-nowrap text-ink-soft">{{ $fmt::whole($cap) }}&nbsp;%</span>
        </div>
    @endif

    @if ($mode === 'fact')
        <p class="text-[13px] text-ink-soft" data-fact-only>{{ __('kpi_ui.fact_only.card') }}</p>
    @else
        <dl @class(['grid gap-2 border-t border-line pt-3', 'grid-cols-3' => $mode === 'scored', 'grid-cols-2' => $mode !== 'scored'])>
            <div class="min-w-0">
                <dt class="text-[11px] font-bold tracking-wide text-ink-soft uppercase">{{ __('kpi_ui.terms.plan') }}</dt>
                <dd class="mt-0.5 font-semibold break-words tabular-nums">@if ($plan === null)<span class="text-ink-soft">{{ __('kpi_ui.flags.not_set') }}</span>@else{{ $fmt::whole($plan) }}@endif</dd>
            </div>
            <div class="min-w-0">
                <dt class="text-[11px] font-bold tracking-wide text-ink-soft uppercase">{{ __('kpi_ui.terms.achievement') }}</dt>
                <dd class="mt-0.5 font-semibold tabular-nums" data-kpi-achievement>{{ $fmt::percent($achievement) }}</dd>
            </div>
            @if ($mode === 'scored')
                <div class="min-w-0">
                    <dt class="text-[11px] font-bold tracking-wide text-ink-soft uppercase">{{ __('kpi_ui.terms.score') }}@if (isset($kpi['weight'])) <span class="normal-case">· {{ __('kpi_ui.terms.weight_short', ['n' => $fmt::percent($kpi['weight'])]) }}</span>@endif</dt>
                    <dd class="mt-0.5 font-semibold tabular-nums" data-kpi-score>
                        @if ($score === null)
                            —
                        @else
                            {{ $low ? '0' : $fmt::decimal($score) }}
                            @if ($low)<small class="block text-[11.5px] font-normal text-bad-fg">{{ __('kpi_ui.flags.low_short') }}</small>@endif
                            @if ($capped)<small class="block text-[11.5px] font-normal text-ok-fg">{{ __('kpi_ui.flags.cap_short', ['value' => $fmt::percent($achievement)]) }}</small>@endif
                        @endif
                    </dd>
                </div>
            @endif
        </dl>
    @endif

    @if ($low && $plan !== null)
        @php($needed = $plan * $threshold / 100)
        <p class="text-[12.5px] text-ink-soft" data-kpi-missing>
            {{ $kpiCode === \App\Enums\KpiCode::NewPayingClients
                ? __('kpi_ui.missing_count', ['need' => $fmt::whole(ceil($needed)), 'more' => $fmt::whole(max(0, ceil($needed) - $fact))])
                : ($isCount
                    ? __('kpi_ui.missing_items', ['need' => $fmt::whole(ceil($needed)), 'more' => $fmt::whole(max(0, ceil($needed) - $fact))])
                    : __('kpi_ui.missing', ['need' => $fmt::whole(ceil($needed)), 'more' => $fmt::whole(max(0, ceil($needed) - $fact))])) }}
        </p>
    @endif

    @if ($lastChange !== null)
        <p class="rounded-[9px] bg-canvas px-3 py-2 text-[12.5px]" data-plan-change>
            {{ __('kpi_ui.plan_changed', [
                'old' => $lastChange['old'] === null ? '—' : $fmt::whole($lastChange['old']),
                'new' => $lastChange['new'] === null ? '—' : $fmt::whole($lastChange['new']),
                'date' => $lastChange['at'] ? \Illuminate\Support\Carbon::parse($lastChange['at'])->timezone(config('app.timezone'))->format('d.m.Y') : '',
            ]) }}
            @if (filled($lastChange['reason'] ?? null))<span class="block text-ink-soft">{{ __('kpi_ui.plan_changed_reason', ['reason' => $lastChange['reason']]) }}</span>@endif
        </p>
    @endif
</section>
