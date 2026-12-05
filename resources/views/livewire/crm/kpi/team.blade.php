{{--
    Team (S15a spec screen 4, 8D): company card, people by role then name (no ranking, K21), roles whose measures come
    later, the ticket mix (K23). Table from 56rem of its width, cards below.
    Only PHP blocks in this file: an inline PHP directive before a block confuses the Blade compiler.
--}}
@php
    $fmt = \App\Services\Kpi\KpiScreens::class;
    $mixRow = function (array $row) {
        $paid = $warranty = $internal = 0;
        foreach (['repair', 'on_site'] as $type) {
            $paid += $row['matrix'][$type]['paid'] ?? 0;
            $warranty += $row['matrix'][$type]['warranty'] ?? 0;
            $internal += ($row['matrix'][$type]['internal'] ?? 0) + ($row['matrix'][$type]['contract'] ?? 0);
        }
        $preSale = (int) ($row['by_type']['pre_sale'] ?? 0);
        $internal += max(0, (int) $row['total'] - $paid - $warranty - $internal - $preSale);

        return ['paid' => $paid, 'warranty' => $warranty, 'internal' => $internal, 'pre_sale' => $preSale, 'total' => (int) $row['total'], 'self' => (int) $row['self_assigned']];
    };
    $share = fn (int $part, int $total) => $total > 0 ? $fmt::whole(round($part * 100 / $total)).' %' : '—';
    $mixRows = collect($mix)->map(fn ($row) => ['name' => $row['name'] ?? __('kpi_ui.team.no_name'), 'user_id' => $row['user_id']] + $mixRow($row))->values();
    $groupLabels = ['sales' => __('kpi_ui.team.sales'), 'tech' => __('kpi_ui.team.tech'), 'operator' => __('kpi_ui.team.operator'), 'finance' => __('kpi_ui.team.finance'), 'courier' => __('kpi_ui.team.courier'), 'other' => __('kpi_ui.team.other')];
    // S15a-2 part 2: the roles with a total score.
    $scoredGroups = ['sales', 'operator', 'finance', 'courier'];
    // S15a-2 part 3: technicians have a total once T1 and T2 are scored (KpiPersonCards show_total).
    $hasTotal = fn (string $group, array $entry): bool => $group === 'tech' ? (bool) ($entry['cards']['show_total'] ?? false) : in_array($group, $scoredGroups, true);
    $threshold = (float) config('crm.kpi.threshold_pct', 70);
    $cap = (float) config('crm.kpi.cap_pct', 150);
    $actions = $canClose
        ? '<a href="'.e(route('crm.kpi.close', ['month' => $month])).'" class="inline-flex min-h-11 w-full items-center justify-center rounded-[9px] bg-primary px-4 text-[14px] font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:w-auto sm:text-[13px]" data-team-close>'.e(__('kpi_ui.close.open_button')).'</a>'
        : ($canExport ? '<a href="'.e(route('crm.kpi.export', ['month' => $month])).'" class="inline-flex min-h-11 w-full items-center justify-center rounded-[9px] border border-line bg-white px-4 text-[14px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:w-auto sm:text-[13px]" data-team-export>'.e(__('kpi_ui.export.title')).'</a>' : null);
