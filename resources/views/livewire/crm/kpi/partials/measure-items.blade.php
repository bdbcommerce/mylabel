{{--
    The items behind one measure (S15a-2 spec §13.3, K38, K40, K46): chips All / misses / hits, misses first then
    newest, table from 56rem of its width and cards below, 25 per page. A record is a link only when the viewer may
    open it; otherwise a plain number (and no client name). Excluded records are counted in the footer with the
    reason. A closed month says the list is as at closing.
--}}
@php
    $fmt = \App\Services\Kpi\KpiScreens::class;
    $measure = $items['measure'];
    $code = (string) $measure['code'];
    $chipClass = fn (bool $active) => 'inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg');
    $number = fn (array $row) => $row['url'] !== null
        ? '<a href="'.e($row['url']).'" class="inline-flex min-h-11 items-center font-mono font-semibold text-primary-dark hover:underline sm:min-h-0">'.e($row['number'] ?: ($row['title'] ?? '—')).'</a>'
        : '<span class="font-mono text-ink" data-plain-number>'.e($row['number'] ?: '—').'</span>';
    $result = fn (array $row) => __('kpi.measure_result.'.($row['result'] ?? 'waiting'))
        .(($row['result'] ?? '') === 'overdue' && ($row['days'] ?? 0) > 0 ? ' · '.trans_choice('kpi_ui.items.days_overdue', (int) $row['days'], ['n' => (int) $row['days']]) : '');
    $date = fn (?string $value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('d.m.Y') : '—';
    $plain = collect($items['rows'])->contains(fn ($row) => $row['url'] === null);
    // S15a-2 part 2: a time item's value is working hours / days (value_unit), not money.
    $valueUnit = collect($items['rows'])->pluck('value_unit')->filter()->first();
    // QA: a list whose rows carry no value (courier lists, O3) has no value column (and no money wording).
    $hasValue = collect($items['rows'])->contains(fn ($row) => isset($row['value']));
    $value = fn (array $row) => isset($row['value_unit']) ? $fmt::measureValue($row['value'], $row['value_unit']) : null;
@endphp
<section class="@container overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="kpi-list-heading" data-kpi-items="{{ $code }}">
    <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1 border-b border-line px-3 py-3 sm:px-4.5">
        <h2 id="kpi-list-heading" tabindex="-1" class="text-[16px] font-bold outline-none">{{ __('kpi_ui.items.title') }} · {{ __('kpi_ui.names.'.$code) }}</h2>
        <span class="text-[12.5px] text-ink-soft" aria-live="polite">{{ $fmt::monthLabel($month) }} · {{ trans_choice('kpi_ui.items.count', $items['counts'][''], ['n' => $items['counts']['']]) }}</span>
        @if ($closed)<x-crm.badge data-as-closed>{{ __('kpi_ui.items.as_closed') }}</x-crm.badge>@endif
        <button type="button" wire:click="showMeasure('')" class="inline-flex min-h-11 cursor-pointer items-center text-[13px] font-semibold text-primary-dark hover:underline sm:ml-auto sm:min-h-0" data-back-to-ledger>{{ __('kpi_ui.items.back') }}</button>
    </div>

    <div class="flex flex-wrap items-center gap-2 border-b border-line px-3 py-2.5 sm:px-4.5" role="group" aria-label="{{ __('kpi_ui.items.filter') }}">
        @foreach (['' => 'all', 'miss' => 'miss', 'hit' => 'hit'] as $chipValue => $label)
            <button type="button" wire:click="setItemsFilter('{{ $chipValue }}')" wire:key="kpi-items-chip-{{ $label }}" class="{{ $chipClass($itemsFilter === $chipValue) }}" aria-pressed="{{ $itemsFilter === $chipValue ? 'true' : 'false' }}" data-items-chip="{{ $label }}">
                {{ $label === 'all' ? __('kpi_ui.ledger.chips.all') : __("kpi_ui.items.chips.{$code}.{$label}") }} <span class="tabular-nums opacity-80">{{ $items['counts'][$chipValue] }}</span>
            </button>
        @endforeach
    </div>

    @if ($items['rows'] === [])
        <p class="px-4 py-10 text-center text-[13px] text-ink-soft" data-items-empty>{{ __('kpi_ui.items.empty') }}</p>
    @else
        <ul class="divide-y divide-line @4xl:hidden" data-items-cards>
            @foreach ($items['rows'] as $index => $row)
                <li class="flex flex-col gap-0.5 px-3 py-3 text-[13px]" wire:key="kpi-item-card-{{ $index }}-{{ $row['id'] }}" data-item-row data-item-miss="{{ $row['miss'] ? '1' : '0' }}">
                    <div class="flex items-start justify-between gap-2">
                        <span class="min-w-0 break-words">{!! $number($row) !!}</span>
                        @if (isset($row['value']))@if (isset($row['value_unit']))<span class="tabular-nums">{{ $value($row) }}</span>@else<x-crm.money :amount="$row['value']" signed />@endif @endif
                    </div>
                    @if (! empty($row['title']))<div class="break-words">{{ $row['title'] }}</div>@endif
                    @if (! empty($row['product']))<div class="break-words text-ink-soft">{{ $row['product'] }}</div>@endif
                    @if (! empty($row['client']))<div class="break-words">{{ $row['client'] }}</div>@endif
                    <div class="text-ink-soft"><span @class(['font-semibold text-bad-fg' => $row['miss'], 'text-ok-fg' => ! $row['miss']])>{{ $result($row) }}</span>@if ($row['date'] ?? null) · {{ $date($row['date']) }}@endif</div>
                </li>
            @endforeach
        </ul>

        <div class="hidden @4xl:block">
            <table class="w-full border-collapse text-[13px]" data-items-table>
                <caption class="sr-only">{{ __('kpi_ui.items.caption', ['measure' => __('kpi_ui.names.'.$code), 'month' => $fmt::monthLabel($month)]) }}</caption>
                <thead>
                    <tr class="text-left text-xs font-semibold tracking-wide text-ink-soft uppercase">
                        @foreach (['record', 'client', 'date', 'result'] as $column)
                            <th scope="col" class="border-b border-line px-3 py-2.5">{{ $column === 'date' && \Illuminate\Support\Facades\Lang::has("kpi_ui.items.date_label.{$code}") ? __("kpi_ui.items.date_label.{$code}") : __("kpi_ui.items.columns.{$column}") }}</th>
                        @endforeach
                        @if ($hasValue)<th scope="col" class="border-b border-line px-3 py-2.5 text-right">{{ $valueUnit !== null ? __('kpi_ui.items.columns.time') : __('kpi_ui.items.columns.value') }}</th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($items['rows'] as $index => $row)
                        <tr class="border-b border-line align-top last:border-b-0" wire:key="kpi-item-{{ $index }}-{{ $row['id'] }}" data-item-row data-item-miss="{{ $row['miss'] ? '1' : '0' }}">
                            <td class="px-3 py-2.5">{!! $number($row) !!}@if (! empty($row['title']))<span class="block text-xs text-ink-soft">{{ $row['title'] }}</span>@endif @if (! empty($row['product']))<span class="block text-xs text-ink-soft">{{ $row['product'] }}</span>@endif</td>
                            <td class="px-3 py-2.5 break-words">{{ $row['client'] ?: '—' }}</td>
                            <td class="px-3 py-2.5 tabular-nums">{{ $date($row['date'] ?? null) }}</td>
                            <td class="px-3 py-2.5"><span @class(['font-semibold text-bad-fg' => $row['miss'], 'text-ok-fg' => ! $row['miss']])>{{ $result($row) }}</span></td>
                            @if ($hasValue)<td class="px-3 py-2.5 text-right">@if (isset($row['value']))@if (isset($row['value_unit']))<span class="tabular-nums">{{ $value($row) }}</span>@else<x-crm.money :amount="$row['value']" :currency="false" signed />@endif @else—@endif</td>@endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    {{-- Review minor 4: the card's arithmetic repeated under the list (numerator side · all · share). --}}
    @php
        $atMost = ($measure['type'] ?? '') === 'not_more_than';
        $amounts = ($measure['basis'] ?? config('crm.kpi.measures.'.$code.'.basis', 'count')) === 'amount';
        $sideLabel = __('kpi_ui.items.chips.'.$code.'.'.($atMost ? 'miss' : 'hit'));
        $hitsCount = (int) ($measure['hits'] ?? 0);
        $allCount = (int) ($measure['count'] ?? 0);
    @endphp
    <div class="flex flex-wrap gap-x-5 gap-y-1 border-t border-line px-3 py-3 text-[13px] sm:px-4.5" data-items-totals>
        <span>{{ $sideLabel }}: @if ($amounts)<b class="tabular-nums">{{ $fmt::whole($measure['numerator'] ?? 0) }} {{ __('crm.documents.currency') }}</b> ({{ $hitsCount }})@else<b class="tabular-nums">{{ $hitsCount }}</b>@endif</span>
        <span>{{ __('kpi_ui.ledger.chips.all') }}: @if ($amounts)<b class="tabular-nums">{{ $fmt::whole($measure['denominator'] ?? 0) }} {{ __('crm.documents.currency') }}</b> ({{ $allCount }})@else<b class="tabular-nums">{{ $allCount }}</b>@endif</span>
        <span class="sm:ml-auto">{{ __('kpi_ui.items.share') }}: <b class="tabular-nums">{{ isset($measure['fact']) ? $fmt::measureValue($measure['fact'], $measure['unit'] ?? 'pct') : '—' }}</b></span>
    </div>

    @if ($items['excluded'] !== [])
        <div class="border-t border-line px-3 py-2.5 text-[12.5px] text-ink-soft sm:px-4.5" data-items-excluded>
            @foreach ($items['excluded'] as $reason => $count)
                <p>{{ trans_choice('kpi.measure_excluded.'.$reason, (int) $count, ['count' => (int) $count]) }}</p>
            @endforeach
        </div>
    @endif
    @if ($plain)
        <p class="border-t border-line px-3 py-2.5 text-[12.5px] text-ink-soft sm:px-4.5" data-no-access-note>{{ __('kpi_ui.ledger.no_access') }}</p>
    @endif

    @if ($items['pages'] > 1)
        <div class="flex items-center justify-end gap-1.5 border-t border-line px-3 py-3 sm:px-4.5">
            <span class="mr-auto text-[13px] text-ink-soft">{{ __('kpi_ui.ledger.page', ['page' => $items['page'], 'pages' => $items['pages']]) }}</span>
            <button type="button" wire:click="previousItems" @disabled($items['page'] <= 1) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.previous') }}"><x-crm.icon name="chevron-left" :size="14" /></button>
            <button type="button" wire:click="nextItems" @disabled($items['page'] >= $items['pages']) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.next') }}"><x-crm.icon name="chevron-right" :size="14" /></button>
        </div>
    @endif
</section>
