{{--
    The KPI ledger (S15a spec screen 2 notes, K19, K20, §5): chips All / Plus / Minus (select on phones), table from
    56rem of its own width, cards below; newest first, 25 per page; footer plus / minus / net. A record the viewer may
    not open is a plain, unfocusable number with one footnote. Opening rows never appear (KpiLedger).
--}}
@php($fmt = \App\Services\Kpi\KpiScreens::class)
@php($chipClass = fn (bool $active) => 'inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
@php($totals = $ledger['totals'])
@php($rows = $ledger['rows'])
@php($plainNumbers = collect($rows)->contains(fn ($row) => $row['source']['url'] === null || ($row['source']['invoice'] !== null && $row['source']['invoice']['url'] === null)))
@php($chips = ['' => $totals['count'], 'plus' => $totals['plus_count'], 'minus' => $totals['minus_count']])
@php($amount = fn (float $value) => '<span class="whitespace-nowrap tabular-nums font-semibold '.($value < 0 ? 'text-bad-fg' : 'text-ok-fg').'">'.($value < 0 ? '<span class="sr-only">'.e(__('kpi_ui.ledger.minus_word')).' </span>−' : '+').e($fmt::whole(abs($value))).'</span>')
@php($link = fn (?string $url, string $text, string $size = '') => $url !== null ? '<a href="'.e($url).'" class="font-mono font-semibold text-primary-dark hover:underline '.$size.'">'.e($text).'</a>' : '<span class="font-mono text-ink" data-plain-number>'.e($text).'</span>')
<section class="@container overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="kpi-ledger-heading" data-kpi-ledger>
    <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1 border-b border-line px-3 py-3 sm:px-4.5">
        <h2 id="kpi-ledger-heading" tabindex="-1" class="text-[16px] font-bold outline-none">{{ __('kpi_ui.ledger.title') }}</h2>
        <span class="text-[12.5px] text-ink-soft">{{ $fmt::monthLabel($month) }} · {{ trans_choice('kpi_ui.ledger.count', $totals['count'], ['n' => $totals['count']]) }}</span>
    </div>

    @if ($totals['count'] > 0)
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-3 py-2.5 sm:px-4.5">
            <label for="kpi-kind" class="sr-only">{{ __('kpi_ui.ledger.kind') }}</label>
            <select id="kpi-kind" x-data x-on:change="$wire.setKind($event.target.value)" class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base sm:hidden">
                @foreach ($chips as $chip => $count)
                    <option value="{{ $chip }}" @selected($kind === $chip)>{{ __('kpi_ui.ledger.chips.'.($chip ?: 'all')) }} · {{ $count }}</option>
                @endforeach
            </select>
            <div class="hidden flex-wrap gap-2 sm:flex" role="group" aria-label="{{ __('kpi_ui.ledger.kind') }}">
                @foreach ($chips as $chip => $count)
                    <button type="button" wire:click="setKind('{{ $chip }}')" wire:key="kpi-kind-{{ $chip ?: 'all' }}" class="{{ $chipClass($kind === $chip) }}" aria-pressed="{{ $kind === $chip ? 'true' : 'false' }}" data-kind-chip="{{ $chip ?: 'all' }}">
                        {{ __('kpi_ui.ledger.chips.'.($chip ?: 'all')) }} <span class="tabular-nums opacity-80">{{ $count }}</span>
                    </button>
                @endforeach
            </div>
        </div>
    @endif

    @if ($rows === [])
        <div class="px-4 py-10 text-center" data-ledger-empty>
            <p class="font-semibold">{{ __('kpi_ui.ledger.empty_title') }}</p>
            <p class="mx-auto mt-1 max-w-md text-[13px] text-ink-soft">{{ $emptyHint ?? __('kpi_ui.ledger.empty_hint') }}</p>
            @if ($kind === '' && $month > \App\Services\Kpi\KpiScreens::firstMonth())
                <button type="button" wire:click="previousMonth" class="mt-2 inline-flex min-h-11 cursor-pointer items-center font-semibold text-primary-dark hover:underline" data-ledger-previous>{{ __('kpi_ui.ledger.see_month', ['month' => $fmt::monthLabel(\App\Services\Kpi\KpiPeriods::previous($month))]) }}</button>
            @endif
        </div>
    @else
        <ul class="divide-y divide-line @4xl:hidden" data-ledger-cards>
            @foreach ($rows as $row)
                <li wire:key="kpi-entry-card-{{ $row['id'] }}" class="flex flex-col gap-1 px-3 py-3 text-[13px]" data-ledger-row="{{ $row['id'] }}">
                    <div class="flex items-start justify-between gap-2">
                        <span class="min-w-0 break-words">{!! $link($row['source']['url'], $row['source']['number'], 'inline-flex min-h-11 items-center') !!} <span class="text-ink-soft">· {{ $row['source']['label'] }}</span></span>
                        {!! $amount($row['amount']) !!}
                    </div>
                    @if ($row['source']['invoice'])<div class="text-ink-soft">{{ __('kpi_ui.source.invoice') }} {!! $link($row['source']['invoice']['url'], (string) $row['source']['invoice']['number'], 'inline-flex min-h-11 items-center') !!}</div>@endif
                    @if ($row['company'])<div class="min-w-0 break-words">@if ($row['company']['url'])<a href="{{ $row['company']['url'] }}" class="inline-flex min-h-11 items-center font-semibold text-primary-dark hover:underline">{{ $row['company']['name'] }}</a>@else{{ $row['company']['name'] }}@endif @if ($row['new_client'])<x-crm.badge tone="ok">{{ __('kpi_ui.flags.new_client') }}</x-crm.badge>@endif</div>@endif
                    <div>@if ($row['minus'])<x-crm.badge tone="bad">{{ __('kpi_ui.flags.minus') }}</x-crm.badge> @endif{{ $row['reason'] }}</div>
                    @foreach ($row['subs'] as $sub)<div class="text-[12.5px] text-ink-soft">{{ $sub }}</div>@endforeach
                    <div class="text-[12.5px] text-ink-soft">{{ $row['recorded_at']->timezone(config('app.timezone'))->format('d.m.Y H:i') }} · {{ $row['month'] }} ({{ $row['why'] }})@if ($row['bank_date']) · {{ __('kpi_ui.ledger.bank_date') }} {{ $row['bank_date']->format('d.m.Y') }}@endif</div>
                    @if ($row['payment'] || $row['actor'] || $row['self'])
                        <div class="text-[12.5px] text-ink-soft">@if ($row['payment']){{ __('kpi_ui.ledger.payment') }} {!! $link($row['payment']['url'], $row['payment']['number'], 'inline-flex min-h-11 items-center') !!}@endif @if ($row['actor'])· {{ $row['actor'] }}@endif @if ($row['self'])<x-crm.badge tone="warn">{{ __('kpi_ui.flags.self') }}</x-crm.badge>@endif</div>
                    @endif
                </li>
            @endforeach
        </ul>

        <div class="hidden @4xl:block">
            <table class="w-full border-collapse text-[13px]" data-ledger-table>
                <caption class="sr-only">{{ __('kpi_ui.ledger.caption', ['month' => $fmt::monthLabel($month)]) }}</caption>
                <thead>
                    <tr class="text-left text-xs font-semibold tracking-wide text-ink-soft uppercase">
                        @foreach (['date', 'source', 'client', 'bank_date', 'month', 'reason'] as $column)
                            <th scope="col" class="border-b border-line px-3 py-2.5">{{ __("kpi_ui.ledger.columns.{$column}") }}</th>
                        @endforeach
                        <th scope="col" class="border-b border-line px-3 py-2.5 text-right">{{ __('kpi_ui.ledger.columns.amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr wire:key="kpi-entry-{{ $row['id'] }}" class="border-b border-line align-top last:border-b-0" data-ledger-row="{{ $row['id'] }}">
                            <td class="px-3 py-2.5 tabular-nums">{{ $row['recorded_at']->timezone(config('app.timezone'))->format('d.m.Y') }}<span class="block text-xs text-ink-soft">{{ $row['recorded_at']->timezone(config('app.timezone'))->format('H:i') }}</span></td>
                            <td class="px-3 py-2.5">{!! $link($row['source']['url'], $row['source']['number']) !!}<span class="block text-xs text-ink-soft">{{ $row['source']['label'] }}@if ($row['source']['invoice']) · {{ __('kpi_ui.source.invoice') }} {!! $link($row['source']['invoice']['url'], (string) $row['source']['invoice']['number']) !!}@endif</span></td>
                            <td class="px-3 py-2.5 break-words">@if ($row['company'])@if ($row['company']['url'])<a href="{{ $row['company']['url'] }}" class="font-semibold text-primary-dark hover:underline">{{ $row['company']['name'] }}</a>@else{{ $row['company']['name'] }}@endif @if ($row['new_client'])<span class="mt-0.5 block"><x-crm.badge tone="ok">{{ __('kpi_ui.flags.new_client') }}</x-crm.badge></span>@endif @else — @endif</td>
                            <td class="px-3 py-2.5 tabular-nums">{{ $row['bank_date']?->format('d.m.Y') ?? '—' }}</td>
                            <td class="px-3 py-2.5">{{ $row['month'] }}<span class="block text-xs text-ink-soft">{{ $row['why'] }}</span></td>
                            <td class="px-3 py-2.5">
                                @if ($row['minus'])<x-crm.badge tone="bad">{{ __('kpi_ui.flags.minus') }}</x-crm.badge> @endif{{ $row['reason'] }}
                                @foreach ($row['subs'] as $sub)<span class="block text-xs text-ink-soft">{{ $sub }}</span>@endforeach
                                @if ($row['payment'])<span class="block text-xs text-ink-soft">{{ __('kpi_ui.ledger.payment') }} {!! $link($row['payment']['url'], $row['payment']['number']) !!}</span>@endif
                                @if ($row['actor'] || $row['self'])<span class="block text-xs text-ink-soft">{{ $row['actor'] }} @if ($row['self'])<x-crm.badge tone="warn">{{ __('kpi_ui.flags.self') }}</x-crm.badge>@endif</span>@endif
                            </td>
                            <td class="px-3 py-2.5 text-right">{!! $amount($row['amount']) !!}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($totals['count'] > 0)
        <div class="flex flex-wrap gap-x-5 gap-y-1 border-t border-line px-3 py-3 text-[13px] sm:px-4.5" data-ledger-totals>
            <span>{{ __('kpi_ui.ledger.chips.plus') }}: {!! $amount($totals['plus']) !!} ({{ $totals['plus_count'] }})</span>
            <span>{{ __('kpi_ui.ledger.chips.minus') }}: @if ($totals['minus_count'] > 0){!! $amount($totals['minus']) !!}@else<b>0</b>@endif ({{ $totals['minus_count'] }})</span>
            <span class="sm:ml-auto">{{ __('kpi_ui.ledger.net') }}: <b class="tabular-nums">@if ($totals['net'] < 0)−@endif{{ $fmt::whole(abs($totals['net'])) }} {{ __('crm.documents.currency') }}</b></span>
        </div>
    @endif

    @if ($plainNumbers)
        <p class="border-t border-line px-3 py-2.5 text-[12.5px] text-ink-soft sm:px-4.5" data-no-access-note>{{ __('kpi_ui.ledger.no_access') }}</p>
    @endif

    @if ($ledger['page']->hasPages())
        <div class="flex items-center justify-end gap-1.5 border-t border-line px-3 py-3 sm:px-4.5">
            <span class="mr-auto text-[13px] text-ink-soft" data-ledger-page>{{ __('kpi_ui.ledger.page', ['page' => $ledger['page']->currentPage(), 'pages' => $ledger['page']->lastPage()]) }}</span>
            <button type="button" wire:click="previousPage" @disabled($ledger['page']->onFirstPage()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.previous') }}"><x-crm.icon name="chevron-left" :size="14" /></button>
            <button type="button" wire:click="nextPage" @disabled(! $ledger['page']->hasMorePages()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.next') }}"><x-crm.icon name="chevron-right" :size="14" /></button>
        </div>
    @endif
</section>
