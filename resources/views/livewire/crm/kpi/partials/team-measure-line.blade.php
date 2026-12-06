{{-- One measure line in a Team phone card (S15a-2 K39): fact · target · score or flag. --}}
@php
    $fmt = \App\Services\Kpi\KpiScreens::class;
    $atMost = ($measure['type'] ?? '') === 'not_more_than';
    $fact = isset($measure['fact']) ? (float) $measure['fact'] : null;
    $target = isset($measure['target']) ? (float) $measure['target'] : null;
    $info = (bool) ($measure['info_only'] ?? false);
    $low = ! $atMost && ! $info && $fact !== null && $target && $fact * 100 / $target < (float) config('crm.kpi.threshold_pct', 70);
    $infoLabel = __('kpi_ui.flags.info_short').(isset($measure['info_until']) ? ' · '.__('kpi_ui.measure.info_until', ['month' => $fmt::monthInSentence($measure['info_until'])]) : '');
@endphp
<div @class(['mt-1', 'text-ink-soft' => $info]) data-team-measure-line="{{ $measure['code'] }}">
    {{ __('kpi_ui.names.'.$measure['code']) }}: <b class="tabular-nums">{{ $fact === null ? '—' : $fmt::measureValue($fact, $measure['unit'] ?? 'pct') }}</b>
    @if ($target !== null) · {{ ($atMost ? '≤ ' : '≥ ').$fmt::measureValue($target, $measure['unit'] ?? 'pct') }}@endif
    @if ($info)<x-crm.badge>{{ $infoLabel }}</x-crm.badge>
    @elseif ($fact === null)<x-crm.badge>{{ __('kpi_ui.flags.no_items') }}</x-crm.badge>
    @elseif ($atMost && $target !== null && $fact >= (float) $fmt::zeroPoint($measure))<x-crm.badge tone="bad">{{ isset($measure['zero_at']) ? __('kpi_ui.flags.at_zero') : __('kpi_ui.flags.twice') }}</x-crm.badge>
    @elseif ($atMost && $target !== null && $fact > $target)<x-crm.badge tone="warn">{{ __('kpi_ui.flags.over') }}</x-crm.badge>
    @elseif ($low)<x-crm.badge tone="bad" data-team-low>{{ __('kpi_ui.flags.low') }}</x-crm.badge>
    @else · {{ __('kpi_ui.terms.score') }} {{ $fmt::decimal($measure['score'] ?? 0) }}@endif
</div>
