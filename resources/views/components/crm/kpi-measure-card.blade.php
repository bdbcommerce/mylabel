{{--
    A computed KPI measure (S15a-2 spec §13.1, K31–K35, K38, K44): one card for the target types at_least ("Maqsad ≥ N",
    the plan layout and bar) and not_more_than ("Chegara ≤ N", gap, bar 0 → 2 × limit). Information only = dashed card,
    badge with the last information month, "Hisoblanmaydi" + the would-be score (K33) and the first scored month with
    its weight; no items = "Yozuv yoʻq", fact "—" (never red, never 0). $measure is one KpiScoring person row measure
    (live or a snapshot: numbers may come back as integers). x-crm.kpi-card renders this for mode "measure".
--}}
@props(['measure', 'weight' => null, 'shortBadge' => false, 'id' => null, 'listable' => true])

@php
    $fmt = \App\Services\Kpi\KpiScreens::class;
    $code = (string) $measure['code'];
    $id ??= 'kpi-measure-'.$code;
    $type = (string) ($measure['type'] ?? 'info');
    $target = isset($measure['target']) ? (float) $measure['target'] : null;
    $fact = isset($measure['fact']) ? (float) $measure['fact'] : null;
    $score = isset($measure['score']) ? (float) $measure['score'] : null;
    $count = (int) ($measure['count'] ?? 0);
    $hits = (int) ($measure['hits'] ?? 0);
    $info = (bool) ($measure['info_only'] ?? false);
    $empty = $fact === null;
    $atMost = $type === 'not_more_than';
    $threshold = (float) config('crm.kpi.threshold_pct', 70);
    $cap = (float) config('crm.kpi.cap_pct', 150);
    $achievement = ! $atMost && $fact !== null && $target ? $fact * 100 / $target : null;
    $over = $atMost && $fact !== null && $target !== null && $fact > $target;
    // Where the score reaches 0: twice the limit, or the measure's own zero point (P4).
    $zero = $fmt::zeroPoint($measure);
    $twice = $over && $zero !== null && $fact >= $zero;
    $zeroText = isset($measure['zero_at']) ? __('kpi_ui.flags.at_zero') : __('kpi_ui.flags.twice');
    $low = ! $atMost && ! $info && $achievement !== null && $achievement < $threshold;
    // Review minor 1: an "at least" measure above the cap gets the green cap flag, as plan cards do.
    $capped = ! $atMost && ! $info && $achievement !== null && $achievement > $cap;
    $gap = isset($measure['gap']) ? (float) $measure['gap'] : null;
    $unit = (string) ($measure['unit'] ?? 'pct');
    $targetText = $target === null ? '—' : ($atMost ? '≤ ' : '≥ ').$fmt::measureValue($target, $unit);
    $targetSr = $target === null ? '' : __($atMost ? 'kpi_ui.measure.at_most_sr' : 'kpi_ui.measure.at_least_sr', ['n' => $fmt::decimal($target), 'unit' => $fmt::srUnit($unit)]);
    $infoUntil = $measure['info_until'] ?? null;
    $scoredFrom = $measure['scored_from'] ?? null;
