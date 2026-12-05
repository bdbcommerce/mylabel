{{--
    KPI plans (S15a spec screen 5, 8E, K12–K15). Quarter grid from sm (scrolls inside its card, sticky first columns);
    below sm one month at a time (client-side month select) with one card per person. Future month = input (one Save,
    Ctrl/⌘+S, unsaved guard, Enter / Shift+Enter move down / up); started = value + ✎ (dialog with a required reason,
    saved at once); closed = value only. Finance: values only, "Faqat koʻrish".
--}}
@php $fmt = \App\Services\Kpi\KpiScreens::class; @endphp
@php $js = fn ($value) => \Illuminate\Support\Js::from($value); @endphp
@php $unit = fn (string $code) => \App\Enums\KpiCode::tryFrom($code)?->unitShort() ?? __('crm.documents.currency'); @endphp
@php $stateLabel = ['future' => __('kpi_ui.plans.state_future'), 'started' => __('kpi_ui.plans.state_started'), 'closed' => __('kpi_ui.plans.state_closed')]; @endphp
@php $groupLabels = ['company' => __('kpi_ui.plans.company'), 'sales' => __('kpi_ui.team.sales'), 'tech' => __('kpi_ui.team.tech'), 'courier' => __('kpi_ui.team.courier'), 'other' => __('kpi_ui.team.other')]; @endphp
@php $errorCount = count($cellErrors); @endphp
<div x-data="{
         month: 0,
         changed: 0,
         mac: /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent),
         {{-- Changed cells are marked and counted while typing (review m8): value vs the saved value in data-initial. --}}
         recount() {
             const keys = new Set();
             this.$root.querySelectorAll('[data-plan-input]').forEach((input) => {
                 const changed = input.value.replace(/\s/g, '') !== (input.dataset.initial ?? '').replace(/\s/g, '');
                 input.toggleAttribute('data-changed', changed);
                 if (changed) { keys.add(input.dataset.cell); }
             });
             this.changed = keys.size;
         },
         async saveGrid() {
             const errors = await $wire.save();
             this.$nextTick(() => {
                 this.recount();
                 {{-- QA: focus the first invalid cell that is visible (the grid on desktop, the card on phones). --}}
                 if (errors > 0) { [...this.$root.querySelectorAll('[data-plan-input][aria-invalid=true]')].find((input) => input.offsetParent !== null)?.focus(); }
             });
         },
         move(event) {
             const target = event.target;
             if (! target.matches('[data-plan-input]')) { return; }
             event.preventDefault();
             const list = [...this.$root.querySelectorAll('[data-plan-input][data-month=\'' + target.dataset.month + '\']')].filter((element) => element.offsetParent !== null);
             list[list.indexOf(target) + (event.shiftKey ? -1 : 1)]?.focus();
         },
     }"
     @if ($canManage) x-on:keydown.window.ctrl.s.prevent="saveGrid()" x-on:keydown.window.meta.s.prevent="saveGrid()" @endif
     x-on:keydown.enter="move($event)" x-on:input="if ($event.target.matches('[data-plan-input]')) { const twin = $root.querySelectorAll('[data-cell=\x27' + $event.target.dataset.cell + '\x27]'); twin.forEach((input) => { if (input !== $event.target) { input.value = $event.target.value; } }); recount(); }"
     x-on:crm-guard-clean.window="$nextTick(() => recount())" data-guard-scope>
    @if ($canManage)
        <x-crm.unsaved-guard :dirty="$dirtyCount > 0 || $errorCount > 0" track-input sticky
                             :title="__('kpi_ui.plans.guard_title')" :body="__('kpi_ui.plans.guard_body')"
                             :confirm="__('kpi_ui.plans.guard_confirm')" :cancel="__('crm.offer_editor.keep_editing')" />
    @endif

    <div class="mb-4">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.overview') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.kpi') }}</h1>
    </div>

    @include('livewire.crm.kpi.partials.sections', ['current' => 'plans'])

    <div class="mb-4 flex flex-wrap items-center gap-x-3 gap-y-2">
        <x-crm.month-picker :options="$quarterOptions" :value="$quarter" model="quarter" id="kpi-quarter" class="w-full sm:w-auto"
                            :label="__('kpi_ui.plans.quarter')" :previous-label="__('kpi_ui.plans.previous_quarter')" :next-label="__('kpi_ui.plans.next_quarter')"
                            previous="previousQuarter" next="nextQuarter" :announce="$quarterOptions[$quarter] ?? ''" />
        @if ($canManage)
            @if (collect($monthStates)->contains('future'))
                <button type="button" data-action="kpi-copy" data-plan-copy
                        x-on:click="$wire.copyChoices().then((choices) => {
                            if (! choices.length) { $store.confirm.ask({ title: {{ $js(__('kpi_ui.plans.copy_title')) }}, body: {{ $js(__('kpi_ui.plans.errors.not_started_only')) }}, confirm: {{ $js(__('crm.confirm.close')) }}, focusConfirm: true }); return; }
                            $store.confirm.ask({
                                title: {{ $js(__('kpi_ui.plans.copy_title')) }},
                                selects: [{ name: 'period', label: {{ $js(__('kpi_ui.plans.copy_target')) }}, hint: {{ $js(__('kpi_ui.plans.copy_hint')) }}, options: choices.map((choice) => ({ value: choice.value, label: choice.label + ' · ' + {{ $js(__('kpi_ui.plans.copy_preview')) }}.replace(':fill', choice.fill).replace(':keep', choice.keep).replace(':skip', choice.skip).replace(':overwrite', choice.overwrite) })) }],
                                checks: [{ value: 'overwrite', label: {{ $js(__('kpi_ui.plans.copy_overwrite')) }} }], checksLabel: {{ $js(__('kpi_ui.plans.copy_options')) }},
                                note: {{ $js(__('kpi_ui.plans.fill_note')) }},
                                confirm: {{ $js(__('kpi_ui.plans.copy_confirm')) }},
                                action: ({ selects, checks }) => $wire.copyPrevious(selects.period, checks.includes('overwrite')),
                            });
                        })"
                        class="inline-flex min-h-11 w-full cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white px-3.5 text-[14px] font-semibold hover:bg-muted-bg sm:ml-auto sm:min-h-9 sm:w-auto sm:text-[13px]">{{ __('kpi_ui.plans.copy') }}</button>
            @endif
        @else
            <x-crm.badge data-view-only>{{ __('kpi_ui.plans.view_only') }}</x-crm.badge>
            <span class="text-[13px] text-ink-soft">{{ __('kpi_ui.plans.view_only_note') }}</span>
        @endif
    </div>

    @if ($canManage)
        <p class="mb-4 rounded-[11px] border border-blue-200 bg-info-bg px-4 py-3 text-[13px] text-info-fg" role="note">{{ __('kpi_ui.plans.intro') }}</p>
    @endif
    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-[13px] text-ok-fg" role="status" data-plans-notice>{{ $notice }}</div>
    @endif

    {{-- One cell: input (future, admin), value + ✎ (started, admin), value (closed / finance). --}}
    @php
    $cell = function (array $row, string $code, string $period, bool $phone = false) use ($monthStates, $canManage, $cellErrors, $planOf, $fmt, $js, $changedCells, $original) {
        $key = \App\Livewire\Crm\Kpi\Plans::key($row['user_id'], $code, $period);
        $state = $monthStates[$period];
        $plan = $planOf($row['user_id'], $code, $period);
        $label = $row['name'].', '.__("kpi_ui.names.{$code}").', '.$fmt::monthLabel($period);
        $id = 'plan-'.$key.($phone ? '-m' : '');
        if ($state === 'future' && $canManage) {
            $error = $cellErrors[$key] ?? null;
            return '<input type="text" inputmode="numeric" id="'.e($id).'" wire:model="cells.'.e($key).'" data-plan-input data-month="'.e($period).'" data-cell="'.e($key).'" data-initial="'.e($original[$key] ?? '').'"'
                .' aria-label="'.e($label).'"'.($error ? ' aria-invalid="true" aria-describedby="'.e($id).'-error"' : '')
                .' class="min-h-11 w-full min-w-[8rem] rounded-lg border border-line bg-white px-2.5 text-right text-base tabular-nums outline-none focus:border-primary aria-invalid:border-red-500 data-changed:border-primary data-changed:bg-primary-light/40 data-changed:shadow-[inset_3px_0_0_var(--color-primary)] sm:min-h-9 sm:text-[13px]">'
                .($error ? '<span id="'.e($id).'-error" class="mt-1 block text-[12px] font-semibold text-bad-fg" data-cell-error>'.e($error).'</span>' : '');
        }
        $value = $plan === null ? '<span class="text-ink-soft">—</span>' : '<span class="tabular-nums">'.e($fmt::whole($plan)).'</span>';
        if ($state === 'started' && $canManage) {
            $config = [
                'title' => __('kpi_ui.plans.change_title'),
                'body' => $row['name'].' · '.__("kpi_ui.names.{$code}").' · '.$fmt::monthLabel($period),
                'warningTitle' => __('kpi_ui.plans.started_note', ['month' => $fmt::monthName($period)]),
                'summary' => [[__('kpi_ui.plans.current'), $plan === null ? '—' : $fmt::whole($plan)]],
                'inputs' => [['name' => 'value', 'label' => __('kpi_ui.plans.new_value'), 'value' => $plan === null ? '' : $fmt::whole($plan), 'inputmode' => 'numeric', 'hint' => __('kpi_ui.plans.new_value_hint'), 'required' => false]],
                'reason' => 'required', 'reasonLabel' => __('kpi_ui.plans.reason'), 'reasonError' => __('kpi_ui.plans.errors.reason'),
                'confirm' => __('kpi_ui.plans.change_confirm'),
            ];
            $button = '<button type="button" data-action="plan-change-'.e($key).'" data-plan-change="'.e($key).'"'
                .' x-on:click="$store.confirm.ask(Object.assign('.e($js($config)).', { action: ({ inputs, reason }) => $wire.changePlan('.e($js($key)).', inputs.value, reason) }))"'
                .($phone || $plan === null
                    ? ' class="inline-flex min-h-11 cursor-pointer items-center rounded-lg border border-line px-2.5 text-[13px] font-semibold hover:bg-muted-bg sm:min-h-8">'.e($plan === null ? __('kpi_ui.plans.enter') : __('kpi_ui.plans.change_text')).'</button>'
                    : ' class="inline-flex size-8 cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg" aria-label="'.e(__('kpi_ui.plans.change_aria', ['cell' => $label])).'" title="'.e(__('kpi_ui.plans.change_text')).'"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg></button>');
            $value = ($plan === null ? '<span class="mr-1 inline-flex rounded-full bg-warn-bg px-2 py-0.5 text-[11.5px] font-semibold text-warn-fg">'.e(__('kpi_ui.flags.no_plan')).'</span>' : $value.' ').$button;
        } elseif ($state !== 'future' && $plan === null && $row['user_id'] !== null) {
            $value = '<span class="inline-flex rounded-full bg-warn-bg px-2 py-0.5 text-[11.5px] font-semibold text-warn-fg">'.e(__('kpi_ui.flags.no_plan')).'</span>';
        }
        if (in_array($key, $changedCells, true)) {
            $value .= '<a href="#kpi-plan-changes" class="mt-0.5 block text-[11.5px] text-ink-soft underline">'.e(__('kpi_ui.plans.changed_marker')).'</a>';
        }
        return '<div class="flex flex-wrap items-center justify-end gap-1">'.$value.'</div>';
    };
    @endphp

    {{-- Phones: one month at a time. --}}
    <div class="sm:hidden" data-plans-phone>
        <label for="kpi-plan-month" class="mb-1 block text-[13px] font-semibold text-ink-soft">{{ __('kpi_ui.picker.month') }}</label>
        <select id="kpi-plan-month" x-model.number="month" class="mb-3 min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base">
            @foreach ($months as $index => $period)
                <option value="{{ $index }}">{{ $fmt::monthLabel($period) }} · {{ $stateLabel[$monthStates[$period]] }}</option>
            @endforeach
        </select>
        @foreach ($months as $index => $period)
            <div x-show="month === {{ $index }}" @if ($index > 0) x-cloak @endif class="flex flex-col gap-3" wire:key="plans-phone-{{ $period }}">
                @foreach ($rows as $row)
                    <section class="rounded-[14px] border border-line bg-white p-3" wire:key="plans-phone-{{ $period }}-{{ $row['user_id'] ?? 0 }}">
                        <h3 class="text-[15px] font-bold">{{ $row['name'] }} <span class="text-[12px] font-semibold text-ink-soft">· {{ $groupLabels[$row['group']] }}</span></h3>
                        @foreach ($row['codes'] as $code)
                            <div class="mt-2">
                                <label for="plan-{{ \App\Livewire\Crm\Kpi\Plans::key($row['user_id'], $code, $period) }}-m" class="mb-1 block py-1 text-[13px] text-ink-soft">{{ __("kpi_ui.names.{$code}") }}, {{ $unit($code) }}</label>
                                {!! $cell($row, $code, $period, true) !!}
                            </div>
                        @endforeach
                    </section>
                @endforeach
            </div>
        @endforeach
    </div>

    {{-- Quarter grid (sm and up). --}}
    <section class="hidden overflow-x-auto rounded-[14px] border border-line bg-white sm:block" data-plans-grid>
        <table class="w-full border-collapse text-[13px]">
            <caption class="sr-only">{{ __('kpi_ui.plans.caption') }}</caption>
            <thead>
                <tr class="text-left text-xs font-semibold tracking-wide text-ink-soft uppercase">
                    <th scope="col" class="sticky left-0 z-10 border-b border-line bg-white px-3 py-2.5">{{ __('kpi_ui.team.person') }}</th>
                    <th scope="col" class="border-b border-line px-3 py-2.5">{{ __('kpi_ui.team.kpi') }}</th>
                    @foreach ($months as $period)
                        <th scope="col" class="border-b border-line px-3 py-2.5 text-right" wire:key="plans-head-{{ $period }}">{{ $fmt::monthLabel($period) }}
                            <span @class(['block text-[11px] font-semibold tracking-normal normal-case', 'text-ok-fg' => $monthStates[$period] === 'closed', 'text-info-fg' => $monthStates[$period] === 'started', 'text-ink-soft' => $monthStates[$period] === 'future'])>@if ($monthStates[$period] === 'closed')<span aria-hidden="true">🔒 </span>@endif{{ $stateLabel[$monthStates[$period]] }}</span>
                        </th>
                    @endforeach
                    @if ($canManage)<th scope="col" class="border-b border-line px-3 py-2.5"><span class="sr-only">{{ __('kpi_ui.plans.actions') }}</span></th>@endif
                </tr>
            </thead>
            <tbody>
                @php $lastGroup = null; @endphp
                @foreach ($rows as $row)
                    @if ($row['group'] !== $lastGroup)
                        <tr><td colspan="{{ 3 + count($months) }}" class="border-b border-line bg-canvas px-3 py-2 text-[11px] font-bold tracking-wider text-ink-soft uppercase">{{ $groupLabels[$row['group']] }}</td></tr>
                        @php $lastGroup = $row['group']; @endphp
                    @endif
                    @foreach ($row['codes'] as $index => $code)
                        <tr wire:key="plans-row-{{ $row['user_id'] ?? 0 }}-{{ $code }}" @class(['align-top', 'border-b border-line' => $index === count($row['codes']) - 1]) data-plan-row="{{ ($row['user_id'] ?? 0).'__'.$code }}">
                            @if ($index === 0)
                                <th scope="{{ count($row['codes']) > 1 ? 'rowgroup' : 'row' }}" rowspan="{{ count($row['codes']) }}" class="sticky left-0 z-10 border-b border-line bg-white px-3 py-2.5 text-left font-semibold">{{ $row['name'] }}</th>
                            @endif
                            <td class="px-3 py-2.5">{{ __("kpi_ui.names.{$code}") }}, {{ $unit($code) }}
                                @if ($row['user_id'] === null)<span class="mt-0.5 block text-[11.5px] text-ink-soft" data-personal-sums>{{ __('kpi_ui.plans.personal_sum') }}: {{ collect($months)->map(fn ($period) => $personalSums[$period] > 0 ? $fmt::whole($personalSums[$period]) : '—')->implode(' · ') }}</span>@endif
                            </td>
                            @foreach ($months as $period)
                                <td class="px-3 py-2.5 text-right" wire:key="plans-cell-{{ $row['user_id'] ?? 0 }}-{{ $code }}-{{ $period }}">{!! $cell($row, $code, $period) !!}</td>
                            @endforeach
                            @if ($canManage)
                                <td class="px-3 py-2.5">
                                    @if (collect($monthStates)->contains('future'))
                                        @php $rowKey = ($row['user_id'] ?? 0).'__'.$code; @endphp
                                        @php
                                        $fillConfig = [
                                            'title' => __('kpi_ui.plans.quarter_title'),
                                            'body' => $row['name'].' · '.__("kpi_ui.names.{$code}").' · '.($quarterOptions[$quarter] ?? ''),
                                            'options' => [['value' => 'same', 'label' => __('kpi_ui.plans.quarter_same'), 'hint' => __('kpi_ui.plans.quarter_same_hint')], ['value' => 'split', 'label' => __('kpi_ui.plans.quarter_split'), 'hint' => __('kpi_ui.plans.quarter_split_hint')]],
                                            'optionsLabel' => __('kpi_ui.plans.quarter_how'),
                                            'inputs' => [['name' => 'amount', 'label' => __('kpi_ui.plans.quarter_amount'), 'inputmode' => 'numeric', 'required' => true]],
                                            'note' => __('kpi_ui.plans.fill_note'),
                                            'confirm' => __('kpi_ui.plans.quarter_confirm'),
                                        ];
                                        @endphp
                                        <button type="button" data-action="plan-quarter-{{ $rowKey }}" data-plan-quarter="{{ $rowKey }}"
                                                x-on:click="$store.confirm.ask(Object.assign({{ $js($fillConfig) }}, { action: ({ choice, inputs }) => $wire.fillQuarter({{ $js($rowKey) }}, choice, inputs.amount) }))"
                                                class="inline-flex min-h-9 cursor-pointer items-center rounded-lg border border-line px-2.5 text-[12.5px] font-semibold whitespace-nowrap hover:bg-muted-bg">{{ __('kpi_ui.plans.quarter_button') }}</button>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>
    </section>

    @if ($canManage && collect($monthStates)->contains('future'))
        <div class="sticky bottom-0 z-20 mt-4 flex flex-wrap items-center gap-2 rounded-[14px] border border-line bg-white px-3 py-2.5 pb-[max(0.625rem,env(safe-area-inset-bottom))] shadow-lg" data-plans-savebar>
            <span class="min-w-0 flex-1 text-[13px]" role="status">
                <b x-show="changed > 0" x-cloak data-live-changed>{{ __('kpi_ui.plans.changed_live', ['n' => '']) }}<span x-text="changed"></span></b>
                <span x-show="changed === 0">
                @if ($dirtyCount > 0 || $errorCount > 0)
                    <b>{{ trans_choice('kpi_ui.plans.changed_count', $dirtyCount, ['n' => $dirtyCount]) }}</b>@if ($errorCount > 0) · <span class="text-bad-fg">{{ trans_choice('kpi_ui.plans.error_count', $errorCount, ['n' => $errorCount]) }}</span>@endif · {{ __('kpi_ui.plans.unsaved') }}
                @else
                    <span class="text-ink-soft">{{ __('kpi_ui.plans.save_hint') }}</span>
                @endif
                </span>
                @if ($errorCount > 0)<span x-show="changed > 0" x-cloak class="text-bad-fg"> · {{ trans_choice('kpi_ui.plans.error_count', $errorCount, ['n' => $errorCount]) }}</span>@endif
            </span>
            <button type="button" wire:click="resetCells" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line px-3.5 text-[14px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('crm.confirm.cancel') }}</button>
            <button type="button" x-on:click="saveGrid()" class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-[9px] bg-primary px-4 text-[14px] font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]" data-plans-save>
                {{ __('kpi_ui.plans.save') }} <span class="hidden font-mono text-[11px] opacity-80 sm:inline" x-text="mac ? '⌘S' : 'Ctrl+S'">Ctrl+S</span>
            </button>
        </div>
    @endif

    <section class="mt-4 overflow-hidden rounded-[14px] border border-line bg-white" id="kpi-plan-changes" aria-labelledby="kpi-plan-changes-heading" data-plan-changes>
        <div class="flex flex-wrap items-baseline gap-x-3 border-b border-line px-4 py-3">
            <h2 id="kpi-plan-changes-heading" class="text-[16px] font-bold">{{ __('kpi_ui.plans.changes_title') }}</h2>
            <span class="text-[12.5px] text-ink-soft">{{ $quarterOptions[$quarter] ?? '' }} · {{ $changes->count() }}</span>
        </div>
        @if ($changes->isEmpty())
            <p class="px-4 py-4 text-[13px] text-ink-soft">{{ __('kpi_ui.plans.changes_empty') }}</p>
        @else
            <ul class="divide-y divide-line">
                @foreach ($changes as $change)
                    <li class="px-4 py-3 text-[13px]" wire:key="plan-change-{{ $change->id }}" data-plan-change-row="{{ $change->id }}">
                        <div class="flex flex-wrap justify-between gap-2">
                            <span><b>{{ $change->user?->name ?? __('kpi_ui.plans.company') }}</b> · {{ __("kpi_ui.names.{$change->kpi_code->value}") }} · {{ $fmt::monthLabel($change->period) }}</span>
                            <span class="tabular-nums">{{ $change->old_target === null ? '—' : $fmt::whole($change->old_target) }} → {{ $change->new_target === null ? '—' : $fmt::whole($change->new_target) }}</span>
                        </div>
                        <div class="text-ink-soft">{{ $change->created_at->timezone(config('app.timezone'))->format('d.m.Y H:i') }} · {{ $change->changer?->name ?? '—' }}@if ($change->reason) · {{ $change->reason }}@endif</div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
