{{--
    Month close (S15a spec screen 6, 8F, K25–K27). Modes: ready (incl. late and own rows), closed (incl. raced),
    earlier ("close {month} first"), nothing. Two columns from 1100px of content width; the action card first on phones.
--}}
@php($fmt = \App\Services\Kpi\KpiScreens::class)
@php($label = $month !== '' ? $fmt::monthLabel($month) : '')
@php($js = fn ($value) => \Illuminate\Support\Js::from($value))
<div>
    <div class="mb-4">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.overview') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.kpi') }}</h1>
    </div>

    @include('livewire.crm.kpi.partials.sections', ['current' => 'close'])

    @if ($mode === 'nothing')
        <section class="rounded-[14px] border border-line bg-white px-5 py-12 text-center" data-close-nothing>
            <p class="font-semibold">{{ __('kpi_ui.close.nothing_title') }}</p>
            <p class="mx-auto mt-1 max-w-lg text-[13px] text-ink-soft">
                @if ($lastClosed){{ __('kpi_ui.close.nothing_last', ['month' => $fmt::monthLabel($lastClosed)]) }} @endif
                {{ __('kpi_ui.close.nothing_current', ['month' => $fmt::monthLabel($current), 'date' => \App\Services\Kpi\KpiPeriods::end($current)->format('d.m.Y')]) }}
            </p>
            @if (\App\Services\Kpi\KpiAccess::seesAll(auth()->user()))<a href="{{ route('crm.kpi.team') }}" class="mt-3 inline-flex min-h-11 items-center font-semibold text-primary-dark hover:underline">{{ __('kpi_ui.company.open_team') }}</a>@endif
        </section>
    @elseif ($mode === 'earlier')
        <section class="rounded-[14px] border border-amber-200 bg-warn-bg px-5 py-6 text-warn-fg" data-close-earlier>
            <p class="font-semibold">{{ __('kpi_ui.close.earlier_first', ['month' => $fmt::monthLabel($earlier)]) }}</p>
            <a href="{{ route('crm.kpi.close', ['month' => $earlier]) }}" class="mt-2 inline-flex min-h-11 items-center font-semibold underline">{{ __('kpi_ui.close.open_button_month', ['month' => $fmt::monthLabel($earlier)]) }}</a>
        </section>
    @else
        @if ($raced)
            <div class="mb-4 rounded-[11px] border border-blue-200 bg-info-bg px-4 py-3 text-[13px] text-info-fg" role="alert" data-close-raced><b>{{ __('kpi_ui.close.raced_title', ['month' => $label]) }}</b> {{ __('kpi_ui.close.raced_body', ['name' => $raced['name'], 'date' => $raced['date']]) }}</div>
        @elseif ($justClosed)
            <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-[13px] text-ok-fg" role="status" data-close-done><b>{{ __('kpi_ui.close.done_title', ['month' => $label]) }}</b> {{ __('kpi_ui.close.done_body') }}</div>
        @endif

        <div class="@container">
            <div class="grid gap-4 @[56rem]:grid-cols-[minmax(0,1fr)_360px] @[56rem]:items-start">
                {{-- Action card (first on phones). --}}
                <aside class="order-first rounded-[14px] border border-line bg-white @[56rem]:order-last" aria-labelledby="kpi-close-action" data-close-action>
                    <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3">
                        <h2 id="kpi-close-action" class="text-[16px] font-bold">{{ $mode === 'closed' ? __('kpi_ui.close.state_heading') : __('kpi_ui.close.heading') }}</h2>
                        @if ($mode === 'closed')
                            <x-crm.badge tone="ok">{{ __('kpi_ui.state.closed') }}</x-crm.badge>
                        @else
                            <x-crm.badge :tone="$deadline['on_time'] ? 'info' : 'warn'" data-deadline-badge>{{ $deadline['on_time'] ? __('kpi_ui.deadline.on_time_badge') : __('kpi_ui.deadline.overdue_badge') }}</x-crm.badge>
                        @endif
                    </div>
                    <div class="flex flex-col gap-3 px-4 py-4 text-[13px]">
                        @if ($mode === 'closed')
                            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5">
                                <dt class="text-ink-soft">{{ __('kpi_ui.close.closed_at') }}</dt><dd class="font-semibold">{{ $record->closed_at->timezone(config('app.timezone'))->format('d.m.Y H:i') }}</dd>
                                <dt class="text-ink-soft">{{ __('kpi_ui.close.closed_by') }}</dt><dd>{{ $record->closer?->name ?? '—' }} @if ($record->self_closed)<x-crm.badge tone="warn">{{ __('kpi_ui.close.self_closed_flag') }}</x-crm.badge>@endif</dd>
                                <dt class="text-ink-soft">{{ __('kpi_ui.deadline.label') }}</dt><dd>{{ $deadline['date']->format('d.m.Y') }} · @if ($snapshotDeadline === false)<b class="text-warn-fg">{{ __('kpi_ui.deadline.late_result') }}</b>@else<b class="text-ok-fg">{{ __('kpi_ui.deadline.on_time') }}</b>@endif</dd>
                            </dl>
                            @if ($canExport)<a href="{{ route('crm.kpi.export', ['month' => $month]) }}" class="inline-flex min-h-11 w-full items-center justify-center rounded-[9px] bg-primary px-4 font-semibold text-white hover:bg-primary-dark sm:min-h-10" data-close-export>{{ __('kpi_ui.export.title') }}</a>@endif
                            @if ($canExport)<a href="{{ route('crm.kpi.team', ['month' => $month]) }}" class="inline-flex min-h-11 w-full items-center justify-center rounded-[9px] border border-line px-4 font-semibold hover:bg-muted-bg sm:min-h-10">{{ __('kpi_ui.company.open_team') }}</a>@endif
                        @else
                            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5" data-deadline>
                                <dt class="text-ink-soft">{{ __('kpi_ui.deadline.label') }}</dt><dd><b>{{ $deadline['date']->format('d.m.Y') }}</b>, {{ $deadline['weekday'] }}</dd>
                                @if ($deadline['on_time'])
                                    <dt class="text-ink-soft">{{ __('kpi_ui.deadline.left_label') }}</dt><dd>{{ trans_choice('kpi_ui.deadline.days', $deadline['left'], ['n' => $deadline['left']]) }}</dd>
                                @else
                                    <dt class="text-ink-soft">{{ __('kpi_ui.deadline.late_label') }}</dt><dd class="font-bold text-warn-fg">{{ trans_choice('kpi_ui.deadline.days', $deadline['late'], ['n' => $deadline['late']]) }}</dd>
                                @endif
                                <dt class="text-ink-soft">{{ __('kpi_ui.deadline.today') }}</dt><dd>{{ now()->timezone(config('app.timezone'))->format('d.m.Y') }}@if ($deadline['today_number']) · {{ __('kpi_ui.deadline.working_day', ['n' => $deadline['today_number']]) }}@endif</dd>
                            </dl>
                            @unless ($deadline['on_time'])
                                <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2 text-warn-fg" role="status">{{ __('kpi_ui.deadline.late_note', ['month' => mb_strtolower($fmt::monthName($month))]) }}</div>
                            @endunless
                            <button type="button" data-action="kpi-close-month" data-close-button
                                    @if ($blocked) aria-disabled="true" aria-describedby="kpi-close-own" @endif
                                    x-data="{ busy: false }" :aria-busy="busy ? 'true' : null"
                                    x-on:click="if ({{ $blocked ? 'true' : 'false' }}) { document.getElementById('kpi-close-own')?.focus(); return; }
                                        if (busy) { return; } busy = true;
                                        $wire.prepareClose().then((config) => {
                                            busy = false;
                                            if (typeof config === 'string') { $store.confirm.ask({ title: {{ $js(__('kpi_ui.close.refused_title')) }}, body: config, confirm: {{ $js(__('crm.confirm.close')) }}, focusConfirm: true }); return; }
                                            $store.confirm.ask(Object.assign(config, { action: ({ ticked }) => $wire.closeMonth(ticked) }));
                                        }).catch(() => { busy = false; });"
                                    @class(['inline-flex min-h-11 w-full cursor-pointer items-center justify-center rounded-[9px] px-4 font-semibold sm:min-h-10', 'bg-primary text-white hover:bg-primary-dark' => ! $blocked, 'cursor-not-allowed border border-line bg-muted-bg text-ink-soft' => $blocked])>
                                <span x-show="! busy">{{ __('kpi_ui.close.button', ['month' => $label]) }}</span>
                                <span x-show="busy" x-cloak>{{ __('kpi_ui.close.checking') }}</span>
                            </button>
                            @if ($blocked)
                                <div id="kpi-close-own" tabindex="-1" class="rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2 text-warn-fg" data-close-own><b>{{ __('kpi_ui.close.own_title') }}</b> {{ trans_choice('kpi_ui.close.own_body', $ownRows, ['n' => $ownRows, 'month' => mb_strtolower($fmt::monthName($month))]) }}</div>
                            @elseif ($ownRows > 0)
                                <p class="text-[12.5px] text-warn-fg" data-close-sole>{{ __('kpi_ui.close.sole_note') }}</p>
                            @endif
                            <p class="text-[12.5px] text-ink-soft">{{ __('kpi_ui.close.no_reopen') }}</p>
                        @endif
                    </div>
                </aside>

                <div class="flex min-w-0 flex-col gap-4">
                    <section class="rounded-[14px] border border-line bg-white" aria-labelledby="kpi-close-frozen" data-close-frozen>
                        <h2 id="kpi-close-frozen" class="border-b border-line px-4 py-3 text-[16px] font-bold">{{ $mode === 'closed' ? __('kpi_ui.close.frozen_done', ['month' => $label]) : __('kpi_ui.close.frozen', ['month' => $label]) }}</h2>
                        <dl class="grid grid-cols-1 gap-x-4 gap-y-1.5 px-4 py-4 text-[13px] sm:grid-cols-[auto_1fr]">
                            <dt class="text-ink-soft">{{ __('kpi_ui.names.company_revenue') }}</dt><dd class="font-bold tabular-nums">{{ $fmt::whole($totals['company']) }} {{ __('crm.documents.currency') }}</dd>
                            <dt class="text-ink-soft">{{ __('kpi_ui.close.plus_rows') }}</dt><dd class="tabular-nums">{{ $totals['plus_count'] }} · +{{ $fmt::whole($totals['plus']) }}</dd>
                            <dt class="text-ink-soft">{{ __('kpi_ui.close.minus_rows') }}</dt><dd class="tabular-nums">{{ $totals['minus_count'] }} · @if ($totals['minus'] < 0)−@endif{{ $fmt::whole(abs($totals['minus'])) }}</dd>
                            <dt class="text-ink-soft">{{ __('kpi_ui.close.unassigned_rows') }}</dt><dd class="tabular-nums">{{ $totals['unassigned_count'] }} · {{ $fmt::whole($totals['unassigned']) }}</dd>
                            <dt class="text-ink-soft">{{ __('kpi_ui.close.people') }}</dt><dd>{{ __('kpi_ui.close.people_value', ['sales' => $totals['sales_people'], 'tech' => $totals['tech_people']]) }}</dd>
                            <dt class="text-ink-soft">{{ __('kpi_ui.close.plans') }}</dt><dd>{{ __('kpi_ui.close.plans_value', ['month' => $label]) }}</dd>
                            <dt class="text-ink-soft">{{ __('kpi_ui.close.tickets') }}</dt><dd>{{ __('kpi_ui.close.tickets_value', ['n' => $totals['tickets']]) }}</dd>
                        </dl>
                        @if ($mode !== 'closed')
                            <p class="px-4 pb-4 text-[13px] text-ink-soft">{{ __('kpi_ui.close.after_note', ['month' => mb_strtolower($fmt::monthName($month)), 'next' => mb_strtolower($fmt::monthName(\App\Services\Kpi\KpiPeriods::next($month)))]) }}</p>
                        @endif
                    </section>

                    @php($warnCount = collect($items)->where('tone', 'warn')->count())
                    <section class="rounded-[14px] border border-line bg-white" aria-labelledby="kpi-close-checks" data-close-checks>
                        <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3">
                            <h2 id="kpi-close-checks" class="text-[16px] font-bold">{{ $mode === 'closed' ? __('kpi_ui.close.checks_done') : __('kpi_ui.close.checks') }}</h2>
                            @if ($mode !== 'closed')
                                @if ($warnCount > 0)<x-crm.badge tone="warn">{{ trans_choice('kpi_ui.close.warn_count', $warnCount, ['n' => $warnCount]) }}</x-crm.badge>@else<x-crm.badge tone="ok">{{ __('kpi_ui.close.no_warnings') }}</x-crm.badge>@endif
                                <span class="text-[12.5px] text-ink-soft">{{ __('kpi_ui.close.not_blocking') }}</span>
                            @else
                                <span class="text-[12.5px] text-ink-soft">{{ __('kpi_ui.close.kept') }}</span>
                            @endif
                        </div>
                        @if ($items === [])
                            <p class="px-4 py-4 text-[13px] text-ink-soft">{{ __('kpi_ui.close.no_warnings') }}</p>
                        @else
                            <ul class="divide-y divide-line">
                                @foreach ($items as $item)
                                    <li class="flex flex-wrap gap-x-3 gap-y-1 px-4 py-3 text-[13px]" wire:key="check-{{ $item['key'] }}" data-check="{{ $item['key'] }}" data-check-tone="{{ $item['tone'] }}">
                                        <span aria-hidden="true" @class(['mt-0.5 flex size-5 flex-none items-center justify-center rounded-full text-[11px] font-bold', 'bg-warn-bg text-warn-fg' => $item['tone'] === 'warn', 'bg-ok-bg text-ok-fg' => $item['tone'] === 'ok', 'bg-info-bg text-info-fg' => $item['tone'] === 'info'])>{{ ['warn' => '!', 'ok' => '✓', 'info' => 'i'][$item['tone']] }}</span>
                                        <div class="min-w-0 flex-1">
                                            <p @class(['font-semibold' => $item['tone'] === 'warn'])>{{ $item['text'] }}</p>
                                            @if ($item['sub'])<p class="text-ink-soft">{{ $item['sub'] }}</p>@endif
                                        </div>
                                        @if ($item['link'])<a href="{{ $item['link'] }}" class="inline-flex min-h-11 basis-full items-center pl-8 font-semibold text-primary-dark hover:underline sm:basis-auto sm:flex-none sm:self-center sm:pl-0">{{ $item['link_label'] }}</a>@endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                </div>
            </div>
        </div>
    @endif
</div>