@endphp
<section {{ $attributes->class(['flex min-w-0 flex-col gap-3 rounded-[14px] border p-4', 'border-dashed border-line bg-white' => $info, 'border-line bg-white' => ! $info]) }}
         aria-labelledby="{{ $id }}" data-kpi-measure="{{ $code }}" data-measure-mode="{{ $info ? 'info' : ($empty ? 'empty' : 'scored') }}">
    <div class="flex flex-wrap items-start justify-between gap-2">
        <div class="min-w-0">
            <h2 id="{{ $id }}" class="text-[15px] leading-snug font-bold">{{ __("kpi_ui.names.{$code}") }}</h2>
            <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __("kpi_ui.defs.{$code}") }}</p>
            @if (! empty($measure['base_month']))<p class="mt-0.5 text-[12.5px] text-ink-soft" data-measure-base>{{ __('kpi_ui.measure.base_month', ['month' => $fmt::monthInSentence($measure['base_month'])]) }}</p>@endif
        </div>
        <div class="flex flex-wrap gap-1.5">
            @if ($info)
                <x-crm.badge data-flag="info">{{ $shortBadge || $infoUntil === null ? __('kpi_ui.flags.info_short') : __('kpi_ui.measure.info_badge').' · '.__('kpi_ui.measure.info_until', ['month' => $fmt::monthInSentence($infoUntil)]) }}</x-crm.badge>
            @endif
            @if ($empty)<x-crm.badge data-flag="no-items">{{ __('kpi_ui.flags.no_items') }}</x-crm.badge>@endif
            @if ($twice)<x-crm.badge tone="bad" data-flag="twice">{{ $zeroText }}</x-crm.badge>
            @elseif ($over)<x-crm.badge tone="warn" data-flag="over">{{ __('kpi_ui.flags.over') }}</x-crm.badge>@endif
            @if ($low)<x-crm.badge tone="bad" data-flag="low">{{ __('kpi_ui.flags.low') }}</x-crm.badge>@endif
            @if ($capped)<x-crm.badge tone="ok" data-flag="cap">{{ __('kpi_ui.flags.cap') }}</x-crm.badge>@endif
        </div>
    </div>

    <div>
        <div class="text-[26px] leading-none font-extrabold tabular-nums" data-measure-fact>{{ $empty ? '—' : $fmt::measureValue($fact, $unit) }}</div>
        @unless ($empty)<p class="mt-1 text-[12.5px] text-ink-soft tabular-nums" data-measure-of>{{ \App\Services\Kpi\KpiPersonCards::basisLine($measure) }}</p>@endunless
        {{-- K44: a two-part measure (T4) shows both parts; the worse one is the figure above. --}}
        @if (! $empty && ! empty($measure['parts']))
            <p class="mt-0.5 text-[12.5px] text-ink-soft tabular-nums" data-measure-parts>{{ collect($measure['parts'])->map(fn ($value, $part) => __("kpi_ui.parts.{$part}").' '.($value === null ? '—' : $fmt::measureValue($value, 'pct')))->implode(' · ') }}</p>
        @endif
    </div>

    @if (! $info && ! $empty && ($target || ($atMost && $zero)))
        @if ($atMost)
            {{-- Bar 0 → the zero point; the limit tick sits at its share of it (the middle when it is twice the limit). --}}
            @php $fill = max(0, min(100, $fact / $zero * 100)); $tick = max(0, min(100, $target / $zero * 100)); @endphp
            <div class="relative mt-1 mb-6 h-2 rounded-full bg-[linear-gradient(to_right,var(--color-ok-bg)_50%,var(--color-bad-bg)_50%)]" aria-hidden="true">
                <i @class(['absolute inset-y-0 left-0 rounded-full', 'bg-red-400' => $over, 'bg-green-500' => ! $over]) style="width: {{ number_format($fill, 2, '.', '') }}%"></i>
                <span class="absolute -top-1 h-4 w-0.5 bg-ink" style="left: {{ number_format($tick, 2, '.', '') }}%"><span class="absolute top-4.5 -translate-x-1/2 text-[10px] whitespace-nowrap text-ink-soft">{{ __('kpi_ui.measure.limit_tick') }}</span></span>
                <span class="absolute top-3.5 right-0 text-[10px] whitespace-nowrap text-ink-soft">{{ $fmt::measureValue($zero, $unit) }}</span>
            </div>
        @else
            @php $fill = max(0, min(100, ($achievement ?? 0) / $cap * 100)); @endphp
            <div class="relative mt-1 mb-6 h-2 rounded-full bg-muted-bg" aria-hidden="true">
                <i @class(['absolute inset-y-0 left-0 rounded-full', 'bg-red-400' => $low, 'bg-primary' => ! $low]) style="width: {{ number_format($fill, 2, '.', '') }}%"></i>
                <span class="absolute -top-1 h-4 w-px bg-ink-soft" style="left: {{ number_format($threshold / $cap * 100, 2, '.', '') }}%"><span class="absolute top-4.5 -translate-x-1/2 text-[10px] whitespace-nowrap text-ink-soft">{{ $fmt::whole($threshold) }}&nbsp;%</span></span>
                <span class="absolute -top-1 h-4 w-0.5 bg-ink" style="left: {{ number_format(100 / $cap * 100, 2, '.', '') }}%"><span class="absolute top-4.5 -translate-x-1/2 text-[10px] whitespace-nowrap text-ink-soft">{{ __('kpi_ui.measure.target_tick') }}</span></span>
                <span class="absolute top-3.5 right-0 text-[10px] whitespace-nowrap text-ink-soft">{{ $fmt::whole($cap) }}&nbsp;%</span>
            </div>
        @endif
    @endif

    <dl @class(['grid gap-2 border-t border-line pt-3', 'grid-cols-3' => ! $info, 'grid-cols-2' => $info])>
        <div class="min-w-0">
            <dt class="text-[11px] font-bold tracking-wide text-ink-soft uppercase">{{ __($atMost ? 'kpi_ui.measure.limit' : 'kpi_ui.measure.target') }}</dt>
            <dd class="mt-0.5 font-semibold tabular-nums" data-measure-target><span aria-hidden="true">{{ $targetText }}</span><span class="sr-only">{{ $targetSr }}</span></dd>
        </div>
        <div class="min-w-0">
            <dt class="text-[11px] font-bold tracking-wide text-ink-soft uppercase">{{ __($atMost ? 'kpi_ui.measure.gap' : 'kpi_ui.terms.achievement') }}</dt>
            <dd class="mt-0.5 font-semibold tabular-nums" data-measure-middle>
                @if ($empty)—
                @elseif ($atMost)
                    @if ($gap === null)—@else<span aria-hidden="true">{{ $gap > 0 ? '+' : ($gap < 0 ? '−' : '') }}{{ $fmt::decimal(abs($gap)) }} {{ $fmt::gapUnit($unit) }}</span><span class="sr-only">{{ ($gap > 0 ? __('kpi_ui.measure.plus_word').' ' : ($gap < 0 ? __('kpi_ui.ledger.minus_word').' ' : '')).$fmt::decimal(abs($gap)).' '.$fmt::srUnit($unit, true) }}</span>@endif
                @else{{ $fmt::percent($achievement) }}
                @endif
            </dd>
        </div>
        <div @class(['min-w-0', 'col-span-2' => $info])>
            <dt class="text-[11px] font-bold tracking-wide text-ink-soft uppercase">{{ __('kpi_ui.terms.score') }}@if (! $info && ! $empty && $weight !== null) <span class="normal-case">· {{ __('kpi_ui.terms.weight_short', ['n' => $fmt::percent($weight)]) }}</span>@endif</dt>
            <dd class="mt-0.5 font-semibold break-words tabular-nums" data-measure-score>
                @if ($empty)—
                @elseif ($info)
                    <span class="text-ink-soft">{{ __('kpi_ui.measure.not_scored') }}</span>
                    @if ($score !== null)<small class="text-[11.5px] font-normal text-ink-soft" data-would-be> · {{ __('kpi_ui.measure.would_be', ['n' => $fmt::decimal($score)]) }}</small>@endif
                @elseif ($score === null)—
                @else{{ $low || ($twice) ? '0' : $fmt::decimal($score) }}
                    @if ($low)<small class="block text-[11.5px] font-normal text-bad-fg">{{ __('kpi_ui.flags.low_short') }}</small>@endif
                    @if ($capped)<small class="block text-[11.5px] font-normal text-ok-fg">{{ __('kpi_ui.flags.cap_short', ['value' => $fmt::percent($achievement)]) }}</small>@endif
                @endif
            </dd>
        </div>
    </dl>

    @if ($info && $scoredFrom !== null && (float) ($weight ?? 0) > 0)
        <p class="text-[12.5px] text-ink-soft" data-scored-from>{{ __('kpi_ui.measure.scored_from', ['month' => $fmt::monthInSentence($scoredFrom), 'n' => $fmt::whole($weight ?? 0)]) }}</p>
    @elseif ($info)
        <p class="text-[12.5px] text-ink-soft">{{ __('kpi_ui.measure.not_in_total') }}</p>
    @endif
    @if ($empty && ! $info)
        <p class="text-[12.5px] text-ink-soft" data-measure-empty>{{ __('kpi_ui.measure.empty') }}</p>
    @endif

    @if ($listable && $count > 0)
        <button type="button" wire:click="showMeasure('{{ $code }}')" class="inline-flex min-h-11 cursor-pointer items-center self-start font-semibold text-primary-dark hover:underline sm:min-h-0" data-measure-items="{{ $code }}">
            {{ trans_choice('kpi_ui.measure.items_link', $count, ['n' => $count]) }}
        </button>
    @endif
</section>