@endphp
<div>
    <div class="mb-4">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.overview') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.kpi') }}</h1>
    </div>

    @include('livewire.crm.kpi.partials.sections', ['current' => 'team'])

    @include('livewire.crm.kpi.partials.month-bar', ['actions' => $actions])

    @include('livewire.crm.kpi.partials.company', ['unassignedLink' => route('crm.kpi.unassigned', ['month' => $month])])

    <section class="@container mb-4 overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="kpi-people-heading" data-kpi-people>
        <div class="flex flex-wrap items-baseline gap-x-3 border-b border-line px-4 py-3">
            <h2 id="kpi-people-heading" class="text-[16px] font-bold">{{ __('kpi_ui.team.people') }}</h2>
            <span class="text-[12.5px] text-ink-soft">{{ __('kpi_ui.team.order_note') }}</span>
        </div>

        {{-- Cards (below 56rem of the card's width). --}}
        <div class="@4xl:hidden">
            @foreach ($groups as $group => $people)
                @continue($people === [])
                <h3 class="border-b border-line bg-canvas px-4 py-2 text-[11px] font-bold tracking-wider text-ink-soft uppercase">{{ $groupLabels[$group] }}</h3>
                <ul class="divide-y divide-line">
                    @foreach ($people as $entry)
                        @php $row = $entry['row']; @endphp
                        <li wire:key="team-card-{{ $row['user_id'] }}" class="px-4 py-3 text-[13px]" data-team-card="{{ $row['user_id'] }}">
                            <div class="flex items-start justify-between gap-2">
                                <a href="{{ route('crm.kpi.person', ['user' => $row['user_id'], 'month' => $month]) }}" class="flex min-h-11 items-center font-bold text-primary-dark hover:underline sm:min-h-0">{{ $row['name'] }}</a>
                                @if ($hasTotal($group, $entry))<b class="tabular-nums">{{ $entry['cards']['total_state'] === 'ok' ? $fmt::percent($entry['cards']['total']) : '—' }}</b>@endif
                            </div>
                            @if ($group === 'other')<div class="text-ink-soft">{{ collect($row['roles'] ?? [])->map(fn ($role) => __("crm.roles.{$role}"))->implode(', ') }}</div>@endif
                            @foreach ($entry['cards']['cards'] as $card)
                                <div class="mt-1">{{ __("kpi_ui.names.{$card['code']}") }}: <b class="tabular-nums">{{ $fmt::whole($card['kpi']['fact'] ?? 0) }}</b>
                                    @if ($card['mode'] !== 'fact') · {{ __('kpi_ui.terms.plan') }} @if (($card['kpi']['plan'] ?? null) === null)<x-crm.badge tone="warn">{{ __('kpi_ui.flags.no_plan') }}</x-crm.badge>@else{{ $fmt::whole($card['kpi']['plan']) }} · {{ $fmt::percent($card['kpi']['achievement'] ?? null) }}@endif @endif
                                    {{-- Review m9: the same score flags as the table. --}}
                                    @if ($card['mode'] === 'scored' && isset($card['kpi']['achievement']))
                                        @if ((float) $card['kpi']['achievement'] < $threshold)<x-crm.badge tone="bad" data-flag="low">{{ __('kpi_ui.flags.low') }}</x-crm.badge>
                                        @elseif ((float) $card['kpi']['achievement'] > $cap)<x-crm.badge tone="ok" data-flag="cap">{{ __('kpi_ui.flags.cap') }}</x-crm.badge>@endif
                                    @endif
                                </div>
                            @endforeach
                            @foreach ($entry['cards']['measures'] ?? [] as $measure)
                                @include('livewire.crm.kpi.partials.team-measure-line', ['measure' => $measure])
                            @endforeach
                        </li>
                    @endforeach
                </ul>
            @endforeach
        </div>

        {{-- Table (from 56rem). --}}
        <div class="hidden @4xl:block">
            <table class="w-full border-collapse text-[13px]" data-team-table>
                <caption class="sr-only">{{ __('kpi_ui.team.caption') }}</caption>
                <thead>
                    <tr class="text-left text-xs font-semibold tracking-wide text-ink-soft uppercase">
                        <th scope="col" class="border-b border-line px-3 py-2.5">{{ __('kpi_ui.team.person') }}</th>
                        <th scope="col" class="border-b border-line px-3 py-2.5">{{ __('kpi_ui.team.kpi') }}</th>
                        @foreach (['actual', 'plan_target', 'achievement', 'score', 'total'] as $column)
                            <th scope="col" class="border-b border-line px-3 py-2.5 text-right">{{ __("kpi_ui.terms.{$column}") }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($groups as $group => $people)
                        @continue($people === [])
                        <tr><td colspan="7" class="border-b border-line bg-canvas px-3 py-2 text-[11px] font-bold tracking-wider text-ink-soft uppercase">{{ $groupLabels[$group] }}@if ($group === 'tech' && ! collect($people)->contains(fn ($entry) => $hasTotal('tech', $entry))) <span class="font-semibold tracking-normal normal-case">· {{ __('kpi_ui.team.tech_note') }}</span>@elseif ($group === 'other') <span class="font-semibold tracking-normal normal-case">· {{ __('kpi_ui.team.other_note') }}</span>@endif</td></tr>
                        @foreach ($people as $entry)
                            @php
                                $row = $entry['row'];
                                // S15a-2 K39: plan rows, then measure rows (information-only last, muted).
                                $measureLines = collect($entry['cards']['measures'] ?? [])->sortBy(fn ($measure) => (int) (bool) ($measure['info_only'] ?? false))
                                    ->map(fn ($measure) => ['code' => $measure['code'], 'measure' => $measure, 'mode' => 'measure', 'kpi' => []])->values()->all();
                                $cards = array_merge($entry['cards']['cards'], $measureLines);
                                $below = collect($measureLines)->filter(fn ($line) => ! ($line['measure']['info_only'] ?? false) && isset($line['measure']['fact'], $line['measure']['target'])
                                    && (($line['measure']['type'] ?? '') === 'not_more_than' ? (float) $line['measure']['fact'] > (float) $line['measure']['target'] : (float) $line['measure']['fact'] < (float) $line['measure']['target']))->count();
                            @endphp
                            @foreach ($cards as $index => $card)
                                @php
                                    $kpi = $card['kpi'];
                                    $low = $card['mode'] === 'scored' && isset($kpi['achievement']) && (float) $kpi['achievement'] < $threshold;
                                    $capped = $card['mode'] === 'scored' && isset($kpi['achievement']) && (float) $kpi['achievement'] > $cap;
                                @endphp
                                <tr wire:key="team-row-{{ $row['user_id'] }}-{{ $card['code'] }}" @class(['align-top', 'border-b border-line' => $index === count($cards) - 1, 'text-ink-soft' => $card['mode'] === 'measure' && ($card['measure']['info_only'] ?? false)]) data-team-row="{{ $row['user_id'] }}" @if ($card['mode'] === 'measure') data-team-measure="{{ $card['code'] }}" @endif>
                                    @if ($index === 0)
                                        <th scope="{{ count($cards) > 1 ? 'rowgroup' : 'row' }}" rowspan="{{ count($cards) }}" class="border-b border-line px-3 py-2.5 text-left font-normal">
                                            <a href="{{ route('crm.kpi.person', ['user' => $row['user_id'], 'month' => $month]) }}" class="font-bold text-primary-dark hover:underline" data-person-link="{{ $row['user_id'] }}">{{ $row['name'] }}</a>
                                            @if ($group === 'other')<span class="block text-xs text-ink-soft">{{ collect($row['roles'] ?? [])->map(fn ($role) => __("crm.roles.{$role}"))->implode(', ') }}</span>@endif
                                            @if ($below > 0)<span class="block text-xs text-ink-soft" data-team-below>{{ trans_choice('kpi_ui.team.below_target', $below, ['n' => $below]) }}</span>@endif
                                            @if (($minusCounts[$row['user_id']] ?? 0) > 0)<span class="block text-xs text-ink-soft">{{ trans_choice('kpi_ui.company.minus_rows', $minusCounts[$row['user_id']], ['n' => $minusCounts[$row['user_id']]]) }}</span>@endif
                                        </th>
                                    @endif
                                    @if ($card['mode'] === 'measure')
                                        @include('livewire.crm.kpi.partials.team-measure-cells', ['measure' => $card['measure']])
                                    @else
                                    <td class="px-3 py-2.5">{{ __("kpi_ui.names.{$card['code']}") }}</td>
                                    <td class="px-3 py-2.5 text-right tabular-nums">{{ $fmt::whole($kpi['fact'] ?? 0) }}</td>
                                    <td class="px-3 py-2.5 text-right tabular-nums">@if ($card['mode'] === 'fact')<span class="text-ink-soft">—</span>@elseif (($kpi['plan'] ?? null) === null)<x-crm.badge tone="warn">{{ __('kpi_ui.flags.no_plan') }}</x-crm.badge>@else{{ $fmt::whole($kpi['plan']) }}@endif</td>
                                    <td class="px-3 py-2.5 text-right tabular-nums">{{ $card['mode'] === 'fact' ? '—' : $fmt::percent($kpi['achievement'] ?? null) }}</td>
                                    <td class="px-3 py-2.5 text-right tabular-nums">
                                        @if ($card['mode'] !== 'scored' || ($kpi['score'] ?? null) === null)<span class="text-ink-soft">—</span>
                                        @else{{ $low ? '0' : $fmt::decimal($kpi['score']) }}@if ($low)<span class="block text-xs text-bad-fg">{{ __('kpi_ui.flags.low_short') }}</span>@elseif ($capped)<span class="block text-xs text-ok-fg">{{ __('kpi_ui.flags.cap_word') }}</span>@endif
                                        @endif
                                    </td>
                                    @endif
                                    @if ($index === 0)
                                        <td rowspan="{{ count($cards) }}" class="border-b border-line px-3 py-2.5 text-right">
                                            @if ($hasTotal($group, $entry) && $entry['cards']['total_state'] === 'ok')<b class="text-[15px] tabular-nums" data-team-total="{{ $row['user_id'] }}">{{ $fmt::percent($entry['cards']['total']) }}</b>
                                            @else<span class="text-ink-soft">—</span>@if ($hasTotal($group, $entry) && $entry['cards']['total_state'] === 'no_plan')<span class="block text-xs text-ink-soft">{{ __('kpi_ui.team.no_plan_total') }}</span>@elseif ($group === 'other')<span class="block text-xs text-ink-soft">{{ __('kpi_ui.team.fact_only') }}</span>@endif
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>

        @if ($later->isNotEmpty())
            <div class="border-t border-line px-4 py-3 text-[13px] text-ink-soft" data-team-later>
                <b class="text-ink">{{ __('kpi_ui.team.later_roles') }}:</b>
                {{ $later->map(fn ($count, $role) => __("crm.roles.{$role}").' ('.$count.($role === 'admin' ? ', '.mb_strtolower(__('kpi_ui.badges.info_only')) : '').')')->implode(' · ') }}.
            </div>
        @endif
        @if (collect($groups)->flatten(1)->isEmpty())
            <p class="px-4 py-8 text-center text-[13px] text-ink-soft">{{ __('kpi_ui.team.nobody') }}</p>
        @endif
    </section>

    <section class="@container overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="kpi-mix-heading" data-kpi-mix>
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-line px-4 py-3">
            <h2 id="kpi-mix-heading" class="text-[16px] font-bold">{{ __('kpi_ui.mix.title') }}</h2>
            <x-crm.badge>{{ __('kpi_ui.badges.info_only') }}</x-crm.badge>
            <span class="text-[12.5px] text-ink-soft">{{ __('kpi_ui.mix.sub') }}</span>
        </div>
        @if ($mixRows->isEmpty())
            <p class="px-4 py-6 text-center text-[13px] text-ink-soft" data-mix-empty>{{ __('kpi_ui.mix.empty') }}</p>
        @else
            {{-- Phones: one sentence per technician (review nit 2: the mix is shown here only, not again in the people cards). --}}
            <ul class="divide-y divide-line @4xl:hidden">
                @foreach ($mixRows as $mixFor)
                    <li class="px-4 py-3 text-[13px]" wire:key="mix-card-{{ $mixFor['user_id'] ?? 0 }}" data-mix-card><b>{{ $mixFor['name'] }}</b><span class="block text-ink-soft">{{ __('kpi_ui.mix.sentence', ['total' => $mixFor['total'], 'paid' => $mixFor['paid'], 'warranty' => $mixFor['warranty'], 'internal' => $mixFor['internal'], 'pre_sale' => $mixFor['pre_sale'], 'self' => $mixFor['self']]) }}</span></li>
                @endforeach
            </ul>
            <div class="hidden @4xl:block">
                <table class="w-full border-collapse text-[13px]" data-mix-table>
                    <caption class="sr-only">{{ __('kpi_ui.mix.caption') }}</caption>
                    <thead>
                        <tr class="text-xs font-semibold tracking-wide text-ink-soft uppercase">
                            <th scope="col" class="border-b border-line px-3 py-2.5 text-left">{{ __('kpi_ui.mix.technician') }}</th>
                            @foreach (['paid', 'warranty', 'internal', 'pre_sale', 'total', 'self'] as $column)
                                <th scope="col" class="border-b border-line px-3 py-2.5 text-right">{{ __("kpi_ui.mix.columns.{$column}") }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($mixRows as $mixFor)
                            <tr class="border-b border-line" wire:key="mix-row-{{ $mixFor['user_id'] ?? 0 }}">
                                <th scope="row" class="px-3 py-2.5 text-left font-semibold">{{ $mixFor['name'] }}</th>
                                @foreach (['paid', 'warranty', 'internal', 'pre_sale'] as $column)
                                    <td class="px-3 py-2.5 text-right tabular-nums">{{ $mixFor[$column] }} <span class="text-xs text-ink-soft">{{ $share($mixFor[$column], $mixFor['total']) }}</span></td>
                                @endforeach
                                <td class="px-3 py-2.5 text-right font-bold tabular-nums">{{ $mixFor['total'] }}</td>
                                <td class="px-3 py-2.5 text-right tabular-nums">{{ $mixFor['self'] }} <span class="text-xs text-ink-soft">{{ $share($mixFor['self'], $mixFor['total']) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="font-semibold">
                            <td class="px-3 py-2.5">{{ __('kpi_ui.mix.columns.total') }}</td>
                            @foreach (['paid', 'warranty', 'internal', 'pre_sale', 'total', 'self'] as $column)
                                <td class="px-3 py-2.5 text-right tabular-nums">{{ $mixRows->sum($column) }}</td>
                            @endforeach
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
        <p class="border-t border-line px-4 py-2.5 text-[12.5px] text-ink-soft">{{ __('kpi_ui.mix.note') }}</p>
    </section>
</div>
