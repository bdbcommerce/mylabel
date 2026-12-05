{{--
    The person's KPI cards (S15a spec screens 2, 3, 4-person, 8A–B, 9; §13.2, K36, K41, K43): $person =
    KpiPersonCards::build(). Order: total → plan KPIs and scored measures by weight → information-only measures →
    "Nazorat koʻrsatkichlari" (K37) → "Ball qanday hisoblanadi?" (K30) → "Keyinroq qoʻshiladi" (K9). Technicians keep
    the "not yet" total card (with its first month) until T1 and T2 are scored, then the total card (S15a-2 part 3). Grid: 3 columns from 56rem, 2 from 42rem; below 42rem a person with more than three
    cards gets one list of closed details rows (K41), three or fewer stay stacked cards. All measures still information
    only → one notice above the cards (K43), short badges on them.
--}}
@php
    $fmt = \App\Services\Kpi\KpiScreens::class;
    $entries = $person['entries'] ?? array_map(fn ($card) => ['kind' => 'plan', 'code' => $card['code'], 'card' => $card, 'info' => false], $person['cards']);
    $collapse = count($entries) > 3;
    // Older person rows (closed snapshots read before part 3) carry no show_total: the first-version rule.
    $showTotal = $person['show_total'] ?? ($person['kind'] === 'sales' || ($person['kind'] === 'measures' && ! ($person['all_info'] ?? false)));
@endphp
@if (($person['all_info'] ?? false) && $person['info_until'])
    <div class="mb-3 rounded-[11px] border border-blue-200 bg-info-bg px-4 py-3 text-[13px] text-info-fg" role="note" data-kpi-all-info>
        {{ __('kpi_ui.measure.all_info', ['list' => collect($person['measures'])->map(fn ($measure) => __('kpi_ui.names.'.$measure['code']))->implode(', '), 'month' => $fmt::monthInSentence($person['info_until'])]) }}
    </div>
@endif

