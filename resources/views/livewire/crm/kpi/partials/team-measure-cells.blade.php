{{-- Team table cells of one computed measure (S15a-2 K39): name, fact, "Reja / maqsad" (≥ / ≤), achievement or gap, score ("Maʼlumot" while information only, "Yozuv yoʻq" with no items). --}}
@php
    $fmt = \App\Services\Kpi\KpiScreens::class;
    $atMost = ($measure['type'] ?? '') === 'not_more_than';
    $fact = isset($measure['fact']) ? (float) $measure['fact'] : null;
    $target = isset($measure['target']) ? (float) $measure['target'] : null;
    $info = (bool) ($measure['info_only'] ?? false);
    $low = ! $atMost && ! $info && $fact !== null && $target && $fact * 100 / $target < (float) config('crm.kpi.threshold_pct', 70);
    $infoLabel = __('kpi_ui.flags.info_short').(isset($measure['info_until']) ? ' · '.__('kpi_ui.measure.info_until', ['month' => $fmt::monthInSentence($measure['info_until'])]) : '');
@endphp
<td class="px-3 py-2.5">{{ __('kpi_ui.names.'.$measure['code']) }}</td>
<td class="px-3 py-2.5 text-right tabular-nums">{{ $fact === null ? '—' : $fmt::measureValue($fact, $measure['unit'] ?? 'pct') }}</td>
<td class="px-3 py-2.5 text-right tabular-nums">{{ $target === null ? '—' : ($atMost ? '≤ ' : '≥ ').$fmt::measureValue($target, $measure['unit'] ?? 'pct') }}</td>
<td class="px-3 py-2.5 text-right tabular-nums">
    @if ($fact === null || $target === null)—
    @elseif ($atMost){{ ($fact - $target) > 0 ? '+' : (($fact - $target) < 0 ? '−' : '') }}{{ $fmt::decimal(abs($fact - $target)) }} {{ $fmt::gapUnit($measure['unit'] ?? 'pct') }}
    @else{{ $fmt::percent($fact * 100 / $target) }}@endif
</td>
<td class="px-3 py-2.5 text-right tabular-nums">
    @if ($info)<x-crm.badge>{{ $infoLabel }}</x-crm.badge>
    @elseif ($fact === null)<span class="text-ink-soft">{{ __('kpi_ui.flags.no_items') }}</span>
    @else{{ $low ? '0' : $fmt::decimal($measure['score'] ?? 0) }}
        @if ($low)<span class="block text-xs text-bad-fg" data-team-low>{{ __('kpi_ui.flags.low_short') }}</span>@endif
        @if ($atMost && $target !== null && $fact >= (float) $fmt::zeroPoint($measure))<span class="block text-xs text-bad-fg">{{ isset($measure['zero_at']) ? __('kpi_ui.flags.at_zero') : __('kpi_ui.flags.twice') }}</span>
        @elseif ($atMost && $target !== null && $fact > $target)<span class="block text-xs text-warn-fg">{{ __('kpi_ui.flags.over') }}</span>@endif
    @endif
</td>