<div class="@container mb-4">
    @if ($showTotal)
        <div class="mb-3 grid grid-cols-1 gap-3 @2xl:hidden">
            @include('livewire.crm.kpi.partials.total-card', ['suffix' => '-m'])
        </div>
    @elseif ($person['kind'] === 'tech' && $collapse)
        {{-- Review minor 7: the technicians' "not yet" total stays visible above the collapsed list. --}}
        <div class="mb-3 grid grid-cols-1 gap-3 @2xl:hidden">@include('livewire.crm.kpi.partials.tech-total-card', ['suffix' => '-m'])</div>
    @endif

    @if ($collapse)
        {{-- K41: phones, more than three cards — one list of details rows, closed by default. --}}
        <ul class="flex flex-col gap-2 @2xl:hidden" data-kpi-collapsed>
            @foreach ($entries as $entry)
                @php
                    $isMeasure = $entry['kind'] === 'measure';
                    $item = $isMeasure ? $entry['measure'] : $entry['card']['kpi'];
                    $fact = $isMeasure ? (isset($item['fact']) ? $fmt::measureValue($item['fact'], $item['unit'] ?? 'pct') : '—') : $fmt::whole($item['fact'] ?? 0);
                    $goal = $isMeasure
                        ? (isset($item['target']) ? (($item['type'] ?? '') === 'not_more_than' ? '≤ ' : '≥ ').$fmt::measureValue($item['target'], $item['unit'] ?? 'pct') : '')
                        : (isset($item['plan']) ? $fmt::whole($item['plan']) : __('kpi_ui.flags.no_plan'));
                    $end = $isMeasure
                        ? (($item['info_only'] ?? false) ? __('kpi_ui.flags.info_short') : (isset($item['fact']) ? $fmt::decimal($item['score'] ?? 0) : __('kpi_ui.flags.no_items')))
                        : (($entry['card']['mode'] ?? '') === 'scored' && isset($item['score']) ? $fmt::decimal($item['score']) : $fmt::percent($item['achievement'] ?? null));
                    // Review minor 2: the attention flag in the closed row.
                    $scoredRow = $isMeasure ? ! ($item['info_only'] ?? false) : ($entry['card']['mode'] ?? '') === 'scored';
                    $achieved = $isMeasure
                        ? (isset($item['fact'], $item['target']) && (float) $item['target'] > 0 && ($item['type'] ?? '') === 'at_least' ? (float) $item['fact'] * 100 / (float) $item['target'] : null)
                        : (isset($item['achievement']) ? (float) $item['achievement'] : null);
                    $rowFlag = match (true) {
                        ! $scoredRow => null,
                        $isMeasure && ($item['type'] ?? '') === 'not_more_than' && isset($item['fact'], $item['target']) && (float) $item['fact'] >= 2 * (float) $item['target'] => ['bad', __('kpi_ui.flags.twice')],
                        $isMeasure && ($item['type'] ?? '') === 'not_more_than' && isset($item['fact'], $item['target']) && (float) $item['fact'] > (float) $item['target'] => ['warn', __('kpi_ui.flags.over')],
                        $achieved !== null && $achieved < (float) config('crm.kpi.threshold_pct', 70) => ['bad', __('kpi_ui.flags.low_short')],
                        default => null,
                    };
                @endphp
                <li wire:key="kpi-row-{{ $entry['code'] }}">
                    <details class="group rounded-[14px] border border-line bg-white" data-kpi-row="{{ $entry['code'] }}">
                        <summary class="flex min-h-14 cursor-pointer list-none items-center gap-3 px-4 py-2 text-[13px]">
                            <span class="min-w-0 flex-1">
                                <b class="block text-[14px] leading-snug">{{ __('kpi_ui.names.'.$entry['code']) }}</b>
                                <span class="text-ink-soft tabular-nums">{{ $fact }}@if ($goal !== '') · {{ $goal }}@endif</span>
                            </span>
                            <span class="text-right"><b class="tabular-nums">{{ $end }}</b>@if ($rowFlag)<span @class(['block text-[11.5px] font-semibold', 'text-bad-fg' => $rowFlag[0] === 'bad', 'text-warn-fg' => $rowFlag[0] === 'warn']) data-row-flag>{{ $rowFlag[1] }}</span>@endif</span>
                            <x-crm.icon name="chevron-down" :size="16" class="text-ink-soft transition-transform group-open:rotate-180" />
                        </summary>
                        <div class="border-t border-line">
                            @include('livewire.crm.kpi.partials.entry', ['suffix' => '-m', 'entry' => $entry])
                        </div>
                    </details>
                </li>
            @endforeach
        </ul>
    @endif

    <div @class(['grid grid-cols-1 gap-3 @2xl:grid-cols-2 @4xl:grid-cols-3', 'hidden @2xl:grid' => $collapse]) data-kpi-cards>
        @if ($showTotal)
            <div class="hidden @2xl:contents">@include('livewire.crm.kpi.partials.total-card', ['suffix' => ''])</div>
        @endif

        @foreach ($entries as $entry)
            <div class="contents" wire:key="kpi-entry-{{ $entry['code'] }}">@include('livewire.crm.kpi.partials.entry', ['suffix' => '', 'entry' => $entry])</div>
        @endforeach

        @if ($person['kind'] === 'tech' && ! $showTotal)
            <div @class(['contents', 'hidden @2xl:contents' => $collapse])>@include('livewire.crm.kpi.partials.tech-total-card', ['suffix' => ''])</div>
        @endif
    </div>
</div>

@if (($person['control'] ?? []) !== [])
    <section class="mb-4 overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="kpi-control-heading" data-kpi-control>
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-line px-4 py-3">
            <h2 id="kpi-control-heading" class="text-[16px] font-bold">{{ __('kpi_ui.control.title') }}</h2>
            <x-crm.badge>{{ __('kpi_ui.control.not_scored') }}</x-crm.badge>
        </div>
        <table class="w-full border-collapse text-[13px]">
            <caption class="sr-only">{{ __('kpi_ui.control.caption') }}</caption>
            <thead class="sr-only"><tr><th scope="col">{{ __('kpi_ui.control.name') }}</th><th scope="col">{{ __('kpi_ui.control.value') }}</th></tr></thead>
            <tbody>
                @foreach ($person['control'] as $row)
                    <tr class="border-b border-line last:border-b-0" wire:key="kpi-control-{{ $row['code'] }}" data-control-row="{{ $row['code'] }}">
                        <th scope="row" class="px-4 py-2.5 text-left font-normal">
                            @if ($row['kind'] === 'measure'){{ __('kpi_ui.names.'.$row['code']) }}<span class="block text-xs text-ink-soft">{{ __('kpi_ui.defs.'.$row['code']) }}</span>
                            @else{{ __('kpi.measure_control.'.$row['code']) }}@if (\Illuminate\Support\Facades\Lang::has('kpi_ui.control.basis.'.$row['code']))<span class="block text-xs text-ink-soft" data-control-basis>{{ __('kpi_ui.control.basis.'.$row['code']) }}</span>@endif
                            @endif
                        </th>
                        <td class="px-4 py-2.5 text-right font-semibold tabular-nums">
                            @if ($row['kind'] === 'measure')
                                @if (isset($row['measure']['fact'])){{ $fmt::measureValue($row['measure']['fact'], $row['measure']['unit'] ?? 'pct') }}<span class="block text-xs font-normal text-ink-soft">{{ \App\Services\Kpi\KpiPersonCards::basisLine($row['measure']) }}</span>@if (isset($row['measure']['control']['amount_rate']))<span class="block text-xs font-normal text-ink-soft" data-control-by-amount>{{ __('kpi_ui.control.by_amount', ['n' => $fmt::percent($row['measure']['control']['amount_rate'])]) }}</span>@endif@else<span class="font-normal text-ink-soft">{{ __('kpi_ui.flags.no_items') }}</span>@endif
                                @if ((int) ($row['measure']['count'] ?? 0) > 0)
                                    <button type="button" wire:click="showMeasure('{{ $row['code'] }}')" class="mt-0.5 inline-flex min-h-11 cursor-pointer items-center text-xs font-semibold text-primary-dark hover:underline sm:min-h-0" data-measure-items="{{ $row['code'] }}">{{ trans_choice('kpi_ui.measure.items_link', (int) $row['measure']['count'], ['n' => (int) $row['measure']['count']]) }}</button>
                                @endif
                            @elseif ($row['value'] === null)—
                            @elseif ($row['format'] === 'pct'){{ $fmt::percent($row['value']) }}
                            @elseif ($row['format'] === 'money')<x-crm.money :amount="$row['value']" />
                            @else{{ $fmt::whole($row['value']) }}@endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>
@endif

@if ($person['kind'] === 'sales' || (int) ($person['scored_count'] ?? 0) > 0)
    <details class="mb-4 rounded-[14px] border border-line bg-white" data-kpi-how>
        <summary class="flex min-h-11 cursor-pointer items-center px-4 text-sm font-semibold">{{ __('kpi_ui.how.title') }}</summary>
        <p class="border-t border-line px-4 py-3 text-[13px] leading-relaxed text-ink-soft">{{ __('kpi_ui.how.body') }}</p>
        @if (($person['measures'] ?? []) !== [])<p class="px-4 pb-3 text-[13px] leading-relaxed text-ink-soft" data-kpi-how-measures>{{ __('kpi_ui.how.measures') }}</p>@endif
    </details>
@endif

@if ($person['kind'] === 'sales' || ($person['kind'] === 'tech' && ($person['measures'] ?? []) === []))
    <p class="mb-4 text-[12.5px] text-ink-soft" data-kpi-later><b>{{ __('kpi_ui.later.label') }}</b> {{ __('kpi_ui.later.'.$person['kind']) }}</p>
@endif
